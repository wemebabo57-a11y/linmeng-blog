<?php
/**
 * 退出登录（仅接受 POST + CSRF，防 CSRF 登出攻击）
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
Security::setSecurityHeaders();

// GET：显示退出确认页（含 CSRF 表单），不直接执行退出
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $pageTitle = '退出登录';
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle); ?> - <?php echo e(getSetting('site_name', '我的博客')); ?></title>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?php echo APP_VERSION; ?>">
    <link rel="stylesheet" href="/assets/css/theme-refresh.css?v=<?php echo APP_VERSION; ?>">
</head>
<body>
    <div class="login-page">
        <div class="login-box" style="text-align:center;">
            <div class="login-title">确认退出登录？</div>
            <p style="color: var(--text-light); margin: 12px 0 20px;">退出后需要重新登录才能访问个人中心。</p>
            <form method="POST" action="/logout.php">
                <?php echo Security::csrfField(); ?>
                <button type="submit" class="btn btn-primary" style="width:100%;">确认退出</button>
            </form>
            <p style="margin-top:16px;"><a href="/">← 返回首页</a></p>
        </div>
    </div>
</body>
</html>
    <?php
    exit;
}

// POST：校验 CSRF 后执行退出
Security::checkCsrf();

// 使数据库中的“记住我”令牌失效，防止旧令牌在退出后仍可自动登录
if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0) {
    try {
        db()->update('app_admin', ['remember_token' => null], 'id = ?', [(int)$_SESSION['user_id']]);
    } catch (Throwable $e) {
        // 忽略：即使清库失败，下方仍会清除本地 Cookie 并销毁会话
    }
}

// 清除会话
$_SESSION = [];

// 清除cookie
if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'secure' => app_is_https(),
        'samesite' => 'Lax'
    ]);
}

if (isset($_COOKIE['remember_token'])) {
    setcookie('remember_token', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'secure' => app_is_https(),
        'samesite' => 'Lax'
    ]);
}

session_destroy();

Security::redirect('/');
