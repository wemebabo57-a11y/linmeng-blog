<?php
/**
 * LINUX DO OAuth 登录数据库升级脚本
 *
 * 为 app_admin 表添加 LINUX DO 关联字段（linuxdo_id / linuxdo_username），运行一次即可。
 * 安全约束与其它迁移脚本一致：仅管理员、DDL 仅 POST + CSRF；
 * 区别是 GET 会渲染一个带 CSRF 的确认页，避免管理员点链接只看到 405 文本。
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
Security::setSecurityHeaders();

// 仅管理员可执行：迁移脚本含 DDL 操作，严禁匿名访问
if (!isAdmin()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Access Denied');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>LINUX DO 登录数据库升级</title>
<style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Microsoft YaHei", sans-serif; max-width: 640px; margin: 80px auto; padding: 0 20px; color: #1c1c1e; line-height: 1.7; }
    h1 { font-size: 1.35rem; }
    code { background: #f2f2f4; padding: 1px 5px; border-radius: 4px; }
    .note { color: #5c5c63; font-size: .9rem; }
    button { margin-top: 20px; padding: 10px 22px; font-size: 1rem; border: 0; border-radius: 8px; background: #ffb003; color: #1c1c1e; cursor: pointer; font-weight: 600; }
    button:hover { background: #f0a400; }
</style>
</head>
<body>
    <h1>LINUX DO 登录数据库升级</h1>
    <p>本操作会给 <code>app_admin</code> 表添加两列：</p>
    <ul>
        <li><code>linuxdo_id</code>：LINUX DO 用户 ID（唯一）</li>
        <li><code>linuxdo_username</code>：LINUX DO 用户名</li>
    </ul>
    <p class="note">已有同名列时会自动跳过，可安全重复执行。完成后建议删除本文件。</p>
    <form method="POST" action="">
        <?php echo Security::csrfField(); ?>
        <button type="submit">执行升级</button>
    </form>
</body>
</html>
    <?php
    exit;
}

Security::checkCsrf();
header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = Database::getInstance()->getPdo();

    // 检查 linuxdo_id 字段是否存在
    $stmt = $pdo->prepare("SHOW COLUMNS FROM app_admin LIKE 'linuxdo_id'");
    $stmt->execute();
    if ($stmt->fetch()) {
        echo "linuxdo_id 字段已存在，无需重复升级。\n";
    } else {
        $pdo->exec("ALTER TABLE app_admin ADD COLUMN linuxdo_id VARCHAR(64) NULL UNIQUE COMMENT 'LINUX DO 用户 ID'");
        echo "已添加 linuxdo_id 字段。\n";
    }

    // 检查 linuxdo_username 字段是否存在
    $stmt = $pdo->prepare("SHOW COLUMNS FROM app_admin LIKE 'linuxdo_username'");
    $stmt->execute();
    if ($stmt->fetch()) {
        echo "linuxdo_username 字段已存在，无需重复升级。\n";
    } else {
        $pdo->exec("ALTER TABLE app_admin ADD COLUMN linuxdo_username VARCHAR(255) NULL COMMENT 'LINUX DO 用户名'");
        echo "已添加 linuxdo_username 字段。\n";
    }

    // 注：linuxdo_id 为 UNIQUE 列，MySQL 已为其隐式建索引，无需再建冗余 ADD INDEX。

    echo "\n升级完成，请删除本文件或妥善保存。\n";
} catch (Throwable $e) {
    error_log('LINUX DO OAuth upgrade failed: ' . $e->getMessage());
    http_response_code(500);
    echo "升级失败，请稍后重试。\n";
}
