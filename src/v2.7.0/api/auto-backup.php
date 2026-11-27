<?php
/**
 * GitHub 自动备份脚本（定时任务入口）
 *
 * 用法一（推荐，服务器 crontab / 宝塔计划任务）：
 *   每小时执行一次：php /www/wwwroot/blog/api/auto-backup.php
 *   脚本内部按「自动备份间隔」（默认 5 小时）判断是否真的需要执行，
 *   因此把计划任务设成每小时一次即可，多余调用会立即退出。
 *
 * 用法二（Web 触发，需带密钥）：
 *   curl "https://example.com/api/auto-backup.php?key=后台生成的触发密钥"
 *
 * 用法三（后台手动触发）：
 *   后台 > 数据备份 > 自动备份到 GitHub > 立即备份一次。
 *
 * 用法四（CLI 强制立即执行，忽略间隔）：
 *   php api/auto-backup.php --force
 *
 * 说明：自动备份只由本脚本（CLI/cron 或带密钥的 Web 触发）或后台「立即备份一次」执行；
 *       仪表盘不再同步懒触发，避免备份耗时阻塞页面请求。
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Backup.php';
require_once APP_ROOT . '/includes/AutoBackup.php';

$isCli = php_sapi_name() === 'cli';
$force = false;

if ($isCli) {
    $force = in_array('--force', $argv ?? [], true) || in_array('-f', $argv ?? [], true);
} else {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    // 先限流再比对密钥：401/403 猜测也要计入次数，否则等于允许无限次暴力尝试
    $clientIp = Security::getClientIp();
    if (!Security::checkRateLimit($clientIp, 'auto_backup_auth', 20, 3600)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => '尝试次数过多，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $key = (string)($_GET['key'] ?? '');
    $savedKey = (string)getSetting('auto_backup_web_key', '');
    if ($savedKey === '' || $key === '' || !hash_equals($savedKey, $key)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => '无权访问或未配置触发密钥'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Web 触发每小时最多 6 次，避免密钥泄露后被反复调用刷爆 GitHub 配额
    if (!Security::checkRateLimit($clientIp, 'auto_backup_web', 6, 3600)) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => '触发过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $force = false; // Web 触发永不绕间隔：force 仅 CLI --force 有效，防密钥泄露后 ?force=1 刷爆配额
}

// 备份是慢任务，放宽时限（cURL 另有单独超时约束）
@set_time_limit(600);
@ignore_user_abort(true);

try {
    $cfg = AutoBackup::config();

    if (!$cfg['enabled']) {
        $payload = ['success' => false, 'skipped' => true, 'message' => '自动备份未启用，已跳过'];
        if ($isCli) {
            echo $payload['message'] . "\n";
            exit(0);
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $problems = AutoBackup::configProblems($cfg);
    if ($problems) {
        $message = '配置不完整：' . implode('；', $problems);
        AutoBackup::run(true, $isCli ? 'cron' : 'web'); // 走一次失败记录，便于后台看到原因
        if ($isCli) {
            echo $message . "\n";
            exit(1);
        }
        echo json_encode(['success' => false, 'message' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 未强制时先判间隔：计划任务可以设成每小时跑，实际按配置间隔执行
    if (!$force && !AutoBackup::isDue($cfg)) {
        $nextAt = AutoBackup::nextRunAt($cfg);
        $payload = [
            'success' => true,
            'skipped' => true,
            'message' => '未到备份时间，已跳过',
            'next_run' => $nextAt > 0 ? date('Y-m-d H:i:s', $nextAt) : '',
        ];
        if ($isCli) {
            echo $payload['message'] . ($payload['next_run'] !== '' ? '，下次执行：' . $payload['next_run'] : '') . "\n";
            exit(0);
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $result = AutoBackup::run($force, $isCli ? 'cron' : 'web');

    if ($isCli) {
        echo ($result['ok'] ? '成功：' : '失败：') . $result['message'] . "\n";
        foreach ($result['pruned'] as $path) {
            echo "  已删除旧备份：{$path}\n";
        }
        foreach ($result['warnings'] as $warning) {
            echo "  注意：{$warning}\n";
        }
        exit($result['ok'] ? 0 : 1);
    }

    echo json_encode([
        'success' => $result['ok'],
        'message' => $result['message'],
        'file' => $result['file'],
        'size' => $result['size'],
        'uploaded_bytes' => $result['bytes'],
        'pruned' => $result['pruned'],
        'warnings' => $result['warnings'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('auto-backup endpoint failed: ' . $e->getMessage());
    if ($isCli) {
        echo '备份失败：' . $e->getMessage() . "\n";
        exit(1);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => '备份失败，请查看后台备份记录'], JSON_UNESCAPED_UNICODE);
}
