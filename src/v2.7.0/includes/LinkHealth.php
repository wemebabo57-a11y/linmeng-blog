<?php
/**
 * 管理员友链测活。检测记录独立保存，绝不修改友链的显示状态。
 */
class LinkHealth
{
    public const NORMAL_INTERVAL = 21600;
    public const FAILURE_INTERVAL = 1800;
    public const RECHECK_INTERVAL = 300;
    public const BATCH_SIZE = 2;
    private const JOIN_SQL = ' FROM app_link l LEFT JOIN app_link_health h ON h.link_id = l.id AND BINARY h.checked_url = BINARY l.url ';
    private static $schemaReady = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaReady) {
            return;
        }
        // 后台每个页面都会读取测活摘要，避免每次请求都执行 DDL。
        if (function_exists('app_schema_fresh') && app_schema_fresh('link_health')) {
            self::$schemaReady = true;
            return;
        }
        db()->query("CREATE TABLE IF NOT EXISTS `app_link_health` (
            `link_id` INT UNSIGNED NOT NULL,
            `checked_url` VARCHAR(500) NOT NULL,
            `state` VARCHAR(16) NOT NULL DEFAULT 'unchecked',
            `http_code` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `message` VARCHAR(255) NOT NULL DEFAULT '',
            `failures` INT UNSIGNED NOT NULL DEFAULT 0,
            `checked_at` DATETIME NULL,
            `last_success_at` DATETIME NULL,
            `next_check_at` DATETIME NULL,
            PRIMARY KEY (`link_id`),
            KEY `idx_next_check` (`next_check_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (function_exists('app_schema_touch')) {
            app_schema_touch('link_health');
        }
        self::$schemaReady = true;
    }

    public static function snapshot(): array
    {
        self::ensureSchema();
        $summary = db()->fetchOne("SELECT COUNT(*) AS total,
            COALESCE(SUM(h.checked_at IS NOT NULL), 0) AS checked,
            COALESCE(SUM(h.state IN ('warning', 'suspect')), 0) AS suspected,
            COALESCE(SUM(h.checked_at IS NULL OR h.state = 'skipped'), 0) AS unverified,
            MAX(h.checked_at) AS last_checked" . self::JOIN_SQL);
        foreach (['total', 'checked', 'suspected', 'unverified'] as $key) {
            $summary[$key] = (int)($summary[$key] ?? 0);
        }
        $suspects = db()->fetchAll('SELECT l.id, l.name, l.url, h.state, h.http_code,
            h.message, h.failures, h.checked_at, h.last_success_at' . self::JOIN_SQL . "
            WHERE h.state IN ('warning', 'suspect')
            ORDER BY h.failures DESC, h.checked_at DESC, l.id DESC");
        foreach ($suspects as &$row) {
            foreach (['id', 'http_code', 'failures'] as $key) {
                $row[$key] = (int)$row[$key];
            }
        }
        unset($row);
        return ['summary' => $summary, 'suspects' => $suspects];
    }

    private static function dueSql(bool $force, int $linkId): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::RECHECK_INTERVAL);
        $sql = ' WHERE (h.link_id IS NULL OR h.checked_at IS NULL OR ';
        $params = [];
        if ($force) {
            $sql .= 'h.checked_at <= ?)';
            $params[] = $cutoff;
        } else {
            $sql .= 'h.next_check_at IS NULL OR h.next_check_at <= ?)';
            $params[] = date('Y-m-d H:i:s');
        }
        if ($linkId > 0) {
            $sql .= ' AND l.id = ?';
            $params[] = $linkId;
        }
        return [$sql, $params];
    }

    public static function runBatch(bool $force = false, int $linkId = 0): array
    {
        self::ensureSchema();
        // MySQL 锁可跨进程/服务器协作；不占用管理员的 PHP 会话锁。
        $lock = 'lm-link-health-' . substr(hash('sha256', APP_ROOT), 0, 32);
        if ((int)db()->fetchColumn('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return ['busy' => true, 'checked' => 0, 'remaining' => true] + self::snapshot();
        }
        try {
            [$where, $params] = self::dueSql($force, $linkId);
            $links = db()->fetchAll('SELECT l.id, l.url' . self::JOIN_SQL . $where .
                " ORDER BY COALESCE(h.checked_at, '1970-01-01 00:00:00') ASC, l.id ASC LIMIT " . self::BATCH_SIZE, $params);
            $checked = 0;
            foreach ($links as $link) {
                self::record($link, self::probe($link['url']));
                $checked++;
            }
            $remaining = (int)db()->fetchColumn('SELECT COUNT(*)' . self::JOIN_SQL . $where, $params) > 0;
            return ['busy' => false, 'checked' => $checked, 'remaining' => $remaining] + self::snapshot();
        } finally {
            db()->fetchColumn('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    public static function record(array $link, array $result): void
    {
        // 检测期间友链可能被编辑或删除，不将旧网址的结果关联到新网址。
        if (!db()->fetchOne('SELECT id FROM app_link WHERE id = ? AND BINARY url = BINARY ?', [(int)$link['id'], $link['url']])) {
            return;
        }
        $previous = db()->fetchOne('SELECT * FROM app_link_health WHERE link_id = ?', [(int)$link['id']]);
        if (!$previous || $previous['checked_url'] !== $link['url']) {
            $previous = [];
        }
        $state = $result['state'];
        $failures = $state === 'failed' ? (int)($previous['failures'] ?? 0) + 1 : 0;
        if ($state === 'failed') {
            $state = $failures >= 2 ? 'suspect' : 'warning';
        }
        $now = date('Y-m-d H:i:s');
        $success = in_array($state, ['online', 'restricted'], true) ? $now : ($previous['last_success_at'] ?? null);
        $next = date('Y-m-d H:i:s', time() + ($failures > 0 ? self::FAILURE_INTERVAL : self::NORMAL_INTERVAL));
        db()->query('INSERT INTO app_link_health
            (link_id, checked_url, state, http_code, message, failures, checked_at, last_success_at, next_check_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE checked_url = VALUES(checked_url), state = VALUES(state),
            http_code = VALUES(http_code), message = VALUES(message), failures = VALUES(failures),
            checked_at = VALUES(checked_at), last_success_at = VALUES(last_success_at), next_check_at = VALUES(next_check_at)',
            [(int)$link['id'], $link['url'], $state, (int)$result['http_code'], mb_substr($result['message'], 0, 255), $failures, $now, $success, $next]);
    }

    private static function inSubnet(string $ip, string $network, int $bits): bool
    {
        $address = @inet_pton($ip);
        $subnet = @inet_pton($network);
        if ($address === false || $subnet === false || strlen($address) !== strlen($subnet)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        return substr($address, 0, $bytes) === substr($subnet, 0, $bytes) &&
            ($remainder === 0 || ((ord($address[$bytes]) ^ ord($subnet[$bytes])) & (255 << (8 - $remainder))) === 0);
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (strpos($ip, ':') !== false) {
            // 只允许全球单播 IPv6，拒绝映射 IPv4、隧道和文档/特殊用途段。
            return self::inSubnet($ip, '2000::', 3) &&
                !self::inSubnet($ip, '2001::', 23) &&
                !self::inSubnet($ip, '2001:db8::', 32) &&
                !self::inSubnet($ip, '2002::', 16) &&
                !self::inSubnet($ip, '3fff::', 20);
        }
        // filter_var 的 NO_RES_RANGE 在不同 PHP 版本覆盖范围不一致（实测 8.2 不拦文档网段），
        // 这里显式补充：保留段 + 文档网段（TEST-NET-1/2/3），避免探测内网/回环之外的"假公网"地址。
        foreach ([['0.0.0.0', 8], ['100.64.0.0', 10], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 3]] as [$network, $bits]) {
            if (self::inSubnet($ip, $network, $bits)) {
                return false;
            }
        }
        return true;
    }

    private static function parseTarget(string $url): ?array
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' ||
            (!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }
        return ['host' => $host, 'port' => $port, 'scheme' => $scheme];
    }

    public static function resolveRedirect(string $base, string $location): ?string
    {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
            return null;
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location)) {
            return self::parseTarget($location) ? $location : null;
        }
        $parts = parse_url($base);
        if (!self::parseTarget($base)) {
            return null;
        }
        if (substr($location, 0, 2) === '//') {
            $url = $parts['scheme'] . ':' . $location;
            return self::parseTarget($url) ? $url : null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $basePath = $parts['path'] ?? '/';
        if ($location[0] === '#') {
            return preg_replace('/#.*$/', '', $base) . $location;
        }
        if ($location[0] === '?') {
            return $origin . $basePath . $location;
        }
        $relative = parse_url($location);
        if ($relative === false) {
            return null;
        }
        $path = $relative['path'] ?? '';
        if ($location[0] !== '/') {
            $path = substr($basePath, 0, strrpos($basePath, '/') + 1) . $path;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = implode('/', $segments);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        if (preg_match('#/(?:\.|\.\.)$#', $relative['path'] ?? '') && substr($path, -1) !== '/') {
            $path .= '/';
        }
        return $origin . $path . (isset($relative['query']) ? '?' . $relative['query'] : '') .
            (isset($relative['fragment']) ? '#' . $relative['fragment'] : '');
    }

    private static function result(string $state, string $message, int $code = 0): array
    {
        return ['state' => $state, 'http_code' => $code, 'message' => $message];
    }

    public static function probe(string $url): array
    {
        if (!function_exists('curl_init')) {
            return self::result('skipped', '服务器未启用 cURL，暂时无法检测');
        }
        // 旧数据的 URL 可能已被 xssClean 转义；仅在请求时还原。
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $deadline = microtime(true) + 8;
        $seen = [];
        for ($hop = 0; $hop < 4; $hop++) {
            $target = self::parseTarget($url);
            if (!$target) {
                return self::result('skipped', '网址格式不支持，未进行检测');
            }
            if (isset($seen[$url])) {
                return self::result('failed', '网站重定向循环');
            }
            $seen[$url] = true;
            $host = $target['host'];
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $addresses = [$host];
            } else {
                $addresses = @gethostbynamel($host) ?: [];
                $v6 = @dns_get_record($host, DNS_AAAA) ?: [];
                foreach ($v6 as $record) {
                    if (!empty($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
            if (!$addresses) {
                return self::result('failed', 'DNS 解析失败，域名可能已失效');
            }
            foreach ($addresses as $address) {
                if (!self::isPublicIp($address)) {
                    return self::result('skipped', '网址指向内网或保留地址，未进行检测');
                }
            }
            $remaining = (int)(($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                return self::result('failed', '连接或响应超时');
            }
            $location = '';
            $bytes = 0;
            $limited = false;
            $curl = curl_init($url);
            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT_MS => min(3000, $remaining),
                CURLOPT_TIMEOUT_MS => min(6000, $remaining),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'LM-FriendLinkHealth/1.0',
                CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8'],
                CURLOPT_HEADERFUNCTION => static function ($ch, $header) use (&$location) {
                    if (stripos($header, 'HTTP/') === 0) {
                        $location = '';
                    } elseif (stripos($header, 'Location:') === 0) {
                        $location = trim(substr($header, 9));
                    }
                    return strlen($header);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$bytes, &$limited) {
                    $bytes += strlen($chunk);
                    if ($bytes > 65536) {
                        $limited = true;
                        return 0;
                    }
                    return strlen($chunk);
                },
            ];
            if (!filter_var($host, FILTER_VALIDATE_IP)) {
                $address = $addresses[0];
                $options[CURLOPT_RESOLVE] = [$host . ':' . $target['port'] . ':' .
                    (strpos($address, ':') !== false ? '[' . $address . ']' : $address)];
            }
            curl_setopt_array($curl, $options);
            $ok = curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $errno = curl_errno($curl);
            curl_close($curl);
            if ($ok === false && !($limited && $errno === CURLE_WRITE_ERROR && $code > 0)) {
                $messages = [
                    CURLE_COULDNT_RESOLVE_HOST => 'DNS 解析失败，域名可能已失效',
                    CURLE_COULDNT_CONNECT => '无法连接网站服务器',
                    CURLE_OPERATION_TIMEDOUT => '连接或响应超时',
                    CURLE_PEER_FAILED_VERIFICATION => 'HTTPS 证书校验失败',
                    CURLE_SSL_CONNECT_ERROR => 'HTTPS 连接失败',
                ];
                return self::result('failed', $messages[$errno] ?? '网站连接异常，请手动确认', $code);
            }
            if (in_array($code, [301, 302, 303, 307, 308], true) && $location !== '') {
                $next = self::resolveRedirect($url, $location);
                if (!$next) {
                    return self::result('failed', '网站返回了无效的重定向地址', $code);
                }
                $url = $next;
                continue;
            }
            if ($code >= 200 && $code < 400) {
                return self::result('online', '网站可访问（HTTP ' . $code . '）', $code);
            }
            if (in_array($code, [401, 403, 407, 429], true)) {
                return self::result('restricted', '网站已响应，但有访问限制（HTTP ' . $code . '）', $code);
            }
            if ($code >= 400) {
                return self::result('failed', '网站返回 HTTP ' . $code . '，请手动确认', $code);
            }
            return self::result('failed', '未收到有效的 HTTP 响应', $code);
        }
        return self::result('failed', '网站重定向次数过多');
    }
}
