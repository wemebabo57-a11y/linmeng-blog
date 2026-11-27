<?php
/**
 * 数据备份 / 还原 v2.1
 * - 一键导出：数据库 SQL + 文章 Markdown 打包为 zip 下载
 * - 一键导入：上传上面导出的原格式 zip，完全覆盖还原
 * - 自动备份：按固定间隔把同样的 zip 上传到 GitHub 仓库，并自动清理超期备份
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Backup.php';
require_once APP_ROOT . '/includes/AutoBackup.php';

session_start();
requireAdmin();

$pageTitle = '数据备份';
$currentPage = 'backup';

$error = '';
$success = '';
$importResult = null;
$autoResult = null;          // 自动备份「立即执行」的结果
$autoTestResult = null;      // 连接测试结果
$revealedWebKey = null;      // 本次新生成的触发密钥，仅当次显示

// 单次上传上限（upload_max_filesize 与 post_max_size 取较小值，仅用于提示）
$effectiveUploadMax = min(
    appParseSize(ini_get('upload_max_filesize')),
    appParseSize(ini_get('post_max_size'))
);

// 自动备份按间隔兜底检查由公共后台模板统一调度。

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $action = $_POST['action'] ?? 'export';

        // 自动备份同样能导出全库或改写导出目标，不能复用入口处的管理员权限缓存。
        if (in_array($action, ['auto_save', 'auto_run', 'auto_test', 'auto_genkey'], true) && !isAdmin(true)) {
            $error = '管理员权限已变更，请重新登录后再试';
        } elseif ($action === 'export') {
            // 高危动作强制新鲜校验：备份含全库明文数据，跳过 60s 缓存直查库，防降权/禁用窗口内导出
            if (!isAdmin(true)) {
                $error = '管理员权限已变更，请重新登录后再试';
            } else {
            $tmpFile = null;
            try {
                if (!class_exists('ZipArchive')) {
                    throw new RuntimeException('当前 PHP 未启用 ZipArchive 扩展，无法生成压缩包。');
                }
                $tmpFile = Backup::exportZip(db()->getPdo(), APP_ROOT, DB_NAME);
                // M11：备份下载审计（备份含全库数据，记录谁、何时、下多大）
                error_log(sprintf('backup export download: uid=%s ip=%s size=%d file=%s', $_SESSION['user_id'] ?? '?', Security::getClientIp(), filesize($tmpFile), basename($tmpFile)));

                // 推送下载
                $downloadName = 'backup-' . date('Ymd-His') . '.zip';
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $downloadName . '"');
                header('Content-Length: ' . filesize($tmpFile));
                header('Cache-Control: no-store');
                readfile($tmpFile);
                @unlink($tmpFile);
                exit;
            } catch (Throwable $e) {
                if ($tmpFile) {
                    @unlink($tmpFile);
                }
                $error = '备份失败：' . $e->getMessage();
            }
            } // end fresh-admin guard
        } elseif ($action === 'import') {
            // 完全覆盖还原，可能耗时较长
            @set_time_limit(0);

            // 高危动作强制新鲜校验：跳过 60s 缓存直查库，防降权/禁用窗口内执行破坏性还原
            if (!isAdmin(true)) {
                $error = '管理员权限已变更，请重新登录后再试';
            } elseif (($_POST['confirm_overwrite'] ?? '') !== '1') {
                $error = '请先勾选「我已知晓：导入会完全覆盖现有数据」';
            } elseif (empty($_FILES['backup_zip']) || !isset($_FILES['backup_zip']['tmp_name'])) {
                $error = '请选择要导入的备份 zip 文件'
                    . ($effectiveUploadMax < PHP_INT_MAX ? '（单次上传上限约 ' . appFormatSize($effectiveUploadMax) . '）' : '');
            } else {
                $file = $_FILES['backup_zip'];
                $tmpFile = null;

                try {
                    if (!class_exists('ZipArchive')) {
                        throw new RuntimeException('当前 PHP 未启用 ZipArchive 扩展，无法读取压缩包。');
                    }
                    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                        throw new RuntimeException(appUploadErrorMessage((int)$file['error']));
                    }
                    if (!is_uploaded_file($file['tmp_name'])) {
                        throw new RuntimeException('上传文件校验失败，请重试。');
                    }

                    // 落盘到临时目录，交由 Backup 统一处理
                    $tmpFile = tempnam(sys_get_temp_dir(), 'lmimp_');
                    if ($tmpFile === false || !move_uploaded_file($file['tmp_name'], $tmpFile)) {
                        throw new RuntimeException('无法保存上传的压缩包，请检查系统临时目录权限。');
                    }

                    $info = Backup::inspectZip($tmpFile);
                    if (!$info['valid']) {
                        throw new RuntimeException($info['message'] ?: '压缩包内容无法识别。');
                    }

                    $importResult = Backup::importZip($tmpFile, db()->getPdo(), APP_ROOT, true);
                    // 还原后必须清掉页面缓存与 sitemap/rss：否则访客在 TTL 内仍会拿到还原前的页面
                    app_purge_page_cache();
                    $success = sprintf(
                        '还原完成：数据库执行 %d 条语句（重建 %d 张表），文章 Markdown 还原 %d 个。',
                        $importResult['statements'],
                        $importResult['tables'],
                        $importResult['articles']
                    );
                    if (!empty($importResult['warnings'])) {
                        $success .= ' 注意：' . implode('；', array_slice($importResult['warnings'], 0, 5));
                    }
                    if (!empty($importResult['snapshot'])) {
                        $success .= ' 还原前快照已保存：' . $importResult['snapshot'];
                    }
                } catch (Throwable $e) {
                    $error = '导入失败：' . $e->getMessage();
                } finally {
                    if ($tmpFile) {
                        @unlink($tmpFile);
                    }
                }
            }
        } elseif ($action === 'auto_save') {
            $saved = AutoBackup::saveConfig([
                'enabled' => ($_POST['auto_backup_enabled'] ?? '') === '1',
                'token' => $_POST['auto_backup_token'] ?? '',
                'clear_token' => ($_POST['clear_token'] ?? '') === '1',
                'repo' => $_POST['auto_backup_repo'] ?? '',
                'branch' => $_POST['auto_backup_branch'] ?? '',
                'folder' => $_POST['auto_backup_folder'] ?? '',
                'interval_hours' => $_POST['auto_backup_interval_hours'] ?? AutoBackup::DEFAULT_INTERVAL_HOURS,
                'retention_days' => $_POST['auto_backup_retention_days'] ?? AutoBackup::DEFAULT_RETENTION_DAYS,
                'web_key' => $_POST['auto_backup_web_key'] ?? '',
            ]);

            if (!empty($saved['errors'])) {
                $error = '保存失败：' . implode('；', $saved['errors']);
            } else {
                $success = '自动备份设置已保存'
                    . (($_POST['auto_backup_enabled'] ?? '') === '1' ? '，已启用' : '')
                    . (($_POST['clear_token'] ?? '') === '1' ? '（Token 已清除）' : '');
            }
        } elseif ($action === 'auto_run') {
            // 手动立即生成并上传一次备份。
            @set_time_limit(600);
            $autoResult = AutoBackup::run(true, 'manual');
            if (!empty($autoResult['ok'])) {
                $success = $autoResult['message'] . '（Web 同步执行，可能阻塞数分钟；常规备份请使用 CLI/cron）';
            } else {
                $error = '立即备份失败：' . $autoResult['message'];
            }
        } elseif ($action === 'auto_test') {
            $autoTestResult = AutoBackup::testConnection();
            if (!empty($autoTestResult['ok'])) {
                $success = '连接测试通过：' . $autoTestResult['message'];
            } else {
                $error = '连接测试失败：' . $autoTestResult['message'];
            }
        } elseif ($action === 'auto_genkey') {
            $revealedWebKey = AutoBackup::generateWebKey();
            $success = '已生成新的触发密钥，请立即复制保存（仅本次显示）。';
        }
    }
}

/**
 * 解析 php.ini 的 size 写法（如 8M / 2G）为字节数；0 或空表示不限
 */
function appParseSize($value): int
{
    $value = trim((string)$value);
    if ($value === '') {
        return PHP_INT_MAX;
    }
    $unit = strtolower(substr($value, -1));
    $num = (float)$value;
    switch ($unit) {
        case 'g':
            $num *= 1024 * 1024 * 1024;
            break;
        case 'm':
            $num *= 1024 * 1024;
            break;
        case 'k':
            $num *= 1024;
            break;
    }
    if ($num <= 0) {
        // php.ini 中 0 代表不限制
        return PHP_INT_MAX;
    }
    return (int)$num;
}

function appFormatSize(int $bytes): string
{
    // 统一走 includes/functions.php 的 formatFileSize()，保留本别名防历史调用散落。
    return formatFileSize($bytes);
}

function appUploadErrorMessage(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
            return '上传文件超过服务器 upload_max_filesize 限制。';
        case UPLOAD_ERR_FORM_SIZE:
            return '上传文件超过表单限制。';
        case UPLOAD_ERR_PARTIAL:
            return '文件只上传了一部分，请重试。';
        case UPLOAD_ERR_NO_FILE:
            return '没有选择文件。';
        case UPLOAD_ERR_NO_TMP_DIR:
            return '服务器缺少临时目录。';
        case UPLOAD_ERR_CANT_WRITE:
            return '服务器写入磁盘失败。';
        case UPLOAD_ERR_EXTENSION:
            return '上传被 PHP 扩展中断。';
        default:
            return '上传失败（错误码 ' . $code . '）。';
    }
}

/**
 * 把时间戳格式化为「Y-m-d H:i:s」，0 或无效值返回占位符
 */
function appTimeLabel($timestamp, string $empty = '—'): string
{
    $timestamp = (int)$timestamp;
    return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : $empty;
}

/**
 * 相对当前时间的人类可读描述（传入目标时间戳，过去显示「…前」，未来显示「…后」）
 */
function appRelative(int $timestamp): string
{
    $delta = $timestamp - time();
    $future = $delta > 0;
    $seconds = abs($delta);
    if ($seconds < 60) {
        $text = $seconds . ' 秒';
    } elseif ($seconds < 3600) {
        $text = floor($seconds / 60) . ' 分钟';
    } elseif ($seconds < 86400) {
        $text = floor($seconds / 3600) . ' 小时 ' . floor(($seconds % 3600) / 60) . ' 分钟';
    } else {
        $text = floor($seconds / 86400) . ' 天 ' . floor(($seconds % 86400) / 3600) . ' 小时';
    }
    return $text . ($future ? '后' : '前');
}

$autoStatus = AutoBackup::status();
$autoCfg = $autoStatus['config'];
$autoProblems = $autoStatus['problems'];
$autoNextAt = (int)$autoStatus['next_at'];
$autoLastSuccess = (string)$autoStatus['last_success'];
$autoLock = $autoStatus['lock'] ?? ['state' => 'available', 'info' => [], 'message' => ''];

// 仓库内现有备份清单（带缓存，失败不影响页面其余部分）
// 只要求 Token 与仓库可用；ZipArchive/cURL 属于执行期依赖，不影响读取清单
$autoListing = null;
if ($autoCfg['token_state'] === 'ok' && $autoCfg['repo'] !== '' && AutoBackup::isValidRepo($autoCfg['repo'])) {
    $autoListing = AutoBackup::repoListing($autoCfg, isset($_GET['refresh_repo']));
}

$siteRoot = rtrim(str_replace('\\', '/', APP_ROOT), '/');
$cliCommand = 'php ' . $siteRoot . '/api/auto-backup.php';
$webUrl = rtrim(SITE_URL, '/') . '/api/auto-backup.php?key=' . ($autoCfg['web_key'] !== '' ? $autoCfg['web_key'] : 'YOUR_KEY');

require_once APP_ROOT . '/admin/template/header.php';
?>

<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>
<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="6.01" y1="6" y2="6"/><line x1="6" x2="6.01" y1="18" y2="18"/></svg>数据备份</div>
    </div>
    <div class="card-body">
        <p style="margin-bottom: 8px;">点击下方按钮即可生成并下载全站备份压缩包，内容包含：</p>
        <ul style="margin-bottom: 16px; padding-left: 20px; line-height: 1.8;">
            <li>数据库完整导出（表结构 + 数据，SQL 格式）</li>
            <li>全部文章 Markdown 源文件</li>
            <li>站点配置清单说明（敏感信息已打码，.env 文件本身不会打包）</li>
        </ul>
        <p style="margin-bottom: 16px;">数据较多时生成可能需要几秒钟，请耐心等待，不要重复点击。</p>
        <form method="POST" action="">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="export">
            <button type="submit" class="btn btn-primary">下载备份</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M12 3v12"/><path d="m8 11 4 4 4-4"/><path d="M3 21h18"/></svg>一键导入（还原）</div>
    </div>
    <div class="card-body">
        <p style="margin-bottom: 8px;">上传由本页导出的备份 zip，即可原格式还原数据库与文章。支持的格式为：</p>
        <ul style="margin-bottom: 16px; padding-left: 20px; line-height: 1.8;">
            <li><code>database.sql</code> — 数据库结构与数据</li>
            <li><code>articles/*.md</code> — 文章 Markdown 源文件</li>
        </ul>
        <div class="alert alert-warning" style="margin-bottom: 16px;">
            <strong>⚠️ 导入为覆盖式还原</strong>：同名数据表会先改名暂存再重建，文章文件按文件名覆盖。<br>            系统会在导入前<b>自动生成一份还原前快照</b>（cache/backups/pre-import-*.zip，保留最近 5 份）；若任一条语句失败会自动回滚到导入前状态，不会留下半截数据。
        </div>
        <?php if ($importResult && !empty($importResult['warnings'])): ?>
        <div class="alert alert-error" style="margin-bottom: 16px;">
            导入告警：<?php echo e(implode('；', $importResult['warnings'])); ?>
        </div>
        <?php endif; ?>
        <form method="POST" action="" enctype="multipart/form-data">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="import">
            <div class="form-group" style="margin-bottom: 12px;">
                <label class="form-label">选择备份 zip 文件</label>
                <input type="file" name="backup_zip" accept=".zip,application/zip" class="form-input" required>
                <div class="form-hint">单次上传上限约 <?php echo e($effectiveUploadMax >= PHP_INT_MAX ? '不限' : appFormatSize($effectiveUploadMax)); ?>，若超出请调整 php.ini 的 upload_max_filesize / post_max_size。</div>
            </div>
            <label style="display: flex; align-items: center; gap: 8px; margin-bottom: 16px; cursor: pointer;">
                <input type="checkbox" name="confirm_overwrite" value="1" style="width: auto;" required>
                <span>我已知晓：导入会完全覆盖现有数据</span>
            </label>
            <button type="submit" class="btn btn-danger" data-confirm="确认要完全覆盖现有数据吗？此操作不可撤销！">上传并还原</button>
        </form>
    </div>
</div>

<?php
$autoEnabled = !empty($autoCfg['enabled']);
$autoHasToken = $autoCfg['token_state'] !== 'empty';
$autoTokenBad = $autoCfg['token_state'] === 'undecryptable';
$autoReady = $autoEnabled && empty($autoProblems);
?>
<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"/><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"/><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"/><path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"/></svg>自动备份到 GitHub（<?php echo e($autoCfg['interval_hours']); ?> 小时一次，保留 <?php echo e($autoCfg['retention_days']); ?> 天）</div>
    </div>
    <div class="card-body">
        <p style="margin-bottom: 8px;">启用后，系统会按设定间隔自动生成与「下载备份」完全相同的 zip，上传到你的 GitHub 仓库，并自动删除超过保留期的旧备份，避免仓库无限膨胀。</p>
        <div class="alert alert-warning" style="margin-bottom: 16px;">
            <strong>⚠️ 备份仓库必须设为 Private 私有</strong>：备份 zip 含数据库全量数据（用户/邮箱/配置），公开仓库会导致数据泄露。GitHub 建仓时选 Private；若已是 Public 请立即改为 Private。
        </div>
        <ul style="margin-bottom: 16px; padding-left: 20px; line-height: 1.8;">
            <li>支持<strong>经典 Token</strong>（<code>ghp_</code> 开头）与<strong>细粒度 Token</strong>（<code>github_pat_</code> 开头）</li>
            <li>Token 使用 AES-256-GCM 加密后存入数据库，页面不会回显</li>
            <li>只清理本功能生成的 <code>backup-日期-时间.zip</code>，仓库中其他文件一律不动</li>
        </ul>

        <?php if ($autoProblems): ?>
        <div class="alert alert-warning" style="margin-bottom: 16px;">
            <strong>尚不可用：</strong><?php echo e(implode('；', $autoProblems)); ?>
        </div>
        <?php endif; ?>

        <?php if ($autoTokenBad): ?>
        <div class="alert alert-error" style="margin-bottom: 16px;">
            已保存的 Token 无法解密（通常是 <code>SECRET_KEY</code> 变更导致），请在下方重新填写 Token。
        </div>
        <?php endif; ?>

        <div style="background: var(--bg-subtle); padding: 16px; border-radius: var(--radius); margin-bottom: 16px; line-height: 1.9; font-size: 0.9rem;">
            <div>运行状态：<strong style="color: <?php echo $autoReady ? 'var(--success-color, #16a34a)' : 'var(--text-light)'; ?>;"><?php echo $autoReady ? '已启用' : '未启用'; ?></strong>
                <?php if ($autoEnabled && $autoProblems): ?><span style="color: var(--text-light);">（配置不完整，不会执行）</span><?php endif; ?>
            </div>
            <?php if (($autoLock['state'] ?? '') === 'busy'): ?>
            <div>当前任务：<strong style="color: var(--warning-color, #d97706);">正在执行</strong>
                <?php $lockInfo = (array)($autoLock['info'] ?? []); ?>
                <?php if (!empty($lockInfo['started_at'])): ?>
                <span style="color: var(--text-light);">（开始于 <?php echo e((string)$lockInfo['started_at']); ?><?php echo !empty($lockInfo['trigger']) ? '，来源：' . e((string)$lockInfo['trigger']) : ''; ?><?php echo !empty($lockInfo['stage']) ? '，阶段：' . e((string)$lockInfo['stage']) : ''; ?>）</span>
                <?php endif; ?>
            </div>
            <?php elseif (($autoLock['state'] ?? '') === 'unavailable'): ?>
            <div>备份锁：<span style="color: var(--danger-color, #dc2626);"><?php echo e((string)($autoLock['message'] ?? '不可用')); ?></span></div>
            <?php endif; ?>
            <div>上次成功：<strong><?php echo e($autoLastSuccess !== '' ? $autoLastSuccess : '从未成功'); ?></strong>
                <?php if ($autoLastSuccess !== ''): ?><span style="color: var(--text-light);">（<?php echo e(appRelative((int)strtotime($autoLastSuccess))); ?>）</span><?php endif; ?>
            </div>
            <div>上次备份文件：<?php echo $autoStatus['last_file'] !== '' ? '<code>' . e($autoStatus['last_file']) . '</code>' : '<span style="color: var(--text-light);">—</span>'; ?></div>
            <div>下次执行：<strong><?php echo e(appTimeLabel($autoNextAt, '等待首次执行')); ?></strong>
                <?php if ($autoNextAt > 0): ?><span style="color: var(--text-light);">（<?php echo e(appRelative($autoNextAt)); ?>）</span><?php endif; ?>
            </div>
            <div>上次尝试：<?php echo e(appTimeLabel(strtotime((string)$autoStatus['last_attempt']))); ?>
                <?php if ((int)$autoStatus['failures'] > 0): ?>
                ，连续失败 <strong style="color: var(--danger-color, #dc2626);"><?php echo (int)$autoStatus['failures']; ?></strong> 次（已自动退避重试）
                <?php endif; ?>
            </div>
            <?php if ((string)$autoStatus['last_error'] !== ''): ?>
            <div>最近错误：<span style="color: var(--danger-color, #dc2626);"><?php echo e($autoStatus['last_error']); ?></span></div>
            <?php endif; ?>
        </div>

        <form method="POST" action="">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="auto_save">

            <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" name="auto_backup_enabled" value="1" id="auto_backup_enabled" <?php echo $autoEnabled ? 'checked' : ''; ?> style="width: auto;">
                <label for="auto_backup_enabled" style="margin-bottom: 0;">启用自动备份</label>
            </div>

            <div class="form-group">
                <label class="form-label">GitHub Personal Access Token</label>
                <input type="password" name="auto_backup_token" class="form-input" autocomplete="new-password"
                       placeholder="<?php echo ($autoHasToken && !$autoTokenBad) ? '已保存，留空不修改' : ($autoTokenBad ? 'Token 无法解密，请重新填写' : 'ghp_xxxxxxxxxxxx 或 github_pat_xxxxxxxxxxxx'); ?>" value="">
                <div class="form-hint">
                    需要目标仓库的 <strong>写入（Contents / Repository contents: Read and write）</strong> 权限。
                    经典 Token 在 <a href="https://github.com/settings/tokens" target="_blank" rel="noopener">settings/tokens</a> 生成（勾选 <code>repo</code>）；
                    细粒度 Token 在 <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">personal-access-tokens</a> 生成（Repository access 选中该仓库，Permissions → Contents 设为 Read and write）。
                    留空将保留已保存的 Token。
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">目标仓库</label>
                    <input type="text" name="auto_backup_repo" class="form-input" placeholder="username/repo-name" value="<?php echo e($autoCfg['repo']); ?>">
                    <div class="form-hint">格式：用户名/仓库名</div>
                </div>
                <div class="form-group">
                    <label class="form-label">分支</label>
                    <input type="text" name="auto_backup_branch" class="form-input" placeholder="main" value="<?php echo e($autoCfg['branch']); ?>">
                    <div class="form-hint">不存在时首次备份自动创建</div>
                </div>
                <div class="form-group">
                    <label class="form-label">仓库内目录</label>
                    <input type="text" name="auto_backup_folder" class="form-input" placeholder="blog-backups" value="<?php echo e($autoCfg['folder']); ?>">
                    <div class="form-hint">留空表示仓库根目录</div>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">备份间隔（小时）</label>
                    <input type="number" name="auto_backup_interval_hours" class="form-input" min="1" max="168" value="<?php echo e($autoCfg['interval_hours']); ?>">
                    <div class="form-hint">默认 5 小时（1-168）</div>
                </div>
                <div class="form-group">
                    <label class="form-label">保留天数</label>
                    <input type="number" name="auto_backup_retention_days" class="form-input" min="1" max="365" value="<?php echo e($autoCfg['retention_days']); ?>">
                    <div class="form-hint">超过该天数的仓库备份会被自动删除，默认 7 天</div>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">Web 触发密钥</label>
                <input type="text" name="auto_backup_web_key" class="form-input" placeholder="留空则只能通过命令行触发" value="<?php echo e($autoCfg['web_key']); ?>">
                <div class="form-hint">用于通过浏览器 / 外部定时服务访问 <code>api/auto-backup.php?key=密钥</code> 触发。留空表示禁用 Web 触发（更安全，推荐用服务器 crontab）。</div>
            </div>

            <?php if ($autoHasToken): ?>
            <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" name="clear_token" value="1" id="clear_token" style="width: auto;">
                <label for="clear_token" style="margin-bottom: 0; color: var(--danger-color, #dc2626);">清除已保存的 Token</label>
            </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-primary">保存自动备份设置</button>
        </form>

        <div style="display: flex; flex-wrap: wrap; gap: 10px; margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--border-color);">
            <form method="POST" action="" style="display: inline;">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="auto_test">
                <button type="submit" class="btn" <?php echo $autoHasToken ? '' : 'disabled'; ?>>测试连接</button>
            </form>
            <form method="POST" action="" style="display: inline;">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="auto_run">
                <button type="submit" class="btn" <?php echo empty($autoProblems) ? '' : 'disabled'; ?> data-confirm="将立即同步生成备份并上传到 GitHub，可能阻塞页面数分钟，执行期间请勿关闭/刷新页面；常规备份推荐使用 CLI/cron。确认继续？">立即备份一次</button>
            </form>
            <form method="POST" action="" style="display: inline;">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="auto_genkey">
                <button type="submit" class="btn" data-confirm="重新生成后旧密钥立即失效，确认继续？">生成 Web 触发密钥</button>
            </form>
        </div>

        <?php if ($autoTestResult): ?>
        <div class="alert <?php echo !empty($autoTestResult['ok']) ? 'alert-success' : 'alert-error'; ?>" style="margin-top: 16px;">
            <strong><?php echo e($autoTestResult['message']); ?></strong>
            <?php if (!empty($autoTestResult['details'])): ?>
            <ul style="margin: 8px 0 0; padding-left: 20px; line-height: 1.8;">
                <?php foreach ($autoTestResult['details'] as $detail): ?>
                <li><?php echo e($detail); ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($revealedWebKey !== null): ?>
        <div class="alert alert-success" style="margin-top: 16px;">
            新的 Web 触发密钥（仅本次显示，请立即复制）：
            <div style="margin-top: 8px;"><code style="word-break: break-all;"><?php echo e($revealedWebKey); ?></code></div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>定时执行方式</div>
    </div>
    <div class="card-body">
        <div style="background: var(--bg-subtle); padding: 16px; border-radius: var(--radius); margin-bottom: 16px; line-height: 1.9; font-size: 0.9rem;">
            <p style="margin-bottom: 8px;"><strong>推荐：服务器 crontab</strong>（脚本内部会自行判断是否到了间隔时间，因此每小时跑一次即可）</p>
            <pre style="background: var(--bg-subtle); padding: 12px; border-radius: var(--radius); overflow-x: auto; margin-bottom: 12px;"><code>0 * * * * <?php echo e($cliCommand); ?></code></pre>
            <p style="margin-bottom: 8px;">在服务器执行 <code>crontab -e</code>，把上面这行加进去并保存即可。</p>
            <p style="margin-bottom: 8px;"><strong>手动触发（测试用）</strong></p>
            <pre style="background: var(--bg-subtle); padding: 12px; border-radius: var(--radius); overflow-x: auto; margin-bottom: 12px;"><code><?php echo e($cliCommand); ?> --force</code></pre>
            <?php if ($autoCfg['web_key'] !== ''): ?>
            <p style="margin-bottom: 8px;"><strong>备用：Web 触发</strong>（适用于不支持命令行、但支持访问 URL 的定时服务）</p>
            <pre style="background: var(--bg-subtle); padding: 12px; border-radius: var(--radius); overflow-x: auto; margin-bottom: 4px;"><code><?php echo e($webUrl); ?></code></pre>
            <p style="margin: 0; color: var(--text-light);">该地址携带密钥，请勿公开分享；已对其做请求限流。</p>
            <?php else: ?>
            <p style="margin: 0; color: var(--text-light);">当前未设置 Web 触发密钥，只能通过命令行触发。如需通过 URL 触发，请在上方生成并保存密钥。</p>
            <?php endif; ?>
        </div>
        <p style="margin: 0; color: var(--text-light); font-size: 0.85rem;">提示：访问后台也会按间隔检查并补跑自动备份；配置上方定时任务可确保无人访问时仍准时执行。</p>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M21 8v13H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/></svg>仓库中的备份</div>
    </div>
    <div class="card-body">
        <?php if ($autoListing === null): ?>
        <p style="margin: 0; color: var(--text-light);">请先填写并保存 Token 与目标仓库，然后点击「测试连接」查看仓库中的备份。</p>
        <?php elseif (empty($autoListing['ok'])): ?>
        <div class="alert alert-error" style="margin: 0;"><?php echo e($autoListing['message']); ?></div>
        <?php elseif (empty($autoListing['files'])): ?>
        <p style="margin: 0; color: var(--text-light);">仓库中暂时还没有备份文件。点击上方「立即备份一次」可马上生成第一个。</p>
        <?php else: ?>
        <?php
        $autoTotalBytes = 0;
        foreach ($autoListing['files'] as $f) {
            $autoTotalBytes += (int)$f['size'];
        }
        ?>
        <p style="margin-bottom: 12px;">共 <strong><?php echo count($autoListing['files']); ?></strong> 个备份，合计 <strong><?php echo e(AutoBackup::formatBytes($autoTotalBytes)); ?></strong>。超过保留期（<?php echo e($autoCfg['retention_days']); ?> 天）的会在下次自动备份时被删除。</p>
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                <thead>
                    <tr style="text-align: left; border-bottom: 1px solid var(--border-color);">
                        <th style="padding: 8px 6px;">文件名</th>
                        <th style="padding: 8px 6px;">大小</th>
                        <th style="padding: 8px 6px;">备份时间</th>
                        <th style="padding: 8px 6px;">状态</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($autoListing['files'] as $f): ?>
                <?php $fAge = time() - (int)$f['ts']; $fExpired = $fAge > $autoCfg['retention_days'] * 86400; ?>
                    <tr style="border-bottom: 1px solid var(--border-color);">
                        <td style="padding: 8px 6px;"><code><?php echo e($f['name']); ?></code></td>
                        <td style="padding: 8px 6px;"><?php echo e(AutoBackup::formatBytes((int)$f['size'])); ?></td>
                        <td style="padding: 8px 6px;"><?php echo e(date('Y-m-d H:i:s', (int)$f['ts'])); ?> <span style="color: var(--text-light);">（<?php echo e(appRelative((int)$f['ts'])); ?>）</span></td>
                        <td style="padding: 8px 6px;">
                            <?php if ($fExpired): ?>
                            <span style="color: var(--danger-color, #dc2626);">已超期，待清理</span>
                            <?php else: ?>
                            <span style="color: var(--success-color, #16a34a);">保留中</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>自动备份记录</div>
    </div>
    <div class="card-body">
        <?php $autoHistory = $autoStatus['history']; ?>
        <?php if (empty($autoHistory)): ?>
        <p style="margin: 0; color: var(--text-light);">还没有执行记录。</p>
        <?php else: ?>
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                <thead>
                    <tr style="text-align: left; border-bottom: 1px solid var(--border-color);">
                        <th style="padding: 8px 6px;">时间</th>
                        <th style="padding: 8px 6px;">触发</th>
                        <th style="padding: 8px 6px;">结果</th>
                        <th style="padding: 8px 6px;">耗时</th>
                        <th style="padding: 8px 6px;">说明</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($autoHistory as $h): ?>
                    <tr style="border-bottom: 1px solid var(--border-color);">
                        <td style="padding: 8px 6px; white-space: nowrap;"><?php echo e((string)($h['at'] ?? '')); ?></td>
                        <td style="padding: 8px 6px;"><?php echo e((string)($h['trigger'] ?? '')); ?></td>
                        <td style="padding: 8px 6px;">
                            <?php if (!empty($h['ok'])): ?>
                            <span style="color: var(--success-color, #16a34a);">成功</span>
                            <?php else: ?>
                            <span style="color: var(--danger-color, #dc2626);">失败</span>
                            <?php endif; ?>
                        </td>
                        <td style="padding: 8px 6px; white-space: nowrap;"><?php echo isset($h['duration']) ? e(rtrim(rtrim(number_format((float)$h['duration'], 1, '.', ''), '0'), '.')) . ' 秒' : '—'; ?></td>
                        <td style="padding: 8px 6px;"><?php echo e((string)($h['message'] ?? '')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
