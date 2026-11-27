<?php
/**
 * PageCache —— 纯静态内容层的文件级页面缓存
 *
 * 目标：降低 index/archive/tags/about/links 等“只读列表/静态页”的
 * PHP 渲染与数据库负载，让匿名访客的重复请求直接命中磁盘缓存，
 * 命中后仍由源站替换访客令牌，HTML 响应禁止 CDN/代理共享缓存。
 *
 * 缓存策略：
 * - 仅匿名访客（未开启 PHP 会话）的 GET/HEAD 请求；
 * - 仅当 query 参数全部落在各页面声明的白名单内时才缓存，
 *   其余 query（如 search、msg、API 探针参数等）一律跳过，
 *   避免任意参数写入缓存文件造成污染；
 * - 粒度按 REQUEST_URI 键控（含 query），文件存 APP_ROOT/cache/pages/；
 * - TTL 默认 300 秒，可在入口用 define('APP_PAGE_CACHE_TTL', 秒) 覆盖。
 *
 * CSRF meta 处理（template/header.php 会输出 <meta name="csrf-token">）：
 * 缓存写入前将本次渲染得到的令牌值替换为占位符 {{APP_CSRF_TOKEN}}，
 * HIT 时再替换回当前请求的无状态令牌（Security::generateToken()），
 * 保证缓存文件不含任何一次性/会话令牌，HIT/MISS 均不串号。
 *
 * CSP nonce 处理（内联 <script nonce="..."> 同理）：
 * 落盘前替换为占位符 {{APP_CSP_NONCE}}，HIT 时替换回当前请求的 nonce
 * （Security::cspNonce()），保证缓存体与 setSecurityHeaders 发出的
 * CSP 头中的 nonce 始终一致，内联脚本不被误拦。
 */
class PageCache {

    /** 默认缓存时长（秒），可被常量 APP_PAGE_CACHE_TTL 覆盖 */
    const DEFAULT_TTL = 300;

    /** 缓存文件数量上限，超出后由 gc() 删除最旧条目 */
    const MAX_FILES = 5000;

    /** 缓存文件内用于替换 CSRF 令牌的占位符 */
    const CSRF_PLACEHOLDER = '{{APP_CSRF_TOKEN}}';

    /** 缓存文件内用于替换 CSP nonce 的占位符 */
    const NONCE_PLACEHOLDER = '{{APP_CSP_NONCE}}';

    /** 运行期禁用开关：数据读取异常等场景下不再落盘，避免把错误页缓存给访客 */
    protected static $disabled = false;

    /**
     * 运行期禁用页面缓存
     *
     * 已启动的输出缓冲仍会正常输出，但不再写入缓存文件；
     * 同时下发 no-store，避免上游/CDN 继续缓存错误内容。
     */
    public static function disable() {
        self::$disabled = true;
        self::debugHeader('SKIP');
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        }
    }

    /**
     * 在页面入口顶部调用。
     *
     * 命中时直接输出缓存内容（带头 X-Page-Cache: HIT、Age）并 exit；
     * 未命中时启动输出缓冲（X-Page-Cache: MISS），脚本结束时自动落盘；
     * 不满足缓存条件时静默通过（X-Page-Cache: SKIP），页面正常渲染。
     *
     * 安全断言：含 csrfField()/POST 表单的页面永不进入共享缓存。
     * 即使 isCacheable() 通过（如匿名 GET），渲染结果若含 CSRF 隐藏字段或 POST 表单，
     * 也会在落盘前被拦截（仅输出不存储），防止把某用户的令牌发给另一用户导致 403，
     * 也避免 NAT 下 HMAC(day|IP) 复用带来的串号风险。
     * 目前 article.php/guestbook.php 等含表单页已用 app_no_cache_headers() 豁免，
     * 此处为纵深兜底。
     *
     * @param array $allowedQueryKeys 该页面允许缓存的 GET 参数名白名单
     * @param string|null $canonicalUri 归一化后的缓存键（可选）。传入时用它代替原始 REQUEST_URI
     *        生成缓存文件，把 ?page=01 / ?page=999999 / ?id=007 这类等价变体折叠到同一份缓存，
     *        避免任意 URI 变体各生成一个文件（缓存键爆炸）。
     */
    public static function start(array $allowedQueryKeys = [], $canonicalUri = null) {
        if (!empty($GLOBALS['app_database_unavailable']) || !empty($GLOBALS['app_data_degraded'])) {
            self::disable();
            return;
        }
        if (self::$disabled) {
            return;
        }
        if (!self::isCacheable($allowedQueryKeys)) {
            self::debugHeader('SKIP');
            return;
        }

        $release = '<!-- APP_PAGE_CACHE_RELEASE:' . (defined('APP_VERSION') ? (string)APP_VERSION : '') . ' -->' . "\n";
        $uri = ($canonicalUri !== null && $canonicalUri !== '')
            ? (string)$canonicalUri
            : (string)($_SERVER['REQUEST_URI'] ?? '/');
        $file = self::fileFor($uri);
        $ttl  = self::ttl();

        if (is_file($file) && (time() - filemtime($file)) < $ttl) {
            $html = @file_get_contents($file);
            if ($html !== false && strpos($html, $release) === 0) {
                $html = substr($html, strlen($release));
                self::debugHeader('HIT');
                if (!headers_sent()) {
                    header('Age: ' . (time() - filemtime($file)));
                }
                // 同时替换 CSRF 令牌与 CSP nonce 占位符为当前请求的值
                $html = str_replace(self::CSRF_PLACEHOLDER, Security::generateToken(), $html);
                $html = str_replace(self::NONCE_PLACEHOLDER, Security::cspNonce(), $html);
                echo $html;
                exit;
            }
        }

        // MISS：捕获渲染输出，写入缓存后原样输出
        $token = Security::generateToken();
        $nonce = Security::cspNonce();
        self::debugHeader('MISS');
        ob_start(function ($buffer) use ($file, $token, $nonce, $uri, $release) {
            if (!empty($GLOBALS['app_database_unavailable'])) {
                // 业务 catch 连接异常后可能继续渲染，甚至重新设置了 200。
                // 在输出缓冲结束前恢复故障状态，绝不将这类缺数据响应落盘。
                self::disable();
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    http_response_code(503);
                    header('Retry-After: 5');
                }
                return $buffer;
            }
            if (!empty($GLOBALS['app_data_degraded'])) {
                // 查询失败也可能被业务层降级成空列表；只禁止缓存，不改变页面状态。
                self::disable();
                return $buffer;
            }
            $status = http_response_code();
            // 仅缓存成功且非空的完整响应
            if (!self::$disabled && $status >= 200 && $status < 300 && $buffer !== '') {
                // 断言：含 csrfField() 隐藏字段 / POST 表单的响应绝不落盘（仅输出）。
                // 注意：<meta name="csrf-token"> 仅供 JS 读取并由占位符机制替换，不在此拦截；
                // 仅拦截真正的表单字段（<input name="app_csrf_token">）与 POST <form>。
                $hasCsrfField = false;
                if (defined('CSRF_TOKEN_NAME')) {
                    $csrfName = (string)CSRF_TOKEN_NAME;
                    // 匹配 csrfField() 输出的隐藏 input（大小写不敏感，允许属性顺序变化）
                    if (preg_match('/<input\b[^>]*name\s*=\s*["\']?' . preg_quote($csrfName, '/') . '["\']?/i', $buffer)) {
                        $hasCsrfField = true;
                    }
                }
                $hasPostForm = (bool)preg_match('/<form\b[^>]*method\s*=\s*["\']?post/is', $buffer);
                if ($hasCsrfField || $hasPostForm) {
                    return $buffer;
                }
                $cached = $buffer;
                if ($token !== '') {
                    $cached = str_replace($token, self::CSRF_PLACEHOLDER, $cached);
                }
                if ($nonce !== '') {
                    $cached = str_replace($nonce, self::NONCE_PLACEHOLDER, $cached);
                }
                // 发布版本变化后旧 HTML 自动失效，不再引用旧的不可变 CDN URL。
                self::store($file, $release . $cached, $uri);
            }
            return $buffer;
        });
    }

    /**
     * 判断当前请求是否可缓存。
     */
    protected static function isCacheable(array $allowedQueryKeys) {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        // 会话已开启（登录用户、记住我、携带会话 Cookie 的回头访客）：响应私有，不缓存
        if (session_status() === PHP_SESSION_ACTIVE) {
            return false;
        }
        if (!empty($_COOKIE['remember_token'])) {
            return false;
        }
        // query 白名单之外的参数一律不缓存；白名单内的参数值也必须是标量，
        // 避免 ?page[]=1 这类数组参数生成无意义、且数量无上限的缓存键
        foreach ($_GET as $key => $value) {
            if (!in_array($key, $allowedQueryKeys, true) || !is_scalar($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * REQUEST_URI → 缓存文件路径（sha1 键控，自动建目录、放空 index.html 防列目录）。
     */
    protected static function fileFor($uri) {
        $dir = APP_ROOT . '/cache/pages';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir . '/' . sha1((string)$uri) . '.html';
    }

    protected static function ttl() {
        return defined('APP_PAGE_CACHE_TTL') ? max(1, (int)APP_PAGE_CACHE_TTL) : self::DEFAULT_TTL;
    }

    /**
     * 落盘（临时文件 + rename，防并发读到的半文件），并概率性回收过期缓存。
     */
    protected static function store($file, $html, $uri = null) {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $html, LOCK_EX) !== false) {
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
                return;
            }
            // 记录 URI 旁路索引，供 purgePrefix 精准按前缀失效；
            // 回收或失效时与 HTML 一起清理，避免索引长期累积。
            if ($uri !== null && $uri !== '') {
                @file_put_contents($file . '.uri', (string)$uri, LOCK_EX);
            }
            self::gc();
        } else {
            @unlink($tmp);
        }
    }

    /**
     * 概率性回收：删除已过期的缓存文件；若存活条目仍超过上限，再删除最旧的。
     *
     * 缓存键含 query 值，因此每个不同的 URL 都会新增一个文件，而过期条目在读取时
     * 只是被判定为 MISS、不会被删除。缺少回收机制时，匿名访客可以用
     * /?sort=<任意串> 这类请求无上限地写盘，最终耗尽磁盘或 inode。
     */
    protected static function gc() {
        if (mt_rand(1, 100) !== 1) {
            return;
        }
        $dir = APP_ROOT . '/cache/pages';
        if (!is_dir($dir)) {
            return;
        }
        $ttl = self::ttl();
        $now = time();
        $alive = [];
        foreach (glob($dir . '/*.html') ?: [] as $f) {
            if (basename($f) === 'index.html') {
                continue;
            }
            $mtime = @filemtime($f);
            if ($mtime === false) {
                continue;
            }
            if (($now - $mtime) >= $ttl) {
                self::removeEntry($f);
            } else {
                $alive[$f] = $mtime;
            }
        }
        if (count($alive) > self::MAX_FILES) {
            asort($alive);
            $excess = count($alive) - self::MAX_FILES;
            foreach (array_keys($alive) as $f) {
                if ($excess-- <= 0) {
                    break;
                }
                self::removeEntry($f);
            }
        }
        self::purgeOrphanIndexes($dir);
    }

    /** 删除一个缓存及其 URI 索引，也处理只剩索引的条目。 */
    protected static function removeEntry($file) {
        $removed = is_file($file) ? @unlink($file) : false;
        if ($removed || !is_file($file)) {
            @unlink($file . '.uri');
        }
        return $removed;
    }

    /** 清理旧版本回收流程留下的孤立索引。 */
    protected static function purgeOrphanIndexes($dir) {
        foreach (glob($dir . '/*.html.uri') ?: [] as $sidecar) {
            if (!is_file(substr($sidecar, 0, -4))) {
                @unlink($sidecar);
            }
        }
    }

    protected static function debugHeader($state) {
        if (!headers_sent()) {
            header('X-Page-Cache: ' . $state);
        }
    }

    /**
     * 手动失效：清空全部页面缓存（保留 index.html）。
     * 挂接点见 docs/cdn-caching.md（如文章发布/更新、友链/站点设置变更后调用）。
     *
     * 精准失效重载：purgeAll($uris) 传字符串或数组时只清这些 URI（内部走 purgeUri），
     * 传 null（默认）时保持老行为清全部；23 处老调用 purgeAll() 无需改动。
     * 文章改动影响首页分页/归档/标签等多页时，优先用 purgePrefix/purgeUris 缩小范围。
     */
    public static function purgeAll($uris = null) {
        if ($uris !== null) {
            return self::purgeUris(is_array($uris) ? $uris : [$uris]);
        }
        $dir = APP_ROOT . '/cache/pages';
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (glob($dir . '/*.html') ?: [] as $f) {
            if (basename($f) === 'index.html') {
                continue;
            }
            if (self::removeEntry($f)) {
                $count++;
            }
        }
        self::purgeOrphanIndexes($dir);
        return $count;
    }

    /**
     * 失效单个 URL（按其 REQUEST_URI 键值删除，如 purgeUri('/?page=2')）。
     */
    public static function purgeUri($uri) {
        $file = self::fileFor($uri);
        return self::removeEntry($file);
    }

    /**
     * 批量精准失效多个 URL，返回实际删除数。
     */
    public static function purgeUris(array $uris) {
        $count = 0;
        foreach ($uris as $uri) {
            if (self::purgeUri((string)$uri)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * 按 URI 前缀精准失效（如 purgePrefix('/?page=') 只清首页分页）。
     * 依赖 store() 写入的旁路 .uri 索引；无索引的孤儿缓存不误删。
     */
    public static function purgePrefix($prefix) {
        $prefix = (string)$prefix;
        if ($prefix === '') {
            return self::purgeAll();
        }
        $dir = APP_ROOT . '/cache/pages';
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (glob($dir . '/*.html') ?: [] as $f) {
            if (basename($f) === 'index.html') {
                continue;
            }
            $sidecar = $f . '.uri';
            if (!is_file($sidecar)) {
                continue;
            }
            $uri = trim((string)@file_get_contents($sidecar));
            if ($uri !== '' && strpos($uri, $prefix) === 0) {
                if (self::purgeUri($uri)) {
                    $count++;
                }
            }
        }
        return $count;
    }
}
