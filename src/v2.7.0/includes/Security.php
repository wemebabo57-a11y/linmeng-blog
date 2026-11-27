<?php
/**
 * 安全核心类
 * 包含SQL防注入、XSS过滤、CSRF防护、密码加密等
 */

class Security {

    private static $instance = null;
    /** @deprecated 死代码：历史遗留的实例 DB 引用，现统一走 Database::getInstance()，保留防外部调用报错 */
    private $db;

    /** 当前请求的 CSP nonce（首次访问时生成，同一请求内复用） */
    private static $cspNonce = null;

    /** Cloudflare 官方 IPv4 网段（仅在 APP_TRUST_PROXY 开启时用于校验 CF-Connecting-IP 来源） */
    private const CF_IPV4_CIDRS = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    ];

    /** Cloudflare 官方 IPv6 网段（2400:cb00::/32 等常见前缀） */
    private const CF_IPV6_CIDRS = [
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
        '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    
    private function __construct() {}
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * @deprecated 死代码：历史遗留，现统一走 Database::getInstance()，保留空壳防外部调用报错
     */
    public function setDb($db) {
        $this->db = $db;
    }

    /**
     * 获取全局 PDO 实例
     */
    private static function getDb() {
        if (!empty($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
            return $GLOBALS['db'];
        }
        // 优先走公共 db() 入口：连接失败时会统一设置 503/no-store/Retry-After
        // 并标记 app_database_unavailable，避免登录/限流路径绕过降级处理。
        if (function_exists('db')) {
            $database = db();
            if ($database instanceof PDO) {
                return $database;
            }
            if (is_object($database) && method_exists($database, 'getPdo')) {
                return $database->getPdo();
            }
        }
        return Database::getInstance()->getPdo();
    }
    
    /**
     * @deprecated 已废弃：历史遗留的 magic_quotes 兼容逻辑（stripslashes 会吃掉合法反斜杠，
     * 且与 xssClean()/e() 职责重叠）。入库前请用 Security::xssClean()，输出时请用 e()。
     * 为兼容历史调用保留空壳，直接原样返回，不做任何转义/过滤。
     */
    public static function clean($data) {
        return $data;
    }
    
    /**
     * XSS过滤
     */
    public static function xssClean($data) {
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = self::xssClean($value);
            }
            return $data;
        }
        
        $data = (string)$data;
        
        // 移除不可见字符
        $data = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $data);
        
        // 转义HTML实体
        $data = htmlspecialchars($data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        
        return $data;
    }
    
    /**
     * URL 协议白名单校验
     * 仅允许 http://、https://、/、#、mailto:（可选校验邮箱格式）
     */
    public static function sanitizeUrl($url) {
        $url = trim((string)$url);
        if ($url === '' || $url === '#') {
            return '#';
        }
        // 规范化后再做协议白名单：解码实体防 &#106; 等绕过，剥离控制字符防
        // java\tscript: 拆分绕过，反斜杠归一防 javascript\: 解析差异绕过。
        // 注意只剥 \x00-\x1F 与 \x7F：空格(0x20)是 URL 里的合法字符，一并删掉会把
        // "https://a.com/我的 博客" 静默改成另一个地址（应交给浏览器编码为 %20）。
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = (string)preg_replace('/[\x00-\x1F\x7F]+/', '', $url);
        $url = str_replace('\\', '/', $url);
        $url = trim($url);
        if ($url === '' || $url === '#') {
            return '#';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if ($scheme !== null) {
            $scheme = strtolower($scheme);
            if (in_array($scheme, ['http', 'https', 'mailto'], true)) {
                return $url;
            }
            return '#';
        }

        // 无协议：仅允许相对路径（以 / 开头）或纯锚点
        if (strpos($url, '/') === 0 || strpos($url, '#') === 0) {
            return $url;
        }

        // 其它包含冒号的内容视为危险协议
        if (preg_match('#^[^/]*:#', $url)) {
            return '#';
        }

        return $url;
    }

    /**
     * 后台入库前的 URL 协议白名单校验（仅 http/https）。
     * sanitizeUrl() 是渲染时的净化（非法协议返回 '#'），
     * 这里是入库前的“拒收”判断，两者配套使用。
     */
    public static function isHttpUrl($url) {
        $url = trim((string)$url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * 富文本XSS过滤（允许部分HTML标签及安全属性）
     *
     * 采用 DOMDocument 白名单方式：保留指定标签的指定属性，
     * 既防 XSS 又保留作者在后台所做的排版（style / class / align / width 等）。
     * 旧的 strip_tags 实现会无差别删除所有属性，导致排版丢失，故废弃。
     *
     * 仅用于受信任作者（后台管理员）提交的富文本，仍做严格属性过滤。
     */
    public static function xssCleanHtml($html) {
        if ($html === '' || $html === null) {
            return '';
        }

        // 标签白名单 => 允许的属性白名单
        $allowed = [
            'p'          => ['style', 'class', 'align'],
            'span'       => ['style', 'class'],
            'div'        => ['style', 'class', 'align'],
            'br'         => ['style', 'class'],
            'hr'         => ['style', 'class'],
            'strong'     => ['style', 'class'],
            'b'          => ['style', 'class'],
            'em'         => ['style', 'class'],
            'i'          => ['style', 'class'],
            'u'          => ['style', 'class'],
            's'          => ['style', 'class'],
            'del'        => ['style', 'class'],
            'ins'        => ['style', 'class'],
            'mark'       => ['style', 'class'],
            'small'      => ['style', 'class'],
            'sub'        => ['style', 'class'],
            'sup'        => ['style', 'class'],
            'abbr'       => ['style', 'class', 'title'],
            'cite'       => ['style', 'class'],
            'q'          => ['style', 'class', 'cite'],
            'time'       => ['style', 'class', 'datetime'],
            'h1'         => ['style', 'class', 'align', 'id'],
            'h2'         => ['style', 'class', 'align', 'id'],
            'h3'         => ['style', 'class', 'align', 'id'],
            'h4'         => ['style', 'class', 'align', 'id'],
            'h5'         => ['style', 'class', 'align', 'id'],
            'h6'         => ['style', 'class', 'align', 'id'],
            'ul'         => ['style', 'class'],
            'ol'         => ['style', 'class', 'start', 'type', 'reversed'],
            'li'         => ['style', 'class', 'value'],
            'dl'         => ['style', 'class'],
            'dt'         => ['style', 'class'],
            'dd'         => ['style', 'class'],
            'blockquote' => ['style', 'class', 'cite'],
            'pre'        => ['style', 'class'],
            'code'       => ['style', 'class'],
            'kbd'        => ['style', 'class'],
            'samp'       => ['style', 'class'],
            'var'        => ['style', 'class'],
            'a'          => ['href', 'title', 'target', 'rel', 'style', 'class', 'id'],
            'img'        => ['src', 'alt', 'title', 'width', 'height', 'style', 'class', 'loading'],
            'figure'     => ['style', 'class'],
            'figcaption' => ['style', 'class'],
            'table'      => ['style', 'class', 'border', 'cellpadding', 'cellspacing', 'width', 'align', 'summary'],
            'caption'    => ['style', 'class', 'align'],
            'colgroup'   => ['style', 'class', 'span'],
            'col'        => ['style', 'class', 'span', 'width'],
            'thead'      => ['style', 'class', 'align', 'valign'],
            'tbody'      => ['style', 'class', 'align', 'valign'],
            'tfoot'      => ['style', 'class', 'align', 'valign'],
            'tr'         => ['style', 'class', 'align', 'valign'],
            'td'         => ['style', 'class', 'align', 'valign', 'colspan', 'rowspan', 'width', 'height', 'headers'],
            'th'         => ['style', 'class', 'align', 'valign', 'colspan', 'rowspan', 'width', 'height', 'scope', 'headers', 'abbr'],
            'details'    => ['style', 'class', 'open'],
            'summary'    => ['style', 'class'],
            'iframe'     => ['src', 'title', 'width', 'height', 'style', 'class', 'allow', 'allowfullscreen', 'frameborder', 'loading', 'sandbox'],
            'video'      => ['src', 'poster', 'width', 'height', 'style', 'class', 'controls', 'preload', 'muted', 'loop', 'playsinline'],
            'audio'      => ['src', 'style', 'class', 'controls', 'preload', 'muted', 'loop'],
            'source'     => ['src', 'type', 'media'],
        ];

        // 连同内容一起删除的标签（其子节点一并移除）
        $dropWithContent = [
            'script', 'style', 'noscript', 'template', 'head', 'title',
            'meta', 'link', 'base', 'object', 'embed', 'applet', 'param',
            'form', 'input', 'button', 'textarea', 'select', 'option', 'optgroup',
            'fieldset', 'legend', 'label', 'output', 'progress', 'meter',
        ];

        // 回退：环境不支持 DOMDocument 时不能假装还能做 HTML 白名单。
        // strip_tags 会被畸形标签/属性绕过（如 srcdoc、href 中的 javascript:），
        // 这里统一按纯文本输出，宁可丢失富文本格式，也不能留下存储型 XSS。
        if (!class_exists('DOMDocument') || !function_exists('libxml_use_internal_errors')) {
            error_log('xssCleanHtml: DOM 扩展不可用，HTML 已降级为纯文本输出');
            $fallback = htmlspecialchars(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return nl2br($fallback, false);
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        // 包装根 div + xml 声明以确保 UTF-8 正确解析
        $dom->loadHTML(
            '<?xml encoding="UTF-8"?><div id="__app_root__">' . $html . '</div>',
            LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        // 定位包装根（getElementById 在无 DTD 时不可靠，改用 XPath）
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[@id="__app_root__"]');
        $root = $nodes->length > 0 ? $nodes->item(0) : $dom->documentElement;

        if ($root === null) {
            // 极端情况解析失败，回退到 strip_tags
            $allowedTagsStr = '<' . implode('><', array_keys($allowed)) . '>';
            $fallback = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/iu', '', $html);
            $fallback = strip_tags($fallback, $allowedTagsStr);
            $fallback = preg_replace('/\s*on\w+\s*=\s*["\']?[^"\'>]*["\']?/iu', '', $fallback);
            return $fallback;
        }

        self::cleanHtmlNode($root, $allowed, $dropWithContent);

        // 输出根内的 HTML 片段（不包含包装 div）
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    }

    /**
     * 递归清理 DOM 节点：
     * - 移除黑名单标签（连同内容）
     * - 非白名单标签用其子节点替换（保留文本内容，去掉标签）
     * - 白名单标签清理属性后继续递归
     */
    private static function cleanHtmlNode($node, array $allowed, array $dropWithContent) {
        if ($node === null) {
            return;
        }

        // 1. 先删除"连同内容删除"的子节点
        if ($node->hasChildNodes()) {
            $toRemove = [];
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $tag = strtolower($child->nodeName);
                    if (in_array($tag, $dropWithContent, true)) {
                        $toRemove[] = $child;
                    }
                }
            }
            foreach ($toRemove as $n) {
                $n->parentNode->removeChild($n);
            }
        }

        // 2. 收集剩余元素子节点（递归处理，避免在遍历中修改 live NodeList）
        $children = [];
        if ($node->hasChildNodes()) {
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $children[] = $child;
                }
            }
        }
        foreach ($children as $child) {
            $tag = strtolower($child->nodeName);
            if ($tag === 'iframe') {
                // M4: iframe 专项处理（返回值语义：null=已移除；a 元素=已降级；iframe 元素=白名单保留）
                $next = self::cleanIframeElement($child, $allowed, $dropWithContent);
                if ($next === null) {
                    continue;
                }
                if (strtolower($next->nodeName) !== 'iframe') {
                    // 已降级为 <a>：按 a 白名单清理后递归
                    self::cleanHtmlAttributes($next, $allowed['a'] ?? ['href', 'title', 'target', 'rel']);
                    self::cleanHtmlNode($next, $allowed, $dropWithContent);
                    continue;
                }
                // 白名单 iframe：常规属性清理 + 递归（sandbox 已在 cleanIframeElement 内强制）
                self::cleanHtmlAttributes($next, $allowed['iframe']);
                self::cleanHtmlNode($next, $allowed, $dropWithContent);
                continue;
            }
            if (!isset($allowed[$tag])) {
                // 非白名单：先递归清理其子节点，再用子节点替换它（保留文本内容）
                self::cleanHtmlNode($child, $allowed, $dropWithContent);
                $frag = $node->ownerDocument->createDocumentFragment();
                while ($child->firstChild) {
                    $frag->appendChild($child->firstChild);
                }
                if ($child->parentNode) {
                    $child->parentNode->replaceChild($frag, $child);
                }
            } else {
                // 白名单：清理属性后递归处理子节点
                self::cleanHtmlAttributes($child, $allowed[$tag]);
                self::cleanHtmlNode($child, $allowed, $dropWithContent);
            }
        }
    }

    /**
     * M4: iframe 专项清理：src 域名白名单 + 非白名单降级为链接 + 强制 sandbox。
     * 仅允许主流视频站嵌入（youtube/bilibili/youku/tencent 系），其余一律降级为
     * <a href target=_blank rel=noopener> 防止任意站 iframe 钓鱼/点击劫持。
     */
    private static function cleanIframeElement($el, array $allowed, array $dropWithContent) {
        $doc = $el->ownerDocument;
        $src = $el->hasAttribute('src') ? (string)$el->getAttribute('src') : '';
        $src = trim(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $src = (string)preg_replace('/[\x00-\x20]+/', '', $src);
        $src = str_replace('\\', '/', $src);
        if ($src === '' || $src === '#') {
            // 无有效 src：先递归清理 fallback 子节点，再拼回父节点，返回 null 表示已移除
            self::cleanHtmlNode($el, $allowed, $dropWithContent);
            $frag = $doc->createDocumentFragment();
            while ($el->firstChild) {
                $frag->appendChild($el->firstChild);
            }
            if ($el->parentNode) {
                $el->parentNode->replaceChild($frag, $el);
            }
            return null;
        }
        $safe = self::sanitizeUrl($src);
        if ($safe === '#') {
            // 危险协议：同上移除（保留已清理的子节点）
            self::cleanHtmlNode($el, $allowed, $dropWithContent);
            $frag = $doc->createDocumentFragment();
            while ($el->firstChild) {
                $frag->appendChild($el->firstChild);
            }
            if ($el->parentNode) {
                $el->parentNode->replaceChild($frag, $el);
            }
            return null;
        }
        if (!self::isAllowedIframeHost($safe)) {
            // 非白名单：降级为外链，保留原 innerText（无文本时用 src 兜底），返回新 <a> 节点
            $text = trim($el->textContent);
            if ($text === '') {
                $text = $safe;
            }
            $a = $doc->createElement('a');
            $a->setAttribute('href', $safe);
            $a->setAttribute('target', '_blank');
            $a->setAttribute('rel', 'noopener noreferrer nofollow');
            $a->appendChild($doc->createTextNode($text));
            if ($el->parentNode) {
                $el->parentNode->replaceChild($a, $el);
            }
            return $a;
        }
        // 白名单：回写规范化后的 src，并强制 sandbox 防逃逸，返回原节点
        $el->setAttribute('src', $safe);
        if (!$el->hasAttribute('sandbox')) {
            $el->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
        }
        return $el;
    }

    /**
     * iframe src 域名白名单：youtube / bilibili / youku(含土豆) / tencent 系（含 qq.com）。
     * 子域名放行（正则后缀匹配），IP/相对路径/其他域名一律不放行。
     */
    private static function isAllowedIframeHost($url) {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        $suffixes = [
            'youtube.com', 'youtu.be', 'youtube-nocookie.com',
            'bilibili.com', 'hdslb.com', 'biligame.com',
            'youku.com', 'tudou.com',
            'qq.com', 'tencent.com', 'weixin.qq.com',
        ];
        foreach ($suffixes as $s) {
            if ($host === $s || substr($host, -strlen('.' . $s)) === '.' . $s) {
                return true;
            }
        }
        return false;
    }

    /**
     * 清理单个元素的属性：
     * - 移除 on* 事件处理器
     * - 移除 libxml 注入的命名空间属性
     * - 净化 style 属性（剔除 CSS 中的 XSS 向量）
     * - 校验 URL 类属性协议（仅允许 http/https/mailto/相对路径）
     * - 移除不在白名单内的属性
     */
    private static function cleanHtmlAttributes($el, array $allowedAttrs) {
        $toRemove = [];
        foreach ($el->attributes as $attr) {
            $name = strtolower($attr->nodeName);
            $value = $attr->nodeValue;

            // 移除所有 on* 事件处理器
            if (strncmp($name, 'on', 2) === 0) {
                $toRemove[] = $attr->nodeName;
                continue;
            }
            // 移除 libxml 可能注入的命名空间属性
            if ($name === 'xmlns' || $name === 'xml:lang' || strpos($name, 'xmlns:') === 0) {
                $toRemove[] = $attr->nodeName;
                continue;
            }
            // style 属性：净化危险 CSS
            if ($name === 'style') {
                $cleaned = self::sanitizeStyle($value);
                if ($cleaned === '') {
                    $toRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('style', $cleaned);
                }
                continue;
            }
            // URL 类属性：协议白名单校验
            if (in_array($name, ['href', 'src', 'cite', 'poster', 'action', 'formaction', 'data', 'background', 'longdesc', 'usemap'], true)) {
                $safe = self::sanitizeUrl($value);
                $el->setAttribute($name, $safe);
                continue;
            }
            // 其他属性必须在白名单内
            if (!in_array($name, $allowedAttrs, true)) {
                $toRemove[] = $attr->nodeName;
            }
        }
        foreach ($toRemove as $n) {
            $el->removeAttribute($n);
        }

        // a 标签若有 target=_blank/_top，强制 rel=noopener noreferrer 防反向钓鱼（去重防降级链接重复堆叠）
        if (strtolower($el->nodeName) === 'a' && $el->hasAttribute('target')) {
            $target = strtolower(trim($el->getAttribute('target')));
            if ($target === '_blank' || $target === '_top') {
                $tokens = preg_split('/\s+/', trim($el->getAttribute('rel') . ' noopener noreferrer'), -1, PREG_SPLIT_NO_EMPTY);
                $tokens = array_values(array_unique($tokens));
                $el->setAttribute('rel', implode(' ', $tokens));
            }
        }
    }

    /**
     * 净化内联 style 属性，移除 CSS 中的 XSS 向量
     */
    private static function sanitizeStyle($style) {
        if ($style === '' || $style === null) {
            return '';
        }
        // 排版属性白名单：仅保留无害排版声明，其余声明整条丢弃（防 expression/behavior/-moz-binding 等）
        $allowedProps = [
            'color', 'background-color', 'font', 'font-size', 'font-weight', 'font-style',
            'font-family', 'line-height', 'letter-spacing', 'word-spacing', 'text-align',
            'text-decoration', 'text-indent', 'vertical-align', 'white-space',
            'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
            'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            'width', 'max-width', 'min-width', 'height', 'max-height', 'min-height',
            'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
            'border-color', 'border-width', 'border-style', 'border-radius',
            'background', 'display', 'float', 'clear', 'overflow', 'list-style',
            'list-style-type', 'table-layout', 'border-collapse', 'border-spacing',
        ];
        $out = [];
        foreach (explode(';', (string)$style) as $decl) {
            $decl = trim($decl);
            if ($decl === '' || strpos($decl, ':') === false) {
                continue;
            }
            list($prop, $val) = explode(':', $decl, 2);
            $prop = strtolower(trim($prop));
            $val = trim($val);
            if ($prop === '' || $val === '' || !in_array($prop, $allowedProps, true)) {
                continue;
            }
            // 声明值内拒绝危险向量
            if (preg_match('/expression\s*\(/iu', $val)) {
                continue;
            }
            if (preg_match('/javascript\s*:|vbscript\s*:|-moz-binding\s*:|behavior\s*:|@import|@charset/iu', $val)) {
                continue;
            }
            // url() 仅允许 http/https/相对路径：其余（data:/javascript:/vbscript:/file: 等）整条声明丢弃
            $drop = false;
            if (preg_match_all('/url\s*\(\s*(["\']?)([^)\'"]*)\1\s*\)/iu', $val, $mm)) {
                foreach ($mm[2] as $u) {
                    $u = trim(html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $u = (string)preg_replace('/[\x00-\x20]+/', '', $u);
                    $u = str_replace('\\', '/', $u);
                    if ($u === '') {
                        continue;
                    }
                    $scheme = strtolower((string)(parse_url($u, PHP_URL_SCHEME) ?: ''));
                    if ($scheme !== '') {
                        if (!in_array($scheme, ['http', 'https'], true)) {
                            $drop = true;
                            break;
                        }
                    } else {
                        // 无协议：仅允许相对路径（/ 开头）或纯文件名相对引用；data:/冒号形式已在上层拦截
                        if (strpos($u, '#') === 0 || preg_match('#^[a-zA-Z0-9._\-/]+$#', $u)) {
                            continue;
                        }
                        if (strpos($u, '/') !== 0) {
                            $drop = true;
                            break;
                        }
                    }
                }
            }
            if ($drop) {
                continue;
            }
            $out[] = $prop . ': ' . $val;
        }
        return trim(implode('; ', $out));
    }

    /**
     * 解析 php.ini memory_limit（如 128M/1G/-1）为字节数，-1/空视为不限（返回 -1）。
     */
    private static function parseMemoryLimit($value) {
        $value = trim((string)$value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $num = (float)$value;
        if (in_array($unit, ['g', 'm', 'k'], true)) {
            switch ($unit) {
                case 'g': $num *= 1024 * 1024 * 1024; break;
                case 'm': $num *= 1024 * 1024; break;
                case 'k': $num *= 1024; break;
            }
        }
        return (int)$num;
    }
    
    /**
     * 生成密码哈希 - 使用强加密
     */
    public static function hashPassword($password) {
        // 使用PHP默认的PASSWORD_DEFAULT（当前是bcrypt）
        return password_hash($password, PASSWORD_DEFAULT, ['cost' => 12]);
    }
    
    /**
     * 验证密码
     */
    public static function verifyPassword($password, $hash) {
        return password_verify($password, $hash);
    }
    
    /**
     * 检查密码强度
     */
    public static function checkPasswordStrength($password) {
        $score = 0;
        $errors = [];
        $lengthOk = strlen($password) >= 8;
        
        if (!$lengthOk) {
            $errors[] = '密码长度至少8位';
        } else {
            $score++;
        }
        
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = '需包含大写字母';
        } else {
            $score++;
        }
        
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = '需包含小写字母';
        } else {
            $score++;
        }
        
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = '需包含数字';
        } else {
            $score++;
        }
        
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = '需包含特殊字符';
        } else {
            $score++;
        }
        
        // 检查常见弱口令
        $commonPasswords = ['123456', 'password', 'admin', 'root', 'qwerty', '111111', '12345678'];
        foreach ($commonPasswords as $common) {
            if (stripos($password, $common) !== false) {
                $errors[] = '密码过于简单，包含常见弱口令';
                $score = 0;
                break;
            }
        }
        
        return [
            'score' => $score,
            'strong' => $lengthOk && $score >= 4,
            'errors' => $errors
        ];
    }
    
    /**
     * 生成CSRF Token
     */
    public static function generateToken() {
        // 会话已开启（登录用户、表单提交等）：使用绑定会话的随机令牌
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (empty($_SESSION[CSRF_TOKEN_NAME])) {
                $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
            }
            return $_SESSION[CSRF_TOKEN_NAME];
        }
        // 无会话的匿名请求：为当前访客 IP 派生无状态令牌。
        // 源站页面缓存落盘前将其替换为占位符，输出时还原；响应仅对当前访客有效。
        return self::anonymousToken();
    }

    /**
     * 匿名无状态 CSRF 令牌：HMAC(密钥, 用途|日期|客户端IP)
     * 注意：强度弱于会话令牌 —— 同一 NAT/代理出口后的多用户共享同一 IP 即共享同一令牌，
     * 且令牌可被同一 IP 下的任何访客复用；用于源站页面缓存的匿名 GET 页面占位替换，
     * 整页响应应禁止 CDN 等共享缓存；含 POST 表单 / csrfField() 的页面也不落入源站页面缓存。
     * 按天轮换，校验时允许今天与昨天（兼容跨零点提交）。
     */
    private static function anonymousToken($day = null) {
        $ip = self::getClientIp();
        $day = $day ?? date('Ymd');
        return hash_hmac('sha256', 'lm-anon-csrf|' . $day . '|' . $ip, SECRET_KEY);
    }
    
    /**
     * 验证CSRF Token（双模式）：
     * 1) 会话令牌：登录用户与已开启会话的请求，行为与旧版一致；
     * 2) 匿名无状态令牌：匿名页面上的 API 提交；
     * 3) 惰性恢复会话：API 入口未提前 session_start 时，已登录用户仍可校验。
     */
    public static function validateToken($token) {
        if (!is_string($token) || $token === '') {
            return false;
        }
        // 1) 会话令牌
        if (session_status() === PHP_SESSION_ACTIVE
            && !empty($_SESSION[CSRF_TOKEN_NAME])
            && hash_equals($_SESSION[CSRF_TOKEN_NAME], $token)) {
            return true;
        }
        // 2) 匿名无状态令牌（今天 / 昨天）
        if (hash_equals(self::anonymousToken(), $token)
            || hash_equals(self::anonymousToken(date('Ymd', strtotime('-1 day'))), $token)) {
            return true;
        }
        // 3) 惰性恢复会话再校验（携带会话 Cookie 的已登录用户）
        if (session_status() === PHP_SESSION_NONE && isset($_COOKIE[session_name()])) {
            session_start();
            if (!empty($_SESSION[CSRF_TOKEN_NAME])
                && hash_equals($_SESSION[CSRF_TOKEN_NAME], $token)) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * 获取CSRF Token输入框HTML
     */
    public static function csrfField() {
        $token = self::generateToken();
        return '<input type="hidden" name="' . CSRF_TOKEN_NAME . '" value="' . $token . '">';
    }
    
    /**
     * 验证CSRF（用于POST请求）
     */
    public static function checkCsrf() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $token = $_POST[CSRF_TOKEN_NAME] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            if (!self::validateToken($token)) {
                http_response_code(403);
                die('CSRF Token验证失败');
            }
        }
    }
    
    /**
     * 获取客户端真实IP
     * 注意：如果服务器没有使用CDN/代理，应优先使用REMOTE_ADDR
     */
    public static function getClientIp() {
        // 1. Cloudflare 环境：直连来源（REMOTE_ADDR）确属 Cloudflare 官方网段时，
        //    才可信任 HTTP_CF_CONNECTING_IP（该头来自 CF 之外时可被任意伪造）。
        //    此处不再叠加 APP_TRUST_PROXY 开关：CF 网段校验本身已足以防伪造，
        //    而漏判会让源站把所有访客都看成同一个 CF 边缘 IP，导致限流、登录锁定
        //    与匿名 CSRF 令牌在整条边缘节点上被共享。
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
            $remote = $_SERVER['REMOTE_ADDR'] ?? '';
            if (filter_var($ip, FILTER_VALIDATE_IP) && self::isCloudflareIp($remote)) {
                return $ip;
            }
        }

        // 2. 代理环境：仅当显式启用 APP_TRUST_PROXY 时才信任 X-Forwarded-For
        //    否则客户端可任意伪造此头，绕过登录锁定与速率限制
        if (defined('APP_TRUST_PROXY') && APP_TRUST_PROXY && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($ips[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        // 3. 回退到 REMOTE_ADDR
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '0.0.0.0';
    }

    /**
     * 获取用于"展示类"场景的访客 IP（天气定位、问候语等）
     *
     * 信任链依次为：
     * 1. Cloudflare：仅当 TCP 直连对端（REMOTE_ADDR）确属 CF 官方网段时，
     *    采信 CF-Connecting-IP（该头由 CF 边缘节点强制覆盖，直连对端为 CF 时无法伪造）。
     * 2. 其他 CDN / 反向代理：依次尝试 X-Real-IP 与 X-Forwarded-For 首跳。
     * 3. 直连：REMOTE_ADDR。
     *
     * 注意：X-Real-IP / XFF 可被客户端伪造。本方法仅用于天气定位等展示场景，
     * 最坏影响是显示错误的城市/天气；严禁用于风控、登录锁定、限速等安全判断。
     */
    public static function getDisplayClientIp() {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
            if (filter_var($ip, FILTER_VALIDATE_IP) && self::isCloudflareIp($remote)) {
                return $ip;
            }
        }

        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = trim($_SERVER['HTTP_X_REAL_IP']);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($ips[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return $remote;
    }

    /**
     * 判断 IP 是否属于 Cloudflare 官方网段
     */
    private static function isCloudflareIp($ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $cidrs = array_merge(self::CF_IPV4_CIDRS, self::CF_IPV6_CIDRS);
        foreach ($cidrs as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 判断 IP 是否落在给定 CIDR 网段内（支持 IPv4 / IPv6）
     */
    private static function ipInCidr($ip, $cidr) {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $subnetBin = inet_pton($subnet);
        if ($subnetBin === false || strlen($subnetBin) !== strlen($ipBin)) {
            return false;
        }
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        if ($rest > 0) {
            $mask = chr(0xFF << (8 - $rest) & 0xFF);
            if ((ord($ipBin[$bytes]) & ord($mask)) !== (ord($subnetBin[$bytes]) & ord($mask))) {
                return false;
            }
        }
        return true;
    }
    
    /**
     * 生成随机字符串（精确到指定长度，支持奇数）
     */
    public static function randomString($length = 32) {
        $length = max(1, (int)$length);
        return substr(bin2hex(random_bytes((int)ceil($length / 2))), 0, $length);
    }
    
    /**
     * 安全的重定向：仅允许站内相对路径。
     * 规则：必须以单个 `/` 开头，且不能以 `//` 开头（协议相对 URL），
     * 否则一律回退到 `/`。javascript:/data: 等无 host 的 scheme 因此无法绕过。
     */
    public static function redirect($url) {
        // 先清理 CRLF / NUL，防止响应头注入；反斜杠在部分浏览器中等价于 /，
        // 归一化后再判断，避免 /\evil.com 被解析成 //evil.com。
        $url = str_replace(["\r", "\n", "\0"], '', (string)$url);
        $url = str_replace('\\', '/', $url);

        // 仅允许以单个 / 开头的站内相对路径
        if ($url === '' || $url[0] !== '/' || (isset($url[1]) && $url[1] === '/')) {
            $url = '/';
        }

        header("Location: $url");
        exit;
    }
    
    /**
     * 安全的JSON输出
     */
    public static function jsonResponse($data, $statusCode = 200) {
        $statusCode = (int)$statusCode;
        if ($statusCode >= 100 && $statusCode <= 599) {
            http_response_code($statusCode);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    
    /**
     * 获取当前请求的 CSP nonce（幂等：首次调用生成，之后复用）。
     * 页面内联 <script> 通过 nonce="..." 属性获得 CSP 执行许可：
     * 每请求随机，攻击者无法预知，安全性等同/优于无内联。
     */
    public static function cspNonce() {
        if (self::$cspNonce === null) {
            self::$cspNonce = bin2hex(random_bytes(16));
        }
        return self::$cspNonce;
    }

    /**
     * 判断当前请求是否为 HTTPS。
     * 仅在 APP_TRUST_PROXY 开启时才采信 X-Forwarded-Proto，与会话 Cookie 的 secure 判定一致。
     */
    public static function isHttps() {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return defined('APP_TRUST_PROXY') && APP_TRUST_PROXY
            && !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
    }

    /**
     * 设置安全响应头
     *
     * 注意：HSTS、CSP 等头若同时在 Web 服务器（Nginx/Apache，如宝塔面板）中配置，
     * 浏览器会收到重复响应头。请在服务器侧移除同名配置，统一由此函数管理。
     */
    public static function setSecurityHeaders() {
        // 先清除 PHP 侧已设置的同类头，避免重复
        header_remove('X-Frame-Options');
        header_remove('X-Content-Type-Options');
        header_remove('X-XSS-Protection');
        header_remove('Referrer-Policy');
        header_remove('Strict-Transport-Security');
        header_remove('Permissions-Policy');
        header_remove('Content-Security-Policy');

        header('X-Frame-Options: DENY', true);
        header('X-Content-Type-Options: nosniff', true);
        header('X-XSS-Protection: 1; mode=block', true);
        header('Referrer-Policy: strict-origin-when-cross-origin', true);

        // HSTS：强制 HTTPS（仅 HTTPS 环境下发送，防止 HTTP 首次劫持）
        // 使用 replace=true 强制覆盖任何已存在的同名头，避免重复
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload', true);
        }

        // Permissions-Policy：限制浏览器 API 权限，仅放行必要能力
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), magnetometer=(), gyroscope=(), accelerometer=(), interest-cohort=()', true);

        // CSP：script-src 携带本请求的 nonce，放行页面自身的内联脚本
        //（主题初始化/欢迎提示/各页交互脚本），同时拒绝无 nonce 的注入脚本。
        // 统计域名与 functions.php isValidAnalyticsCode() 白名单保持一致：
        // 后台"统计代码"设置项允许配置这些第三方分析服务，需在 CSP 同步放行，
        // 否则统计脚本会被自身 CSP 拦截（script-src 加载域名、connect-src 放行上报）。
        $analyticsScriptSrc = ' https://www.google-analytics.com https://www.googletagmanager.com https://ssl.google-analytics.com https://hm.baidu.com https://static.cloudflareinsights.com https://analytics.umami.is https://plausible.io https://scripts.simpleanalyticscdn.com';
        $analyticsConnectSrc = ' https://www.google-analytics.com https://www.googletagmanager.com https://ssl.google-analytics.com https://hm.baidu.com https://cloudflareinsights.com https://analytics.umami.is https://plausible.io https://queue.simpleanalyticscdn.com';
        // wttr.in 是天气组件自建代理不可用时的兜底数据源（assets/js/weather-widget.js），
        // 不放行 connect-src 的话该兜底会被 CSP 拦掉且静默失败。
        $weatherConnectSrc = ' https://wttr.in';
        // 看板娘模型 JSON/资源走 jsDelivr CDN（live2d-widget + 模型），需放行 connect-src，否则 fetch 模型被拦。
        $live2dConnectSrc = ' https://cdn.jsdelivr.net';
        // 全站已改为系统中文字体，不再有页面加载 Google Fonts / jsDelivr 字体包，
        // 因此 style-src / font-src 不再需要放行 fonts.googleapis.com、fonts.gstatic.com。
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . self::cspNonce() . "' https://cdn.jsdelivr.net https://challenges.cloudflare.com https://static.geetest.com https://*.geetest.com https://*.geetest.com.cn https://*.geevisit.com" . $analyticsScriptSrc . "; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://*.geetest.com https://*.geetest.com.cn; img-src 'self' data: https: http:; font-src 'self' data: https://*.geetest.com https://*.geetest.com.cn; frame-ancestors 'none'; connect-src 'self' https://challenges.cloudflare.com https://*.geetest.com https://*.geetest.com.cn https://*.geevisit.com" . $analyticsConnectSrc . $weatherConnectSrc . $live2dConnectSrc . "; frame-src 'self' https://challenges.cloudflare.com https://*.geetest.com https://*.geetest.com.cn https://*.geevisit.com; worker-src 'self' blob: https://*.geetest.com https://*.geetest.com.cn; object-src 'none'; base-uri 'self'; form-action 'self';", true);
    }

    public static function verifyGeetestCaptcha($captchaId, $captchaKey, $lotNumber, $captchaOutput, $passToken, $genTime) {
        if (empty($captchaId) || empty($captchaKey) || empty($lotNumber) || empty($captchaOutput) || empty($passToken) || empty($genTime)) {
            return ['success' => false, 'error' => '缺少极验验证参数'];
        }

        $result = self::httpPostForm(
            'https://gcaptcha4.geetest.com/validate?captcha_id=' . rawurlencode($captchaId),
            [
                'lot_number' => $lotNumber,
                'captcha_output' => $captchaOutput,
                'pass_token' => $passToken,
                'gen_time' => $genTime,
                'sign_token' => hash_hmac('sha256', $lotNumber, $captchaKey)
            ],
            [],
            10
        );

        if (!$result['success']) {
            return ['success' => false, 'error' => '极验验证服务请求失败'];
        }

        $data = json_decode($result['response'], true);
        if (!is_array($data)) {
            return ['success' => false, 'error' => '极验验证服务返回异常'];
        }

        if (($data['result'] ?? '') === 'success') {
            return ['success' => true, 'error' => null];
        }

        return ['success' => false, 'error' => $data['reason'] ?? '极验人机验证失败'];
    }

    /**
     * 验证 Cloudflare Turnstile 人机验证 Token
     *
     * @param string $token 前端返回的 token
     * @param string $secret Cloudflare Turnstile Secret Key
     * @param string|null $ip 用户真实 IP（可选）
     * @return array ['success' => bool, 'error' => string|null]
     */
    public static function verifyTurnstileToken($token, $secret, $ip = null) {
        if (!is_string($token) || trim($token) === '' || strlen($token) > 2048
            || !is_string($secret) || trim($secret) === '') {
            return ['success' => false, 'error' => '缺少验证参数'];
        }

        if (!function_exists('curl_init')) {
            return ['success' => false, 'error' => '服务器未启用 cURL 扩展，无法完成验证'];
        }

        $payload = [
            'secret' => $secret,
            'response' => $token,
        ];
        if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
            $payload['remoteip'] = $ip;
        }

        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            // 网络细节仅写服务器日志，避免把内部代理地址等内容返回给访客。
            error_log('Turnstile siteverify request failed: HTTP ' . $httpCode);
            return ['success' => false, 'error' => '服务器暂时无法连接人机验证服务，请稍后重新验证'];
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return ['success' => false, 'error' => '验证服务返回异常'];
        }

        if (!empty($data['success']) && $data['success'] === true) {
            return ['success' => true, 'error' => null];
        }

        $errorCodes = $data['error-codes'] ?? [];
        $errorMap = [
            'missing-input-secret' => 'Secret Key 缺失',
            'invalid-input-secret' => 'Secret Key 无效',
            'missing-input-response' => '人机验证未完成',
            'invalid-input-response' => '人机验证响应无效',
            'bad-request' => '验证请求格式错误',
            'timeout-or-duplicate' => '验证已过期或重复使用',
            'internal-error' => 'Cloudflare 内部错误',
        ];
        $messages = [];
        foreach (is_array($errorCodes) ? $errorCodes : [] as $code) {
            if (is_string($code) && isset($errorMap[$code])) {
                $messages[] = $errorMap[$code];
            }
        }

        return [
            'success' => false,
            'error' => empty($messages) ? '人机验证失败' : implode('，', $messages),
        ];
    }
    
    /**
     * 防暴力破解 - 检查登录锁定
     */
    public static function checkLoginLock($identifier) {
        $db = self::getDb();
        $maxAttempts = defined('APP_LOGIN_MAX_ATTEMPTS') ? (int)APP_LOGIN_MAX_ATTEMPTS : 5;

        $stmt = $db->prepare("SELECT locked_until FROM app_login_lock WHERE identifier = ?");
        $stmt->execute([$identifier]);
        $lockedUntil = (int)$stmt->fetchColumn();

        if ($lockedUntil > time()) {
            return [
                'locked' => true,
                'remaining' => $lockedUntil - time()
            ];
        }

        return ['locked' => false];
    }

    /**
     * 记录登录失败
     * $maxAttempts / $lockoutTime 可按维度覆盖：如纯用户名维度用更宽阈值，
     * 防止攻击者轮换 IP 对同一账号分布式爆破
     */
    public static function recordLoginFail($identifier, $maxAttempts = null, $lockoutTime = null) {
        $db = self::getDb();
        $maxAttempts = $maxAttempts ?? (defined('APP_LOGIN_MAX_ATTEMPTS') ? (int)APP_LOGIN_MAX_ATTEMPTS : 5);
        $lockoutTime = $lockoutTime ?? (defined('APP_LOGIN_LOCKOUT_TIME') ? (int)APP_LOGIN_LOCKOUT_TIME : 1800);

        // locked_until=0 表示尚未锁定，必须继续累加；只有已到期的锁才重置计数。
        // MySQL 按赋值顺序计算，下面设置锁定时间时使用更新后的 fail_count。
        $stmt = $db->prepare(
            "INSERT INTO app_login_lock (identifier, fail_count, locked_until, updated_at)
             VALUES (?, 1, 0, UNIX_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
             fail_count = IF(locked_until > 0 AND locked_until <= UNIX_TIMESTAMP(), 1, fail_count + 1),
             updated_at = UNIX_TIMESTAMP(),
             locked_until = IF(locked_until > UNIX_TIMESTAMP(), locked_until,
                               IF(fail_count >= ?, UNIX_TIMESTAMP() + ?, 0))"
        );
        $stmt->execute([$identifier, $maxAttempts, $lockoutTime]);

        // 判断当前是否已触发锁定
        $stmt = $db->prepare("SELECT fail_count, locked_until FROM app_login_lock WHERE identifier = ?");
        $stmt->execute([$identifier]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row && (int)$row['fail_count'] >= $maxAttempts && (int)$row['locked_until'] > time()) {
            return true;
        }

        return false;
    }

    /**
     * 清除登录失败记录
     */
    public static function clearLoginFail($identifier) {
        $db = self::getDb();
        $stmt = $db->prepare("DELETE FROM app_login_lock WHERE identifier = ?");
        $stmt->execute([$identifier]);
    }
    
    /**
     * 验证上传文件
     * @param array $file $_FILES 项
     * @param int|null $maxBytes 允许的最大字节数，默认 UPLOAD_MAX_SIZE（5M）；
     *                           图库等需更大配额时由调用方显式传入（如 $galleryMaxSizeBytes）
     */
    public static function validateUpload($file, $maxBytes = null) {
        $errors = [];
        
        if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['valid' => false, 'errors' => ['非法上传']];
        }
        
        // 检查文件大小（调用方可显式覆盖默认 5M，避免与业务配置矛盾）
        $limit = ($maxBytes !== null) ? (int)$maxBytes : UPLOAD_MAX_SIZE;
        if ($limit <= 0) {
            $limit = UPLOAD_MAX_SIZE;
        }
        if ($file['size'] > $limit) {
            $errors[] = '文件大小超过限制（最大' . round($limit / 1024 / 1024, 1) . 'MB）';
        }
        
        // 检查MIME类型
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        
        if (!in_array($mimeType, UPLOAD_ALLOWED_TYPES)) {
            $errors[] = '不支持的文件类型';
        }
        
        // 检查文件扩展名
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        if (!in_array($ext, $allowedExts)) {
            $errors[] = '不支持的文件扩展名';
        }
        
        // 检查图片尺寸（防止图片炸弹：必须在解码前按像素总量拦截，
        // getimagesize 只读文件头，真正的内存分配发生在 reprocessImage 的解码阶段；
        // 保留商业版单边 10000px / 总 4000 万像素，重编码前另做内存预算检查）
        if (empty($errors)) {
            $imageInfo = getimagesize($file['tmp_name']);
            if ($imageInfo === false) {
                $errors[] = '无效的图片文件';
            } else {
                $imgWidth = (int)($imageInfo[0] ?? 0);
                $imgHeight = (int)($imageInfo[1] ?? 0);
                if ($imgWidth <= 0 || $imgHeight <= 0
                    || $imgWidth > 10000 || $imgHeight > 10000
                    || ($imgWidth * $imgHeight) > 40000000) {
                    $errors[] = '图片尺寸过大（单边最大 10000 像素，总像素不超过 4000 万）';
                }
            }
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'mime' => $mimeType,
            'ext' => $ext
        ];
    }
    
    /**
     * 生成安全文件名
     */
    public static function generateFileName($ext) {
        return date('Ymd') . '_' . self::randomString(16) . '.' . $ext;
    }
    
    /**
     * 重新处理图片（防止图片马）
     * 前置内存预检：按 4 字节/像素估算解码内存，超过 memory_limit 50% 直接拒绝，
     * 避免大图在 imagecreatefrom* 阶段 OOM。
     */
    public static function reprocessImage($sourcePath, $targetPath, $mimeType) {
        try {
            if (!function_exists('imagecreatetruecolor')) {
                return false;
            }

            // 解码前内存预检（文件头尺寸，非解码后尺寸，保守估算）
            $pre = @getimagesize($sourcePath);
            if (is_array($pre) && isset($pre[0], $pre[1])) {
                $px = (int)$pre[0] * (int)$pre[1];
                if ($px > 40000000 || (int)$pre[0] > 10000 || (int)$pre[1] > 10000) {
                    return false;
                }
                $need = $px * 4 * 2.5; // 源 + 目标 + GD 开销
                $limitBytes = self::parseMemoryLimit(ini_get('memory_limit'));
                if ($limitBytes > 0) {
                    $usage = function_exists('memory_get_usage') ? memory_get_usage(true) : 0;
                    // 保守拒绝：预估占用超过 memory_limit 的一半即拒收，避免 OOM 拖垮请求。
                    // （此前内层判断只在超过整个上限时才拒绝，注释里的 50% 余量从未生效）
                    if ($usage + $need > $limitBytes * 0.5) {
                        return false;
                    }
                }
            }

            switch ($mimeType) {
                case 'image/jpeg':
                    $src = imagecreatefromjpeg($sourcePath);
                    break;
                case 'image/png':
                    $src = imagecreatefrompng($sourcePath);
                    // 保留透明度
                    imagealphablending($src, false);
                    imagesavealpha($src, true);
                    break;
                case 'image/gif':
                    $src = imagecreatefromgif($sourcePath);
                    break;
                case 'image/webp':
                    if (function_exists('imagecreatefromwebp')) {
                        $src = imagecreatefromwebp($sourcePath);
                    } else {
                        return false;
                    }
                    break;
                default:
                    return false;
            }
            
            if (!$src) {
                return false;
            }
            
            // 获取原始尺寸
            $width = imagesx($src);
            $height = imagesy($src);
            
            // 如果图片太大，进行缩放
            $maxDimension = 2000;
            if ($width > $maxDimension || $height > $maxDimension) {
                $ratio = min($maxDimension / $width, $maxDimension / $height);
                $newWidth = (int)($width * $ratio);
                $newHeight = (int)($height * $ratio);
                
                $dst = imagecreatetruecolor($newWidth, $newHeight);
                if ($mimeType === 'image/png') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                imagedestroy($src);
                $src = $dst;
            }
            
            // 保存处理后的图片（写盘失败必须上报，否则会返回一个并不存在的图片 URL）
            switch ($mimeType) {
                case 'image/jpeg':
                    $saved = imagejpeg($src, $targetPath, 90);
                    break;
                case 'image/png':
                    $saved = imagepng($src, $targetPath, 6);
                    break;
                case 'image/gif':
                    $saved = imagegif($src, $targetPath);
                    break;
                case 'image/webp':
                    $saved = function_exists('imagewebp') ? imagewebp($src, $targetPath, 90) : false;
                    break;
                default:
                    $saved = false;
            }
            
            imagedestroy($src);
            return $saved !== false;
            
        } catch (Throwable $e) {
            return false;
        }
    }
    
    /**
     * AES-256-GCM 加密（带认证标签，防篡改）
     * 密钥派生自 SECRET_KEY，适合加密 API Key 等敏感配置。
     * 输出格式："GCM:" + base64(iv(12B) + tag(16B) + ciphertext)。
     * 环境不支持 GCM 时回退旧 CBC 格式（无前缀）。
     */
    public static function encrypt($plaintext) {
        if (!function_exists('openssl_encrypt')) {
            throw new Exception('openssl 扩展未启用');
        }
        $key = hash('sha256', SECRET_KEY, true);

        if (in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt((string)$plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if ($cipher === false) {
                throw new Exception('加密失败');
            }
            return 'GCM:' . base64_encode($iv . $tag . $cipher);
        }

        // 回退：无 GCM 支持的环境使用 CBC（保持与旧数据格式一致）
        $iv = random_bytes(16);
        $cipher = openssl_encrypt((string)$plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            throw new Exception('加密失败');
        }
        return base64_encode($iv . $cipher);
    }

    /**
     * 解密：优先识别 "GCM:" 前缀的新格式，否则按旧 CBC 格式解密
     * （数据库中已存在的 CBC 密文无需迁移，仍可正常读取）
     * 失败返回 false
     */
    public static function decrypt($encoded) {
        if (!function_exists('openssl_decrypt')) {
            return false;
        }
        $key = hash('sha256', SECRET_KEY, true);
        $data = (string)$encoded;

        // 新格式：GCM（认证解密，密文或标签被篡改时失败）
        if (strpos($data, 'GCM:') === 0) {
            $raw = base64_decode(substr($data, 4), true);
            if ($raw === false || strlen($raw) < 12 + 16) {
                return false;
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $result = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $result === false ? false : $result;
        }

        // 旧格式：CBC（兼容历史数据，仅解密用，新数据不再产生）
        $raw = base64_decode($data, true);
        if ($raw === false || strlen($raw) < 16) {
            return false;
        }
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $result = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $result === false ? false : $result;
    }
    
    /**
     * 通用 JSON POST 请求
     *
     * @return array ['success' => bool, 'response' => string|null, 'http_code' => int|null, 'error' => string|null]
     */
    public static function httpPostJson($url, $payload, $headers = [], $timeout = 30) {
        if (!function_exists('curl_init')) {
            return ['success' => false, 'response' => null, 'http_code' => null, 'error' => 'cURL 扩展未启用'];
        }
        
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $timeout));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json'
        ], $headers));
        
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($response === false) {
            return ['success' => false, 'response' => null, 'http_code' => $httpCode, 'error' => $error];
        }

        // 3xx：不自动跟随重定向（防 Authorization 头泄露到跨域主机），
        // 重定向空体/HTML 被当正常响应解析会变成莫名的“返回格式异常”，这里明确判失败
        if ($httpCode >= 300 && $httpCode < 400) {
            return ['success' => false, 'response' => $response, 'http_code' => $httpCode, 'error' => 'HTTP ' . $httpCode . '：地址被重定向，请确认填的是完整接口端点而非 base 地址'];
        }

        // 上游返回 4xx/5xx 时判失败并带上状态码与片段，否则调用方会把错误页当正常 JSON 解析，
        // 丢掉 HTTP 码导致“生成失败”无法定位（各调用方均已按 success 分支处理）
        if ($httpCode >= 400) {
            $snippet = function_exists('mb_substr')
                ? mb_substr(trim((string)$response), 0, 300, 'UTF-8')
                : substr((string)$response, 0, 300);
            return ['success' => false, 'response' => $response, 'http_code' => $httpCode, 'error' => 'HTTP ' . $httpCode . ': ' . $snippet];
        }
        
        return ['success' => true, 'response' => $response, 'http_code' => $httpCode, 'error' => null];
    }

    public static function httpPostForm($url, $payload, $headers = [], $timeout = 30) {
        if (!function_exists('curl_init')) {
            return ['success' => false, 'response' => null, 'http_code' => null, 'error' => 'cURL 扩展未启用'];
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $timeout));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
            'Content-Type: application/x-www-form-urlencoded; charset=utf-8',
            'Accept: application/json'
        ], $headers));

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            return ['success' => false, 'response' => null, 'http_code' => $httpCode, 'error' => $error];
        }

        // 同 httpPostJson：4xx/5xx 判失败，避免错误页被当正常 JSON 解析
        if ($httpCode >= 400) {
            $snippet = function_exists('mb_substr')
                ? mb_substr(trim((string)$response), 0, 300, 'UTF-8')
                : substr((string)$response, 0, 300);
            return ['success' => false, 'response' => $response, 'http_code' => $httpCode, 'error' => 'HTTP ' . $httpCode . ': ' . $snippet];
        }

        return ['success' => true, 'response' => $response, 'http_code' => $httpCode, 'error' => null];
    }
    
    /**
     * 滑动窗口限流
     *
     * @param string $identifier 限流标识，如 IP
     * @param string $action 操作类型
     * @param int $maxAttempts 窗口内最大次数
     * @param int $windowSeconds 窗口时长（秒）
     * @return bool 是否允许继续
     */
    public static function checkRateLimit($identifier, $action, $maxAttempts = 10, $windowSeconds = 3600) {
        try {
            $db = self::getDb();
            $now = time();
            
            $stmt = $db->prepare("INSERT INTO app_rate_limit (identifier, action, attempts, first_attempt, last_attempt) VALUES (?, ?, 1, ?, ?) ON DUPLICATE KEY UPDATE attempts = IF(first_attempt + ? <= ?, 1, attempts + 1), first_attempt = IF(first_attempt + ? <= ?, ?, first_attempt), last_attempt = ?");
            $stmt->execute([$identifier, $action, $now, $now, $windowSeconds, $now, $windowSeconds, $now, $now, $now]);
            
            $stmt = $db->prepare("SELECT attempts FROM app_rate_limit WHERE identifier = ? AND action = ?");
            $stmt->execute([$identifier, $action]);
            $attempts = (int)$stmt->fetchColumn();
            
            // 机会式清理：app_rate_limit 以 (identifier, action) 为唯一键长期累积，
            // 若无清理会无界增长（每行都含 IP，属可识别信息，涉及数据最小化）。
            // 现网最长窗口为 1 小时，因此清理 24 小时前的记录不会放宽任何既有策略。
            // 1/200 概率执行；清理失败只记日志，绝不能落到外层 fail-closed（否则一次清理异常就会拒绝所有请求）。
            if (mt_rand(1, 200) === 1) {
                try {
                    $db->prepare("DELETE FROM app_rate_limit WHERE last_attempt < ?")->execute([$now - 86400]);
                } catch (Throwable $e) {
                    error_log('rate limit gc failed: ' . $e->getMessage());
                }
            }
            return $attempts <= $maxAttempts;
        } catch (Throwable $e) {
            // 限流异常时默认拒绝（fail-closed），避免限流存储故障时被绕过刷接口；
            // 每次请求仅告警一次，避免日志刷屏的同时保留可观测性
            static $rateLimitWarned = false;
            if (!$rateLimitWarned) {
                $rateLimitWarned = true;
                error_log('Rate limit check failed (fail-closed, request denied): ' . $e->getMessage());
            }
            return false;
        }
    }

    /**
     * 判断 URL 是否为可安全请求的公网 http(s) 地址。
     * 用于 AI Provider 等服务端出站请求，防止管理员配置内网/元数据地址造成 SSRF。
     * 注意：这里只做请求前校验，DNS 重绑定仍可能绕过；更强保证需在 curl 层固定解析结果。
     */
    public static function isPublicHttpUrl($url) {
        $url = trim((string)$url);
        if ($url === '' || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower(trim((string)($parts['host'] ?? '')));
        if ($host === '') {
            return false;
        }
        if (strlen($host) >= 2 && $host[0] === '[' && substr($host, -1) === ']') {
            $host = substr($host, 1, -1);
        }
        if ($host === 'localhost' || substr($host, -10) === '.localhost'
            || substr($host, -6) === '.local' || substr($host, -9) === '.internal'
            || substr($host, -10) === '.home.arpa') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host);
        }
        // 单标签主机名（如 intranet、metadata）一律拒绝；公网域名必须带点。
        if (strpos($host, '.') === false) {
            return false;
        }
        static $cache = [];
        if (array_key_exists($host, $cache)) {
            return $cache[$host];
        }
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) {
                    $ips[] = (string)$record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $ips[] = (string)$record['ipv6'];
                }
            }
        }
        if (empty($ips)) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }
        if (empty($ips)) {
            return $cache[$host] = false;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return $cache[$host] = false;
            }
        }
        return $cache[$host] = true;
    }

    /**
     * 拒绝私网、回环、链路本地、组播、文档/保留地址，以及 IPv4 映射/6to4 等特殊 IPv6。
     */
    public static function isPublicIp($ip) {
        $ip = trim((string)$ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            $long = (int)sprintf('%u', $long);
            $ranges = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24],
                ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
                ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4],
                ['240.0.0.0', 4], ['255.255.255.255', 32],
            ];
            foreach ($ranges as [$base, $bits]) {
                $baseLong = (int)sprintf('%u', ip2long($base));
                $mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
                if (($long & $mask) === ($baseLong & $mask)) {
                    return false;
                }
            }
            return true;
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return false;
        }
        // IPv4 映射（::ffff:0:0/96）与已废弃的 IPv4 兼容地址（::/96）都按内嵌 IPv4 判断，
        // 防止 ::127.0.0.1 这类写法绕过回环/内网拦截。
        if (substr($bin, 0, 12) === str_repeat(chr(0), 10) . chr(255) . chr(255)
            || substr($bin, 0, 12) === str_repeat(chr(0), 12)) {
            return self::isPublicIp((string)inet_ntop(substr($bin, 12, 4)));
        }
        if ($bin === str_repeat(chr(0), 16) || $bin === str_repeat(chr(0), 15) . chr(1)) {
            return false;
        }
        // 特殊用途前缀：NAT64、丢弃前缀、Teredo、基准测试、ORCHID。
        // 这些地址可能内嵌/转发到内网 IPv4，不能只按“公网 IPv6”放行。
        $hex = bin2hex($bin);
        if (strpos($hex, '0064ff9b') === 0       // 64:ff9b::/32（含 64:ff9b::/96、64:ff9b:1::/48）
            || strpos($hex, '0100000000000000') === 0 // 100::/64
            || strpos($hex, '20010000') === 0    // 2001::/32 Teredo
            || strpos($hex, '20010002') === 0    // 2001:2::/48 基准测试
            || strpos($hex, '2001001') === 0     // 2001:10::/28 ORCHID
            || strpos($hex, '2001002') === 0) {  // 2001:20::/28 ORCHIDv2
            return false;
        }
        $first = ord($bin[0]);
        // fc00::/7、fe00::/8、ff00::/8
        if (($first & 0xFE) === 0xFC || $first === 0xFE || $first === 0xFF) {
            return false;
        }
        // 2001:db8::/32（文档）、2002::/16（6to4，可内嵌私网 IPv4）
        if (substr($bin, 0, 4) === pack('n2', 0x2001, 0x0db8) || substr($bin, 0, 2) === pack('n', 0x2002)) {
            return false;
        }
        return true;
    }
}
