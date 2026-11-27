<?php
/** 仅供管理员后台使用的友链测活接口。 */
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

Security::setSecurityHeaders();
header('Cache-Control: no-store, private');
session_start();
app_check_session_timeout();
if (!isAdmin(true)) {
    Security::jsonResponse(['success' => false, 'message' => '仅管理员可查看友链检测结果'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    Security::jsonResponse(['success' => false, 'message' => '仅允许 POST 请求'], 405);
}
$token = $_POST[CSRF_TOKEN_NAME] ?? '';
if (!is_string($token) || !Security::validateToken($token)) {
    Security::jsonResponse(['success' => false, 'message' => 'CSRF 验证失败，请刷新后台页面'], 403);
}
$action = $_POST['action'] ?? 'check';
if (!is_string($action) || !in_array($action, ['check', 'recheck'], true)) {
    Security::jsonResponse(['success' => false, 'message' => '检测操作无效'], 400);
}
$linkId = filter_var($_POST['link_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($linkId === false) {
    Security::jsonResponse(['success' => false, 'message' => '友链参数无效'], 400);
}
session_write_close();

try {
    require_once APP_ROOT . '/includes/LinkHealth.php';
    $result = LinkHealth::runBatch($action === 'recheck', $linkId);
    if (!$result['busy'] && $action === 'recheck' && $result['checked'] === 0) {
        $result['message'] = '近期已检测完成；同一友链每 5 分钟可手动复测一次';
    }
    Security::jsonResponse(['success' => true] + $result);
} catch (Throwable $e) {
    error_log('Friend link health check failed: ' . $e->getMessage());
    Security::jsonResponse(['success' => false, 'message' => '友链检测暂时不可用，请检查数据库建表权限和服务器日志'], 500);
}
