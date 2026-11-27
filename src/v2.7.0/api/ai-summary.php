<?php
/**
 * AI 总结代理 API
 * 前端通过此接口请求文章总结，真实 API Key 不在前端暴露
 *
 * 支持两种模式：
 *  - 普通模式（默认）：返回完整 JSON
 *  - 流式模式（stream=1）：返回 text/event-stream，逐段推送总结
 *
 * 安全增强：
 *  - 仅允许同源 AJAX 请求（Origin/Referer 校验）
 *  - 必须带 X-Requested-With: XMLHttpRequest
 *  - 全局开关 + IP 限流（10/小时）+ 文章维度限流（同 IP 同文章 5/小时）
 *  - 已登录用户额外按用户 ID 限流（20/小时），防止单 IP 多账号滥用
 *  - 缓存命中不消耗限流额度
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/AiProvider.php';
require_once APP_ROOT . '/includes/AiSummaryCache.php';
require_once APP_ROOT . '/includes/SseHelper.php';

// 注：不再 session_start()。CSRF 校验由 validateToken 双模式完成；
// 已登录用户由 validateToken 惰性恢复会话；读取限流所需的用户 ID 后立即释放会话锁。
// 匿名请求不创建会话，避免多余的 Set-Cookie。

// 关闭错误输出，避免污染 SSE 流；错误写入日志
ini_set('display_errors', '0');
error_reporting(E_ALL);

// 统一 JSON 响应头：SSE 分支稍后由 startSseStream() 覆盖为 text/event-stream；
// 此前非流式成功/缓存命中路径没有任何 Content-Type，浏览器按 HTML 猜测，易被误解析。
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$isStream = isset($_POST['stream']) && $_POST['stream'] === '1';
$aiSseStarted = false;
// 未捕获异常：SSE 已开始只能回 SSE 事件，否则回 JSON，避免前端 JSON.parse 炸出 Unexpected token '<'
set_exception_handler(function ($e) {
    global $isStream, $aiSseStarted;
    error_log('AI summary uncaught: ' . ($e instanceof Throwable ? $e->getMessage() : 'unknown'));
    if (!headers_sent()) {
        if (!empty($isStream) && !empty($aiSseStarted)) {
            header('Content-Type: text/event-stream; charset=utf-8');
            echo 'data: ' . json_encode(['success' => false, 'message' => '总结生成失败，请稍后重试'], JSON_UNESCAPED_UNICODE) . "\n\n";
        } else {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['success' => false, 'message' => '总结生成失败，请稍后重试']);
        }
    }
    exit;
});

/* ------------------------- 安全校验 ------------------------- */

// 1) 必须是 POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJsonError('请求方式错误');
}

// 2) 必须带 AJAX 标识，阻止浏览器直接访问或跨站简单表单提交
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    sendJsonError('非法请求');
}

// 3) Origin/Referer 同源校验，防止跨站调用
if (!isSameOriginRequest()) {
    sendJsonError('非法来源');
}

// 4) CSRF 校验
$token = $_POST[CSRF_TOKEN_NAME] ?? '';
if (!Security::validateToken($token)) {
    sendJsonError('安全验证失败，请刷新页面重试');
}

// 摘要请求及缓存回放都可能持续较久，不能占住同一访客的会话锁。
// 先保存用户 ID，保证释放锁后用户级限流仍使用本次验证过的会话身份。
$summaryUserId = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// 5) 全局开关
if (getSetting('ai_summary_enabled', '0') !== '1') {
    sendJsonError('AI 总结功能未启用');
}

$articleId = isset($_POST['article_id']) ? (int)$_POST['article_id'] : 0;
// 前端可指定 provider_id（文章页模型下拉），但只作为“偏好”交给 resolveAiProvider()，
// 它只认 enabled = 1 的 Provider：伪造 ID 或指向已停用渠道时会回退到后台默认，
// 因此无法越权调用未启用的模型；限流在下游按 IP/文章/用户统一计数，切换模型不能绕过。
$requestedProviderId = isset($_POST['provider_id']) ? (int)$_POST['provider_id'] : 0;
$clientIp = Security::getClientIp();

if ($articleId <= 0) {
    sendJsonError('参数错误');
}

try {
    // 读取已发布文章
    $article = db()->fetchOne(
        "SELECT id, title, content FROM app_article WHERE id = ? AND status = 'published'",
        [$articleId]
    );
    if (!$article) {
        sendJsonError('文章不存在');
    }

    // 文章正文过短则不生成总结（兼容数据库 HTML 与 Markdown 文件）
    $plainCheck = getArticlePlainText($article);
    if (mb_strlen($plainCheck, 'UTF-8') < 50) {
        sendJsonError('文章内容过短，无需生成总结');
    }

    // 确定 Provider：按前端偏好解析，但白名单由 resolveAiProvider() 把关。
    // 回退链：所选（需 enabled=1）→ 后台默认 → 排序最高的启用 Provider，
    // 所以用户选了不存在的模型只会静默用回默认，而不会报错或越权。
    $provider = resolveAiProvider($requestedProviderId);
    if (!$provider) {
        sendJsonError('所选 AI 模型不可用：请管理员在后台「AI 管理」启用至少一个 Provider');
    }
    $providerId = (int)$provider['id'];

    // 正文、模型或提示词变化时使用新的缓存文件。
    $systemPrompt = getSetting('ai_summary_prompt', '请用中文总结下面这篇文章。');
    $contentHash = hash('sha256', implode("\n", [
        // 输出规范变更时升级版本，避免复用旧版混入思考文本的摘要。
        'summary-output-v2-content-only',
        $article['title'],
        $plainCheck,
        (string)($provider['model'] ?? ''),
        (string)($provider['compatibility'] ?? ''),
        $systemPrompt
    ]));
    $cachedSummary = AiSummaryCache::get($articleId, $providerId, $contentHash);
    if ($cachedSummary !== null) {
        if ($isStream) {
            startSseStream();
            sseEmit(['success' => true, 'streaming' => true, 'cached' => true]);
            streamCachedSummary($cachedSummary);
            sseEmit(['done' => true, 'cached' => true]);
            exit;
        }
        echo json_encode([
            'success' => true,
            'summary' => $cachedSummary,
            'cached' => true
        ]);
        exit;
    }

    /* ------------------------- 缓存未命中后再计入限流 ------------------------- */
    if (!Security::checkRateLimit($clientIp, 'ai_summary', 10, 3600)) {
        sendJsonError('请求过于频繁，请稍后再试');
    }
    if (!Security::checkRateLimit($clientIp . '_art' . $articleId, 'ai_summary_article', 5, 3600)) {
        sendJsonError('该文章请求过于频繁，请稍后再试');
    }
    if ($summaryUserId > 0) {
        if (!Security::checkRateLimit('u' . $summaryUserId, 'ai_summary_user', 20, 3600)) {
            sendJsonError('请求过于频繁，请稍后再试');
        }
    }

    // 内容清洗与截断
    $plainContent = $plainCheck;
    $maxChars = 8000;
    if (mb_strlen($plainContent, 'UTF-8') > $maxChars) {
        $plainContent = mb_substr($plainContent, 0, $maxChars, 'UTF-8') . '...';
    }

    $content = "标题：" . $article['title'] . "\n正文：\n" . $plainContent;

    $ai = new AiProvider($provider);

    if (!$isStream) {
        // 普通模式：阻塞请求，整体返回
        $summary = $ai->request($content, $systemPrompt);
        saveFileCache($articleId, $providerId, $contentHash, $summary);
        echo json_encode([
            'success' => true,
            'summary' => $summary,
            'cached' => false
        ]);
        exit;
    }

    /* ------------------------- 流式模式 ------------------------- */
    startSseStream();
    sseEmit(['success' => true, 'streaming' => true]);

    // 客户端断开时停止向上游读取
    ignore_user_abort(true);
    ob_implicit_flush(true);

    $fullSummary = '';
    try {
        $fullSummary = $ai->requestStream($content, $systemPrompt, function ($delta) {
            if (connection_aborted()) {
                throw new Exception('client_aborted');
            }
            sseEmit(['delta' => $delta]);
        });
    } catch (Throwable $e) {
        // 上游错误或客户端中断
        if ($e->getMessage() === 'client_aborted') {
            exit;
        }
        error_log('AI summary stream error: ' . $e->getMessage());
        // 不回显上游原始错误（可能包含上游账号/密钥线索），仅记录到错误日志
        sseEmit(['success' => false, 'message' => '总结生成失败，请稍后重试']);
        exit;
    }

    // 完整保存缓存
    if (trim($fullSummary) !== '') {
        saveFileCache($articleId, $providerId, $contentHash, $fullSummary);
    }
    sseEmit(['done' => true]);

} catch (Throwable $e) {
    error_log('AI summary error: ' . $e->getMessage());
    sendJsonError('总结生成失败，请稍后重试');
}

/* ======================== 辅助函数（薄包装，唯一实现见 includes/SseHelper.php） ======================== */

/**
 * 同源校验：检查 Origin/Referer 是否为本站
 */
function isSameOriginRequest() {
    return SseHelper::isSameOrigin();
}

/**
 * 统一 JSON 错误输出
 */
function sendJsonError($message) {
    SseHelper::jsonError($message);
}

/**
 * 开启 SSE 流式输出
 */
function startSseStream() {
    global $aiSseStarted;
    $aiSseStarted = true;
    SseHelper::startStream();
}

/**
 * 发送一条 SSE 数据
 */
function sseEmit(array $data) {
    SseHelper::emit($data);
}

/** Stream a cached summary in readable UTF-8 chunks. */
function streamCachedSummary($summary) {
    $length = mb_strlen($summary, 'UTF-8');
    $chunkSize = 18;
    for ($offset = 0; $offset < $length; $offset += $chunkSize) {
        if (connection_aborted()) {
            return;
        }
        sseEmit(['delta' => mb_substr($summary, $offset, $chunkSize, 'UTF-8'), 'cached' => true]);
        usleep(18000);
    }
}

/** Save the generated Markdown summary to the 30-day file cache. */
function saveFileCache($articleId, $providerId, $contentHash, $summary) {
    try {
        AiSummaryCache::put($articleId, $providerId, $contentHash, $summary);
    } catch (Throwable $e) {
        error_log('AI summary file cache save failed: ' . $e->getMessage());
    }
}
