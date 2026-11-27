<?php
/**
 * Live2D 看板娘管理
 * 模型来源：粘贴 model.json 直链（CDN/自建）或单文件上传 model.json；
 * 批量资源（moc/纹理/动作）请 via FTP 放到 /assets/live2d/<目录>/ 后再登记 URL。
 * PHP 未启用 ZipArchive，故不支持 zip 一键解包，避免不可审计的批量写入。
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
requireAdmin();

$pageTitle = '看板娘管理';
$currentPage = 'live2d';

$error = '';
$success = '';

ensureLive2dTables();

// 自托管模型目录：正常情况下它随代码一起部署（assets/live2d/index.html 入库占位），
// 这里只做兜底与体检，并把"为什么不可用"记下来，供保存失败时给出明确原因。
// 历史坑：目录缺失时只尝试一次静默 mkdir，失败后 file_put_contents 返回 false，
// 页面却只报一句"模型文件保存失败"，排查成本极高。
$live2dDir = APP_ROOT . '/assets/live2d/';
$live2dDirError = '';
if (!is_dir($live2dDir)) {
    @mkdir($live2dDir, 0755, true);
}
if (!is_dir($live2dDir)) {
    $live2dDirError = '目录 /assets/live2d/ 不存在，且自动创建失败——请手动创建该目录并确保 PHP 运行用户有写权限';
} elseif (!is_writable($live2dDir)) {
    $live2dDirError = '目录 /assets/live2d/ 不可写——请给 PHP 运行用户写权限（例如 chown -R www:www assets/live2d）';
} elseif (!is_file($live2dDir . '.htaccess')) {
    // 防护文件缺失时补写：旧版本只在"创建目录"那一次写过它，
    // 若目录是手工建的就会一直缺失，等于该目录可执行 PHP。
    @file_put_contents($live2dDir . '.htaccess', 'php_flag engine off' . chr(10) . '<FilesMatch "\\.(php|phtml|phar|pl|py|sh|cgi|asp|aspx)$">' . chr(10) . '    Require all denied' . chr(10) . '</FilesMatch>' . chr(10));
}

// ---------- 删除模型 ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_model' && isset($_POST['id'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $id = (int)$_POST['id'];
        try {
            $delRow = db()->fetchOne("SELECT model_json_url FROM app_live2d_model WHERE id = ?", [$id]);
            db()->delete('app_live2d_model', 'id = ?', [$id]);
            // 同步清理自托管的描述文件：仅删除本后台生成的 live2d_YYYYMMDD_<16hex>.model.json，
            // 文件名白名单 + realpath 圈定在 /assets/live2d/ 内，防路径穿越误删
            $localJson = is_string($delRow['model_json_url'] ?? null) ? $delRow['model_json_url'] : '';
            if (preg_match('#^/assets/live2d/live2d_\d{8}_[0-9a-f]{16}\.model\.json$#', $localJson)) {
                $full = realpath(APP_ROOT . $localJson);
                $dir = realpath(APP_ROOT . '/assets/live2d');
                if ($full !== false && $dir !== false && strpos($full, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
                    @unlink($full);
                }
            }
            if ((int)getSetting('live2d_model_id', 0) === $id) {
                setSetting('live2d_model_id', '0');
            }
            $success = '模型已删除';
            app_purge_page_cache();
        } catch (Throwable $e) {
            $error = '删除失败';
        }
    }
}

// ---------- 保存模型（新增/编辑） ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_model') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $modelId = isset($_POST['model_id']) ? (int)$_POST['model_id'] : 0;
        $name = trim($_POST['name'] ?? '');
        $modelJsonUrl = trim($_POST['model_json_url'] ?? '');
        $previewUrl = trim($_POST['preview_url'] ?? '');
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $enabled = isset($_POST['enabled']) ? 1 : 0;
        $assetNotice = '';

        // 单文件上传 model.json（覆盖 URL 字段）
        if (!empty($_FILES['model_json_file']['tmp_name']) && is_uploaded_file($_FILES['model_json_file']['tmp_name'])) {
            $jf = $_FILES['model_json_file'];
            if ($jf['size'] > 2 * 1024 * 1024) {
                $error = 'model.json 超过 2MB 上限';
            } elseif (strtolower(pathinfo($jf['name'], PATHINFO_EXTENSION)) !== 'json') {
                $error = '仅允许上传 .json 后缀的模型描述文件';
            } else {
                $raw = @file_get_contents($jf['tmp_name']);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                // 两代模型的字段布局完全不同，必须都认：
                //   Cubism 2  顶层 model + textures
                //   Cubism 4  Version + FileReferences{Moc, Textures}
                $generation = live2dModelGeneration($decoded);
                if ($generation === 0) {
                    $error = '该 JSON 不像 Live2D 模型描述文件：'
                        . 'Cubism 2 需在顶层含 model + textures 字段，'
                        . 'Cubism 3/4/5 需含 Version 与 FileReferences{Moc, Textures} 字段';
                } else {
                    $safeName = 'live2d_' . date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.model.json';
                    if ($live2dDirError !== '') {
                        $error = '模型文件保存失败：' . $live2dDirError;
                    } elseif (@file_put_contents($live2dDir . $safeName, $raw) === false) {
                        $error = '模型文件保存失败：写入被拒绝，请检查 /assets/live2d/ 的权限与磁盘空间';
                    } else {
                        $modelJsonUrl = '/assets/live2d/' . $safeName;
                        // 描述文件里引用的是相对路径，而这里只保存了这一个 JSON；
                        // moc/moc3、贴图、动作等需要使用者自行放到同一目录，否则前端 404。
                        $assetPaths = live2dModelAssetPaths($decoded);
                        $assetNotice = '（识别为 Cubism ' . $generation . '）';
                        if (!empty($assetPaths)) {
                            $assetNotice .= '它引用了 ' . count($assetPaths) . ' 个相对路径资源，例如 '
                                . implode('、', array_slice($assetPaths, 0, 3))
                                . '，请把这些文件按同样结构放到 /assets/live2d/ 下，否则模型显示不出来。';
                        }
                    }
                }
            }
        }

        // 预览图上传（复用图片安全链：校验 + 重处理防图片马）
        if (empty($error) && !empty($_FILES['preview_file']['tmp_name'])) {
            $upload = saveUploadedImage($_FILES['preview_file'], 'live2d_');
            if (!$upload['success']) {
                $error = '预览图上传失败：' . $upload['message'];
            } else {
                $previewUrl = $upload['url'];
            }
        }

        if (empty($error) && $name === '') {
            $error = '请填写模型名称';
        }
        if (empty($error) && !isValidLive2dModelUrl($modelJsonUrl)) {
            $error = 'model.json 地址不正确（仅允许 http(s) 或站内 / 开头路径）';
        }
        if (empty($error) && $previewUrl !== '' && !isValidImageUrl($previewUrl)) {
            $error = '预览图地址格式不正确';
        }

        if (empty($error)) {
            try {
                // 这些字段要么是 URL、要么只用于纯文本输出；存原文，
                // 由模板层 e()/e_decoded() 负责转义，避免 URL 中的 & 变成 &amp;。
                $data = [
                    'name' => mb_substr($name, 0, 100),
                    'model_json_url' => $modelJsonUrl,
                    'preview_url' => $previewUrl,
                    'enabled' => $enabled,
                    'sort_order' => $sortOrder,
                ];
                if ($modelId > 0) {
                    db()->update('app_live2d_model', $data, 'id = ?', [$modelId]);
                    $success = '模型已更新';
                } else {
                    db()->insert('app_live2d_model', $data);
                    $success = '模型已添加';
                }
                // 模型列表参与首页 HTML 里的 LIVE2D_CONFIG，不清缓存的话前台最长
                // 一个 TTL 内仍会拿到旧配置（表现为"改了模型但前台没反应"）。
                app_purge_page_cache();
            } catch (Throwable $e) {
                $error = '保存失败';
            }
        }
        // 模型资源依赖提示：保存成功后才追加，避免被上面的赋值覆盖
        if (empty($error) && $assetNotice !== '') {
            $success .= $assetNotice;
        }
    }
}

// ---------- 保存看板娘 + AI 设置 ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_settings') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $live2dModelId = (int)($_POST['live2d_model_id'] ?? 0);
        $live2dModelJson = trim($_POST['live2d_model_json'] ?? '');
        if ($live2dModelJson !== '' && !isValidLive2dModelUrl($live2dModelJson)) {
            $error = '自定义 model.json 地址不正确';
        } else {
            setSetting('live2d_enabled', isset($_POST['live2d_enabled']) ? '1' : '0');
            setSetting('live2d_model_id', (string)$live2dModelId);
            setSetting('live2d_model_json', $live2dModelJson);
            $w = max(120, min(300, (int)($_POST['live2d_width'] ?? 160)));
            $h = max(160, min(400, (int)($_POST['live2d_height'] ?? 210)));
            setSetting('live2d_width', (string)$w);
            setSetting('live2d_height', (string)$h);
            setSetting('live2d_mobile_show', isset($_POST['live2d_mobile_show']) ? '1' : '0');
            setSetting('live2d_greeting', mb_substr(trim($_POST['live2d_greeting'] ?? ''), 0, 200));
            setSetting('live2d_ai_enabled', isset($_POST['live2d_ai_enabled']) ? '1' : '0');
            setSetting('live2d_ai_provider_id', (string)(int)($_POST['live2d_ai_provider_id'] ?? 0));
            $prompt = trim($_POST['live2d_ai_prompt'] ?? '');
            if ($prompt === '') {
                $prompt = '你是本站的看板娘，用中文、亲切简短地回答。';
            }
            setSetting('live2d_ai_prompt', mb_substr($prompt, 0, 4000));
            if (!empty($GLOBALS['app_setting_write_failed'])) {
                $error = '部分设置保存失败，请检查数据库写入权限或稍后重试';
            } else {
                app_purge_page_cache();
                $success = '看板娘设置已保存';
            }
        }
    }
}

$allModels = getAllLive2dModels();
$presets = getLive2dPresetModels();
try {
    $providers = db()->fetchAll("SELECT id, name, model, enabled FROM app_ai_provider ORDER BY sort_order DESC, id ASC");
} catch (Throwable $e) {
    $providers = [];
}
$effectiveAiProvider = resolveAiProvider(0);
$settings = [
    'live2d_enabled' => getSetting('live2d_enabled', '1'),
    'live2d_model_id' => getSetting('live2d_model_id', '0'),
    'live2d_model_json' => getSetting('live2d_model_json', ''),
    'live2d_width' => getSetting('live2d_width', '160'),
    'live2d_height' => getSetting('live2d_height', '210'),
    'live2d_mobile_show' => getSetting('live2d_mobile_show', '0'),
    'live2d_greeting' => getSetting('live2d_greeting', '你好呀，我是本站看板娘，点击我可以聊天哦～'),
    'live2d_ai_enabled' => getSetting('live2d_ai_enabled', '0'),
    'live2d_ai_provider_id' => getSetting('live2d_ai_provider_id', getSetting('ai_default_provider_id', '0')),
    'live2d_ai_prompt' => getSetting('live2d_ai_prompt', '你是本站的看板娘，用中文、亲切简短地回答。'),
];

require_once APP_ROOT . '/admin/template/header.php';
?>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<?php if ($live2dDirError !== ''): ?>
<div class="alert alert-error">
    <strong>自托管模型目录不可用：</strong><?php echo e($live2dDirError); ?>。
    上传描述文件会失败；可先改用下方「自定义 model.json 直链」登记模型地址，或把模型放到外部 CDN。
</div>
<?php endif; ?>

<?php
// 当前实际生效的模型。优先级容易踩坑（清空"自定义直链"才会回落到预设），
// 直接把结果亮出来，避免"我明明换回默认了却还是旧的"这类困惑。
$effectiveModelJson = getLive2dActiveModelJson();
?>
<div style="margin-bottom: 20px; padding: 12px 16px; border: 1px solid var(--border-color); border-radius: 8px; background: var(--bg-subtle);">
    <div style="font-size: 0.82rem; color: var(--text-light); margin-bottom: 4px;">当前生效的模型</div>
    <code style="word-break: break-all; font-size: 0.85rem;"><?php echo e($effectiveModelJson); ?></code>
    <div class="form-hint" style="margin-top: 6px;">优先级：已选中的模型 &gt; 「自定义 model.json 直链」&gt; 内置默认预设。注意自定义直链是独立设置项，即使把上方"默认模型"选回预设，只要直链没清空，它仍然优先。</div>
</div>

<div class="card" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title">看板娘基础设置</div>
    </div>
    <div class="card-body">
        <form method="POST" action="" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_settings">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                    <input type="checkbox" name="live2d_enabled" id="live2d_enabled" <?php echo $settings['live2d_enabled'] === '1' ? 'checked' : ''; ?> style="width: auto;">
                    <label for="live2d_enabled" style="margin-bottom: 0;">全站启用看板娘</label>
                </div>
                <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                    <input type="checkbox" name="live2d_mobile_show" id="live2d_mobile_show" <?php echo $settings['live2d_mobile_show'] === '1' ? 'checked' : ''; ?> style="width: auto;">
                    <label for="live2d_mobile_show" style="margin-bottom: 0;">移动端也显示（默认隐藏防遮挡）</label>
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">默认模型</label>
                    <select name="live2d_model_id" class="form-select">
                        <option value="0">不指定（用下方直链 / 内置）</option>
                        <?php foreach ($allModels as $m): ?>
                        <option value="<?php echo (int)$m['id']; ?>" <?php echo (int)$settings['live2d_model_id'] === (int)$m['id'] ? 'selected' : ''; ?>><?php echo e_decoded($m['name']); ?>（#<?php echo (int)$m['id']; ?>）</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">宽度 px（120-300）</label>
                    <input type="number" name="live2d_width" class="form-input" min="120" max="300" value="<?php echo (int)$settings['live2d_width']; ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">高度 px（160-400）</label>
                    <input type="number" name="live2d_height" class="form-input" min="160" max="400" value="<?php echo (int)$settings['live2d_height']; ?>">
                </div>
            </div>
            <div class="form-hint" style="margin-top: 4px;">前台按设置值的 85% 显示（移动端 72%），按钮固定在模型正下方；保存后刷新前台即可看到效果。</div>
            <div class="form-group">
                <label class="form-label">自定义 model.json 直链（优先级低于上方模型选择，为空用内置）</label>
                <input type="text" name="live2d_model_json" class="form-input" placeholder="https://... / xxx.model.json（Cubism 2）或 xxx.model3.json（Cubism 4），或 /assets/live2d/xxx.model.json" value="<?php echo e($settings['live2d_model_json']); ?>">
            </div>
            <div class="form-group">
                <label class="form-label">打招呼文案</label>
                <input type="text" name="live2d_greeting" class="form-input" maxlength="200" value="<?php echo e($settings['live2d_greeting']); ?>">
            </div>
            <div class="card" style="margin: 16px 0; background: var(--bg-secondary, #f8fafc);">
                <div class="card-header"><div class="card-title">看板娘 AI（独立配置）</div></div>
                <div class="card-body">
                    <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                        <input type="checkbox" name="live2d_ai_enabled" id="live2d_ai_enabled" <?php echo $settings['live2d_ai_enabled'] === '1' ? 'checked' : ''; ?> style="width: auto;">
                        <label for="live2d_ai_enabled" style="margin-bottom: 0;">启用 AI 聊天（Key 走服务端代理，前端不暴露）</label>
                    </div>
                    <div class="form-group">
                        <label class="form-label">专用 AI Provider（在 <a href="ai-providers.php">AI 管理</a> 中维护 URL / Key / 模型）</label>
                        <select name="live2d_ai_provider_id" class="form-select">
                            <option value="0">跟随文章总结默认<?php echo $effectiveAiProvider ? '（当前生效：' . e_decoded($effectiveAiProvider['name']) . ' #' . (int)$effectiveAiProvider['id'] . '）' : '（当前无启用的 Provider，请先到 AI 管理添加）'; ?></option>
                            <?php foreach ($providers as $p): ?>
                            <option value="<?php echo (int)$p['id']; ?>" <?php echo (int)$settings['live2d_ai_provider_id'] === (int)$p['id'] ? 'selected' : ''; ?>><?php echo e_decoded($p['name']); ?> / <?php echo e_decoded($p['model']); ?>（#<?php echo (int)$p['id']; ?><?php echo (int)$p['enabled'] === 1 ? '' : '・停用'; ?>）</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">提示词（管理员可写）</label>
                        <textarea name="live2d_ai_prompt" class="form-textarea" style="min-height: 120px;"><?php echo e($settings['live2d_ai_prompt']); ?></textarea>
                        <div class="form-hint">AI 只能读到站点公开聚合信息（文章标题/分类/标签、说说/日记摘要、友链、统计），读不到用户表、评论 IP/邮箱、密钥类设置。</div>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">保存设置</button>
        </form>
    </div>
</div>

<div class="card" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title">添加/编辑模型</div>
    </div>
    <div class="card-body">
        <form method="POST" action="" enctype="multipart/form-data" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_model">
            <input type="hidden" name="model_id" id="live2d_model_id" value="0">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">模型名称 *</label>
                    <input type="text" name="name" class="form-input" placeholder="如 shizuku" required id="live2d_name">
                </div>
                <div class="form-group">
                    <label class="form-label">排序</label>
                    <input type="number" name="sort_order" class="form-input" value="0" id="live2d_sort">
                    <div class="form-hint">数字越大越靠前</div>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">model.json 直链</label>
                <input type="text" name="model_json_url" class="form-input" placeholder="https://... / xxx.model.json（Cubism 2）或 xxx.model3.json（Cubism 4），或 /assets/live2d/xxx.model.json" id="live2d_json_url">
                <div class="form-hint">可用预设：
                    <?php foreach ($presets as $k => $pm): ?>
                    <a href="#" data-preset-url="<?php echo e($pm['url']); ?>"><?php echo e($pm['name']); ?></a><?php if ($k !== array_key_last($presets)) echo '｜'; ?>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">上传模型描述文件（覆盖上方直链，≤2MB）</label>
                    <input type="file" name="model_json_file" class="form-input" accept=".json,application/json">
                    <div class="form-hint" style="margin-top: 4px;">支持 <code>xxx.model.json</code>（Cubism 2）与 <code>xxx.model3.json</code>（Cubism 3/4/5）。这里只保存这一个描述文件，它引用的 moc/moc3、纹理、动作需另行放到同目录。</div>
                </div>
                <div class="form-group">
                    <label class="form-label">预览图（可选：直链或本地上传）</label>
                    <input type="text" name="preview_url" class="form-input" placeholder="https://... 直链" id="live2d_preview_url" style="margin-bottom: 8px;">
                    <input type="file" name="preview_file" class="form-input" accept="image/*">
                </div>
            </div>
            <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" name="enabled" id="live2d_model_enabled" checked style="width: auto;">
                <label for="live2d_model_enabled" style="margin-bottom: 0;">启用该模型</label>
            </div>
            <div class="form-hint" style="margin-bottom: 12px;">自托管：把整套模型（含 moc/moc3、纹理、动作，相对路径保持不变）传到 <code>/assets/live2d/模型名/</code> 后，在此登记 <code>/assets/live2d/模型名/xxx.model.json</code>（Cubism 2）或 <code>xxx.model3.json</code>（Cubism 3/4/5）即可。两代都支持，本机不支持 zip 解包。</div>
            <div style="display: flex; gap: 12px;">
                <button type="submit" class="btn btn-primary" id="live2d_submit_btn">添加模型</button>
                <button type="button" class="btn btn-secondary" id="reset-live2d-form">重置</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">模型列表</div>
    </div>
    <div class="card-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>名称</th>
                    <th>model.json</th>
                    <th>排序</th>
                    <th>状态</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allModels as $m): ?>
                <tr>
                    <td><?php echo (int)$m['id']; ?></td>
                    <td><?php echo e_decoded($m['name']); ?></td>
                    <td style="max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?php echo e_decoded($m['model_json_url']); ?></td>
                    <td><?php echo (int)$m['sort_order']; ?></td>
                    <td>
                        <span class="badge <?php echo (int)$m['enabled'] === 1 ? 'badge-success' : 'badge-danger'; ?>">
                            <?php echo (int)$m['enabled'] === 1 ? '启用' : '停用'; ?>
                        </span>
                    </td>
                    <td>
                        <button type="button" class="btn btn-sm btn-primary"
                                data-edit-live2d-id="<?php echo (int)$m['id']; ?>"
                                data-edit-live2d-name="<?php echo e_decoded($m['name']); ?>"
                                data-edit-live2d-url="<?php echo e_decoded($m['model_json_url']); ?>"
                                data-edit-live2d-preview="<?php echo e_decoded($m['preview_url']); ?>"
                                data-edit-live2d-sort="<?php echo (int)$m['sort_order']; ?>"
                                data-edit-live2d-enabled="<?php echo (int)$m['enabled']; ?>">编辑</button>
                        <form method="POST" action="" style="display: inline;">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="delete_model">
                            <input type="hidden" name="id" value="<?php echo (int)$m['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger" data-confirm="确定要删除该模型吗？">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($allModels)): ?>
                <tr>
                    <td colspan="6" style="text-align: center; color: var(--text-light); padding: 40px;">暂无模型，可点上方预设一键填入后添加</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="/assets/js/admin/admin-live2d.js?v=<?php echo APP_VERSION; ?>"></script>

<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
