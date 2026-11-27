<?php
/**
 * 服务探测接口
 * - 直接访问（POST id=N + CSRF）：返回单次探测结果 JSON，供后台测试按钮调用
 * - 作为库被 require：仅提供 probeService() 函数，不输出
 */
if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

// 内网探测开关：默认关闭（默认拒绝私网/保留段，防 SSRF 放大）。
// 确需监控内网服务时，在 config.php 中 define('ALLOW_PRIVATE_PROBE', true) 再放行。
if (!defined('ALLOW_PRIVATE_PROBE')) {
    define('ALLOW_PRIVATE_PROBE', false);
}

/**
 * 判断 IP 是否属于私有/保留段（默认拒绝，防 SSRF）。
 * 与 music-proxy.php 的 isPrivateIp 同策略：合法公网返回 false，其余返回 true。
 */
function isPrivateProbeIp($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return true;
    }
    if ($ip === '::1') {
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $packed = @inet_pton($ip);
        if ($packed !== false && isset($packed[0]) && ((ord($packed[0]) & 0xFE) === 0xFC)) {
            return true; // fc00::/7 ULA
        }
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true;
    }
    return false;
}

/**
 * 探测单个服务
 * @param array $service 服务行（含 name/host/type/port/path）
 * @return array ['online' => bool, 'latency' => int(ms), 'message' => string]
 */
function probeService(array $service) {
    $host = trim($service['host']);
    $port = (int)$service['port'];
    $type = $service['type'];
    // path 入库时已做严格校验（admin/services.php）；此处再做纵深兜底：
    // 兼容历史数据里被 xssClean 过的 &amp;（解码一次），非法 path 直接拒绝探测。
    $path = html_entity_decode(!empty($service['path']) ? (string)$service['path'] : '/', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match('#^/[^\s<>"\'\\\\]*$#', $path) || strpos($path, "\n") !== false || strpos($path, "\r") !== false) {
        return ['online' => false, 'latency' => 0, 'message' => '探测路径不合法'];
    }

    // 校验 host 合法性，防止拼接到 URL/curl 导致异常
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN) && !filter_var($host, FILTER_VALIDATE_IP)) {
        return ['online' => false, 'latency' => 0, 'message' => '主机地址不合法'];
    }
    if ($port < 1 || $port > 65535) {
        return ['online' => false, 'latency' => 0, 'message' => '端口不合法'];
    }

    // SSRF 防护：默认拒绝私网/保留段（复用 music-proxy 的 isPrivateIp 策略）。
    // 仅当 config.php 中 define('ALLOW_PRIVATE_PROBE', true) 时才放行内网，
    // 此时仍拒绝回环/链路本地（含云元数据 169.254.169.254）。
    $isLoopbackOrLinkLocal = function (string $ip): bool {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        // 127.0.0.0/8 回环
        if (strpos($ip, '127.') === 0) {
            return true;
        }
        // 169.254.0.0/16 链路本地（含云元数据 169.254.169.254）
        if (strpos($ip, '169.254.') === 0) {
            return true;
        }
        // ::1 IPv6 回环
        if ($ip === '::1') {
            return true;
        }
        return false;
    };

    // 同时解析 A/AAAA：gethostbynamel() 只返回 IPv4，只有 AAAA 记录的域名
    // 会绕过下面的私网校验。校验后还用 CURLOPT_RESOLVE 固定解析结果，防 DNS 重绑定。
    $resolvedAddresses = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $resolvedAddresses = [$host];
    } else {
        $resolvedAddresses = @gethostbynamel($host) ?: [];
        $aaaaRecords = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($aaaaRecords as $record) {
            if (!empty($record['ipv6'])) {
                $resolvedAddresses[] = $record['ipv6'];
            }
        }
        $resolvedAddresses = array_values(array_unique(array_filter($resolvedAddresses, 'is_string')));
        if (empty($resolvedAddresses)) {
            return ['online' => false, 'latency' => 0, 'message' => 'DNS 解析失败，无法确认目标地址'];
        }
    }

    if (!ALLOW_PRIVATE_PROBE) {
        foreach ($resolvedAddresses as $resolvedIp) {
            if (isPrivateProbeIp($resolvedIp)) {
                return ['online' => false, 'latency' => 0, 'message' => '禁止探测私有/保留地址'];
            }
        }
    } else {
        foreach ($resolvedAddresses as $resolvedIp) {
            if ($isLoopbackOrLinkLocal($resolvedIp)) {
                return ['online' => false, 'latency' => 0, 'message' => '禁止探测回环或链路本地地址'];
            }
        }
    }

    $resolvePin = [];
    if (!filter_var($host, FILTER_VALIDATE_IP) && !empty($resolvedAddresses)) {
        $pin = $resolvedAddresses[0];
        $resolvePin = [$host . ':' . $port . ':' . (strpos($pin, ':') !== false ? '[' . $pin . ']' : $pin)];
    }

    $start = microtime(true);

    if ($type === 'http' && function_exists('curl_init')) {
        $scheme = ($port === 443 || $port === 8443) ? 'https://' : 'http://';
        $urlHost = strpos($host, ':') !== false ? '[' . $host . ']' : $host;
        $url = $scheme . $urlHost . ':' . $port . $path;

        // 第一轮：HEAD 请求 + 严格 SSL
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_NOBODY         => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'LM-ServiceMonitor/1.0',
        ]);
        if ($resolvePin) {
            curl_setopt($ch, CURLOPT_RESOLVE, $resolvePin);
        }
        $result   = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        $latency = (int)round((microtime(true) - $start) * 1000);

        // HEAD 成功
        if ($result !== false && $httpCode > 0) {
            return ['online' => true, 'latency' => $latency, 'message' => 'HTTP ' . $httpCode];
        }

        // 第二轮：GET 请求回退（部分服务器不支持 HEAD）
        $start2 = microtime(true);
        $ch2 = curl_init($url);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_NOBODY         => false,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT      => 'LM-ServiceMonitor/1.0',
        ]);
        if ($resolvePin) {
            curl_setopt($ch2, CURLOPT_RESOLVE, $resolvePin);
        }
        $result2   = curl_exec($ch2);
        $httpCode2 = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        $error2    = curl_error($ch2);
        curl_close($ch2);

        $latency2 = (int)round((microtime(true) - $start2) * 1000);

        if ($result2 !== false && $httpCode2 > 0) {
            return ['online' => true, 'latency' => $latency2, 'message' => 'HTTP ' . $httpCode2];
        }

        // 注：曾有第三轮“放宽 SSL 验证（VERIFYPEER=false）”回退，已删除。
        // 原因：跳过证书校验会放行 MITM，对监控探针无必要；前两轮均保留严格校验。
        // 如需排查 CA 过期问题，手动在本地复现时临时放宽，禁止在生产代码中默认开启。
        $lastError = $error2 ?: $error ?: '连接失败';
        return ['online' => false, 'latency' => $latency2, 'message' => $lastError];
    }

    // TCP 探测（type=tcp，或 http 但无 curl 时降级为端口连通性检测）
    $fp = @fsockopen($host, $port, $errno, $errstr, 4);
    $latency = (int)round((microtime(true) - $start) * 1000);

    if ($fp) {
        fclose($fp);
        return ['online' => true, 'latency' => $latency, 'message' => $type === 'tcp' ? '端口连通' : '连接成功'];
    }
    return ['online' => false, 'latency' => $latency, 'message' => $errstr ?: '端口不通'];
}

/**
 * 写入一条探测日志
 */
function logServiceProbe($serviceId, array $probe) {
    try {
        db()->insert('app_service_log', [
            'service_id' => (int)$serviceId,
            'status'     => $probe['online'] ? 1 : 0,
            'latency_ms' => $probe['latency'],
            'message'    => mb_substr($probe['message'], 0, 250),
        ]);
    } catch (Throwable $e) {
        // 日志写入失败不影响主流程
    }
}

/**
 * 批量探测所有启用的服务，并更新最后探测时间
 * 供 cron 脚本 / 状态页懒触发 / 后台手动触发共用
 * @return array 每项 ['name','online','latency','message']
 */
function probeAllServices() {
    $services = db()->fetchAll("SELECT * FROM app_service WHERE enabled = 1 ORDER BY sort_order ASC, id ASC");
    $results = [];
    foreach ($services as $svc) {
        $probe = probeService($svc);
        logServiceProbe($svc['id'], $probe);
        $results[] = [
            'name'    => $svc['name'],
            'online'  => $probe['online'],
            'latency' => $probe['latency'],
            'message' => $probe['message'],
        ];
    }
    setSetting('service_last_probe_at', date('Y-m-d H:i:s'));
    return $results;
}

// ===== 直接访问时作为 AJAX 接口（仅 POST + CSRF + 每管理员限流） =====
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');

    // 仅管理员可调用测试接口
    session_start();
    app_check_session_timeout();
    if (!isAdmin()) {
        Security::jsonResponse(['success' => false, 'message' => '无权访问'], 403);
    }

    // 仅允许 POST：避免 GET 被 <img>/链接预取误触发，造成探测放大
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        Security::jsonResponse(['success' => false, 'message' => '仅允许 POST 请求'], 405);
    }

    // CSRF 校验（兼容表单字段与 X-CSRF-TOKEN 请求头）
    $csrfToken = $_POST[CSRF_TOKEN_NAME] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!Security::validateToken($csrfToken)) {
        Security::jsonResponse(['success' => false, 'message' => 'CSRF 验证失败'], 403);
    }

    // 每管理员限流：10 次/分钟，防后台会话被盗用后刷探测放大
    if (!Security::checkRateLimit($_SESSION['user_id'] ?? 0, 'probe', 10, 60)) {
        Security::jsonResponse(['success' => false, 'message' => '探测过于频繁，请稍后再试'], 429);
    }

    // 探测最长 12 秒，释放会话锁避免阻塞同一管理员其它请求。
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if ($id <= 0) {
        Security::jsonResponse(['success' => false, 'message' => '参数错误']);
    }

    try {
        $service = db()->fetchOne("SELECT * FROM app_service WHERE id = ?", [$id]);
        if (!$service) {
            Security::jsonResponse(['success' => false, 'message' => '服务不存在']);
        }

        $probe = probeService($service);
        logServiceProbe($service['id'], $probe);

        Security::jsonResponse([
            'success' => true,
            'online'  => $probe['online'],
            'latency' => $probe['latency'],
            'message' => $probe['message'],
            'name'    => $service['name'],
        ]);
    } catch (Throwable $e) {
        Security::jsonResponse(['success' => false, 'message' => '探测失败']);
    }
}
