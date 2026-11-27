<?php
/**
 * Gitee OAuth 登录数据库升级脚本
 * 运行一次即可，为 app_admin 表添加 Gitee 关联字段
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

header('Content-Type: text/plain; charset=utf-8');

// 仅管理员可执行：迁移脚本含 DDL 操作，严禁匿名访问
session_start();
if (!isAdmin()) {
    http_response_code(403);
    exit('Access Denied');
}

// DDL 仅允许 POST 触发，避免 GET 预加载/爬虫误执行；GET 直接 405 提示
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('本升级脚本仅支持 POST 请求执行，请使用 POST 提交（含 CSRF Token）。');
}
Security::checkCsrf();

try {
    $pdo = Database::getInstance()->getPdo();

    // 检查 gitee_id 字段是否存在
    $stmt = $pdo->prepare("SHOW COLUMNS FROM app_admin LIKE 'gitee_id'");
    $stmt->execute();
    $hasGiteeId = $stmt->fetch();

    if ($hasGiteeId) {
        echo "gitee_id 字段已存在，无需重复升级。\n";
    } else {
        $pdo->exec("ALTER TABLE app_admin ADD COLUMN gitee_id VARCHAR(64) NULL UNIQUE COMMENT 'Gitee 用户 ID' AFTER github_username");
        echo "已添加 gitee_id 字段。\n";
    }

    // 检查 gitee_username 字段是否存在
    $stmt = $pdo->prepare("SHOW COLUMNS FROM app_admin LIKE 'gitee_username'");
    $stmt->execute();
    $hasGiteeUsername = $stmt->fetch();

    if ($hasGiteeUsername) {
        echo "gitee_username 字段已存在，无需重复升级。\n";
    } else {
        $pdo->exec("ALTER TABLE app_admin ADD COLUMN gitee_username VARCHAR(255) NULL COMMENT 'Gitee 用户名' AFTER gitee_id");
        echo "已添加 gitee_username 字段。\n";
    }

    // 注：gitee_id 为 UNIQUE 列，MySQL 已为其隐式建索引，无需再建冗余 ADD INDEX。

    echo "\n升级完成，请删除本文件或妥善保存。\n";
} catch (Throwable $e) {
    error_log('Gitee OAuth upgrade failed: ' . $e->getMessage());
    http_response_code(500);
    echo "升级失败，请稍后重试。\n";
}
