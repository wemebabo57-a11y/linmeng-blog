<?php
/**
 * 全局错误兜底层
 *
 * 目标：任何「未捕获异常 / 致命错误」都不再输出半截 HTML 或空白页，而是：
 *   1) 写一条带 request_id 的结构化日志（便于把日志、慢查询、前端报错串起来）；
 *   2) 返回 500 与一个自包含的提示页（API/JSON 请求则返回约定格式的 JSON）；
 *   3) 绝不把异常信息、文件路径、SQL 直接吐给访客。
 *
 * 仅对 Web 请求安装：CLI（含 tests/ 下的脚本、cron）保持原生行为，
 * 否则测试里的“未捕获异常 = 失败”会被这里吞掉，红变绿。
 *
 * 加载时机：includes/functions.php 顶部 require，早于任何业务逻辑。
 */

if (PHP_SAPI === 'cli' || defined('APP_ERROR_HANDLER_INSTALLED')) {
    return;
}
define('APP_ERROR_HANDLER_INSTALLED', true);

/**
 * 请求级 ID：日志、错误页、前端上报共用同一串，便于串联一次请求的全链路。
 */
function app_request_id() {
    static $id = null;
    if ($id === null) {
        try {
            $id = substr(bin2hex(random_bytes(6)), 0, 12);
        } catch (Throwable $e) {
            $id = substr((string)mt_rand(), 0, 12);
        }
    }
    return $id;
}

/**
 * 判断调用方是否期望 JSON（API 目录 / Accept 头 / XHR）。
 * 这些请求不能返回 HTML 错误页，否则前端 fetch 解析失败，错误信息彻底丢失。
 */
function app_error_wants_json() {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (strpos($script, '/api/') !== false) {
        return true;
    }
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (strpos($accept, 'application/json') !== false) {
        return true;
    }
    return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/**
 * 记录异常：error_log 一条（含 request_id、类型、位置），其余交给 PHP 错误日志管道。
 * 不在此处写文件，避免在磁盘满/无权限时引发二次故障。
 */
function app_log_uncaught(Throwable $e, $kind = 'uncaught') {
    error_log(sprintf(
        '[lm-error] req=%s kind=%s type=%s msg=%s at %s:%d uri=%s',
        app_request_id(),
        $kind,
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        (string)($_SERVER['REQUEST_URI'] ?? '')
    ));
}

/**
 * 输出 500 响应并结束请求。已被安全头中间件设置过的头会保留。
 */
function app_emit_fatal_response() {
    // 丢弃半截输出（模板已渲染一半的 HTML），避免“半页 + 错误提示”的鬼畜组合。
    // 清理缓冲会触发 PageCache 的回调，先置 500 保证它判定为非 2xx、不落盘。
    if (!headers_sent()) {
        http_response_code(500);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (app_error_wants_json()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode([
            'success' => false,
            'message' => '服务器内部错误，请稍后重试',
            'request_id' => app_request_id(),
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $rid = htmlspecialchars(app_request_id(), ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>服务暂时不可用</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:ui-sans-serif,system-ui,"Microsoft YaHei",sans-serif;background:#f7f6f3;color:#22262a;padding:24px}'
        . '.box{max-width:440px;padding:36px 28px;text-align:center;background:#fff;border:1px solid #dcdad3;border-radius:14px}'
        . 'h1{margin:0 0 10px;font-size:1.25rem}p{margin:0 0 6px;color:#79838c;line-height:1.8;font-size:.94rem}'
        . '.rid{margin-top:18px;font-size:.78rem;color:#9aa3ab;letter-spacing:.04em}</style>'
        . '</head><body><div class="box"><h1>服务暂时不可用</h1>'
        . '<p>页面遇到了意外错误，已记录日志。请稍后刷新重试。</p>'
        . '<p class="rid">请求编号 ' . $rid . '</p></div></body></html>';
}

$GLOBALS['app_fatal_handled'] = false;

set_exception_handler(function ($e) {
    if (!($e instanceof Throwable)) {
        return;
    }
    if (!empty($GLOBALS['app_fatal_handled'])) {
        return;
    }
    $GLOBALS['app_fatal_handled'] = true;
    app_log_uncaught($e, 'uncaught');
    app_emit_fatal_response();
});

/**
 * 致命错误（内存耗尽、执行超时、语法/编译错误）不会走异常处理器，只能用 shutdown 兜底。
 */
register_shutdown_function(function () {
    $err = error_get_last();
    if (!$err) {
        return;
    }
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_CORE_WARNING, E_COMPILE_ERROR, E_COMPILE_WARNING, E_USER_ERROR];
    if (!in_array((int)$err['type'], $fatalTypes, true)) {
        return;
    }
    if (!empty($GLOBALS['app_fatal_handled'])) {
        return;
    }
    $GLOBALS['app_fatal_handled'] = true;
    app_log_uncaught(new ErrorException((string)$err['message'], 0, (int)$err['type'], (string)$err['file'], (int)$err['line']), 'fatal');
    app_emit_fatal_response();
});
