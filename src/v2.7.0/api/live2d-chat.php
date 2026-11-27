<?php
/**
 * Live2D 看板娘 AI 聊天代理
 * Key 走服务端，绝不暴露到前端；AI 只能读 getLive2dSiteContext() 的公开聚合信息。
 */
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/AiProvider.php';
require_once APP_ROOT . '/includes/SseHelper.php';
require_once APP_ROOT . '/includes/Live2dChat.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Cache-Control: private, no-store, no-transform');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// 任何未捕获的可抛出对象都转成 JSON(而非 HTML 500 页),前端 response.json() 才不会炸出 Unexpected token '<'
// 注意：SSE 流一旦开始（Content-Type 已是 event-stream），只能回 SSE 错误事件，不能再发 JSON。
$live2dSseStarted = false;
set_exception_handler(function ($e) {
    global $live2dSseStarted;
    error_log('Live2D chat uncaught: ' . ($e instanceof Throwable ? $e->getMessage() : 'unknown'));
    if (!headers_sent()) {
        if (!empty($live2dSseStarted)) {
            header('Content-Type: text/event-stream; charset=utf-8');
            echo 'data: ' . json_encode(['success' => false, 'message' => '生成失败，请稍后重试'], JSON_UNESCAPED_UNICODE) . "\n\n";
        } else {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['success' => false, 'message' => '生成失败，请稍后重试']);
        }
    }
    exit;
});

$isStream = isset($_POST['stream']) && $_POST['stream'] === '1';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    live2dChatError('请求方式错误');
}
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    live2dChatError('非法请求');
}
if (!live2dIsSameOrigin()) {
    live2dChatError('非法来源');
}
$token = $_POST[CSRF_TOKEN_NAME] ?? '';
if (!Security::validateToken($token)) {
    live2dChatError('安全验证失败，请刷新页面重试');
}
if (getSetting('live2d_enabled', '1') !== '1') {
    live2dChatError('看板娘功能未启用');
}
if (getSetting('live2d_ai_enabled', '0') !== '1') {
    live2dChatError('AI 聊天未启用');
}

$message = trim((string)($_POST['message'] ?? ''));
$message = strip_tags($message);
// 注意：不要在这里 xssClean（htmlspecialchars），否则 AI 收到的全是 &lt; 等实体；
// 输出到前端时由 textContent / json_encode 负责转义。
$message = preg_replace('/\s+/u', ' ', $message);
$message = trim((string)$message);
if ($message === '' || mb_strlen($message, 'UTF-8') > 500) {
    live2dChatError('消息长度需在 1-500 字之间');
}

// 可选历史（前端传 JSON，最多 6 条，每条 300 字），拼接到 content，避免滥用
$historyText = '';
if (!empty($_POST['history'])) {
    $hist = json_decode((string)$_POST['history'], true);
    if (is_array($hist)) {
        $hist = array_slice($hist, -6);
        $lines = [];
        foreach ($hist as $h) {
            if (!is_array($h)) continue;
            $role = ($h['role'] ?? 'user') === 'assistant' ? '看板娘' : '访客';
            $c = mb_substr(trim(strip_tags((string)($h['content'] ?? ''))), 0, 300, 'UTF-8');
            if ($c === '') continue;
            $lines[] = $role . '：' . $c;
        }
        if ($lines) {
            $historyText = "聊天历史：\n" . implode("\n", $lines) . "\n";
        }
    }
}

$clientIp = Security::getClientIp();
if (!Security::checkRateLimit($clientIp, 'live2d_chat', 20, 3600)) {
    live2dChatError('请求过于频繁，请稍后再试');
}
if (function_exists('isLoggedIn') && isLoggedIn()) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid > 0 && !Security::checkRateLimit('u' . $uid, 'live2d_chat_user', 30, 3600)) {
        live2dChatError('请求过于频繁，请稍后再试');
    }
}

// CSRF/用户限流已经读取完会话；不要在等待 AI 时锁住同一访客的后续请求。
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    // 看板娘专用 Provider → 后台默认 → 排序最高的启用 Provider，逐级回退，
    // 避免后台默认模型未指定/已停用时全站聊天直接报“AI 模型不可用”
    $provider = resolveAiProvider((int)getSetting('live2d_ai_provider_id', 0));
    if (!$provider) {
        live2dChatError('AI 模型不可用：请管理员在后台「AI 管理」启用至少一个 Provider');
    }

    $basePrompt = trim((string)getSetting('live2d_ai_prompt', '你是本站的看板娘，用中文、亲切简短地回答。'));
    if ($basePrompt === '') {
        $basePrompt = '你是本站的看板娘，用中文、亲切简短地回答。';
    }
    $siteCtx = '';
    try { $siteCtx = getLive2dSiteContext(3500); } catch (Throwable $t) { error_log('Live2D site context failed: ' . $t->getMessage()); $siteCtx = ''; }
    $systemPrompt = $basePrompt . "\n【站点公开信息（只可据此介绍，缺失就说不知道）】\n" . $siteCtx
        . "\n规则：中文、亲切、简短（120字内）；不编造未收录的文章；不索取、不泄露隐私与密钥；遇到敏感信息请求要拒绝。";
    $content = $historyText . "访客说：" . $message;

    $ai = new AiProvider($provider);

    if (!$isStream) {
        $reply = $ai->request($content, $systemPrompt);
        $reply = mb_substr(rtrim(Live2dChat::trimReplyStart(strip_tags($reply))), 0, 800, 'UTF-8');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['success' => true, 'reply' => $reply]);
        exit;
    }

    live2dStartSse();
    $live2dSseStarted = true;
    live2dSse(['success' => true, 'streaming' => true]);
    ignore_user_abort(true);
    ob_implicit_flush(true);
    $full = '';
    $replyStarted = false;
    // 与非流式路径保持同一输出契约：最多 800 字。
    // 注意：流式分片可能在标签中间截断，因此不在这里逐片 strip_tags（会切坏标签），
    // HTML 不经浏览器解析——前端 assets/js/live2d.js 一律用 textContent 渲染。
    $emittedChars = 0;
    $streamLimit = 800;
    try {
        $full = $ai->requestStream($content, $systemPrompt, function ($delta) use (&$replyStarted, &$emittedChars, $streamLimit) {
            if (connection_aborted()) {
                throw new Exception('client_aborted');
            }
            $delta = (string)$delta;
            if (!$replyStarted) {
                $delta = Live2dChat::trimReplyStart($delta);
                if ($delta === '') return;
                $replyStarted = true;
            }
            $remaining = $streamLimit - $emittedChars;
            if ($remaining <= 0) {
                return;
            }
            if (function_exists('mb_substr')) {
                $delta = mb_substr($delta, 0, $remaining, 'UTF-8');
            } else {
                $delta = substr($delta, 0, $remaining);
            }
            if ($delta === '') {
                return;
            }
            $emittedChars += function_exists('mb_strlen') ? mb_strlen($delta, 'UTF-8') : strlen($delta);
            live2dSse(['delta' => $delta]);
        });
    } catch (Throwable $e) {
        if (($e->getMessage() ?? '') === 'client_aborted') {
            exit;
        }
        error_log('Live2D chat stream error: ' . $e->getMessage());
        live2dSse(['success' => false, 'message' => live2dSafeChatMessage($e->getMessage())]);
        exit;
    }
    live2dSse(['done' => true]);
} catch (Throwable $e) {
    error_log('Live2D chat error: ' . $e->getMessage());
    live2dChatError(live2dSafeChatMessage($e->getMessage()));
}

/**
 * 把上游原始异常映射成可展示给访客的安全文案。
 * 原则：绝不回显上游原始 body（其中常含 Key 片段、账号信息、内网地址），
 * 原文只写 error_log；但仍要区分 Key 无效 / 认证失败 / 限流 / 网络不通 /
 * 兼容模式配错 / SSE 流内业务错误这几类，否则永远是“一句生成失败”。
 */
function live2dSafeChatMessage($raw) {
    $raw = trim((string)$raw);
    if ($raw === '') {
        return '生成失败，请稍后再试（已记录日志）';
    }
    if (stripos($raw, 'client_aborted') !== false) {
        return '生成失败，请稍后再试（已记录日志）';
    }
    if (stripos($raw, 'API key') !== false) {
        return 'AI Key 无效，请检查后台 AI 配置的 Key 是否正确填写';
    }
    if (strpos($raw, '自定义模式必须填写') !== false) {
        return '自定义模式缺少请求模板/响应提取路径，请检查 Provider 配置';
    }
    if (strpos($raw, '自定义请求模板不是有效') !== false) {
        return '自定义请求模板不是有效 JSON，请检查 Provider 配置';
    }
    if (strpos($raw, '无法从响应中提取') !== false || strpos($raw, '返回格式异常') !== false) {
        return 'AI 返回格式异常，可能是兼容模式或响应路径不对（详情见服务端错误日志）';
    }
    if (strpos($raw, '返回总结为空') !== false || strpos($raw, '返回为空') !== false) {
        return 'AI 返回为空：可能是模型名不对或被上游拒绝（已自动改用非流式重试仍失败，详情见服务端错误日志）';
    }
    if (strpos($raw, '不支持的兼容模式') !== false) {
        return 'Provider 兼容模式配置不对，请检查后台 AI 配置';
    }
    if (strpos($raw, '重定向') !== false) {
        return 'API 地址被重定向：请管理员把后台「AI 管理」的 API URL 填成完整接口地址（OpenAI 兼容一般以 /chat/completions 结尾；只填 base 地址也可以，会自动补全）';
    }
    // SSE 流中上游以 HTTP 200 回的业务错误（如欠费/模型无权限/触发风控）。
    // 只给固定文案：截断 200 字不是脱敏，上游 body 里的 Key/账号信息不能落到访客手里。
    if (strpos($raw, 'AI 返回错误') !== false) {
        return 'AI 上游返回业务错误（常见于欠费、模型无权限或触发风控），详情见服务端错误日志';
    }
    if (strpos($raw, 'cURL 扩展未启用') !== false) {
        return '服务器未启用 cURL 扩展，联系运维开启后重试';
    }
    if (preg_match('/HTTP\s*(\d{3})/i', $raw, $m)) {
        $code = (int)$m[1];
        if ($code === 401 || $code === 403) {
            return 'AI 认证失败（HTTP ' . $code . '），请检查 Key 是否有效、模型是否有权限';
        }
        if ($code === 429) {
            return 'AI 上游限流（HTTP 429），请稍后再试';
        }
        if ($code >= 500) {
            return 'AI 上游服务异常（HTTP ' . $code . '），请稍后再试';
        }
        return 'AI 请求被拒绝（HTTP ' . $code . '），请检查后台 AI 配置（模型名/接口地址/额度），详情见服务端错误日志';
    }
    if (stripos($raw, 'could not resolve') !== false || stripos($raw, 'timed out') !== false
        || stripos($raw, 'timeout') !== false || stripos($raw, 'connection') !== false
        || stripos($raw, 'SSL') !== false || stripos($raw, 'curl') !== false) {
        return '连不上 AI 上游（网络/超时/SSL），请检查服务器能否访问 api_url';
    }
    return '生成失败，请稍后再试（已记录日志）';
}

function live2dChatError($message) {
    SseHelper::jsonError($message);
}

function live2dIsSameOrigin() {
    return SseHelper::isSameOrigin();
}

function live2dStartSse() {
    SseHelper::startStream();
    header('Cache-Control: private, no-store, no-transform');
}

function live2dSse(array $data) {
    SseHelper::emit($data);
}
