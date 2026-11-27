<?php
/**
 * Live2D 看板娘画布宿主（iframe 文档）
 * ============================================================================
 * 【为什么单独开一个文档】
 * 前端要支持 Cubism 4（*.model3.json），主流方案 pixi-live2d-display 依赖 PIXI，
 * 而 PIXI 在创建渲染器时会调用 unsafeEvalSupported()（内部是 new Function）——
 * CSP 一旦不含 'unsafe-eval' 就直接抛
 *   "Current environment does not allow unsafe-eval"。
 *
 * 主站 CSP（includes/Security.php）是 script-src 'self' 'nonce-…' https://cdn.jsdelivr.net，
 * 故意不含 'unsafe-eval'，不能为了一个装饰组件把全站策略放宽。于是把画布隔离到本文档：
 *   · 只有这一个文档放行 'unsafe-eval'，主站策略完全不变
 *   · 文档内只有固定的渲染代码 + canvas，不含任何用户可控内容
 *   · frame-ancestors 'self'，只允许本站页面嵌入
 * （frame-ancestors 会覆盖 nginx 全局的 X-Frame-Options: DENY，实测同源嵌入正常。）
 *
 * 【本文件不读数据库、不碰会话】，只把查询参数里的模型地址交给渲染脚本。
 * 参数：model=模型描述文件地址  w/h=画布尺寸(px)
 */

/**
 * 允许的模型地址：与后台 isValidLive2dModelUrl() 保持同一口径——
 * 站内绝对路径，或任意 http(s) 直链（含自建 CDN）。
 * 之前这里只放行 jsDelivr，导致自建 CDN 的直链被静默置空、模型永远不显示。
 */
function app_frame_model_url_ok($url) {
    if (!is_string($url) || $url === '' || strlen($url) > 500) {
        return false;
    }
    if (strpbrk($url, "\r\n\t\"'<>") !== false) {
        return false;
    }
    if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
        return true;
    }
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
    return in_array($scheme, ['http', 'https'], true)
        && filter_var($url, FILTER_VALIDATE_URL) !== false;
}

$model = isset($_GET['model']) && is_string($_GET['model']) ? trim($_GET['model']) : '';
$width = isset($_GET['w']) ? (int)$_GET['w'] : 136;
$height = isset($_GET['h']) ? (int)$_GET['h'] : 178;
$width = max(60, min(400, $width));
$height = max(80, min(560, $height));

$modelOk = app_frame_model_url_ok($model);
$nonce = base64_encode(random_bytes(16));

// ---- 安全头：本文档专用的放宽版 CSP ----
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: SAMEORIGIN');
header(
    "Content-Security-Policy: default-src 'none';"
    . " script-src 'self' 'nonce-" . $nonce . "' https://cdn.jsdelivr.net 'unsafe-eval';"
    . " style-src 'self' 'unsafe-inline';"
    // 模型可以放在任意 http(s) 直链（含自建 CDN），所以 connect/img 放开到 https:；
    // 本文件不含任何用户可控内容（只有 canvas 与固定渲染代码），且 frame-ancestors 'self'
    // 只允许本站嵌入，因此放宽这两项的风险可控。http: 保留只是与后台校验口径一致，
    // HTTPS 站点下浏览器仍会按混合内容拦截它。
    . " img-src 'self' data: https: http:;"
    . " connect-src 'self' https: http:;"
    . " object-src 'none'; base-uri 'none'; frame-ancestors 'self'",
    true
);
// 模型切换走整页刷新，画布文档本身可短缓存；但含随机 nonce，必须私有不缓存
header('Cache-Control: private, no-store, max-age=0');
header('Content-Type: text/html; charset=UTF-8');
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="color-scheme" content="only light">
<meta name="robots" content="noindex, nofollow">
<title>Live2D</title>
<style>
    html { color-scheme: only light; }
    html, body { margin: 0; padding: 0; width: 100%; height: 100%; background: transparent; overflow: hidden; }
    canvas { display: block; width: 100% !important; height: 100% !important; cursor: pointer; }
    #lm-frame-error { display: none; }
</style>
</head>
<body>
<script nonce="<?php echo $nonce; ?>">
window.LIVE2D_FRAME_CONFIG = <?php echo json_encode([
    'model' => $modelOk ? $model : '',
    'width' => $width,
    'height' => $height,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script defer src="https://cdn.jsdelivr.net/npm/pixi.js@6.5.10/dist/browser/pixi.min.js"
        crossorigin="anonymous" referrerpolicy="no-referrer"
        integrity="sha384-98eYPI3XO3wKMBW5IUYk3WpffOsMLc+0WSK+ZMutD8S5R6e4E7hKIqFKcdHBLOMB"></script>
<script defer src="/assets/js/live2d-frame.js?v=<?php echo rawurlencode(substr((string)(@hash_file('sha256', __DIR__ . '/assets/js/live2d-frame.js') ?: @filemtime(__DIR__ . '/assets/js/live2d-frame.js')), 0, 16)); ?>"></script>
</body>
</html>
