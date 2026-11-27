<?php
/**
 * 自动备份到 GitHub 仓库 v1.0
 *
 * 在「数据备份」页由管理员配置 GitHub Token（经典 PAT / 细粒度 PAT 均可）与目标
 * 仓库后，按固定间隔（默认 5 小时）自动执行：
 *
 *   1. 复用 Backup::exportZip() 生成与「下载备份」完全一致的 zip
 *      （database.sql + articles/*.md + config-profile.txt）；
 *   2. 通过 GitHub Git Data API（blobs → trees → commits → refs）上传，
 *      文件以流式 base64 读取，不会把 zip 整体读进 PHP 内存，
 *      因此不受 Contents API 的 100MB 请求体限制；
 *   3. 清理仓库内超过保留期（默认 7 天）的旧备份，避免仓库无限膨胀。
 *
 * 依赖：includes/Backup.php、includes/Security.php（加解密 Token）、
 *       includes/functions.php（getSetting / setSetting），以及 cURL + zip 扩展。
 *
 * 配置项（均存在 app_setting 表）：
 *   auto_backup_enabled        1/0
 *   auto_backup_token          AES-256-GCM 密文（GCM: 前缀），兼容明文
 *   auto_backup_repo           owner/repo
 *   auto_backup_branch         分支名，默认 main
 *   auto_backup_folder         仓库内目录，默认 blog-backups
 *   auto_backup_interval_hours 间隔小时数，默认 5
 *   auto_backup_retention_days 保留天数，默认 7
 *   auto_backup_web_key        Web 触发密钥（留空则仅允许 CLI 触发）
 *   auto_backup_last_success   上次成功时间
 *   auto_backup_last_file      上次上传的仓库内路径
 *   auto_backup_last_error     上次失败原因
 *   auto_backup_last_attempt   上次尝试时间（含失败）
 *   auto_backup_failures       连续失败次数（用于退避重试）
 *   auto_backup_history        最近若干次执行记录（JSON）
 *   auto_backup_repo_cache     仓库备份清单缓存（JSON，减少 API 调用）
 */

if (!class_exists('Backup')) {
    require_once __DIR__ . '/Backup.php';
}

class AutoBackup
{
    /** GitHub REST API 根地址 */
    public const API = 'https://api.github.com';

    public const DEFAULT_INTERVAL_HOURS = 5;
    public const DEFAULT_RETENTION_DAYS = 7;
    public const DEFAULT_FOLDER = 'blog-backups';

    /**
     * 实际使用的 API 根地址。
     *
     * 请求统一走这里（而不是直接写 self::API），以便测试时指向本地 mock 服务；
     * 正式运行不会改写，值始终等于 self::API。
     */
    private static string $apiBase = self::API;

    /** 仅供测试使用：临时覆盖 API 根地址，传 null 恢复默认 */
    public static function setApiBase(?string $base): void
    {
        self::$apiBase = ($base === null || $base === '') ? self::API : rtrim($base, '/');
    }

    /** 备份文件名格式：backup-YYYYmmdd-His.zip（可带 -N 后缀防同秒冲突） */
    public const FILE_PATTERN = '/^backup-(\d{8})-(\d{6})(?:-\d+)?\.zip$/';

    /** 单文件上限：GitHub blobs API 为 100MB，留出余量 */
    public const MAX_UPLOAD_BYTES = 95 * 1024 * 1024;

    /** 历史记录条数上限 */
    public const MAX_HISTORY = 30;

    /** 单次运行最多删除的旧备份数量（防止一次刷爆 API 配额，剩余下次继续） */
    public const MAX_DELETE_PER_RUN = 60;

    /** 无论保留期多短，始终至少保留的备份份数（防止唯一备份被清空） */
    public const MIN_KEEP_FILES = 3;

    /** 失败退避：基础 15 分钟，每次连续失败翻倍，上限 6 小时 */
    public const RETRY_BASE_SECONDS = 900;
    public const RETRY_MAX_SECONDS = 21600;

    /** 仓库清单缓存时长（秒） */
    public const REPO_CACHE_TTL = 300;

    /** 当前请求持有锁时写入锁文件的诊断信息 */
    private static array $activeLockInfo = [];

    /* ------------------------------------------------------------------ *
     * 配置读写
     * ------------------------------------------------------------------ */

    /**
     * 读取当前自动备份配置
     *
     * @return array{enabled:bool,token:string,token_state:string,repo:string,branch:string,folder:string,interval_hours:int,retention_days:int,web_key:string}
     */
    public static function config(): array
    {
        $rawToken = trim((string)getSetting('auto_backup_token', ''));
        $token = '';
        $tokenState = 'empty';
        if ($rawToken !== '') {
            if (strpos($rawToken, 'GCM:') === 0) {
                $decrypted = Security::decrypt($rawToken);
                if ($decrypted === false) {
                    $tokenState = 'undecryptable';
                } else {
                    $token = (string)$decrypted;
                    $tokenState = 'ok';
                }
            } else {
                // 兼容手工写入的明文 Token
                $token = $rawToken;
                $tokenState = 'ok';
            }
        }

        $folder = self::normalizeFolder((string)getSetting('auto_backup_folder', self::DEFAULT_FOLDER));

        return [
            'enabled' => getSetting('auto_backup_enabled', '0') === '1',
            'token' => $token,
            'token_state' => $tokenState,
            'repo' => trim((string)getSetting('auto_backup_repo', '')),
            'branch' => trim((string)getSetting('auto_backup_branch', 'main')) ?: 'main',
            'folder' => $folder,
            'interval_hours' => self::clamp((int)getSetting('auto_backup_interval_hours', (string)self::DEFAULT_INTERVAL_HOURS), 1, 168),
            'retention_days' => self::clamp((int)getSetting('auto_backup_retention_days', (string)self::DEFAULT_RETENTION_DAYS), 1, 365),
            'web_key' => trim((string)getSetting('auto_backup_web_key', '')),
        ];
    }

    /**
     * 保存配置（Token 仅在填写时覆盖，避免留空清空）
     *
     * @return array{errors:array<int,string>,saved:bool}
     */
    public static function saveConfig(array $input): array
    {
        $errors = [];

        $repo = trim((string)($input['repo'] ?? ''));
        $branch = trim((string)($input['branch'] ?? ''));
        $folder = self::normalizeFolder((string)($input['folder'] ?? self::DEFAULT_FOLDER));
        $interval = (int)($input['interval_hours'] ?? self::DEFAULT_INTERVAL_HOURS);
        $retention = (int)($input['retention_days'] ?? self::DEFAULT_RETENTION_DAYS);
        $token = trim((string)($input['token'] ?? ''));
        $webKey = trim((string)($input['web_key'] ?? ''));
        $enabled = !empty($input['enabled']);
        $clearToken = !empty($input['clear_token']);

        if ($repo !== '' && !self::isValidRepo($repo)) {
            $errors[] = '仓库格式不正确，应形如 用户名/仓库名（如 linmeng/blog-backup）';
        }
        if ($branch !== '' && !self::isValidBranch($branch)) {
            $errors[] = '分支名不合法（只允许字母、数字、. _ - /）';
        }
        if ($folder !== '' && !self::isValidFolder($folder)) {
            $errors[] = '仓库目录不合法（只允许字母、数字、. _ - /，且不能包含 ..）';
        }
        if ($interval < 1 || $interval > 168) {
            $errors[] = '备份间隔需在 1-168 小时之间';
        }
        if ($retention < 1 || $retention > 365) {
            $errors[] = '保留天数需在 1-365 天之间';
        }
        if ($token !== '' && !self::looksLikeToken($token)) {
            $errors[] = 'Token 格式看起来不对（经典 Token 以 ghp_ 开头，细粒度 Token 以 github_pat_ 开头）';
        }
        // Web 触发密钥就是该端点的全部凭据，太短等于没有：留空表示不启用 Web 触发
        if ($webKey !== '' && !self::isValidWebKey($webKey)) {
            $errors[] = '触发密钥至少 24 位，只能包含字母、数字、下划线和短横线；可点「生成新密钥」';
        }

        if ($clearToken && $token !== '') {
            $errors[] = '请不要同时填写新的 Token 和勾选清除 Token';
        }

        // 不能只看数据库字段是否非空：SECRET_KEY 变更后，旧密文虽然存在但已无法使用。
        $storedTokenUsable = self::config()['token_state'] === 'ok';
        if ($enabled) {
            if ($repo === '') {
                $errors[] = '启用自动备份前请先填写目标仓库';
            }
            // 保存后必须仍有一个可用 Token：本次填了新的，或保留了已保存的（且本次没有勾选清除）
            $tokenAvailable = !$clearToken && ($token !== '' || $storedTokenUsable);
            if (!$tokenAvailable) {
                $errors[] = '启用自动备份前请先填写 GitHub Token';
            }
        }

        if ($errors) {
            return ['errors' => $errors, 'saved' => false];
        }

        // 先完成加密，再写其余配置；加密失败时不留下半套新配置。
        $encryptedToken = null;
        if (!$clearToken && $token !== '') {
            try {
                $encryptedToken = Security::encrypt($token);
            } catch (Throwable $e) {
                return ['errors' => ['Token 加密失败（请检查 SECRET_KEY 与 openssl 扩展）：' . $e->getMessage()], 'saved' => false];
            }
        }

        setSetting('auto_backup_repo', $repo);
        setSetting('auto_backup_branch', $branch === '' ? 'main' : $branch);
        setSetting('auto_backup_folder', $folder);
        setSetting('auto_backup_interval_hours', (string)$interval);
        setSetting('auto_backup_retention_days', (string)$retention);
        setSetting('auto_backup_web_key', $webKey);

        if ($clearToken) {
            setSetting('auto_backup_token', '');
            setSetting('auto_backup_failures', '0');
        } elseif ($encryptedToken !== null) {
            setSetting('auto_backup_token', $encryptedToken);
            // 换了 Token，清零连续失败计数，让下次立即重试
            setSetting('auto_backup_failures', '0');
        }

        // 配置变化后作废仓库清单缓存，让页面立即反映新仓库
        setSetting('auto_backup_repo_cache', '');
        setSetting('auto_backup_enabled', $enabled ? '1' : '0');

        if (!empty($GLOBALS['app_setting_write_failed'])) {
            return ['errors' => ['部分设置写入数据库失败，请检查写入权限或稍后重试'], 'saved' => false];
        }

        return ['errors' => [], 'saved' => true];
    }

    public static function hasToken(): bool
    {
        $raw = trim((string)getSetting('auto_backup_token', ''));
        return $raw !== '';
    }

    /**
     * 生成 Web 触发密钥
     */
    public static function generateWebKey(): string
    {
        $key = Security::randomString(40);
        setSetting('auto_backup_web_key', $key);
        return $key;
    }

    /**
     * 检查配置是否可用于执行，返回缺失项说明
     *
     * @return array<int,string> 空数组表示配置完整
     */
    public static function configProblems(array $cfg): array
    {
        $problems = [];
        if ($cfg['token_state'] === 'empty') {
            $problems[] = '未填写 GitHub Token';
        } elseif ($cfg['token_state'] === 'undecryptable') {
            $problems[] = '已保存的 Token 无法解密（SECRET_KEY 可能已变更），请重新填写';
        }
        if ($cfg['repo'] === '') {
            $problems[] = '未填写目标仓库';
        } elseif (!self::isValidRepo($cfg['repo'])) {
            $problems[] = '目标仓库格式不正确';
        }
        if (!class_exists('ZipArchive')) {
            $problems[] = 'PHP 未启用 ZipArchive 扩展';
        }
        if (!function_exists('curl_init')) {
            $problems[] = 'PHP 未启用 cURL 扩展';
        }
        return $problems;
    }

    /**
     * 只允许上传到私有仓库
     *
     * 备份包含整站数据库（管理员账号与密码哈希、申请者邮箱、评论），公开仓库等于把数据公开。
     * 每次执行前实时复核一次：既拦住一开始就填了公开仓库，也拦住启用后仓库被改成公开。
     *
     * @return string|null 错误信息；null 表示可以继续
     */
    private static function ensurePrivateRepo(array $cfg): ?string
    {
        $res = self::request($cfg, 'GET', self::$apiBase . '/repos/' . $cfg['repo'], null, 30);
        if (!$res['ok'] || $res['code'] !== 200) {
            return self::describe($res, '读取仓库信息失败，无法确认仓库可见性，已中止本次备份');
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        if (empty($json['private'])) {
            return '目标仓库 ' . $cfg['repo'] . ' 是公开仓库：备份包含整站数据库，为防止数据外泄已拒绝上传；'
                . '请到 GitHub 把仓库改为 Private，或改用另一个私有仓库。';
        }
        return null;
    }

    /* ------------------------------------------------------------------ *
     * 调度
     * ------------------------------------------------------------------ */

    /**
     * 下次应执行的时间戳（0 表示立即可执行）
     *
     * 正常情况：上次成功时间 + 间隔。
     * 若上一次执行失败，则额外要求「不早于退避窗口」
     * （即 last_attempt + backoff），两者取较晚的一个：
     *   - 刚从失败中恢复时不会提前重试；
     *   - 已有新鲜备份时也不会为了重试而额外增加一次上传。
     */
    public static function nextRunAt(array $cfg, ?int $now = null): int
    {
        $lastSuccess = strtotime((string)getSetting('auto_backup_last_success', '')) ?: 0;
        $next = $lastSuccess > 0 ? $lastSuccess + $cfg['interval_hours'] * 3600 : 0;

        $failures = (int)getSetting('auto_backup_failures', '0');
        if ($failures > 0) {
            $lastAttempt = strtotime((string)getSetting('auto_backup_last_attempt', '')) ?: 0;
            if ($lastAttempt > 0) {
                $backoff = min(self::RETRY_MAX_SECONDS, self::RETRY_BASE_SECONDS * (2 ** min($failures - 1, 6)));
                $next = max($next, $lastAttempt + $backoff);
            }
        }

        return $next > 0 ? $next : 0;
    }

    /**
     * 是否已到执行时间
     */
    public static function isDue(array $cfg, ?int $now = null): bool
    {
        $now = $now ?? time();
        return $now >= self::nextRunAt($cfg, $now);
    }

    /**
     * 供后台页面/cron 调用：到期则执行一次，未到期直接返回 null。
     *
     * @return array|null run() 的结果；未到期返回 null
     */
    public static function runIfDue(string $trigger = 'auto'): ?array
    {
        if (!function_exists('getSetting') || !function_exists('db')) {
            return null;
        }
        try {
            $cfg = self::config();
            if (!$cfg['enabled'] || self::configProblems($cfg)) {
                return null;
            }
            if (!self::isDue($cfg)) {
                return null;
            }
            // 不再预先抢锁再释放：run() 自己持锁执行，抢不到锁会返回 skipped，
            // 这样既没有「释放到重新获取」的空窗，也不会把并发跳过记成失败。
            $result = self::run(false, $trigger);
            return !empty($result['skipped']) ? null : $result;
        } catch (Throwable $e) {
            error_log('AutoBackup::runIfDue failed: ' . $e->getMessage());
            return null;
        }
    }

    /* ------------------------------------------------------------------ *
     * 执行
     * ------------------------------------------------------------------ */

    /**
     * 执行一次「导出 → 上传 → 清理旧备份」
     *
     * @param bool   $force   忽略间隔限制，立即执行
     * @param string $trigger 触发来源，仅用于记录
     * @return array{ok:bool,message:string,file:string,size:int,bytes:int,pruned:array<int,string>,warnings:array<int,string>,skipped?:bool}
     */
    public static function run(bool $force = false, string $trigger = 'manual'): array
    {
        $cfg = self::config();

        if (!$cfg['enabled'] && !$force) {
            return self::fail('自动备份未启用', $trigger);
        }
        $problems = self::configProblems($cfg);
        if ($problems) {
            return self::fail('配置不完整：' . implode('；', $problems), $trigger);
        }

        $lockResult = self::acquireLock($trigger);
        $lock = $lockResult['handle'];
        if ($lock === null) {
            if ($lockResult['state'] === 'busy') {
                // 并发跳过不是错误：不累加失败计数、不触发退避，也不污染失败提示
                $info = $lockResult['info'];
                $detail = '';
                if (!empty($info['started_at'])) {
                    $detail .= '（自 ' . $info['started_at'] . ' 起';
                    if (!empty($info['trigger'])) {
                        $detail .= '，来源：' . $info['trigger'];
                    }
                    if (!empty($info['stage'])) {
                        $detail .= '，阶段：' . $info['stage'];
                    }
                    $detail .= '）';
                }
                return [
                    'ok' => true,
                    'skipped' => true,
                    'message' => '已有备份任务正在执行，本次跳过' . $detail,
                    'file' => '',
                    'size' => 0,
                    'bytes' => 0,
                    'pruned' => [],
                    'warnings' => [],
                ];
            }

            // 锁不可用与「已有任务」不同，后者不应掩盖目录权限或 flock 配置问题。
            return self::fail($lockResult['message'] ?: '无法获取备份锁，请检查 cache 目录的读写权限', $trigger);
        }

        $timeout = (int)ini_get('max_execution_time');
        @set_time_limit(300);

        $tmpFile = null;
        $started = microtime(true);
        $result = [
            'ok' => false,
            'message' => '',
            'file' => '',
            'size' => 0,
            'bytes' => 0,
            'pruned' => [],
            'warnings' => [],
        ];

        try {
            // 锁内复核一次配置：避免配置在点击后被改动
            $cfg = self::config();
            if (!$cfg['enabled'] && !$force) {
                return self::fail('自动备份未启用', $trigger, $started);
            }

            // 私有仓库硬校验：公开仓库一律不上传（每次执行实时复核，不信任保存时的状态）
            $visibilityError = self::ensurePrivateRepo($cfg);
            if ($visibilityError !== null) {
                return self::fail($visibilityError, $trigger, $started);
            }

            setSetting('auto_backup_last_attempt', date('Y-m-d H:i:s'));

            // ---------- 1. 导出 ----------
            self::setLockStage($lock, '正在导出数据');
            $tmpFile = Backup::exportZip(db()->getPdo(), APP_ROOT, DB_NAME);
            $size = (int)@filesize($tmpFile);
            if ($size <= 0) {
                return self::fail('生成的备份包为空，已放弃上传', $trigger, $started);
            }
            if ($size > self::MAX_UPLOAD_BYTES) {
                return self::fail(sprintf(
                    '备份包 %s 超过 GitHub 单文件上限（%s），请改用「下载备份」，或减少文章/数据库体积',
                    self::formatBytes($size),
                    self::formatBytes(self::MAX_UPLOAD_BYTES)
                ), $trigger, $started);
            }

            // ---------- 2. 上传 ----------
            self::setLockStage($lock, '正在上传到 GitHub');
            $remotePath = self::filePathFor($cfg['folder'], date('Ymd-His'));
            $upload = self::uploadFile($cfg, $tmpFile, $remotePath, $size);
            if (!$upload['ok']) {
                return self::fail($upload['message'], $trigger, $started);
            }

            $result['file'] = $remotePath;
            $result['size'] = $size;
            $result['bytes'] = $upload['bytes'];

            // 上传成功先落成功状态，避免随后的清理失败把整次运行标记为失败
            setSetting('auto_backup_last_success', date('Y-m-d H:i:s'));
            setSetting('auto_backup_last_file', $remotePath);
            setSetting('auto_backup_last_error', '');
            setSetting('auto_backup_failures', '0');

            // ---------- 3. 清理超期备份 ----------
            try {
                self::setLockStage($lock, '正在清理过期备份');
                $prune = self::prune($cfg, $remotePath);
                $result['pruned'] = $prune['deleted'];
                $result['warnings'] = $prune['warnings'];
            } catch (Throwable $e) {
                $result['warnings'][] = '清理旧备份失败：' . $e->getMessage();
            }

            $result['ok'] = true;
            $result['message'] = sprintf(
                '备份成功：%s（%s），已清理 %d 个超过 %d 天的旧备份',
                $remotePath,
                self::formatBytes($size),
                count($result['pruned']),
                $cfg['retention_days']
            );
            self::appendHistory([
                'at' => date('Y-m-d H:i:s'),
                'trigger' => $trigger,
                'ok' => true,
                'file' => $remotePath,
                'size' => $size,
                'bytes' => $upload['bytes'],
                'pruned' => count($result['pruned']),
                'duration' => round(microtime(true) - $started, 1),
                'message' => $result['message'],
            ]);
            setSetting('auto_backup_repo_cache', '');

            return $result;
        } catch (Throwable $e) {
            return self::fail('备份异常：' . $e->getMessage(), $trigger, $started);
        } finally {
            if ($tmpFile) {
                @unlink($tmpFile);
            }
            self::releaseLock($lock);
            if ($timeout > 0) {
                @set_time_limit($timeout);
            }
        }
    }

    /**
     * 失败收尾：记录错误、累加连续失败次数、写入历史
     */
    private static function fail(string $message, string $trigger = '', float $started = 0.0): array
    {
        if (function_exists('setSetting')) {
            try {
                setSetting('auto_backup_last_error', $message);
                $failures = (int)getSetting('auto_backup_failures', '0') + 1;
                setSetting('auto_backup_failures', (string)$failures);
                if ($trigger !== '') {
                    self::appendHistory([
                        'at' => date('Y-m-d H:i:s'),
                        'trigger' => $trigger,
                        'ok' => false,
                        'file' => '',
                        'size' => 0,
                        'bytes' => 0,
                        'pruned' => 0,
                        'duration' => $started > 0 ? round(microtime(true) - $started, 1) : 0,
                        'message' => $message,
                    ]);
                }
            } catch (Throwable $e) {
                // 记录失败不应再抛错
            }
        }
        error_log('AutoBackup: ' . $message);
        return [
            'ok' => false,
            'message' => $message,
            'file' => '',
            'size' => 0,
            'bytes' => 0,
            'pruned' => [],
            'warnings' => [],
        ];
    }

    /**
     * 文件级互斥锁，防止并发备份（cron 与后台手动触发撞车）。
     *
     * 锁文件搭配独立状态文件记录持锁任务的开始时间、来源和阶段；这让「已有
     * 任务」可诊断，也避免 cache 目录权限问题被误报成已有任务。
     *
     * @return array{handle:resource|null,state:string,info:array<string,mixed>,message:string}
     */
    private static function acquireLock(string $trigger): array
    {
        $dir = APP_ROOT . '/cache';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return [
                'handle' => null,
                'state' => 'unavailable',
                'info' => [],
                'message' => '无法创建备份锁目录，请检查 cache 目录权限',
            ];
        }
        $path = $dir . '/auto-backup.lock';
        $fp = @fopen($path, 'c');
        if ($fp === false) {
            return [
                'handle' => null,
                'state' => 'unavailable',
                'info' => [],
                'message' => '无法打开备份锁文件，请检查 cache 目录是否可写',
            ];
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            $info = self::readLockInfo();
            @fclose($fp);
            if ($info !== []) {
                return ['handle' => null, 'state' => 'busy', 'info' => $info, 'message' => ''];
            }
            return [
                'handle' => null,
                'state' => 'unavailable',
                'info' => [],
                'message' => '备份锁不可用（可能已有旧版任务占用，或服务器不支持 flock），请检查 PHP 错误日志与 cache 目录权限',
            ];
        }

        self::$activeLockInfo = [
            'pid' => function_exists('getmypid') ? (int)getmypid() : 0,
            'started_at' => date('Y-m-d H:i:s'),
            'trigger' => $trigger,
            'stage' => '准备中',
        ];
        self::writeLockInfo();
        return ['handle' => $fp, 'state' => 'acquired', 'info' => self::$activeLockInfo, 'message' => ''];
    }

    /**
     * 更新当前持锁任务的阶段，供后台页面与错误排查查看。
     *
     * @param resource $fp
     */
    private static function setLockStage($fp, string $stage): void
    {
        if (!is_resource($fp)) {
            return;
        }
        self::$activeLockInfo['stage'] = $stage;
        self::$activeLockInfo['updated_at'] = date('Y-m-d H:i:s');
        self::writeLockInfo();
    }

    /**
     * 任务状态独立于锁文件保存。Windows 下正在被 flock 独占的文件不能被
     * 另一请求读取；分离后后台仍可显示持锁任务的阶段。
     */
    private static function writeLockInfo(): void
    {
        $payload = json_encode(self::$activeLockInfo, JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return;
        }
        @file_put_contents(self::lockInfoPath(), $payload, LOCK_EX);
    }

    /**
     * @return array<string,mixed>
     */
    private static function readLockInfo(): array
    {
        $raw = @file_get_contents(self::lockInfoPath());
        if ($raw === false || $raw === '') {
            return [];
        }
        $info = json_decode($raw, true);
        return is_array($info) && !empty($info['started_at']) ? $info : [];
    }

    private static function lockInfoPath(): string
    {
        return APP_ROOT . '/cache/auto-backup.status.json';
    }

    /**
     * 当前锁状态，供后台展示。不会删除锁文件；文件存在不代表任务仍在执行。
     *
     * @return array{state:string,info:array<string,mixed>,message:string}
     */
    public static function lockStatus(): array
    {
        $path = APP_ROOT . '/cache/auto-backup.lock';
        $fp = @fopen($path, 'c');
        if ($fp === false) {
            return ['state' => 'unavailable', 'info' => [], 'message' => '无法读取备份锁文件，请检查 cache 目录权限'];
        }
        if (@flock($fp, LOCK_EX | LOCK_NB)) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
            return ['state' => 'available', 'info' => [], 'message' => ''];
        }
        $info = self::readLockInfo();
        @fclose($fp);
        if ($info !== []) {
            return ['state' => 'busy', 'info' => $info, 'message' => ''];
        }
        return ['state' => 'unavailable', 'info' => [], 'message' => '备份锁不可用（可能已有旧版任务占用，或服务器不支持 flock）'];
    }

    /**
     * @param resource $fp
     */
    private static function releaseLock($fp): void
    {
        if (is_resource($fp)) {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
        self::$activeLockInfo = [];
    }

    /* ------------------------------------------------------------------ *
     * 上传（Git Data API：blobs → trees → commits → refs）
     * ------------------------------------------------------------------ */

    /**
     * 把本地文件上传到仓库指定路径
     *
     * @return array{ok:bool,message:string,bytes:int,commit:string}
     */
    public static function uploadFile(array $cfg, string $localFile, string $remotePath, int $size = 0): array
    {
        $size = $size ?: (int)@filesize($localFile);
        $bytes = 0;

        // 1) 取目标分支当前 commit（同时得到 tree 基线）
        $ref = self::getRef($cfg['repo'], $cfg['branch'], $cfg);
        $baseCommitSha = '';
        $baseTreeSha = '';
        $createBranch = false;

        if ($ref['ok'] && $ref['code'] === 200) {
            $baseCommitSha = (string)($ref['json']['object']['sha'] ?? '');
            if ($baseCommitSha === '') {
                return ['ok' => false, 'message' => '无法读取分支最新提交', 'bytes' => 0, 'commit' => ''];
            }
            $commit = self::request($cfg, 'GET', self::$apiBase . '/repos/' . $cfg['repo'] . '/git/commits/' . $baseCommitSha);
            if (!$commit['ok'] || $commit['code'] !== 200) {
                return ['ok' => false, 'message' => '读取分支提交失败：' . self::describe($commit), 'bytes' => 0, 'commit' => ''];
            }
            $baseTreeSha = (string)($commit['json']['tree']['sha'] ?? '');
            if ($baseTreeSha === '') {
                return ['ok' => false, 'message' => '无法读取分支目录树', 'bytes' => 0, 'commit' => ''];
            }
        } elseif ($ref['ok'] && in_array($ref['code'], [404, 409], true)) {
            // GitHub 的 Git Data API 无法为空仓库创建首个引用。
            // 目标分支缺失时仅从已有默认分支派生，不上传无可用基线的对象。
            $repoInfo = self::request($cfg, 'GET', self::$apiBase . '/repos/' . $cfg['repo']);
            if (!$repoInfo['ok'] || $repoInfo['code'] !== 200) {
                return ['ok' => false, 'message' => self::describe($repoInfo, '读取仓库信息失败'), 'bytes' => 0, 'commit' => ''];
            }
            $defaultBranch = (string)($repoInfo['json']['default_branch'] ?? '');
            $repoSize = isset($repoInfo['json']['size']) ? (int)$repoInfo['json']['size'] : null;
            $initializeMessage = ($repoSize === 0 ? '目标仓库为空' : '仓库没有可用的默认分支')
                . '，请先在 GitHub 创建 README 或推送一次提交以初始化仓库，再重试备份';
            if ($ref['code'] === 409 || $defaultBranch === '' || $defaultBranch === $cfg['branch']) {
                return ['ok' => false, 'message' => $initializeMessage, 'bytes' => 0, 'commit' => ''];
            }
            $defaultRef = self::getRef($cfg['repo'], $defaultBranch, $cfg);
            if (!$defaultRef['ok'] || $defaultRef['code'] !== 200) {
                $message = $defaultRef['ok'] && in_array($defaultRef['code'], [404, 409], true)
                    ? $initializeMessage
                    : self::describe($defaultRef, '读取默认分支失败');
                return ['ok' => false, 'message' => $message, 'bytes' => 0, 'commit' => ''];
            }
            $baseCommitSha = (string)($defaultRef['json']['object']['sha'] ?? '');
            if ($baseCommitSha === '') {
                return ['ok' => false, 'message' => '无法读取默认分支最新提交', 'bytes' => 0, 'commit' => ''];
            }
            $commit = self::request($cfg, 'GET', self::$apiBase . '/repos/' . $cfg['repo'] . '/git/commits/' . $baseCommitSha);
            if (!$commit['ok'] || $commit['code'] !== 200) {
                return ['ok' => false, 'message' => self::describe($commit, '读取默认分支提交失败'), 'bytes' => 0, 'commit' => ''];
            }
            $baseTreeSha = (string)($commit['json']['tree']['sha'] ?? '');
            if ($baseTreeSha === '') {
                return ['ok' => false, 'message' => '无法读取默认分支目录树', 'bytes' => 0, 'commit' => ''];
            }
            $createBranch = true;
        } else {
            return ['ok' => false, 'message' => self::describe($ref, '读取目标分支失败'), 'bytes' => 0, 'commit' => ''];
        }

        // 2) 上传 blob（流式 base64，避免整包进内存）
        $blob = self::createBlob($cfg, $localFile, $size);
        if (!$blob['ok']) {
            return ['ok' => false, 'message' => $blob['message'], 'bytes' => $blob['bytes'], 'commit' => ''];
        }
        $bytes += $blob['bytes'];
        $blobSha = (string)($blob['json']['sha'] ?? '');
        if ($blobSha === '') {
            return ['ok' => false, 'message' => 'GitHub 未返回 blob 标识', 'bytes' => $bytes, 'commit' => ''];
        }

        // 3) 基于当前 tree 生成新 tree（只增加一个文件，历史不受影响）
        $treePayload = [
            'tree' => [[
                'path' => $remotePath,
                'mode' => '100644',
                'type' => 'blob',
                'sha' => $blobSha,
            ]],
        ];
        if ($baseTreeSha !== '') {
            $treePayload['base_tree'] = $baseTreeSha;
        }
        // Git tree 尚未更新分支，短暂断线时可以安全重试同一个确定性请求。
        $tree = self::requestTree($cfg, json_encode($treePayload));
        if (!$tree['ok'] || $tree['code'] !== 201) {
            $temporaryFailure = (!$tree['ok'] && in_array((int)($tree['errno'] ?? 0), [28, 52, 55, 56], true))
                || ($tree['ok'] && in_array($tree['code'], [502, 503, 504], true));
            $message = self::describe($tree, '创建目录树失败');
            if ($temporaryFailure) {
                $message .= '（已重试 3 次；若持续发生，请检查服务器到 api.github.com 的 HTTPS/代理连接）';
            }
            return ['ok' => false, 'message' => $message, 'bytes' => $bytes, 'commit' => ''];
        }
        $treeSha = (string)($tree['json']['sha'] ?? '');
        if ($treeSha === '') {
            return ['ok' => false, 'message' => 'GitHub 未返回 tree 标识', 'bytes' => $bytes, 'commit' => ''];
        }

        // 4) 创建提交
        $commitPayload = [
            'message' => 'auto backup ' . date('Y-m-d H:i:s'),
            'tree' => $treeSha,
        ];
        if ($baseCommitSha !== '') {
            $commitPayload['parents'] = [$baseCommitSha];
        }
        $commit = self::request($cfg, 'POST', self::$apiBase . '/repos/' . $cfg['repo'] . '/git/commits', json_encode($commitPayload));
        if (!$commit['ok'] || $commit['code'] !== 201) {
            return ['ok' => false, 'message' => self::describe($commit, '创建提交失败'), 'bytes' => $bytes, 'commit' => ''];
        }
        $newCommitSha = (string)($commit['json']['sha'] ?? '');
        if ($newCommitSha === '') {
            return ['ok' => false, 'message' => 'GitHub 未返回提交标识', 'bytes' => $bytes, 'commit' => ''];
        }

        // 5) 更新（或首次创建）分支引用
        if ($createBranch) {
            $refResult = self::request($cfg, 'POST', self::$apiBase . '/repos/' . $cfg['repo'] . '/git/refs', json_encode([
                'ref' => 'refs/heads/' . $cfg['branch'],
                'sha' => $newCommitSha,
            ]));
            if (!$refResult['ok'] || $refResult['code'] !== 201) {
                return ['ok' => false, 'message' => self::describe($refResult, '创建分支失败'), 'bytes' => $bytes, 'commit' => ''];
            }
        } else {
            $refResult = self::request($cfg, 'PATCH', self::$apiBase . '/repos/' . $cfg['repo'] . '/git/refs/heads/' . rawurlencode($cfg['branch']), json_encode([
                'sha' => $newCommitSha,
            ]));
            if (!$refResult['ok'] || $refResult['code'] !== 200) {
                return ['ok' => false, 'message' => self::describe($refResult, '更新分支失败'), 'bytes' => $bytes, 'commit' => ''];
            }
        }

        return ['ok' => true, 'message' => '上传成功', 'bytes' => $bytes, 'commit' => $newCommitSha];
    }

    /**
     * 上传 blob：用 curl 读回调边读边做 base64，内存占用与备份包大小无关。
     *
     * @return array{ok:bool,message:string,json:array<string,mixed>|null,bytes:int}
     */
    private static function createBlob(array $cfg, string $localFile, int $size): array
    {
        $fp = @fopen($localFile, 'rb');
        if ($fp === false) {
            return ['ok' => false, 'message' => '无法读取备份包', 'json' => null, 'bytes' => 0];
        }

        $prefix = '{"content":"';
        $suffix = '","encoding":"base64"}';
        $b64Length = 4 * (int)ceil($size / 3);
        $totalLength = strlen($prefix) + $b64Length + strlen($suffix);

        $encoder = new AutoBackupBlobEncoder($fp, $prefix, $suffix);
        $url = self::$apiBase . '/repos/' . $cfg['repo'] . '/git/blobs';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_UPLOAD, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_INFILESIZE, $totalLength);
        curl_setopt($ch, CURLOPT_READFUNCTION, [$encoder, 'read']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // 备份包可能有几十 MB，禁用 Expect: 100-continue 可避免部分服务器退化为两次请求
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(self::headers($cfg['token']), [
            'Content-Type: application/json',
            'Expect:',
        ]));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        @fclose($fp);

        if ($raw === false) {
            return ['ok' => false, 'message' => '上传备份包失败（网络错误：' . $err . '）', 'json' => null, 'bytes' => 0];
        }
        $json = json_decode((string)$raw, true);
        if ($code !== 201) {
            return [
                'ok' => false,
                'message' => '上传备份包失败：' . self::describe(['ok' => true, 'code' => $code, 'json' => is_array($json) ? $json : null, 'error' => '']),
                'json' => is_array($json) ? $json : null,
                'bytes' => 0,
            ];
        }
        return ['ok' => true, 'message' => '上传成功', 'json' => is_array($json) ? $json : null, 'bytes' => $b64Length];
    }

    /* ------------------------------------------------------------------ *
     * 旧备份清理
     * ------------------------------------------------------------------ */

    /**
     * 删除仓库中超过保留期的备份文件
     *
     * @param string $keepPath 本次刚上传的文件路径，永不删除
     * @return array{deleted:array<int,string>,warnings:array<int,string>,kept:int,examined:int}
     */
    public static function prune(array $cfg, string $keepPath = '', ?int $now = null): array
    {
        $now = $now ?? time();
        $cutoff = $now - $cfg['retention_days'] * 86400;

        $listing = self::repoListing($cfg, true);
        if (!$listing['ok']) {
            return ['deleted' => [], 'warnings' => [$listing['message']], 'kept' => 0, 'examined' => 0];
        }

        $deleted = [];
        $warnings = [];
        $kept = 0;
        $examined = 0;

        // 保护：无论保留期多短，始终保留最近 MIN_KEEP_FILES 份（本次上传的那份另行保护）
        $others = [];
        foreach ($listing['files'] as $file) {
            if ($file['path'] !== $keepPath) {
                $others[] = $file;
            }
        }
        usort($others, static function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });
        $protected = [];
        foreach (array_slice($others, 0, self::MIN_KEEP_FILES) as $file) {
            $protected[$file['path']] = true;
        }

        foreach ($listing['files'] as $file) {
            if ($file['path'] === $keepPath) {
                $kept++;
                continue;
            }
            $examined++;
            if ($file['ts'] >= $cutoff || isset($protected[$file['path']])) {
                $kept++;
                continue;
            }
            if (count($deleted) >= self::MAX_DELETE_PER_RUN) {
                $warnings[] = '本次删除数量已达上限（' . self::MAX_DELETE_PER_RUN . ' 个），剩余旧备份将在下次运行时继续清理';
                break;
            }
            $del = self::deleteFile($cfg, $file['path'], $file['sha'], sprintf(
                '清理 %d 天前的自动备份：%s',
                $cfg['retention_days'],
                $file['name']
            ));
            if ($del['ok']) {
                $deleted[] = $file['path'];
            } else {
                $warnings[] = '删除 ' . $file['name'] . ' 失败：' . $del['message'];
            }
        }

        return ['deleted' => $deleted, 'warnings' => $warnings, 'kept' => $kept, 'examined' => $examined];
    }

    /**
     * 列出仓库目录下由本功能生成的备份文件（按时间倒序）
     *
     * @return array{ok:bool,message:string,files:array<int,array{path:string,name:string,size:int,ts:int,sha:string}>}
     */
    public static function repoListing(array $cfg, bool $force = false): array
    {
        if (!$force) {
            $cached = self::readRepoCache($cfg);
            if ($cached !== null) {
                return ['ok' => true, 'message' => '', 'files' => $cached];
            }
        }

        $dir = $cfg['folder'] === '' ? '' : $cfg['folder'];
        $url = self::$apiBase . '/repos/' . $cfg['repo'] . '/contents/' . self::encodePath($dir) . '?ref=' . rawurlencode($cfg['branch']);
        $res = self::request($cfg, 'GET', $url, null, 30);

        if (!$res['ok']) {
            return ['ok' => false, 'message' => '读取仓库备份列表失败：' . ($res['error'] ?: '网络错误'), 'files' => []];
        }
        if ($res['code'] === 404) {
            // 目录/分支尚不存在，视为暂无备份
            self::writeRepoCache($cfg, []);
            return ['ok' => true, 'message' => '', 'files' => []];
        }
        if ($res['code'] !== 200 || !is_array($res['json'])) {
            return ['ok' => false, 'message' => self::describe($res, '读取仓库备份列表失败'), 'files' => []];
        }

        $files = [];
        foreach ($res['json'] as $entry) {
            if (!is_array($entry) || ($entry['type'] ?? '') !== 'file') {
                continue;
            }
            $name = (string)($entry['name'] ?? '');
            if (!preg_match(self::FILE_PATTERN, $name, $m)) {
                continue; // 只管理本功能生成的文件，其他内容一律不动
            }
            $ts = self::parseFileTime($name);
            if ($ts === null) {
                continue;
            }
            $files[] = [
                'path' => (string)($entry['path'] ?? ($dir === '' ? $name : $dir . '/' . $name)),
                'name' => $name,
                'size' => (int)($entry['size'] ?? 0),
                'ts' => $ts,
                'sha' => (string)($entry['sha'] ?? ''),
            ];
        }
        usort($files, static function ($a, $b) {
            return $b['ts'] <=> $a['ts'];
        });

        self::writeRepoCache($cfg, $files);
        return ['ok' => true, 'message' => '', 'files' => $files];
    }

    /**
     * 删除仓库中的单个文件
     *
     * @return array{ok:bool,message:string}
     */
    private static function deleteFile(array $cfg, string $path, string $sha, string $message): array
    {
        if ($sha === '') {
            return ['ok' => false, 'message' => '缺少文件标识'];
        }
        $url = self::$apiBase . '/repos/' . $cfg['repo'] . '/contents/' . self::encodePath($path);
        $res = self::request($cfg, 'DELETE', $url, json_encode([
            'message' => $message,
            'sha' => $sha,
            'branch' => $cfg['branch'],
        ]), 60);
        if (!$res['ok']) {
            return ['ok' => false, 'message' => $res['error'] ?: '网络错误'];
        }
        if ($res['code'] !== 200) {
            return ['ok' => false, 'message' => self::describe($res)];
        }
        return ['ok' => true, 'message' => '已删除'];
    }

    /* ------------------------------------------------------------------ *
     * GitHub 请求
     * ------------------------------------------------------------------ */

    /**
     * @return array<int,string>
     */
    private static function headers(string $token): array
    {
        return [
            'Authorization: Bearer ' . $token,
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: LM-Blog-AutoBackup/1.0',
        ];
    }

    /**
     * 创建 Git tree 时仅重试网络中断或 GitHub 临时网关错误。
     * 认证、权限和参数错误直接返回，避免无效请求反复打到 GitHub。
     */
    private static function requestTree(array $cfg, string $body): array
    {
        $url = self::$apiBase . '/repos/' . $cfg['repo'] . '/git/trees';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $res = self::request($cfg, 'POST', $url, $body);
            $temporaryNetworkError = !$res['ok'] && in_array((int)($res['errno'] ?? 0), [28, 52, 55, 56], true);
            $temporaryHttpError = $res['ok'] && in_array($res['code'], [502, 503, 504], true);
            if ($attempt === 3 || (!$temporaryNetworkError && !$temporaryHttpError)) {
                return $res;
            }
            sleep($attempt);
        }
        // 循环必定在第三次返回；保留防御性返回以满足静态检查。
        return $res;
    }

    /**
     * 通用 GitHub API 请求
     *
     * @return array{ok:bool,code:int,json:array<string,mixed>|array<int,mixed>|null,raw:string,error:string,errno:int}
     */
    private static function request(array $cfg, string $method, string $url, ?string $body = null, int $timeout = 60): array
    {
        $empty = ['ok' => false, 'code' => 0, 'json' => null, 'raw' => '', 'error' => '', 'errno' => 0];

        if (!function_exists('curl_init')) {
            $empty['error'] = 'cURL 扩展未启用';
            return $empty;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, self::headers($cfg['token']));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        // 固定 HTTP/1.1，减少中间代理对短 JSON POST 的协议兼容问题。
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(self::headers($cfg['token']), ['Content-Type: application/json', 'Expect:']));
        }

        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'code' => $code, 'json' => null, 'raw' => '', 'error' => $error ?: '网络请求失败', 'errno' => $errno];
        }

        $json = json_decode((string)$raw, true);
        return [
            'ok' => true,
            'code' => $code,
            'json' => is_array($json) ? $json : null,
            'raw' => (string)$raw,
            'error' => $error,
            'errno' => $errno,
        ];
    }

    /**
     * 读取分支引用
     */
    private static function getRef(string $repo, string $branch, array $cfg): array
    {
        return self::request($cfg, 'GET', self::$apiBase . '/repos/' . $repo . '/git/ref/heads/' . rawurlencode($branch), null, 30);
    }

    /**
     * 把 GitHub 响应整理成人话
     *
     * @param array{ok:bool,code:int,json:mixed,error:string} $res
     */
    private static function describe(array $res, string $fallback = 'GitHub 请求失败'): string
    {
        if (!$res['ok']) {
            return $fallback . '（' . ($res['error'] ?: '网络错误') . '）';
        }
        $code = (int)$res['code'];
        $ghMessage = '';
        if (is_array($res['json']) && isset($res['json']['message']) && is_string($res['json']['message'])) {
            $ghMessage = $res['json']['message'];
        }
        $detail = $ghMessage !== '' ? '：' . $ghMessage : '';

        switch ($code) {
            case 401:
                return 'GitHub Token 无效或已过期（HTTP 401）' . $detail . '，请重新生成 Token';
            case 403:
                if ($ghMessage !== '' && stripos($ghMessage, 'rate limit') !== false) {
                    return 'GitHub API 调用次数已达上限（HTTP 403），请稍后再试';
                }
                return 'Token 权限不足（HTTP 403）' . $detail . '，请确认已授予目标仓库的 Contents 读写权限';
            case 404:
                return '仓库或分支不存在，或 Token 无权访问（HTTP 404）' . $detail;
            case 409:
                return '仓库为空导致引用冲突（HTTP 409），请先在仓库中创建一次提交';
            case 422:
                return 'GitHub 拒绝了本次请求（HTTP 422）' . $detail;
            default:
                return $fallback . '（HTTP ' . $code . '）' . $detail;
        }
    }

    /**
     * 测试连接：校验 Token、仓库、分支与写入权限
     *
     * @return array{ok:bool,message:string,details:array<int,string>}
     */
    public static function testConnection(?array $cfg = null): array
    {
        $cfg = $cfg ?? self::config();

        // 连接测试只关心「Token / 仓库 / 分支」是否可用，
        // ZipArchive 属于执行期依赖，缺它也不该让连接测试失败
        $problems = [];
        if ($cfg['token_state'] === 'empty') {
            $problems[] = '未填写 GitHub Token';
        } elseif ($cfg['token_state'] === 'undecryptable') {
            $problems[] = '已保存的 Token 无法解密（SECRET_KEY 可能已变更），请重新填写';
        }
        if ($cfg['repo'] === '') {
            $problems[] = '未填写目标仓库';
        } elseif (!self::isValidRepo($cfg['repo'])) {
            $problems[] = '目标仓库格式不正确';
        }
        if (!function_exists('curl_init')) {
            $problems[] = 'PHP 未启用 cURL 扩展';
        }
        if ($problems) {
            return ['ok' => false, 'message' => implode('；', $problems), 'details' => []];
        }

        $details = [];
        $repo = self::request($cfg, 'GET', self::$apiBase . '/repos/' . $cfg['repo']);
        if (!$repo['ok'] || $repo['code'] !== 200) {
            return ['ok' => false, 'message' => self::describe($repo, '读取仓库失败'), 'details' => $details];
        }
        $json = (array)$repo['json'];
        $details[] = '仓库：' . (string)($json['full_name'] ?? $cfg['repo']);
        $details[] = '可见性：' . (!empty($json['private']) ? '私有' : '公开');
        if (empty($json['private'])) {
            // 备份含整站数据库，公开仓库一律视为配置不可用
            return ['ok' => false, 'message' => '该仓库是公开仓库：备份包含整站数据库，请改为 Private 后再启用', 'details' => $details];
        }
        $details[] = '默认分支：' . (string)($json['default_branch'] ?? '-');

        // 经典 Token 会返回 permissions；细粒度 Token 可能没有该字段，不以此判定失败
        $permissions = $json['permissions'] ?? null;
        if (is_array($permissions)) {
            $canPush = !empty($permissions['push']) || !empty($permissions['admin']) || !empty($permissions['maintain']);
            $details[] = '写入权限：' . ($canPush ? '有' : '无');
            if (!$canPush) {
                return ['ok' => false, 'message' => 'Token 对该仓库没有写入权限，请检查 Token 权限设置', 'details' => $details];
            }
        } else {
            $details[] = '写入权限：细粒度 Token 未返回权限字段，将通过分支读取间接验证';
        }

        $ref = self::getRef($cfg['repo'], $cfg['branch'], $cfg);
        if ($ref['ok'] && $ref['code'] === 200) {
            $details[] = '目标分支：' . $cfg['branch'] . ' 已存在';
        } elseif ($ref['ok'] && $ref['code'] === 404) {
            // 分支不存在不是致命错误：首次备份会自动从默认分支派生
            $details[] = '目标分支：' . $cfg['branch'] . ' 尚未创建，首次备份时将自动创建';
        } else {
            return ['ok' => false, 'message' => self::describe($ref, '读取分支失败'), 'details' => $details];
        }

        $listing = self::repoListing($cfg, true);
        if ($listing['ok']) {
            $dirLabel = $cfg['folder'] === '' ? '仓库根目录' : $cfg['folder'] . '/';
            $details[] = '备份目录：' . $dirLabel . '，现有备份 ' . count($listing['files']) . ' 个';
        } else {
            $details[] = '备份目录：读取失败（' . $listing['message'] . '）';
        }

        return ['ok' => true, 'message' => '连接正常，配置可用', 'details' => $details];
    }

    /* ------------------------------------------------------------------ *
     * 状态 / 历史 / 缓存
     * ------------------------------------------------------------------ */

    /**
     * 汇总页面需要的全部状态
     *
     * @return array<string,mixed>
     */
    public static function status(): array
    {
        $cfg = self::config();
        $nextAt = self::nextRunAt($cfg);
        return [
            'config' => $cfg,
            'problems' => self::configProblems($cfg),
            'last_success' => (string)getSetting('auto_backup_last_success', ''),
            'last_file' => (string)getSetting('auto_backup_last_file', ''),
            'last_error' => (string)getSetting('auto_backup_last_error', ''),
            'last_attempt' => (string)getSetting('auto_backup_last_attempt', ''),
            'failures' => (int)getSetting('auto_backup_failures', '0'),
            'next_at' => $nextAt,
            'due' => $cfg['enabled'] && $nextAt > 0 && time() >= $nextAt,
            'lock' => self::lockStatus(),
            'history' => self::history(),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function history(): array
    {
        $raw = (string)getSetting('auto_backup_history', '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function appendHistory(array $entry): void
    {
        $history = self::history();
        array_unshift($history, $entry);
        if (count($history) > self::MAX_HISTORY) {
            $history = array_slice($history, 0, self::MAX_HISTORY);
        }
        setSetting('auto_backup_history', json_encode($history, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 读取仓库清单缓存（配置指纹不匹配则视为失效）
     *
     * @return array<int,array<string,mixed>>|null
     */
    private static function readRepoCache(array $cfg): ?array
    {
        $raw = (string)getSetting('auto_backup_repo_cache', '');
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['ts'], $decoded['files']) || !is_array($decoded['files'])) {
            return null;
        }
        if (time() - (int)$decoded['ts'] > self::REPO_CACHE_TTL) {
            return null;
        }
        if (($decoded['key'] ?? '') !== self::cacheKey($cfg)) {
            return null;
        }
        return $decoded['files'];
    }

    private static function writeRepoCache(array $cfg, array $files): void
    {
        setSetting('auto_backup_repo_cache', json_encode([
            'ts' => time(),
            'key' => self::cacheKey($cfg),
            'files' => $files,
        ], JSON_UNESCAPED_UNICODE));
    }

    private static function cacheKey(array $cfg): string
    {
        return sha1($cfg['repo'] . '|' . $cfg['branch'] . '|' . $cfg['folder']);
    }

    /* ------------------------------------------------------------------ *
     * 路径与工具
     * ------------------------------------------------------------------ */

    /**
     * 生成仓库内备份文件路径
     */
    public static function filePathFor(string $folder, string $timestamp): string
    {
        $folder = self::normalizeFolder($folder);
        // 统一成 FILE_PATTERN 要求的 backup-YYYYmmdd-His.zip 形式：
        // 无论传入 'Ymd-His' 还是 'YmdHis'，都取出 14 位数字再补回连字符
        $digits = preg_replace('/[^0-9]/', '', $timestamp);
        if (strlen($digits) === 14) {
            $digits = substr($digits, 0, 8) . '-' . substr($digits, 8);
        }
        $name = 'backup-' . $digits . '.zip';
        return $folder === '' ? $name : $folder . '/' . $name;
    }

    /**
     * 从文件名解析备份时间戳（失败返回 null）
     */
    public static function parseFileTime(string $name): ?int
    {
        if (!preg_match(self::FILE_PATTERN, $name, $m)) {
            return null;
        }
        $dt = DateTime::createFromFormat('Ymd-His', $m[1] . '-' . $m[2]);
        if ($dt === false) {
            return null;
        }
        return $dt->getTimestamp();
    }

    /**
     * 目录名规范化：去首尾斜杠、折叠重复斜杠、剔除 . 与 .. 片段
     */
    public static function normalizeFolder(string $folder): string
    {
        $folder = str_replace('\\', '/', trim($folder));
        $folder = preg_replace('#/+#', '/', $folder) ?? '';
        $parts = [];
        foreach (explode('/', trim($folder, '/')) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $parts[] = $part;
        }
        $folder = implode('/', $parts);
        return mb_substr($folder, 0, 100);
    }

    public static function isValidRepo(string $repo): bool
    {
        return $repo !== '' && strlen($repo) <= 140
            && (bool)preg_match('#^[A-Za-z0-9][A-Za-z0-9_.-]*/[A-Za-z0-9_.-]+$#', $repo)
            && strpos($repo, '..') === false;
    }

    public static function isValidBranch(string $branch): bool
    {
        if ($branch === '' || strlen($branch) > 100) {
            return false;
        }
        if (!preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
            return false;
        }
        return strpos($branch, '..') === false
            && strpos($branch, '//') === false
            && substr($branch, 0, 1) !== '/'
            && substr($branch, -1) !== '/';
    }

    public static function isValidFolder(string $folder): bool
    {
        if ($folder === '' || strlen($folder) > 100) {
            return false;
        }
        return (bool)preg_match('#^[A-Za-z0-9._/-]+$#', $folder)
            && strpos($folder, '..') === false
            && strpos($folder, '//') === false;
    }

    /**
     * 校验 Web 触发密钥强度：至少 24 位、仅字母数字与 _-。
     * 该密钥是 api/auto-backup.php 的唯一凭据，空串表示不开放 Web 触发。
     */
    public static function isValidWebKey(string $key): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{24,128}$/', $key);
    }

    /**
     * 宽松校验 Token 形态（经典 ghp_/gho_/ghu_/ghs_/ghr_ 或细粒度 github_pat_）
     */
    public static function looksLikeToken(string $token): bool
    {
        if (strlen($token) < 20) {
            return false;
        }
        return (bool)preg_match('#^(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})$#', $token);
    }

    /**
     * 逐段 URL 编码仓库路径（保留 / 分隔）
     */
    public static function encodePath(string $path): string
    {
        $path = trim($path, '/');
        if ($path === '') {
            return '';
        }
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return round($bytes / 1024 / 1024 / 1024, 2) . ' GB';
        }
        if ($bytes >= 1024 * 1024) {
            return round($bytes / 1024 / 1024, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}

/**
 * 供 curl 读回调使用的流式 base64 JSON 编码器。
 *
 * 生成 {"content":"<base64>","encoding":"base64"} 的字节流，
 * 每次最多返回 $length 字节，保证 CURLOPT_INFILESIZE 与实际发送长度一致。
 */
final class AutoBackupBlobEncoder
{
    /** @var resource */
    private $fp;
    private string $prefix;
    private string $suffix;
    private string $buffer = '';
    private string $pending = '';
    private bool $prefixDone = false;
    private bool $done = false;

    /**
     * @param resource $fp
     */
    public function __construct($fp, string $prefix, string $suffix)
    {
        $this->fp = $fp;
        $this->prefix = $prefix;
        $this->suffix = $suffix;
    }

    /**
     * curl 读回调
     *
     * @param \CurlHandle|resource $ch
     * @param resource             $fd
     */
    public function read($ch, $fd, int $length): string
    {
        while (strlen($this->buffer) < $length && !$this->done) {
            $this->fill();
        }
        if ($this->buffer === '') {
            return '';
        }
        $out = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($out));
        return $out;
    }

    private function fill(): void
    {
        if (!$this->prefixDone) {
            $this->buffer .= $this->prefix;
            $this->prefixDone = true;
            return;
        }

        // 每块大小取 3 的倍数，保证除最后一块外不会出现 base64 填充
        $chunk = @fread($this->fp, 3 * 2048);
        if ($chunk === false || $chunk === '') {
            if ($this->pending !== '') {
                $this->buffer .= base64_encode($this->pending);
                $this->pending = '';
            }
            $this->buffer .= $this->suffix;
            $this->done = true;
            return;
        }

        $this->pending .= $chunk;
        $remainder = strlen($this->pending) % 3;
        if ($remainder === 0) {
            $flush = $this->pending;
            $this->pending = '';
        } else {
            $flush = substr($this->pending, 0, -$remainder);
            $this->pending = substr($this->pending, -$remainder);
        }
        if ($flush !== '') {
            $this->buffer .= base64_encode($flush);
        }
    }
}
