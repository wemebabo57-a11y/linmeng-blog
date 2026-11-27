<?php
/**
 * SSE / 同源校验共用助手
 * api/ai-summary.php 与 api/live2d-chat.php 原先各存一份
 * isSameOrigin/startSse/sseEmit，这里收敛为唯一实现。
 * 各 API 保留同名薄包装以兼容旧调用。
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}

class SseHelper {
    /**
     * 本站规范 origin（scheme://host[:port]，默认端口省略）。
     * 优先使用配置中的规范站点地址（config.php 的 SITE_URL 常量）。
     * 注意：不要用 getSetting('site_url')——设置表里根本没有这个键，
     * 之前这里永远取空并回退到 HTTP_HOST，等于同源基准可被 Host 头左右。
     * 未配置 SITE_URL 时兜底用请求 Host 推导；生产环境 Nginx 已 pin server_name，
     * 其他部署方式请确保 vhost 做了同样限制。
     *
     * @return string|null 归一化后的 origin，无法解析时返回 null
     */
    public static function siteOrigin() {
        $siteUrl = (defined('SITE_URL') && SITE_URL !== '') ? rtrim((string)SITE_URL, '/') : '';
        if ($siteUrl === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $siteUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        }
        return self::normalizeOrigin($siteUrl);
    }

    /**
     * 判断任意 URL 是否与本站在 scheme、host、port 三方面完全一致。
     * 只比 host 会把 http://本站、https://本站:任意端口 都当成同源（协议降级/跨端口放行），
     * 因此这里必须比较完整 origin。
     */
    public static function matchesSiteOrigin($url) {
        $candidate = self::normalizeOrigin($url);
        if ($candidate === null) {
            return false;
        }
        $expected = self::siteOrigin();
        return $expected !== null && $candidate === $expected;
    }

    /** 归一化为 scheme://host[:port]；非 http(s)、缺 host 或端口非法返回 null。 */
    private static function normalizeOrigin($url) {
        if (!is_string($url) || trim($url) === '') {
            return null;
        }
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port <= 0 || $port > 65535) {
            return null;
        }
        $defaultPort = ($scheme === 'https') ? 443 : 80;
        return $scheme . '://' . strtolower($parts['host']) . ($port === $defaultPort ? '' : ':' . $port);
    }

    public static function isSameOrigin() {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '') {
            return self::matchesSiteOrigin($origin);
        }
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        if ($referer !== '') {
            return self::matchesSiteOrigin($referer);
        }
        return false;
    }

    public static function startStream() {
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('X-Content-Type-Options: nosniff');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        @ini_set('output_buffering', 'off');
        @ini_set('zlib.output_compression', '0');
        flush();
    }

    public static function emit(array $data) {
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }

    public static function jsonError($message) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }
}
