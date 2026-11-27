<?php
/**
 * LINUX DO OAuth 登录回调（薄包装）
 * 流程实现见 includes/OAuthCallback.php（GitHub/GitCode/Gitee/LINUX DO 共用）。
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/OAuthCallback.php';

session_start();
Security::setSecurityHeaders();

// 注意：已登录用户不在此处跳转——回调承载“登录态下主动绑定当前账号”的意图，
// 绑定逻辑在 OAuthCallback::run() 的对应分支中执行。
OAuthCallback::handle('linuxdo');
