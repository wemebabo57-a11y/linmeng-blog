<?php
/**
 * 音乐代理接口 - 解决跨域和 Referer 限制问题
 * 使用方式: /music-proxy.php?url=编码后的音频URL
 *
 * 安全策略：
 * - 域名白名单（防 SSRF，仅允许已知音乐源）
 * - IP 黑名单（防 SSRF，拒绝私有/保留地址段）
 * - 启用 SSL 证书校验（防中间人）
 * - CORS 仅放行本站 Origin（防滥用）
 * - 仅放行音频/视频内容类型；application/octet-stream 需经魔数字节嗅探确认
 * - IP 限流 + 响应体积上限（防公开代理被刷带宽）
 */

// 防止直接访问
if (!defined('APP_ROOT')) {
    define('APP_ROOT', __DIR__);
}

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/SseHelper.php';

if (!Security::checkRateLimit(Security::getClientIp(), 'music_proxy', 20, 60)) {
    http_response_code(429);
    header('Retry-After: 60');
    die('Too many requests');
}

// HTTP 方法收敛：仅 GET / HEAD / OPTIONS；其余 405（不进代理逻辑）
// 注：CORS 只回显本站 Origin，且从不发送 Access-Control-Allow-Credentials，
// 因此不存在 ACAO:* + Credentials:true 组合；预检仅放行 Range 一个头。
$proxyMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($proxyMethod !== 'GET' && $proxyMethod !== 'HEAD' && $proxyMethod !== 'OPTIONS') {
    header('Allow: GET, HEAD, OPTIONS');
    http_response_code(405);
    die('Method Not Allowed');
}

/**
 * 判断 IP 是否属于私有/保留地址段（防 SSRF）
 * - 合法公网 IP → 返回 false（允许）
 * - 合法但私有/保留 → 返回 true（拒绝）
 * - 非法 IP → 返回 true（保守拒绝）
 * 另显式拒绝 IPv6 回环 ::1 与 ULA 地址段 fc00::/7
 */
function isPrivateIp($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return true; // 非法 IP 视为私有，拒绝
    }
    // 显式拒绝 IPv6 回环 ::1
    if ($ip === '::1') {
        return true;
    }
    // IPv6 唯一本地地址 fc00::/7（首字节以 fc/fd 开头）
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $packed = @inet_pton($ip);
        if ($packed !== false && isset($packed[0])) {
            $firstByte = ord($packed[0]);
            if (($firstByte & 0xFE) === 0xFC) {
                return true;
            }
        }
    }
    // 公网校验：通过即公网，未通过即私有/保留
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true;
    }
    return false;
}

/**
 * 通过魔数字节嗅探音频格式
 * 用于 application/octet-stream 响应体的二次确认
 * @param string $data 响应体
 * @return string|null 检测到的 MIME 类型，未匹配返回 null
 */
function sniffAudioMagic($data)
{
    $len = strlen($data);
    // ID3 标签（MP3 带 ID3v2 头）
    if ($len >= 3 && strncmp($data, 'ID3', 3) === 0) {
        return 'audio/mpeg';
    }
    // MPEG 帧同步字节 0xFF 0xFB / 0xF3 / 0xF2
    if ($len >= 2) {
        $first = ord($data[0]);
        $second = ord($data[1]);
        if ($first === 0xFF && in_array($second, [0xFB, 0xF3, 0xF2], true)) {
            return 'audio/mpeg';
        }
    }
    // M4A：ftyp box，offset 4 处为 "ftypM4A"
    if ($len >= 12 && substr($data, 4, 7) === 'ftypM4A') {
        return 'audio/mp4';
    }
    // FLAC
    if ($len >= 4 && strncmp($data, 'fLaC', 4) === 0) {
        return 'audio/flac';
    }
    // RIFF + WAVE
    if ($len >= 12 && strncmp($data, 'RIFF', 4) === 0 && substr($data, 8, 4) === 'WAVE') {
        return 'audio/wav';
    }
    // OggS
    if ($len >= 4 && strncmp($data, 'OggS', 4) === 0) {
        return 'audio/ogg';
    }
    // WebM / Matroska
    if ($len >= 4
        && ord($data[0]) === 0x1A && ord($data[1]) === 0x45
        && ord($data[2]) === 0xDF && ord($data[3]) === 0xA3) {
        return 'audio/webm';
    }
    return null;
}

// 获取音频 URL
// 注意：$_GET 已自动对参数值做一次 URL 解码，无需再 urldecode（否则会双重解码破坏 URL 中的 + 与 % 字符）
$audioUrl = isset($_GET['url']) ? $_GET['url'] : '';

if (empty($audioUrl)) {
    http_response_code(400);
    die('Missing url parameter');
}

// 验证 URL 格式
if (!filter_var($audioUrl, FILTER_VALIDATE_URL) || !in_array(parse_url($audioUrl, PHP_URL_SCHEME), ['http', 'https'])) {
    http_response_code(400);
    die('Invalid URL');
}

// SSRF 防护：仅允许已知音乐源域名白名单
$host = strtolower(parse_url($audioUrl, PHP_URL_HOST));
$allowedHosts = [
    // 网易云
    'music.163.com',
    'm10.music.126.net',
    'm7.music.126.net',
    'm8.music.126.net',
    'music.126.net',
    // 网易云第三方 API 聚合
    'api.uomg.com',
    'api.injahow.cn',
    // QQ 音乐（腾讯）常见音频 CDN
    'isure.wsweb.tc.qq.com',
    'dl.stream.qqmusic.qq.com',
    'dl.stream.qqmusic.tc.qq.com',
    'streamoc.music.tc.qq.com',
    'streamoc.music.qq.com',
    'y.qq.com',
    'dl.y.qq.com',
    // 酷狗
    'm.kugou.com',
    'trackercdn.kugou.com',
    'fsandroid.kugou.com',
    'mobi.kugou.com',
    'webfs.hw.kugou.com',
    'fs.kugou.com',
    'mobiles.kugou.com',
    // 虾米
    'xiami.com',
    'www.xiami.com',
    // 酷我
    'kuwo.cn',
    'www.kuwo.cn',
    'antiserver.kuwo.cn',
    // Bilibili 音频
    'audio-qn.jdcdn.com',
];

// 允许已知音频 CDN 的子域名后缀兜底（循环匹配，避免硬编码）
$allowedSuffixes = [
    '.music.126.net',  // 网易云
    '.qqmusic.qq.com', // QQ 音乐
    '.tc.qq.com',      // 腾讯 CDN
    '.kugou.com',      // 酷狗
    '.kuwo.cn',        // 酷我
    '.xiami.com',      // 虾米
];
$hostAllowed = in_array($host, $allowedHosts, true);
if (!$hostAllowed) {
    foreach ($allowedSuffixes as $suffix) {
        if (substr($host, -strlen($suffix)) === $suffix) {
            $hostAllowed = true;
            break;
        }
    }
}

if (!$hostAllowed) {
    http_response_code(403);
    die('Domain not allowed');
}

// SSRF 防护：解析目标域名 IP，拒绝私有/保留地址段
// 注意：gethostbynamel 仅解析 IPv4 A 记录（足以阻断常见内网回流）
// DNS 解析失败时不硬拒，仍依赖上方域名白名单保护，避免误伤合法域名
$resolvedIps = @gethostbynamel($host);
if (is_array($resolvedIps)) {
    foreach ($resolvedIps as $resolvedIp) {
        if (isPrivateIp($resolvedIp)) {
            // 对外统一回显，不区分域名/内网IP（防存活探测）；内部日志保留区分
            error_log('[music-proxy] blocked internal IPv4 host=' . $host . ' ip=' . $resolvedIp);
            http_response_code(403);
            die('Domain not allowed');
        }
    }
}
// IPv6 补充：AAAA 记录指向 ::1/fc00::/7/fe80::/10/:: 等同样拒绝（防 IPv6 绕过）
if (function_exists('dns_get_record')) {
    $aaaa = @dns_get_record($host, DNS_AAAA);
    if (is_array($aaaa)) {
        foreach ($aaaa as $rec) {
            $ip6 = $rec['ipv6'] ?? '';
            if ($ip6 !== '' && isPrivateIp($ip6)) {
                error_log('[music-proxy] blocked internal IPv6 host=' . $host . ' ip=' . $ip6);
                http_response_code(403);
                die('Domain not allowed');
            }
            // 显式拒绝链路本地/组播/未指定（isPrivateIp 已覆盖大部分，此处兜底）
            if ($ip6 !== '' && preg_match('/^(fe80|ff00|::)/i', $ip6)) {
                error_log('[music-proxy] blocked link-local/multicast IPv6 host=' . $host . ' ip=' . $ip6);
                http_response_code(403);
                die('Domain not allowed');
            }
        }
    }
}

// SSRF 加固：校验用的解析结果必须和真正建连的地址一致，否则存在 DNS 重绑定窗口
// （校验时解析到公网 IP，cURL 再次解析时换成内网 IP）。
// 只固定 IPv4：域名仅有 AAAA 记录时不固定，避免在无 IPv6 出口的机器上直接失败。
$pinPort = (int)(parse_url($audioUrl, PHP_URL_PORT) ?: (parse_url($audioUrl, PHP_URL_SCHEME) === 'https' ? 443 : 80));
$resolvePin = [];
if (is_array($resolvedIps)) {
    foreach ($resolvedIps as $resolvedIp) {
        if (!isPrivateIp($resolvedIp)) {
            $resolvePin[] = $host . ':' . $pinPort . ':' . $resolvedIp;
            break;
        }
    }
}

// 设置请求头
// 安全策略：禁用自动跟随重定向。白名单内的第三方 API（如 api.uomg.com / api.injahow.cn）
// 可能返回 302 跳转到任意 URL（含内网/metadata 端点），跟随会形成 SSRF。
// 改由客户端按需处理 Location 头。
// 放大防护：先 HEAD 取 Content-Length 预拒（超 8MB 直接 403），GET 时分块读到
// 8MB+1 即断开，避免先下载完整响应再限流（内存/带宽放大）。
define('MUSIC_PROXY_MAX_BYTES', 8 * 1024 * 1024);
$proxyUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
$proxyReqHeaders = [
    "Accept: audio/webm,audio/ogg,audio/wav,audio/*;q=0.9,application/ogg;q=0.7,video/*;q=0.6,*/*;q=0.5",
    "Accept-Language: zh-CN,zh;q=0.9,en;q=0.8",
    "Referer: https://music.163.com/",
    "Origin: https://music.163.com",
];

/** cURL HEAD 预检：返回 Content-Length（未知返回 null）。 */
function musicProxyHeadLength($url, array $reqHeaders, $ua, array $resolvePin = []) {
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_NOBODY         => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS      => 0,
        CURLOPT_USERAGENT      => $ua,
        CURLOPT_HTTPHEADER     => $reqHeaders,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($resolvePin) {
        curl_setopt($ch, CURLOPT_RESOLVE, $resolvePin);
    }
    @curl_exec($ch);
    $len = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
    curl_close($ch);
    if (is_numeric($len) && $len >= 0) {
        return (int)$len;
    }
    return null;
}

$headLen = musicProxyHeadLength($audioUrl, $proxyReqHeaders, $proxyUa, $resolvePin);
if ($headLen !== null && $headLen > MUSIC_PROXY_MAX_BYTES) {
    http_response_code(403);
    die('Audio too large');
}

// 透传 Range（音频 seek 不再重下全文件，并发/弱网更稳）
$clientRange = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
if ($clientRange !== '' && preg_match('/^bytes=\d*-\d*(,\d*-\d*)*$/', $clientRange)) {
    $proxyReqHeaders[] = 'Range: ' . $clientRange;
}

if (!function_exists('curl_init')) {
    http_response_code(502);
    die('Failed to fetch audio');
}

// CORS 预计算（头在首包前发送；仅回显本站同源 Origin，无 Credentials 头）
// 与 SSE 接口共用 SseHelper 的 origin 归一化：scheme + host + port 三者全等才算同源，
// 否则 http://本站 或 https://本站:其他端口 都会拿到 ACAO。
$origin = isset($_SERVER['HTTP_ORIGIN']) ? (string)$_SERVER['HTTP_ORIGIN'] : '';
$allowOrigin = ($origin !== '' && SseHelper::matchesSiteOrigin($origin))
    ? (string)SseHelper::siteOrigin()
    : '';

// OPTIONS 预检收敛：仅本站 Origin 回 ACAO，且只放行 GET + Range；不带 Credentials
if ($proxyMethod === 'OPTIONS') {
    header('Vary: Origin');
    if ($allowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $allowOrigin);
        header('Access-Control-Allow-Methods: GET, OPTIONS');
        header('Access-Control-Allow-Headers: Range');
        header('Access-Control-Max-Age: 600');
    }
    http_response_code(204);
    exit;
}

// 流式代理：头回调只记元数据，体回调首包校验通过后即 echo/flush，
// PHP 常驻内存仅一块 chunk（不再 8MB 全缓冲 + 每包 strlen 全串，O(n²)）。
$upstreamStatus = 200;
$upstreamCt = 'audio/mpeg';
$upstreamLen = null;
$upstreamRange = null;
$headersDone = false;
$streamedBytes = 0;
$streamAborted = false;
$firstChunkBuf = '';
$contentTypeChecked = false;

$sendProxyHeaders = function () use (
    &$headersDone, &$upstreamCt, &$upstreamLen, &$upstreamRange, &$upstreamStatus,
    $clientRange, $allowOrigin
) {
    if ($headersDone) {
        return;
    }
    $headersDone = true;
    // 上游 206 透传状态码与 Content-Range，客户端可 seek
    if ($upstreamStatus === 206 && $upstreamRange !== null) {
        http_response_code(206);
        header('Content-Range: ' . $upstreamRange);
    }
    header('Content-Type: ' . $upstreamCt);
    if ($upstreamLen !== null && $clientRange === '') {
        header('Content-Length: ' . $upstreamLen);
    }
    header('Accept-Ranges: bytes');
    if ($allowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $allowOrigin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET');
        header('Access-Control-Allow-Headers: Range');
    }
    header('Cache-Control: public, max-age=3600');
    header('X-Proxy-By: LinMeng-Blog-MusicProxy/1.1-stream');
    header('X-Content-Type-Options: nosniff');
};

$ch = curl_init($audioUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_HEADER         => false,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_MAXREDIRS      => 0,
    CURLOPT_USERAGENT      => $proxyUa,
    CURLOPT_HTTPHEADER     => $proxyReqHeaders,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);
if ($resolvePin) {
    curl_setopt($ch, CURLOPT_RESOLVE, $resolvePin);
}
curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $headerLine) use (&$upstreamStatus, &$upstreamCt, &$upstreamLen, &$upstreamRange) {
    $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (is_numeric($code) && (int)$code >= 100 && (int)$code < 600) {
        $upstreamStatus = (int)$code;
    }
    if (stripos($headerLine, 'Content-Type:') === 0) {
        $upstreamCt = trim(substr($headerLine, 13));
    } elseif (stripos($headerLine, 'Content-Length:') === 0) {
        $v = (int)trim(substr($headerLine, 15));
        $upstreamLen = $v >= 0 ? $v : null;
    } elseif (stripos($headerLine, 'Content-Range:') === 0) {
        $upstreamRange = trim(substr($headerLine, 15));
    }
    return strlen($headerLine);
});
curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curl, $chunk) use (
    &$streamedBytes, &$streamAborted, &$firstChunkBuf, &$contentTypeChecked,
    &$upstreamCt, $sendProxyHeaders
) {
    $chunkLen = strlen($chunk);
    if ($streamedBytes + $chunkLen > MUSIC_PROXY_MAX_BYTES + 1) {
        $streamAborted = true;
        return 0; // 中断传输，上层统一 413
    }
    // 首包做内容类型门禁（含 octet-stream 魔数嗅探），通过后才发头+流
    if (!$contentTypeChecked) {
        $firstChunkBuf .= $chunk;
        // 集满 12 字节再判定（覆盖 ID3/RIFF/OggS/ftyp/WebM 魔数所需长度）
        if (strlen($firstChunkBuf) < 12) {
            return $chunkLen;
        }
        $contentTypeChecked = true;
        $ctLower = strtolower($upstreamCt);
        $ok = false;
        foreach (['audio/', 'video/', 'application/ogg'] as $prefix) {
            if (strpos($ctLower, $prefix) === 0) { $ok = true; break; }
        }
        if (!$ok && $ctLower === 'application/octet-stream') {
            $detected = sniffAudioMagic($firstChunkBuf);
            if ($detected !== null) {
                $upstreamCt = $detected;
                $ok = true;
            }
        }
        // 非首包的 octet-stream 小文件（<12字节）同样在此判定；空体由后置 502 覆盖
        if (!$ok) {
            $streamAborted = true;
            return 0;
        }
        $sendProxyHeaders();
        $streamedBytes += strlen($firstChunkBuf);
        echo $firstChunkBuf;
        if (function_exists('fastcgi_finish_request')) {
            // 长音频仍保持连接流式，不提前结束
        } else {
            @flush();
        }
        $firstChunkBuf = '';
        return $chunkLen;
    }
    $streamedBytes += $chunkLen;
    echo $chunk;
    @flush();
    return $chunkLen;
});
$execOk = @curl_exec($ch);
$curlErr = curl_errno($ch);
curl_close($ch);

// 小文件（<12字节）从未触发首包判定：在此补判一次
if (!$contentTypeChecked && !$streamAborted && $firstChunkBuf !== '') {
    $ctLower = strtolower($upstreamCt);
    $ok = false;
    foreach (['audio/', 'video/', 'application/ogg'] as $prefix) {
        if (strpos($ctLower, $prefix) === 0) { $ok = true; break; }
    }
    if (!$ok && $ctLower === 'application/octet-stream') {
        $detected = sniffAudioMagic($firstChunkBuf);
        if ($detected !== null) { $upstreamCt = $detected; $ok = true; }
    }
    if (!$ok) {
        http_response_code(415);
        die('Unsupported media type');
    }
    $sendProxyHeaders();
    $streamedBytes += strlen($firstChunkBuf);
    echo $firstChunkBuf;
    $firstChunkBuf = '';
    $contentTypeChecked = true;
}

if ($streamAborted || $streamedBytes > MUSIC_PROXY_MAX_BYTES) {
    // 头未发出时可正常发 413/415；已开流则连接中断（客户端表现为截断），同样达到限流目的
    if (!$headersDone) {
        // 区分类型拒绝与体积拒绝：体积优先 413
        if ($streamedBytes > MUSIC_PROXY_MAX_BYTES || strlen($firstChunkBuf) === 0) {
            http_response_code(413);
            die('Audio too large');
        }
        http_response_code(415);
        die('Unsupported media type');
    }
    exit;
}
if ($streamedBytes === 0 && $firstChunkBuf === '') {
    if (!$headersDone) {
        http_response_code(502);
        die('Failed to fetch audio');
    }
    exit;
}
