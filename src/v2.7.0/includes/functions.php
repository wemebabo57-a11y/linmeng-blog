<?php
/**
 * 公共函数库 v2.0
 */
require_once __DIR__ . '/ArticleContent.php';
require_once __DIR__ . '/ErrorHandler.php';
require_once __DIR__ . '/CommentMeta.php';
require_once __DIR__ . '/nav.php';

/**
 * 获取数据库实例
 */
function db() {
    try {
        return Database::getInstance();
    } catch (RuntimeException $e) {
        // 连接失败允许业务层降级，但不能把缺数据的页面当作成功响应缓存。
        // 标记保留到本请求结束，即使调用方 catch 后继续渲染或覆盖状态码也不落盘。
        $GLOBALS['app_database_unavailable'] = true;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            http_response_code(503);
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Retry-After: 5');
        }
        if (class_exists('PageCache', false)) {
            PageCache::disable();
        }
        throw $e;
    }
}

// 数据库按需连接。Security::getDb() 已支持通过 Database::getInstance()
// 获取 PDO；加载函数库不应触发连接，更不能在页面缓存命中前阻塞请求。


function ensureUploadPath() {
    if (!is_dir(UPLOAD_PATH)) {
        @mkdir(UPLOAD_PATH, 0755, true);
    }
    return is_dir(UPLOAD_PATH) && is_writable(UPLOAD_PATH);
}

function saveUploadedImage($file, $prefix = '') {
    $prefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$prefix);
    if (!ensureUploadPath()) {
        return ['success' => false, 'message' => '上传目录不存在或不可写'];
    }

    $validate = Security::validateUpload($file);
    if (!$validate['valid']) {
        return ['success' => false, 'message' => implode('，', $validate['errors'])];
    }

    $fileName = $prefix . Security::generateFileName($validate['ext']);
    $uploadPath = UPLOAD_PATH . $fileName;
    $tmpPath = $file['tmp_name'];

    if (!Security::reprocessImage($tmpPath, $uploadPath, $validate['mime'])) {
        return ['success' => false, 'message' => '图片重新处理失败，上传被拒绝'];
    }

    return ['success' => true, 'url' => '/assets/uploads/' . $fileName];
}

function isValidImageUrl($url) {
    $url = trim((string)$url);
    if ($url === '') {
        return false;
    }
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
    if ($scheme !== '') {
        return in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
    return strpos($url, '/') === 0 && strpos($url, '//') !== 0;
}


/**
 * HTML实体编码
 */
function e($string) {
    return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
}

/**
 * 输出“入库前已转义”的历史字段：先解码再转义，得到正确的单次转义结果。
 * 背景：早期模块把 xssClean()（htmlspecialchars）结果直接入库，输出端若再 e()
 * 会显示成 O&#039;Brien 之类实体；编辑回填保存还会让转义层级逐次累积。
 * 本函数对“已转义”与“原文”两种存量数据都安全（原文含裸标签时同样被转义）。
 */
function e_decoded($string) {
    return e(html_entity_decode((string)$string, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * 渲染评论/留言作者（带网站链接时进行协议校验）
 */
function formatCommentAuthor($comment) {
    // 评论数据入库时经过 xssClean()，这里统一先解码再转义（e_decoded 对原文同样安全），
    // 避免 O'Brien 显示成 O&#039;Brien 之类的双重转义。
    $nickname = e_decoded($comment['nickname'] ?? '');
    $website = trim((string)($comment['website'] ?? ''));
    if ($website !== '') {
        // sanitizeUrl 已做协议白名单校验（仅允许 http/https/mailto，危险协议返回 #）。
        // 先解码再校验，兼容入库前已转义（&amp;）的存量 URL，最后只做一次 e()。
        $safeUrl = Security::sanitizeUrl(html_entity_decode($website, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return '<a href="' . e($safeUrl) . '" target="_blank" rel="noopener noreferrer">' . $nickname . '</a>';
    }
    return $nickname;
}

/**
 * 60 秒内同一 IP + 相同邮箱/内容视为重复评论（留言板与文章评论共用）。
 * 原则：store raw, escape on output —— 入库存原文，输出时 e() 转义。
 * 因此去重哈希必须使用原始值（ip|email|content 原文），PHP 侧与 SQL 侧保持一致；
 * 历史上曾用 xssClean 后再哈希，会与库内存量转义数据对不上，这里统一用原文。
 */
function app_is_recent_comment_duplicate($ip, $email, $content) {
    $dupeHash = hash('sha256', $ip . '|' . $email . '|' . $content);
    // 评论入库前仍会经过 xssClean（HTML 实体转义）。同时计算“入库后形态”
    // 的哈希，否则内容含 & < > 引号时永远无法命中重复检测。
    $storedEmail = class_exists('Security') ? Security::xssClean($email) : $email;
    $storedContent = class_exists('Security') ? Security::xssClean($content) : $content;
    $dupeHashStored = hash('sha256', $ip . '|' . $storedEmail . '|' . $storedContent);
    try {
        return (bool)db()->fetchOne(
            "SELECT id FROM app_comment
             WHERE ip = ? AND SHA2(CONCAT(ip, '|', email, '|', content), 256) IN (?, ?)
               AND created_at > (NOW() - INTERVAL 60 SECOND)
             LIMIT 1",
            [$ip, $dupeHash, $dupeHashStored]
        );
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * 获取设置项
 */
function getSetting($key, $default = '') {
    if (!array_key_exists('app_settings_cache', $GLOBALS)) {
        $GLOBALS['app_settings_cache'] = [];
        try {
            $rows = db()->fetchAll("SELECT setting_key, setting_value FROM app_setting");
            foreach ($rows as $row) {
                $GLOBALS['app_settings_cache'][(string)$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            $GLOBALS['app_settings_cache'] = [];
        }
    }

    return array_key_exists($key, $GLOBALS['app_settings_cache'])
        ? $GLOBALS['app_settings_cache'][$key]
        : $default;
}

/**
 * 设置设置项
 */
function setSetting($key, $value) {
    try {
        // 统计代码变更审计：记录操作人，便于追踪存储型 XSS 投放来源
        if ($key === 'site_analytics') {
            $adminId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
            error_log('[analytics] update by admin_id=' . $adminId . ' ip=' . (class_exists('Security') ? Security::getClientIp() : '?') . ' len=' . strlen((string)$value));
        }
        // 单条 UPSERT：消除"SELECT COUNT 再 UPDATE/INSERT"之间的竞态。
        // 原写法在并发首写同一 key 时两个请求都会走 INSERT，后者撞唯一键抛异常，
        // 被 catch 后静默返回 false，设置就丢了。这里依赖 app_setting.setting_key
        // 的唯一索引（api/visit.php 的计数自增同样依赖它，线上必然存在）。
        db()->query(
            "INSERT INTO app_setting (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [$key, $value]
        );
        if (array_key_exists('app_settings_cache', $GLOBALS)) {
            $GLOBALS['app_settings_cache'][$key] = $value;
        }
        return true;
    } catch (Throwable $e) {
        // 调用方通常会忽略返回值；记录请求级标记与日志，避免页面显示“已保存”
        // 但数据库实际没有写入。
        $GLOBALS['app_setting_write_failed'] = true;
        error_log('setSetting failed for key ' . $key . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * schema 护栏：判断某张表/某组列是否已在本版本确认过，避免每个请求都跑 DDL。
 *
 * 背景：CREATE TABLE IF NOT EXISTS / ALTER TABLE 在请求路径里执行会申请元数据锁，
 * 并发访问时互相等待，是"偶发卡顿"的常见来源。这里用 settings 里的一行标记把它挡掉：
 *   - 版本变更（APP_VERSION 变化）时自动重跑一次，升级后不需要人工干预；
 *   - 极小概率随机复查，兜住"表被手工删掉"的情况；
 *   - 标记读取走 getSetting()，settings 在请求内已缓存，等于零额外查询。
 */
function app_schema_stamp() {
    return defined('APP_VERSION') ? APP_VERSION : 'dev';
}

function app_schema_fresh($key) {
    if (getSetting('app_schema_' . $key, '') !== app_schema_stamp()) {
        return false;
    }
    return mt_rand(1, 50) !== 1;
}

/** 记录"本版本已确认过该 schema"，失败只记日志，不影响主流程。 */
function app_schema_touch($key) {
    try {
        setSetting('app_schema_' . $key, app_schema_stamp());
    } catch (Throwable $e) {
        error_log('app_schema_touch(' . $key . ') failed: ' . $e->getMessage());
    }
}

/**
 * 解析当前可用的 AI Provider（返回含 api_key 等完整字段的行，找不到返回 null）。
 *
 * 回退链：$preferredId（如看板娘专用）→ 设置 ai_default_provider_id → 排序最高的启用 Provider。
 * 后台「设置」里默认模型选“不指定”，或所选 Provider 已停用/删除时，
 * 原实现直接令前台全站报“所选 AI 模型不可用”；这里逐级回退保证只要还有
 * 任一启用的 Provider 就可用。表缺失等数据库异常按“不可用”处理并记日志。
 */
function resolveAiProvider($preferredId = 0) {
    $preferredId = (int)$preferredId;
    try {
        if ($preferredId > 0) {
            $row = db()->fetchOne("SELECT * FROM app_ai_provider WHERE id = ? AND enabled = 1", [$preferredId]);
            if ($row) {
                return $row;
            }
        }
        $defaultId = (int)getSetting('ai_default_provider_id', 0);
        if ($defaultId > 0 && $defaultId !== $preferredId) {
            $row = db()->fetchOne("SELECT * FROM app_ai_provider WHERE id = ? AND enabled = 1", [$defaultId]);
            if ($row) {
                return $row;
            }
        }
        return db()->fetchOne("SELECT * FROM app_ai_provider WHERE enabled = 1 ORDER BY sort_order DESC, id ASC LIMIT 1") ?: null;
    } catch (Throwable $t) {
        error_log('resolveAiProvider failed: ' . $t->getMessage());
        return null;
    }
}

/**
 * 清空静态页面缓存（首页/归档/标签/关于/友链）。
 *
 * 这些页面的渲染依赖文章、评论、说说、友链、分类与站点设置，
 * 任意一处变更后都应立即失效，否则访客最长会看到 TTL（默认 300 秒）的旧内容。
 *
 * 架构说明：PageCache 已支持 purgeUris/purgePrefix 精准失效，
 * 这里保留无参调用=清全部以兼容 20+ 处老调用；新增可选 $uris/$prefixes
 * 参数供高频路径（评论/点赞）使用，避免单条评论打掉全站缓存致惊群。
 */
function app_purge_page_cache($uris = null, $prefixes = []) {
    try {
        if (!class_exists('PageCache')) {
            require_once APP_ROOT . '/includes/PageCache.php';
        }
        // $uris 与 $prefixes 可同时传入：$uris 精确失效已知 URI，$prefixes 覆盖分页等
        // 无法枚举的变体。两者都为空时才退回"清全部"（兼容历史无参调用）。
        $uris = $uris === null ? [] : (array)$uris;
        $prefixes = $prefixes === null ? [] : (array)$prefixes;
        if (empty($uris) && empty($prefixes)) {
            PageCache::purgeAll();
        } else {
            if (!empty($uris)) {
                PageCache::purgeUris($uris);
            }
            foreach ($prefixes as $prefix) {
                $prefix = (string)$prefix;
                if ($prefix !== '') {
                    PageCache::purgePrefix($prefix);
                }
            }
        }
    } catch (Throwable $e) {
        // 缓存清理失败不应影响主流程
        error_log('Page cache purge failed: ' . $e->getMessage());
    }
    app_purge_feed_cache();
}

/**
 * 失效 RSS / Sitemap 文件缓存。
 * 文章发布/编辑/删除走 PageCache 精准失效时也要调用，否则这两个文件
 * 会继续提供旧列表（RSS 15 分钟、Sitemap 1 小时）。
 */
function app_purge_feed_cache() {
    foreach ([APP_ROOT . '/cache/sitemap.xml', APP_ROOT . '/cache/rss.xml'] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

/**
 * 评论/留言变更后的缓存失效范围。
 *
 * 只有"会展示评论数或最新评论"的列表页需要失效：首页（含分页）、归档、标签列表与
 * 标签详情。文章页本身没有接入 PageCache::start()，无需清理。
 * 之前后台审核/删除评论调无参 app_purge_page_cache()，会遍历 cache/pages 下全部文件
 * （上限 5000），评论区活跃时是不必要的 I/O 放大，故收敛到这里统一调用。
 */
function app_purge_comment_related_pages() {
    // 关于页展示评论总数，评论增删后也要失效。
    app_purge_page_cache(['/', '/tags.php', '/about.php'], ['/?page=', '/archive.php', '/tag.php']);
}

/**
 * 获取时间偏移量（秒）
 */
function getTimeOffset() {
    return (int)getSetting('site_time_offset', 0);
}

/**
 * 获取校准后的当前时间戳
 */
function siteTime() {
    return time() + getTimeOffset();
}

/**
 * 对日期/时间戳应用时间偏移
 */
function applyTimeOffset($date) {
    $timestamp = is_numeric($date) ? (int)$date : strtotime($date);
    return $timestamp + getTimeOffset();
}

/**
 * 获取文章数量
 */
function getArticleCount() {
    try {
        return db()->fetchColumn("SELECT COUNT(*) FROM app_article WHERE status = 'published'") ?: 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 获取评论数量
 */
function getCommentCount() {
    try {
        return db()->fetchColumn("SELECT COUNT(*) FROM app_comment WHERE status = 1") ?: 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 获取友链列表
 */
function getLinks() {
    try {
        return db()->fetchAll("SELECT * FROM app_link ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取可见友链列表（前台展示用）
 */
function getVisibleLinks() {
    try {
        return db()->fetchAll(
            "SELECT * FROM app_link WHERE status = 1 ORDER BY sort_order DESC, id ASC"
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 侧栏只取少量随机友链；完整列表由 links.php 使用 getVisibleLinks() 展示。
 * 性能：避免 ORDER BY RAND() 全表排序（并发高时放大），改为“取候选ID + PHP洗牌”。
 */
function getRandomVisibleLinks($limit = 10) {
    $limit = max(1, min(50, (int)$limit));
    try {
        // 候选池上限 200：内存可控，随机性对侧栏足够
        $ids = db()->fetchAll(
            "SELECT id FROM app_link WHERE status = 1 ORDER BY id DESC LIMIT 200"
        );
        if (empty($ids)) {
            return [];
        }
        $pool = array_column($ids, 'id');
        shuffle($pool);
        $picked = array_slice($pool, 0, $limit);
        $placeholders = implode(',', array_fill(0, count($picked), '?'));
        return db()->fetchAll(
            "SELECT id, name, url, logo, description FROM app_link WHERE id IN ({$placeholders})",
            $picked
        );
    } catch (Throwable $e) {
        error_log('getRandomVisibleLinks failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * 为老库补齐友链联系邮箱，并迁移已通过申请中的邮箱（仅首次加列时执行）。
 * 失败交给后台调用方处理，避免邮箱未保存却提示成功。
 */
function ensureLinkEmailColumn() {
    static $done = false;
    if ($done) {
        return;
    }
    if (app_schema_fresh('link_email')) { $done = true; return; }
    if (!db()->fetchOne("SHOW COLUMNS FROM `app_link` LIKE 'email'")) {
        try {
            db()->query("ALTER TABLE `app_link` ADD COLUMN `email` VARCHAR(254) NOT NULL DEFAULT '' COMMENT '站长邮箱'");
        } catch (Throwable $e) {
            // 并发请求可能已经完成加列；其他错误仍需向调用方报告。
            if (!db()->fetchOne("SHOW COLUMNS FROM `app_link` LIKE 'email'")) {
                throw $e;
            }
        }

        $links = db()->fetchAll(
            "SELECT l.id, a.email FROM app_link l
             INNER JOIN app_link_apply a ON a.id = (
                 SELECT a2.id FROM app_link_apply a2
                 WHERE a2.site_url = l.url AND a2.status = 'approved'
                 ORDER BY a2.id DESC LIMIT 1
             )
             WHERE l.email = ''"
        );
        foreach ($links as $link) {
            // 申请邮箱曾经经过 xssClean，恢复为原文后再校验和保存。
            $email = trim(html_entity_decode((string)$link['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                db()->update('app_link', ['email' => $email], "id = ? AND email = ''", [(int)$link['id']]);
            }
        }
    }
    app_schema_touch('link_email');
    $done = true;
}

/**
 * 确保 app_link_apply 存在 site_avatar 列（提交友链申请时自动补列，老库兼容）
 */
function ensureLinkApplyColumns() {
    static $done = false;
    if ($done) {
        return;
    }
    if (app_schema_fresh('link_apply_cols')) { $done = true; return; }
    $done = true;
    try {
        $pdo = db()->getPdo();
        $cols = [];
        $stmt = $pdo->query('SHOW COLUMNS FROM `app_link_apply`');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[strtolower((string)($row['Field'] ?? ''))] = true;
        }
        if (!isset($cols['site_avatar'])) {
            $pdo->exec("ALTER TABLE `app_link_apply` ADD COLUMN `site_avatar` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '头像直链' AFTER `site_description`");
        }
        app_schema_touch('link_apply_cols');
    } catch (Throwable $e) {
        error_log('ensureLinkApplyColumns failed: ' . $e->getMessage());
    }
}

/**
 * 获取赞助商列表
 */
function getSponsors($onlyVisible = true) {
    try {
        $sql = "SELECT * FROM app_sponsor";
        if ($onlyVisible) {
            $sql .= " WHERE status = 1";
        }
        $sql .= " ORDER BY sort_order DESC, id ASC";
        return db()->fetchAll($sql);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取分类列表
 */
function getCategories() {
    try {
        return db()->fetchAll("SELECT * FROM app_category ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取最新文章
 */
function getLatestArticles($limit = 5) {
    try {
        return db()->fetchAll(
            "SELECT id, title, slug, created_at FROM app_article WHERE status = 'published' ORDER BY created_at DESC LIMIT ?",
            [$limit]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取热门文章
 */
function getHotArticles($limit = 5) {
    try {
        return db()->fetchAll(
            "SELECT id, title, slug, views, created_at FROM app_article WHERE status = 'published' ORDER BY views DESC LIMIT ?",
            [$limit]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 标签计数（侧栏/底部/标签页共用，消除三处重复 SQL）。
 * 标签为 CSV 列、无法 SQL 聚合去重：正数限制读取，0 表示完整统计，PHP 侧 explode + arsort，
 * 当次请求按 $limit 做静态缓存，同一请求多次调用只查一次库。
 * 返回 ['tag' => 篇数]（按篇数降序）。
 */
function getTagCounts($limit = 2000) {
    static $cache = [];
    $limit = (int)$limit <= 0 ? 0 : min(5000, (int)$limit);
    if (isset($cache[$limit])) {
        return $cache[$limit];
    }
    $counts = [];
    try {
        $rows = db()->fetchAll(
            "SELECT tags FROM app_article WHERE status = 'published' AND tags != ''" . ($limit > 0 ? " LIMIT " . $limit : '')
        );
        foreach ($rows as $row) {
            foreach (explode(',', (string)($row['tags'] ?? '')) as $tag) {
                $tag = trim($tag);
                if ($tag !== '') {
                    $counts[$tag] = ($counts[$tag] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
    } catch (Throwable $e) {
        $counts = [];
    }
    $cache[$limit] = $counts;
    return $counts;
}

/**
 * 获取创作日历数据
 * 按天聚合已发布文章，返回 ['Y-m-d' => 篇数]
 */
function getArticleCalendarDays() {
    static $days = null;
    if ($days !== null) {
        return $days;
    }
    $days = [];
    try {
        $rows = db()->fetchAll(
            "SELECT DATE(created_at) AS d, COUNT(*) AS c
             FROM app_article
             WHERE status = 'published'
             GROUP BY DATE(created_at)"
        );
        foreach ($rows as $row) {
            if (!empty($row['d'])) {
                $days[$row['d']] = (int)$row['c'];
            }
        }
    } catch (Throwable $e) {
        $days = [];
    }
    return $days;
}

/**
 * 获取运行天数
 */
function getRunningDays() {
    $startDate = getSetting('site_start_date', date('Y-m-d'));
    $start = strtotime($startDate);
    $now = siteTime();
    return max(0, floor(($now - $start) / 86400));
}

/**
 * 获取站点访问人数
 */
function getVisitorCount() {
    try {
        return (int) getSetting('site_visitor_count', 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 格式化日期
 */
function formatDate($date) {
    return date('Y-m-d H:i', applyTimeOffset($date));
}

/**
 * 时间友好显示
 */
function timeAgo($date) {
    $time = applyTimeOffset($date);
    $now = siteTime();
    $diff = $now - $time;
    
    if ($diff < 60) {
        return '刚刚';
    } elseif ($diff < 3600) {
        return floor($diff / 60) . '分钟前';
    } elseif ($diff < 86400) {
        return floor($diff / 3600) . '小时前';
    } elseif ($diff < 604800) {
        return floor($diff / 86400) . '天前';
    } elseif ($diff < 2592000) {
        return floor($diff / 604800) . '周前';
    } elseif ($diff < 31536000) {
        return floor($diff / 2592000) . '个月前';
    } else {
        return floor($diff / 31536000) . '年前';
    }
}

/**
 * 生成文章摘要
 */
function getExcerpt($content, $length = 30) {
    // 去除HTML标签；历史数据库正文可能保存了 HTML 实体（&amp; 等），
    // 这里先还原成原文，调用方输出时再做一次 e()，避免双重转义。
    $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // 去除多余空白
    $text = preg_replace('/\s+/', ' ', $text);
    // 截取
    if (mb_strlen($text) > $length) {
        return mb_substr($text, 0, $length) . '...';
    }
    return $text;
}

/**
 * 格式化文章正文用于前台显示
 *
 * 后台 textarea 是纯文本输入，换行符 \n 在 HTML 中会被折叠为空白，
 * 导致排版丢失。此函数检测内容是否已含块级 HTML 标签：
 * - 是：视为已结构化 HTML，原样返回（保留作者写的 <p>/<h2>/style 等）
 * - 否：纯文本中的有效 Markdown 表格按 Markdown 渲染；其余按空行拆段，
 *       段内单换行转 <br>，保留行内标签（<strong>/<a> 等）
 *
 * 不修改数据库内容，仅在前台渲染时处理。
 */
function formatArticleContent($content) {
    if ($content === '' || $content === null) {
        return '';
    }
    // H1: 富文本统一走 Security::xssCleanHtml 白名单过滤（防后台存储型 XSS 直通前台）
    if (preg_match('/<\/?(p|div|section|article|h[1-6]|ul|ol|li|dl|dt|dd|blockquote|pre|table|thead|tbody|tfoot|tr|td|th|caption|hr|figure|figcaption|details|summary)\b/i', $content)) {
        if (class_exists('Security') && method_exists('Security', 'xssCleanHtml')) {
            return Security::xssCleanHtml($content);
        }
        return $content;
    }
    // 默认数据库模式也可能粘贴 Markdown 表格。只识别无 HTML 的正文，
    // 避免把旧文章已有的 HTML 标签当成 Markdown 转义或改变其结构。
    if (strpos($content, '|') !== false && !preg_match('/<[^>]*>/', $content)) {
        // 数据库 HTML 净化器已编码文本实体，交给 Markdown 前还原一次，
        // 再由 Markdown 统一转义，防止 &amp; 等内容被重复编码。
        $tableSource = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tableDocument = Markdown::renderIfContainsTable($tableSource);
        if ($tableDocument !== null) {
            return $tableDocument;
        }
    }
    // 纯文本或仅含行内标签：按空行分段
    $content = trim($content);
    if ($content === '') {
        return '';
    }
    $paragraphs = preg_split('/\n\s*\n+/', $content);
    $html = '';
    foreach ($paragraphs as $p) {
        $p = trim($p);
        if ($p === '') {
            continue;
        }
        // H1: 行内标签先过白名单再转 <br>，防 <a href=javascript:>/<img onerror> 等行内 XSS
        if (class_exists('Security') && method_exists('Security', 'xssCleanHtml')) {
            $p = Security::xssCleanHtml($p);
        }
        // 段内单换行转 <br>（nl2br 保留已有的行内 HTML 标签）
        $p = nl2br($p);
        $html .= '<p>' . $p . '</p>' . "\n";
    }
    if (class_exists('Security') && method_exists('Security', 'xssCleanHtml')) {
        return Security::xssCleanHtml($html);
    }
    return $html;
}

/** Render an article body from its legacy database HTML or Markdown source. */
function renderArticleContent(array $article) {
    return ArticleContent::render($article);
}

/** Return normalized article text for excerpts, reading time and AI features. */
function getArticlePlainText(array $article) {
    return ArticleContent::plainText($article);
}

/**
 * 截取字符串
 */
function truncate($string, $length = 100, $suffix = '...') {
    if (mb_strlen($string) > $length) {
        return mb_substr($string, 0, $length) . $suffix;
    }
    return $string;
}

/**
 * 格式化文件大小（KB/MB/GB）。
 * gallery.php 与 admin/gallery.php 的本地副本已收敛到此，新增调用请直接用它。
 */
function formatFileSize($bytes) {
    $bytes = max(0, (int)$bytes);
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' B';
}

/**
 * 生成分页HTML
 */
function pagination($currentPage, $totalPages, $urlPattern = '/?page=%d') {
    if ($totalPages <= 1) {
        return '';
    }

    // 分页 href 统一转义：urlPattern 可能含调用方拼入的参数，sprintf 后整体 e() 防属性注入
    $pageUrl = function ($p) use ($urlPattern) {
        return e(sprintf($urlPattern, $p));
    };

    $html = '<div class="pagination">';

    // 上一页
    if ($currentPage > 1) {
        $html .= '<a href="' . $pageUrl($currentPage - 1) . '" class="page-link">&lt;</a>';
    }

    // 页码
    $start = max(1, $currentPage - 2);
    $end = min($totalPages, $currentPage + 2);

    if ($start > 1) {
        $html .= '<a href="' . $pageUrl(1) . '" class="page-link">1</a>';
        if ($start > 2) {
            $html .= '<span class="page-ellipsis">...</span>';
        }
    }

    for ($i = $start; $i <= $end; $i++) {
        if ($i === $currentPage) {
            $html .= '<span class="page-link active">' . $i . '</span>';
        } else {
            $html .= '<a href="' . $pageUrl($i) . '" class="page-link">' . $i . '</a>';
        }
    }

    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $html .= '<span class="page-ellipsis">...</span>';
        }
        $html .= '<a href="' . $pageUrl($totalPages) . '" class="page-link">' . $totalPages . '</a>';
    }

    // 下一页
    if ($currentPage < $totalPages) {
        $html .= '<a href="' . $pageUrl($currentPage + 1) . '" class="page-link">&gt;</a>';
    }
    
    $html .= '</div>';
    
    return $html;
}

/**
 * 生成URL友好的slug
 */
function generateSlug($title) {
    $slug = mb_strtolower($title);
    $slug = preg_replace('/[^\w\s-]/u', '', $slug);
    $slug = preg_replace('/[\s-]+/', '-', $slug);
    $slug = trim($slug, '-');
    
    if (empty($slug)) {
        $slug = date('Y-m-d') . '-' . uniqid();
    }
    
    // 检查是否已存在
    $originalSlug = $slug;
    $counter = 1;
    
    try {
        while (db()->fetchColumn("SELECT COUNT(*) FROM app_article WHERE slug = ?", [$slug]) > 0) {
            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }
    } catch (Throwable $e) {
        // 忽略
    }
    
    return $slug;
}

/**
 * 判断当前请求是否为 HTTPS（兼容反向代理 / CDN 转发）。
 * 与 config.php、api 等处的判断逻辑保持一致，避免各处重复且不一致的检测。
 */
function app_is_https() {
    return Security::isHttps();
}

/**
 * 公共页面条件会话：
 * - 携带会话 Cookie / 记住登录 Cookie，或非 GET/HEAD 请求（表单提交）：正常开启会话；
 * - 匿名 GET：不开启会话，响应不带 Set-Cookie，可使用源站页面缓存。
 * 返回 true 表示会话已开启。
 *
 * 携带 remember_token 的访客视为非匿名，会开启会话并尝试自动登录，
 * 因此其响应为私有、不进共享缓存。
 */
function app_session_start() {
    $started = false;
    if (session_status() === PHP_SESSION_ACTIVE) {
        $started = true;
    } else {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $hasRemember = !empty($_COOKIE['remember_token']);
        if (isset($_COOKIE[session_name()]) || $hasRemember || ($method !== 'GET' && $method !== 'HEAD')) {
            $started = (bool)session_start();
        }
    }
    if ($started) {
        app_attempt_remember_login();
        // 会话超时：前台超时仅清会话降级为匿名，不强制跳转（由 requireLogin/requireAdmin 负责跳转）
        app_check_session_timeout();
    }
    // 维护模式统一在这里拦截：所有前台页面都会调用本函数，
    // 而后台页面用的是原生 session_start()，因此后台天然豁免。
    app_maintenance_guard();
    return $started;
}

/**
 * 维护模式守卫。
 *
 * 后台「维护模式」开关此前只是个存了不用的设置项，这里让它真正生效：
 * - 已登录的管理员放行（否则没人能进去关掉维护）；
 * - 后台、API、静态资源、登录/注册/资料页放行（管理员需要能登录）；
 * - 其余前台请求返回 503 + Retry-After，避免搜索引擎把维护页当成正式内容收录。
 */
function app_maintenance_guard() {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    if (PHP_SAPI === 'cli') {
        return;
    }
    if (getSetting('site_maintenance', '0') !== '1') {
        return;
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    foreach (['/admin/', '/api/', '/assets/', '/cache/'] as $prefix) {
        if (strpos($script, $prefix) !== false) {
            return;
        }
    }
    if (in_array(basename($script), ['login.php', 'logout.php', 'register.php', 'profile.php'], true)) {
        return;
    }
    if (isLoggedIn() && isAdmin()) {
        return;
    }

    app_render_maintenance_page();
}

/**
 * 输出维护页（自包含，不依赖模板）并以 503 结束请求。
 */
function app_render_maintenance_page() {
    $siteName = getSetting('site_name', '我的博客');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(503);
    header('Retry-After: 3600');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>站点维护中 - <?php echo e($siteName); ?></title>
<style>
  :root { --primary: #e45757; --bg: #f7f6f3; --card: #fff; --text: #22262a; --muted: #79838c; --border: #dcdad3; }
  @media (prefers-color-scheme: dark) {
    :root { --primary: #ef7a70; --bg: #15181a; --card: #202428; --text: #e9ebed; --muted: #7f8991; --border: #33393f; }
  }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
         padding: 24px; background: var(--bg); color: var(--text);
         font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif; }
  .box { width: 100%; max-width: 460px; padding: 40px 32px; text-align: center;
         background: var(--card); border: 1px solid var(--border); border-radius: 14px;
         box-shadow: 0 14px 34px rgba(30, 34, 38, 0.08); }
  .badge { display: inline-block; margin-bottom: 18px; padding: 5px 12px; border-radius: 999px;
           background: rgba(228, 87, 87, 0.10); color: var(--primary); font-size: 0.8rem; font-weight: 700; letter-spacing: 0.04em; }
  h1 { margin: 0 0 12px; font-size: 1.35rem; }
  p { margin: 0 0 8px; color: var(--muted); line-height: 1.8; font-size: 0.94rem; }
  .hint { margin-top: 22px; font-size: 0.82rem; color: var(--muted); }
</style>
</head>
<body>
  <div class="box">
    <div class="badge">503 · MAINTENANCE</div>
    <h1><?php echo e($siteName); ?> 正在维护</h1>
    <p>站长正在对站点进行更新，稍后就会恢复访问。</p>
    <p>带来不便，敬请谅解。</p>
    <div class="hint">RSS 与站点地图仍然可用</div>
  </div>
</body>
</html>
    <?php
    exit;
}

/**
 * 身份校验降级标记（请求级）。
 *
 * 背景：currentUser() 在数据库抖动时只能返回 null，而“账号已删除/被禁用”同样返回 null。
 * 若不区分，一次连接中断就会让 requireLogin() 清空会话——所有在线用户被强制登出，
 * 且 remember_token 一并失效。这里用请求级标记把“依赖故障”与“身份失效”分开。
 *
 * @param bool|null $set 传入 true/false 设置状态，null 表示仅读取
 */
function app_auth_degraded($set = null) {
    if ($set !== null) {
        $GLOBALS['app_auth_degraded'] = (bool)$set;
    }
    return !empty($GLOBALS['app_auth_degraded']);
}

/**
 * 依赖不可用时的降级页：503 + Retry-After，但保留会话，提示稍后刷新。
 * 与维护页分开，便于日志/监控区分「主动维护」与「依赖故障」。
 */
function app_render_unavailable_page($message = '', $retrySeconds = 5) {
    $siteName = getSetting('site_name', '我的博客');
    $message = $message !== '' ? $message : '站点正在连接数据库，请稍后刷新重试。';

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(503);
    header('Retry-After: ' . max(1, (int)$retrySeconds));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>服务暂时不可用 - ' . e($siteName) . '</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'font-family:ui-sans-serif,system-ui,"Microsoft YaHei",sans-serif;background:#f7f6f3;color:#22262a;padding:24px}'
        . '.box{max-width:420px;padding:36px 28px;text-align:center;background:#fff;border:1px solid #dcdad3;border-radius:14px}'
        . 'h1{margin:0 0 10px;font-size:1.25rem}p{margin:0;color:#79838c;line-height:1.8;font-size:.94rem}</style>'
        . '</head><body><div class="box"><h1>服务暂时不可用</h1><p>' . e($message) . '</p></div></body></html>';
    exit;
}

/**
 * 尝试通过 remember_token Cookie 自动登录（“记住我”）。
 *
 * - 已登录或无 Cookie 时直接返回；
 * - 命中数据库中启用状态的用户后写入会话，并轮换令牌（旧 Cookie 失效），
 *   降低令牌被盗用后的可重放窗口；
 * - 需要一个已开启的会话；若尚未开启会先行开启。
 *
 * 返回 true 表示已成功自动登录。
 */
function app_attempt_remember_login() {
    if (isLoggedIn()) {
        return true;
    }
    $raw = isset($_COOKIE['remember_token']) ? (string)$_COOKIE['remember_token'] : '';
    // 本站令牌由 Security::randomString(32) 生成，为 32 位十六进制；做基本格式校验避免无谓查询
    if ($raw === '' || !preg_match('/^[a-f0-9]{16,128}$/i', $raw)) {
        return false;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (headers_sent() || !session_start()) {
            return false;
        }
    }

    try {
        $hashed = hash('sha256', $raw);
        $user = db()->fetchOne(
            "SELECT * FROM app_admin WHERE remember_token = ? AND status = 1",
            [$hashed]
        );
    } catch (Throwable $e) {
        return false;
    }

    if (!$user) {
        return false;
    }

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['is_admin'] = ($user['role'] === 'admin');
    // remember 自动登录视为新的登录起点（仍受绝对上限约束）
    $_SESSION['login_time'] = time();
    $_SESSION['last_activity'] = time();
    app_store_session_password((string)$user['password']);

    // 防会话固定
    session_regenerate_id(true);

    // 轮换令牌：旧 Cookie 立即失效
    try {
        $newToken = Security::randomString(32);
        db()->update('app_admin', ['remember_token' => hash('sha256', $newToken)], 'id = ?', [$user['id']]);
        if (!headers_sent()) {
            setcookie('remember_token', $newToken, [
                'expires'  => time() + 30 * 86400,
                'path'     => '/',
                'httponly' => true,
                'secure'   => app_is_https(), // 同时支持本地 HTTP 与 HTTPS 部署
                'samesite' => 'Lax'
            ]);
        }
    } catch (Throwable $e) {
        // 令牌轮换失败不影响本次登录
    }

    return true;
}

/**
 * 页面包含按客户端 IP 派生的 CSRF 令牌，必须禁止 CDN/代理共享 HTML。
 * 匿名页面仍可使用 PageCache：每次回源时将占位符替换为当前访客的令牌。
 * 保留历史参数以兼容现有调用，但不再输出共享缓存 TTL。
 */
function app_public_cache_headers($sMaxage = 600, $swr = 3600) {
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: private, no-cache');
}

/**
 * 实时页面缓存头：禁止一切共享缓存（CDN/代理），浏览器每次回源校验。
 * 用于包含用户实时数据的页面：文章页（评论、点赞状态、点赞数）、留言板等。
 * 这些页面的内容对每位访客都可能不同（点赞按 IP 区分），绝不进边缘缓存。
 */
function app_no_cache_headers() {
    // 已启动源站页面缓存的页面（如空标签结果）必须同时阻止落盘，
    // 仅设置响应头不会影响 PageCache 的文件写入。
    if (class_exists('PageCache', false)) {
        PageCache::disable();
    }
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: private, no-cache');
}

/**
 * 会话超时策略：空闲 30 分钟 / 绝对 8 小时（B组方案，主管落地）
 * - login_time：本次登录起点（密码登录 / OAuth / remember 自动登录均重置）；
 * - last_activity：每次通过检查的请求刷新；
 * - 绝对超时不随活动刷新，空闲超时每次请求刷新。
 */
if (!defined('APP_SESSION_IDLE_TIMEOUT')) {
    define('APP_SESSION_IDLE_TIMEOUT', 1800);
}
if (!defined('APP_SESSION_ABSOLUTE_TIMEOUT')) {
    define('APP_SESSION_ABSOLUTE_TIMEOUT', 28800);
}

/**
 * 校验会话是否因空闲/绝对超时而失效。有效时刷新 last_activity 并返回 true；
 * 超时时清会话 + 失效 remember_token + 销毁会话并返回 false。
 */
function app_check_session_timeout() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return true;
    }
    if (empty($_SESSION['user_id'])) {
        return true;
    }
    $now = time();
    // 老会话升级兼容：缺时间戳时从本次请求起算，不直接踢出
    if (!isset($_SESSION['last_activity']) || !isset($_SESSION['login_time'])) {
        if (!isset($_SESSION['login_time'])) {
            $_SESSION['login_time'] = $now;
        }
        $_SESSION['last_activity'] = $now;
        return true;
    }
    $last = (int)$_SESSION['last_activity'];
    $loginTime = (int)$_SESSION['login_time'];
    if (($now - $last > APP_SESSION_IDLE_TIMEOUT) || ($now - $loginTime > APP_SESSION_ABSOLUTE_TIMEOUT)) {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid > 0) {
            try {
                db()->update('app_admin', ['remember_token' => null], 'id = ?', [$uid]);
            } catch (Throwable $e) { /* 忽略 */ }
        }
        $_SESSION = [];
        if (!headers_sent() && isset($_COOKIE['remember_token'])) {
            setcookie('remember_token', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'secure' => app_is_https(), 'samesite' => 'Lax']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        return false;
    }
    $_SESSION['last_activity'] = $now;
    return true;
}

/**
 * 检查是否已登录
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && $_SESSION['user_id'] > 0;
}

/**
 * 会话密码指纹：密码变更后让其它已登录会话失效，无需新增数据库字段。
 */
function app_password_fingerprint($passwordHash) {
    return hash_hmac('sha256', (string)$passwordHash, SECRET_KEY);
}

/**
 * 登录成功 / 本人改密后，把当前密码哈希指纹写入会话。
 */
function app_store_session_password($passwordHash) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['password_fingerprint'] = app_password_fingerprint($passwordHash);
    }
}

/**
 * 校验会话是否仍对应当前密码。老会话缺少指纹时按当前密码补写一次（平滑升级）。
 * 密码已在其它设备/后台被修改时，立即清空会话并返回 false。
 */
/**
 * 修改管理员密码后，吊销其关联 Agent 的 API 令牌。
 * 失败只记录日志，不阻断密码更新；旧令牌仍受账号/Agent 状态校验。
 */
function app_revoke_agent_tokens_for_admin($adminId) {
    $adminId = (int)$adminId;
    if ($adminId <= 0) {
        return;
    }
    try {
        if (!db()->tableExists('app_agent')) {
            return;
        }
        db()->update('app_agent', [
            'token_hash' => '',
            'token_enc' => null,
            'token_hint' => '',
        ], 'admin_id = ?', [$adminId]);
    } catch (Throwable $e) {
        error_log('revoke agent tokens failed for admin ' . $adminId . ': ' . $e->getMessage());
    }
}

function app_validate_session_password($passwordHash) {
    if (!isset($_SESSION['password_fingerprint'])) {
        app_store_session_password($passwordHash);
        return true;
    }
    if (!hash_equals((string)$_SESSION['password_fingerprint'], app_password_fingerprint($passwordHash))) {
        $_SESSION = [];
        if (!headers_sent() && isset($_COOKIE['remember_token'])) {
            setcookie('remember_token', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'secure' => true, 'samesite' => 'Lax']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        return false;
    }
    return true;
}

/**
 * 检查是否是管理员
 *
 * 为防"管理员被降权/禁用后既有会话仍持有完全权限"（此前最长可保留 2 小时），
 * 后台身份以 60 秒为 TTL 周期对照数据库复核一次：
 * - role 不再是 admin → 本次请求起收回管理员权限（保留登录态）；
 * - status != 1（被禁用）→ 直接踢出登录（清空会话并失效 remember_token）；
 * - 查询失败（数据库抖动）→ 维持现状态，不误伤。
 *
 * @param bool $force 为 true 时跳过 TTL 直接查库（高危动作：备份导入/改角色前调用）
 */
function isAdmin($force = false) {
    if (empty($_SESSION['is_admin']) || $_SESSION['is_admin'] !== true || empty($_SESSION['user_id'])) {
        return false;
    }
    if ($force || empty($_SESSION['_admin_checked_at']) || $_SESSION['_admin_checked_at'] < time() - 60) {
        $_SESSION['_admin_checked_at'] = time();
        try {
            $u = db()->fetchOne("SELECT role, status, password FROM app_admin WHERE id = ? LIMIT 1", [$_SESSION['user_id']]);
        } catch (Throwable $e) {
            $u = null;
        }
        if (is_array($u)) {
            if (!app_validate_session_password((string)($u['password'] ?? ''))) {
                return false;
            }
            if (isset($u['role']) && $u['role'] !== 'admin') {
                // 已降权：立即收回管理员权限
                $_SESSION['is_admin'] = false;
                $_SESSION['role'] = $u['role'];
            }
            if (isset($u['status']) && (int)$u['status'] !== 1) {
                // 账号被禁用：踢出登录
                try {
                    db()->update('app_admin', ['remember_token' => null], 'id = ?', [$_SESSION['user_id']]);
                } catch (Throwable $e) { /* 忽略 */ }
                $_SESSION = [];
            }
        } elseif ($u === false) {
            // 账号已被删除（fetchOne 无记录时返回 false，注意与"查询异常"的 null 区分）：
            // 必须立即失效会话，否则被删除的管理员在会话有效期内仍持有全部后台权限
            try {
                db()->update('app_admin', ['remember_token' => null], 'id = ?', [$_SESSION['user_id']]);
            } catch (Throwable $e) { /* 忽略 */ }
            $_SESSION = [];
        }
    }
    return isset($_SESSION['is_admin']) && $_SESSION['is_admin'] === true;
}

/**
 * 获取当前用户信息（请求级 memo：一页内 header/sidebar/article 多次调用只查一次库）。
 */
function currentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    static $memo = null;
    static $memoUid = 0;
    $uid = (int)$_SESSION['user_id'];
    if ($memo !== null && $memoUid === $uid) {
        return $memo;
    }

    try {
        // 列表/侧栏仅需展示字段，避免 SELECT * 把大字段带进内存
        // 注意：profile/评论回复依赖 email，上传依赖 username，勿精简掉
        $u = db()->fetchOne("SELECT id, username, nickname, avatar, bio, website, email, role, status, password FROM app_admin WHERE id = ? LIMIT 1", [$uid]);
        // fetchOne 无记录时返回 false（注意与"查询异常"的 null/异常区分）：视为会话失效
        // fetchOne() 无记录时返回 false → 账号确实已删除；
        // 返回 null/非数组属异常路径 → 标记降级，不能当作“账号已删除”去清会话。
        if (!is_array($u)) {
            if ($u === null) {
                app_auth_degraded(true);
                error_log('currentUser: 查询返回非预期空值，按依赖降级处理');
            }
            $memo = null;
            $memoUid = $uid;
            return null;
        }
        // 禁用/待审账号立即失效会话，不再提供任何身份
        if ((int)$u['status'] !== 1) {
            $memo = null;
            $memoUid = $uid;
            return null;
        }
        if (!app_validate_session_password((string)($u['password'] ?? ''))) {
            $memo = null;
            $memoUid = $uid;
            return null;
        }
        // 密码哈希只用于会话指纹，不能留在 currentUser() 的返回数组里。
        unset($u['password']);
        $memo = $u;
        $memoUid = $uid;
        return $u;
    } catch (Throwable $e) {
        // 关键：不能静默返回 null 让上层当成“用户已失效”，否则数据库抖动会清空会话。
        app_auth_degraded(true);
        error_log('currentUser: 身份查询失败，按依赖降级处理（保留会话）: ' . $e->getMessage());
        return null;
    }
}

/**
 * 要求登录
 */
function requireLogin() {
    if (!isLoggedIn()) {
        app_attempt_remember_login();
    }
    // 会话空闲/绝对超时：超时后视为未登录，跳登录页（msg=timeout 提示重新登录）
    if (isLoggedIn() && !app_check_session_timeout()) {
        Security::redirect('/login.php?msg=timeout');
    }
    if (!isLoggedIn()) {
        Security::redirect('/login.php');
    }
    // 会话存在但账号已被删除/禁用时，currentUser() 返回 null：清会话后跳登录，
    // 避免 requireLogin 放行后下游 currentUser() 为 null 造成逻辑混乱
    if (currentUser() === null) {
        // 先区分“依赖故障”与“账号失效”：故障时保住会话并回 503，
        // 否则一次数据库抖动就会把所有在线用户（含站长）踢下线。
        if (app_auth_degraded()) {
            error_log('requireLogin: 身份依赖不可用，保留会话并降级为 503 uri=' . ($_SERVER['REQUEST_URI'] ?? ''));
            app_render_unavailable_page();
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        Security::redirect('/login.php');
    }
}

/**
 * 要求管理员权限：失败时跳登录页（而非首页）并记录日志，便于审计越权访问。
 */
function requireAdmin() {
    if (!isLoggedIn()) {
        app_attempt_remember_login();
    }
    // 后台同样受空闲/绝对超时约束
    if (isLoggedIn() && !app_check_session_timeout()) {
        Security::redirect('/login.php?msg=timeout');
    }
    if (!isAdmin()) {
        error_log('requireAdmin denied for ip=' . Security::getClientIp() . ' uri=' . ($_SERVER['REQUEST_URI'] ?? ''));
        Security::redirect('/login.php');
    }
}

/**
 * 高危动作强制复核：备份导入/改角色/改状态前调用，跳过 60s 缓存直接查库。
 * 防止降权/禁用后 60s 窗口内仍执行破坏性操作。
 */
function requireFreshAdmin() {
    if (!isLoggedIn()) {
        app_attempt_remember_login();
    }
    if (isLoggedIn() && !app_check_session_timeout()) {
        Security::redirect('/login.php?msg=timeout');
    }
    if (!isAdmin(true)) {
        error_log('requireFreshAdmin denied for ip=' . Security::getClientIp() . ' uri=' . ($_SERVER['REQUEST_URI'] ?? ''));
        Security::redirect('/login.php');
    }
}

/**
 * 校验统计代码是否仅包含允许的标签与域名
 */
function isValidAnalyticsCode($code) {
    if (trim($code) === '') {
        return true;
    }

    $allowedDomains = [
        'www.google-analytics.com',
        'www.googletagmanager.com',
        'ssl.google-analytics.com',
        'hm.baidu.com',
        'static.cloudflareinsights.com',
        'analytics.umami.is',
        'plausible.io',
        'scripts.simpleanalyticscdn.com',
        'queue.simpleanalyticscdn.com',
    ];

    // 只允许这些标签
    $allowedTags = '<script><noscript><img><iframe><div><span>';
    $cleaned = strip_tags($code, $allowedTags);
    if ($cleaned !== $code) {
        return false;
    }

    // 拒绝 iframe srcdoc：HTML 实体会在浏览器里被还原成标签，
    // 形如 srcdoc="&lt;script src='...'&gt;&lt;/script&gt;" 可以绕过下面的
    // src 域名白名单并执行任意脚本。srcdoc 在统计代码中没有合法用途。
    if (preg_match('/\bsrcdoc\s*=/iu', $code)) {
        return false;
    }

    // 拒绝内联脚本事件处理器
    if (preg_match('/\s*on\w+\s*=/iu', $code)) {
        return false;
    }

    // 拒绝 style 内嵌 XSS 向量（expression/behavior/-moz-binding/伪协议/@import）
    if (preg_match('/expression\s*\(|javascript\s*:|vbscript\s*:|behavior\s*:|-moz-binding|@import|@charset/iu', $code)) {
        return false;
    }

    // src 规范化：解码实体 + 剥离控制字符 + 反斜杠归一，防白名单绕过
    $normalizeSrc = function ($u) {
        $u = trim(html_entity_decode((string)$u, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $u = (string)preg_replace('/[\x00-\x20]+/', '', $u);
        $u = str_replace('\\', '/', $u);
        return trim($u);
    };

    // 标签必须成对闭合：只有开始标签（如 <script src="//evil/x.js">）时，
    // 下面的 script 正则会一个都匹配不到，从而整体跳过域名白名单，
    // 而浏览器依然会加载并执行这个外部脚本。
    $scriptOpenCount = preg_match_all('/<script\b/iu', $code);
    $scriptCloseCount = preg_match_all('/<\/script\s*>/iu', $code);
    if ($scriptOpenCount !== $scriptCloseCount) {
        return false;
    }

    // src 提取：引号闭合优先（防 //evil 切断与引号逃逸），无引号才按空白/>截断
    $extractSrc = function ($tag) {
        if (preg_match('/src\s*=\s*"([^"]*)"/iu', $tag, $m)) {
            return trim($m[1]);
        }
        if (preg_match("/src\s*=\s*'([^']*)'/iu", $tag, $m)) {
            return trim($m[1]);
        }
        if (preg_match('/src\s*=\s*([^\s>]+)/iu', $tag, $m)) {
            return trim($m[1]);
        }
        return null;
    };

    // 检查 script 标签
    if (preg_match_all('/<script\b[^>]*>([\s\S]*?)<\/script>/iu', $code, $matches)) {
        foreach ($matches[0] as $scriptTag) {
            $raw = $extractSrc($scriptTag);
            if ($raw === null || $raw === '') {
                return false; // 拒绝无 src 的内联脚本
            }
            $url = $normalizeSrc($raw);
            $host = parse_url($url, PHP_URL_HOST);
            if (!$host || !in_array(strtolower($host), $allowedDomains, true)) {
                return false;
            }
        }
    }

    // 检查 img 标签
    if (preg_match_all('/<img\b[^>]*>/iu', $code, $matches)) {
        foreach ($matches[0] as $imgTag) {
            $raw = $extractSrc($imgTag);
            if ($raw === null || $raw === '') {
                return false;
            }
            $url = $normalizeSrc($raw);
            $host = parse_url($url, PHP_URL_HOST);
            if (!$host || !in_array(strtolower($host), $allowedDomains, true)) {
                return false;
            }
        }
    }

    // 检查 iframe 标签
    if (preg_match_all('/<iframe\b[^>]*>/iu', $code, $matches)) {
        foreach ($matches[0] as $iframeTag) {
            $raw = $extractSrc($iframeTag);
            if ($raw === null || $raw === '') {
                return false;
            }
            $url = $normalizeSrc($raw);
            $host = parse_url($url, PHP_URL_HOST);
            if (!$host || !in_array(strtolower($host), $allowedDomains, true)) {
                return false;
            }
        }
    }

    return true;
}

/**
 * OAuth 登录 URL 公共构造器（GitHub/GitCode/Gitee/LINUX DO 共用，消除多份复制）。
 * $provider: 'github' | 'gitcode' | 'gitee' | 'linuxdo'；$cfg 可覆盖 scope/authorize_url/callback 等。
 * 各渠道差异：client_id 配置键、state 会话键、回调页、授权地址、默认 scope、response_type。
 * state 统一存 ['token','expires'] 结构（10 分钟有效），与各回调页的校验逻辑对齐；
 * 传入 $cfg['bind_uid'] 时额外记录绑定意图（个人中心「绑定第三方账号」用）。
 */
function getOAuthLoginUrl($provider, $cfg = []) {
    $providers = [
        'github' => [
            'client_key' => 'github_client_id',
            'state_key' => 'github_oauth_state',
            'callback' => '/github-callback.php',
            'authorize_url' => 'https://github.com/login/oauth/authorize',
            'scope' => 'read:user user:email',
            'scope_setting' => null,
            'response_type' => null,
        ],
        'gitcode' => [
            'client_key' => 'gitcode_client_id',
            'state_key' => 'gitcode_oauth_state',
            'callback' => '/gitcode-callback.php',
            'authorize_url' => 'https://gitcode.com/oauth/authorize',
            'scope' => 'all_user',
            'scope_setting' => 'gitcode_oauth_scope',
            'response_type' => 'code',
        ],
        'gitee' => [
            'client_key' => 'gitee_client_id',
            'state_key' => 'gitee_oauth_state',
            'callback' => '/gitee-callback.php',
            'authorize_url' => 'https://gitee.com/oauth/authorize',
            'scope' => 'user_info',
            'scope_setting' => null,
            'response_type' => 'code',
        ],
        'linuxdo' => [
            'client_key' => 'linuxdo_client_id',
            'state_key' => 'linuxdo_oauth_state',
            'callback' => '/linuxdo-callback.php',
            'authorize_url' => 'https://connect.linux.do/oauth2/authorize',
            // connect.linux.do 支持 openid/profile/email 三个 scope；email 决定 userinfo 是否带邮箱
            'scope' => 'openid profile email',
            'scope_setting' => 'linuxdo_oauth_scope',
            'response_type' => 'code',
        ],
    ];
    if (!isset($providers[$provider])) {
        return '#';
    }
    $conf = array_merge($providers[$provider], (array)$cfg);
    $clientId = getSetting($conf['client_key'], '');
    if (empty($clientId)) {
        return '#';
    }
    // OAuth state 需写入会话并在回调中校验；站点对匿名 GET 不开会话（app_session_start 会跳过），
    // 此处确保会话已启动，否则 state 不落盘、回调 hash_equals 校验必然失败
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (function_exists('app_session_start')) {
            app_session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }
    $state = Security::randomString(32);
    $stateRecord = ['token' => $state, 'expires' => time() + 600];
    // 绑定意图：把发起绑定的账号写进 state 记录，回调只允许绑到该账号上
    $bindUid = (int)($conf['bind_uid'] ?? 0);
    if ($bindUid > 0) {
        $stateRecord['bind_uid'] = $bindUid;
    }
    $_SESSION[$conf['state_key']] = $stateRecord;
    $redirectUri = rtrim(SITE_URL, '/') . $conf['callback'];
    // scope 可后台配置的渠道（gitcode）留空回退默认值；$cfg['scope'] 可显式覆盖
    $scope = (string)($conf['scope'] ?? '');
    if (!empty($conf['scope_setting']) && !array_key_exists('scope', (array)$cfg)) {
        // scope 可后台配置，留空回退默认值（读取用户基础资料）
        $configured = getSetting($conf['scope_setting'], '');
        $scope = ($configured === '') ? $scope : $configured;
    }
    $params = [
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
    ];
    if (!empty($conf['response_type'])) {
        $params['response_type'] = $conf['response_type'];
    }
    $params['scope'] = $scope;
    $params['state'] = $state;
    return $conf['authorize_url'] . '?' . http_build_query($params);
}

/**
 * 获取 GitHub OAuth 登录 URL（兼容壳，逻辑见 getOAuthLoginUrl）
 */
function getGithubLoginUrl() {
    return getOAuthLoginUrl('github');
}

/**
 * 获取 GitCode OAuth 登录 URL（兼容壳，逻辑见 getOAuthLoginUrl）
 */
function getGitcodeLoginUrl() {
    return getOAuthLoginUrl('gitcode');
}

/**
 * 获取 Gitee OAuth 登录 URL（与 GitHub/GitCode 对齐：state 落会话 + 回调 hash_equals 校验）
 */
function getGiteeLoginUrl() {
    return getOAuthLoginUrl('gitee');
}

/**
 * 获取 LINUX DO OAuth 登录 URL（connect.linux.do，标准 OAuth2）
 */
function getLinuxdoLoginUrl() {
    return getOAuthLoginUrl('linuxdo');
}

/**
 * 生成「把第三方账号绑定到当前登录账号」的授权 URL。
 * 绑定意图写进 state 记录（bind_uid），回调据此校验发起人，
 * 既避免把第三方账号绑到别人的账号上，也避免绑定流程被当成登录/建号流程。
 */
function getOAuthBindUrl($provider, $userId) {
    return getOAuthLoginUrl($provider, ['bind_uid' => (int)$userId]);
}

/**
 * 第三方账号绑定渠道清单（个人中心渲染用）。
 * enabled 已综合「后台开关 + Client ID + Client Secret」三项，缺一不可。
 */
function getOAuthBindProviders() {
    return [
        'github' => [
            'label' => 'GitHub',
            'id_column' => 'github_id',
            'login_column' => 'github_username',
            'enabled' => getSetting('github_oauth_enabled', '0') === '1'
                && getSetting('github_client_id', '') !== ''
                && getSetting('github_client_secret', '') !== '',
        ],
        'gitcode' => [
            'label' => 'GitCode',
            'id_column' => 'gitcode_id',
            'login_column' => 'gitcode_username',
            'enabled' => getSetting('gitcode_oauth_enabled', '0') === '1'
                && getSetting('gitcode_client_id', '') !== ''
                && getSetting('gitcode_client_secret', '') !== '',
        ],
        'gitee' => [
            'label' => 'Gitee',
            'id_column' => 'gitee_id',
            'login_column' => 'gitee_username',
            'enabled' => getSetting('gitee_oauth_enabled', '0') === '1'
                && getSetting('gitee_client_id', '') !== ''
                && getSetting('gitee_client_secret', '') !== '',
        ],
        'linuxdo' => [
            'label' => 'LINUX DO',
            'id_column' => 'linuxdo_id',
            'login_column' => 'linuxdo_username',
            'enabled' => getSetting('linuxdo_oauth_enabled', '0') === '1'
                && getSetting('linuxdo_client_id', '') !== ''
                && getSetting('linuxdo_client_secret', '') !== '',
        ],
    ];
}

/**
 * 读取某账号的第三方绑定列。
 * 老站点未跑迁移脚本时列可能不存在：整体降级为空（页面显示「未绑定」），
 * 不因一次读失败让个人中心整页报错。
 */
function getOAuthBindings($userId) {
    $columns = [
        'github_id', 'github_username',
        'gitcode_id', 'gitcode_username',
        'gitee_id', 'gitee_username',
        'linuxdo_id', 'linuxdo_username',
    ];
    $select = implode(', ', array_map(static function ($column) {
        return '`' . $column . '`';
    }, $columns));
    try {
        $row = db()->fetchOne("SELECT {$select} FROM app_admin WHERE id = ? LIMIT 1", [(int)$userId]);
        return is_array($row) ? $row : [];
    } catch (Throwable $e) {
        error_log('getOAuthBindings: 绑定列读取失败（可能未执行 OAuth 升级脚本）: ' . $e->getMessage());
        return [];
    }
}

/**
 * 邮箱是否为第三方登录自动生成的占位地址（形如 user@github.local）。
 * 这类账号的密码是系统随机生成的、用户并不知道，不能当作解绑后的登录方式。
 */
function isPlaceholderEmail($email) {
    $email = strtolower(trim((string)$email));
    if ($email === '' || strpos($email, '@') === false) {
        return false;
    }
    foreach (['@github.local', '@gitcode.local', '@gitee.local', '@linuxdo.local'] as $suffix) {
        if (substr($email, -strlen($suffix)) === $suffix) {
            return true;
        }
    }
    return false;
}

/**
 * 账号是否设置了可用的登录密码。
 *
 * 第三方登录建号时 password 存空串（系统没有可用密码，用户也不知道），
 * 用户在个人中心设置密码后才写入真实 hash。空串是「无密码」的哨兵值，
 * 不能用「密码非空」反推用户知道密码（历史账号是随机 hash）。
 */
function accountHasUsablePassword($passwordHash) {
    return trim((string)$passwordHash) !== '';
}

/**
 * 解绑前的可用性检查：解绑后是否还剩可用的登录方式。
 * 返回空串表示允许；否则返回给用户看的原因。
 *
 * 判定规则：还有别的第三方账号绑定 → 允许；账号已设置登录密码 → 允许；
 * 否则解绑即锁死账号，拒绝并要求先设置密码。
 * $passwordHash 为 null 时（老调用方/无法读取）退回占位邮箱判断。
 *
 * 已知限制：早期 OAuth 建号存的是随机 hash，与用户自设密码无法区分，
 * 这类历史账号会被视为「已有密码」；新账号用空串标记，判断准确。
 */
function oauthUnbindBlockedReason($email, array $bindings, $provider, array $providers, $passwordHash = null) {
    if (!isset($providers[$provider])) {
        return '不支持的第三方账号';
    }
    foreach ($providers as $key => $def) {
        if ($key === $provider) {
            continue;
        }
        if (!empty($bindings[$def['id_column'] ?? ''])) {
            return '';
        }
    }
    $hasPassword = ($passwordHash === null) ? !isPlaceholderEmail($email) : accountHasUsablePassword($passwordHash);
    if ($hasPassword) {
        return '';
    }
    return '解绑后将没有可用的登录方式：请先在下方设置登录密码，或先绑定其它第三方账号';
}

/* ==================== 说说模块 ==================== */

/**
 * 确保说说表存在（首次访问自动创建）
 */
function ensureShuoshuoTables() {
    static $checked = false;
    if ($checked) return true;
    if (app_schema_fresh('shuoshuo')) { $checked = true; return true; }
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_shuoshuo` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `content` TEXT NOT NULL,
            `images` TEXT NOT NULL,
            `mood` VARCHAR(30) NOT NULL DEFAULT '',
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_status_created` (`status`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('shuoshuo');
        $checked = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureShuoshuoTables failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * 获取可见说说列表（前台用，分页）
 */
function getVisibleShuoshuo($limit = 10, $offset = 0) {
    ensureShuoshuoTables();
    try {
        return db()->fetchAll(
            "SELECT * FROM app_shuoshuo WHERE status = 1 ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [(int)$limit, (int)$offset]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取说说总数（前台可见）
 */
function getShuoshuoCount() {
    ensureShuoshuoTables();
    try {
        return db()->fetchColumn("SELECT COUNT(*) FROM app_shuoshuo WHERE status = 1") ?: 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 获取全部说说（后台管理用）
 */
function getAllShuoshuo() {
    ensureShuoshuoTables();
    try {
        return db()->fetchAll("SELECT * FROM app_shuoshuo ORDER BY created_at DESC, id DESC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 解析说说的图片字段（JSON 或换行分隔的 URL 列表）为索引数组
 */
function parseShuoshuoImages($images) {
    $raw = trim((string)$images);
    if ($raw === '') {
        return [];
    }
    // 历史说说图片经 xssClean 入库，URL 中的 & 会变成 &amp;；
    // 展示/编辑前统一还原一次，避免图片地址和编辑回填逐次累积转义。
    $normalize = static function ($value) {
        $url = trim((string)$value);
        if ($url === '') {
            return '';
        }
        return function_exists('diaryImageUrl')
            ? diaryImageUrl($url)
            : html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };

    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $urls = [];
        foreach ($decoded as $url) {
            $url = $normalize($url);
            if ($url !== '' && isValidImageUrl($url)) {
                $urls[] = $url;
            }
        }
        return $urls;
    }
    // 兼容后台「每行一个 URL」的输入格式
    $urls = [];
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        $line = $normalize($line);
        if ($line !== '' && isValidImageUrl($line)) {
            $urls[] = $line;
        }
    }
    return $urls;
}

/* ==================== 站点访问统计（PV / UV） ==================== */

/**
 * 获取总 PV（自统计上线起累计的页面浏览量）
 */
function getSitePvTotal() {
    try {
        return (int) getSetting('site_pv_total', 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 今日 PV（ Asia/Shanghai 当天的页面浏览量）
 */
function getTodayPv() {
    try {
        return (int) db()->fetchColumn(
            "SELECT COUNT(*) FROM app_visit_log WHERE created_at >= ?",
            [date('Y-m-d 00:00:00', siteTime())]
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 近 24 小时 PV
 */
function getPv24h() {
    try {
        return (int) db()->fetchColumn(
            "SELECT COUNT(*) FROM app_visit_log WHERE created_at >= ?",
            [date('Y-m-d H:i:s', siteTime() - 86400)]
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 近 24 小时访客（按 IP 去重）
 */
function getVisitors24h() {
    try {
        return (int) db()->fetchColumn(
            "SELECT COUNT(DISTINCT ip) FROM app_visit_log WHERE created_at >= ?",
            [date('Y-m-d H:i:s', siteTime() - 86400)]
        );
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 汇总统计数据（侧栏/接口共用）
 */
function getSiteStats() {
    return [
        'today_pv'    => getTodayPv(),
        'pv_24h'      => getPv24h(),
        'visitors_24h' => getVisitors24h(),
        'total_pv'    => getSitePvTotal(),
        'visitors'    => getVisitorCount(),
    ];
}

/* ==================== 游戏模块 ==================== */

/**
 * 确保游戏表存在（首次访问自动创建）
 */
function ensureGameTables() {
    static $checked = false;
    if ($checked) return;
    if (app_schema_fresh('game')) { $checked = true; return; }
    $checked = true;
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_game` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(150) NOT NULL,
            `description` VARCHAR(500) NOT NULL DEFAULT '',
            `image_url` VARCHAR(500) NOT NULL DEFAULT '',
            `sort_order` INT NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_status_sort` (`status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('game');
    } catch (Throwable $e) {
        error_log('ensureGameTables failed: ' . $e->getMessage());
    }
}

/**
 * 获取所有游戏（后台管理用）
 */
function getAllGames() {
    ensureGameTables();
    try {
        return db()->fetchAll("SELECT * FROM app_game ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取可见游戏列表（前台用）
 */
function getVisibleGames() {
    ensureGameTables();
    try {
        return db()->fetchAll("SELECT * FROM app_game WHERE status = 1 ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取单个游戏
 */
function getGame($id) {
    ensureGameTables();
    try {
        return db()->fetchOne("SELECT * FROM app_game WHERE id = ?", [(int)$id]);
    } catch (Throwable $e) {
        return null;
    }
}

/* ==================== 开源仓库模块 ==================== */

/**
 * 确保仓库表存在（首次访问自动创建）
 */
function ensureRepoTables() {
    static $checked = false;
    if ($checked) return;
    if (app_schema_fresh('repo')) { $checked = true; return; }
    $checked = true;
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_repo` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(150) NOT NULL,
            `url` VARCHAR(500) NOT NULL,
            `description` VARCHAR(500) NOT NULL DEFAULT '',
            `sort_order` INT NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_status_sort` (`status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('repo');
    } catch (Throwable $e) {
        error_log('ensureRepoTables failed: ' . $e->getMessage());
    }
}

/**
 * 获取所有仓库（后台管理用）
 */
function getAllRepos() {
    ensureRepoTables();
    try {
        return db()->fetchAll("SELECT * FROM app_repo ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取可见仓库列表（前台用）
 */
function getVisibleRepos() {
    ensureRepoTables();
    try {
        return db()->fetchAll("SELECT * FROM app_repo WHERE status = 1 ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 获取单个仓库
 */
function getRepo($id) {
    ensureRepoTables();
    try {
        return db()->fetchOne("SELECT * FROM app_repo WHERE id = ?", [(int)$id]);
    } catch (Throwable $e) {
        return null;
    }
}

/* ==================== 曝光/人气：SEO 与动态流辅助 ==================== */

/**
 * 输出 canonical 绝对地址（SEO：避免 ?search/?category 等重复收录）。
 */
function appCanonicalUrl($path = '') {
    $base = rtrim(SITE_URL, '/');
    $path = trim((string)$path);
    if ($path === '' || $path === '/') {
        return $base . '/';
    }
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * 把相对上传路径转成绝对 URL（OG/Twitter/JSON-LD 用）。
 */
function appAbsoluteAssetUrl($url) {
    $url = trim((string)$url);
    if ($url === '' || preg_match('#^(https?:)?//#i', $url)) {
        return $url;
    }
    return rtrim(SITE_URL, '/') . '/' . ltrim($url, '/');
}

/**
 * 最新评论（首页动态流用，默认只取已审核）。
 * 返回字段含文章标题/slug，便于直接跳转。
 */
function getLatestComments($limit = 8) {
    $limit = max(1, min(20, (int)$limit));
    try {
        return db()->fetchAll(
            "SELECT c.id, c.article_id, c.nickname, c.content, c.created_at, c.is_admin, " .
            "a.title AS article_title, a.slug AS article_slug " .
            "FROM app_comment c LEFT JOIN app_article a ON a.id = c.article_id " .
            "WHERE c.status = 1 AND (c.article_id = 0 OR a.status = 'published') " .
            "ORDER BY c.created_at DESC, c.id DESC LIMIT ?",
            [$limit]
        );
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 相关文章：同标签优先，其次同分类，最后按热度补齐。
 * $article 需含 id/category_id/tags 字段。
 */
function getRelatedArticles(array $article, $limit = 6) {
    $limit = max(1, min(12, (int)$limit));
    $id = (int)($article['id'] ?? 0);
    if ($id <= 0) {
        return [];
    }
    $related = [];
    $seen = [$id => true];
    $pick = function ($rows) use (&$related, &$seen, $limit) {
        foreach ((array)$rows as $row) {
            $rid = (int)($row['id'] ?? 0);
            if ($rid <= 0 || isset($seen[$rid])) {
                continue;
            }
            $seen[$rid] = true;
            $related[] = $row;
            if (count($related) >= $limit) {
                break;
            }
        }
    };
    try {
        $tags = [];
        foreach (explode(',', (string)($article['tags'] ?? '')) as $tag) {
            $tag = trim($tag);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }
        $tags = array_slice($tags, 0, 5);
        if (!empty($tags)) {
            $conds = [];
            $params = [$id];
            foreach ($tags as $tag) {
                $conds[] = 'a.tags LIKE ?';
                $params[] = '%' . $tag . '%';
            }
            $rows = db()->fetchAll(
                "SELECT a.id, a.title, a.slug, a.cover_image, a.views, a.created_at " .
                "FROM app_article a WHERE a.status = 'published' AND a.id != ? AND (" . implode(' OR ', $conds) . ") " .
                "ORDER BY a.views DESC, a.created_at DESC LIMIT ?",
                array_merge($params, [$limit])
            );
            $pick($rows);
        }
        $categoryId = (int)($article['category_id'] ?? 0);
        if (count($related) < $limit && $categoryId > 0) {
            $need = $limit - count($related);
            $rows = db()->fetchAll(
                "SELECT a.id, a.title, a.slug, a.cover_image, a.views, a.created_at " .
                "FROM app_article a WHERE a.status = 'published' AND a.id != ? AND a.category_id = ? " .
                "ORDER BY a.views DESC, a.created_at DESC LIMIT ?",
                [$id, $categoryId, $need]
            );
            $pick($rows);
        }
        if (count($related) < $limit) {
            $need = $limit - count($related);
            $ids = array_keys($seen);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = db()->fetchAll(
                "SELECT a.id, a.title, a.slug, a.cover_image, a.views, a.created_at " .
                "FROM app_article a WHERE a.status = 'published' AND a.id NOT IN ({$placeholders}) " .
                "ORDER BY a.views DESC, a.created_at DESC LIMIT ?",
                array_merge($ids, [$need])
            );
            $pick($rows);
        }
    } catch (Throwable $e) {
        return $related;
    }
    return $related;
}

/* ==================== 捐赠者模块（独立于赞助商） ==================== */

/**
 * 确保捐赠者表存在（首次访问自动创建，与 app_sponsor 完全独立）。
 */
function ensureDonorTables() {
    static $checked = false;
    if ($checked) return;
    if (app_schema_fresh('donor')) { $checked = true; return; }
    $checked = true;
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_donor` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) NOT NULL,
            `url` VARCHAR(500) NOT NULL DEFAULT '',
            `amount` DECIMAL(10,2) NULL DEFAULT NULL COMMENT '捐赠金额',
            `sort_order` INT NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_status_sort` (`status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('donor');
    } catch (Throwable $e) {
        error_log('ensureDonorTables failed: ' . $e->getMessage());
    }
}

/**
 * 获取可见捐赠者（前台用）。
 */
function getDonors($onlyVisible = true) {
    ensureDonorTables();
    try {
        $sql = "SELECT * FROM app_donor";
        if ($onlyVisible) {
            $sql .= " WHERE status = 1";
        }
        $sql .= " ORDER BY sort_order DESC, id ASC";
        return db()->fetchAll($sql);
    } catch (Throwable $e) {
        return [];
    }
}

/** 获取全部捐赠者（后台管理用）。 */
function getAllDonors() {
    ensureDonorTables();
    try {
        return db()->fetchAll("SELECT * FROM app_donor ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * 低调捐赠墙取数：名字 + 跳转链接（前台只展示这两项，金额仅后台可见）。
 */
function getDonorWall() {
    $rows = getDonors(true);
    $wall = [];
    foreach ($rows as $row) {
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $url = trim((string)($row['url'] ?? ''));
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            $url = '';
        }
        $wall[] = ['name' => $name, 'url' => $url];
    }
    return $wall;
}

/* ==================== 日记模块 ==================== */

/**
 * 确保日记表存在（首次访问自动创建）
 * 与说说区别：日记是长文（标题 + Markdown 正文），按日记录生活；
 * 说说是碎片化短文本。两表独立，互不影响。
 */
function ensureDiaryTables() {
    static $checked = false;
    if ($checked) return true;
    if (app_schema_fresh('diary')) { $checked = true; return true; }
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_diary` ("
            . " `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,"
            . " `title` VARCHAR(200) NOT NULL DEFAULT '',"
            . " `content` MEDIUMTEXT NOT NULL,"
            . " `images` TEXT NOT NULL,"
            . " `mood` VARCHAR(30) NOT NULL DEFAULT '',"
            . " `weather` VARCHAR(30) NOT NULL DEFAULT '',"
            . " `status` TINYINT NOT NULL DEFAULT 1,"
            . " `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,"
            . " `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,"
            . " PRIMARY KEY (`id`),"
            . " KEY `idx_status_created` (`status`, `created_at`)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('diary');
        $checked = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureDiaryTables failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * 记录日记查询错误：写日志并留痕给页面提示
 * 避免「数据库/表结构出错」被静默当成「没有日记」，让管理员误判数据丢失
 */
function diaryQueryFail($e, $context) {
    $message = $context . ': ' . ($e instanceof Throwable ? $e->getMessage() : (string)$e);
    $GLOBALS['app_diary_query_error'] = $message;
    error_log('diary query failed -> ' . $message);
    return null;
}

/** 取最近一次日记查询错误（无错误返回空串） */
function diaryQueryError() {
    return isset($GLOBALS['app_diary_query_error']) ? (string)$GLOBALS['app_diary_query_error'] : '';
}

/** 校验 YYYY-MM 格式的月份筛选参数，非法返回 '' */
function normalizeDiaryMonth($month) {
    $month = trim((string)$month);
    if ($month === '') return '';
    if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/', $month)) return '';
    return $month;
}

/** 获取可见日记列表（前台用，分页，可按月份筛选） */
function getVisibleDiaries($limit = 10, $offset = 0, $month = '') {
    ensureDiaryTables();
    $month = normalizeDiaryMonth($month);
    try {
        if ($month !== '') {
            return db()->fetchAll(
                "SELECT * FROM app_diary WHERE status = 1 AND DATE_FORMAT(created_at, '%Y-%m') = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
                [$month, (int)$limit, (int)$offset]
            );
        }
        return db()->fetchAll(
            "SELECT * FROM app_diary WHERE status = 1 ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [(int)$limit, (int)$offset]
        );
    } catch (Throwable $e) {
        diaryQueryFail($e, 'getVisibleDiaries');
        return [];
    }
}

/** 获取可见日记总数（可按月份筛选） */
function getDiaryCount($month = '') {
    ensureDiaryTables();
    $month = normalizeDiaryMonth($month);
    try {
        if ($month !== '') {
            return db()->fetchColumn("SELECT COUNT(*) FROM app_diary WHERE status = 1 AND DATE_FORMAT(created_at, '%Y-%m') = ?", [$month]) ?: 0;
        }
        return db()->fetchColumn("SELECT COUNT(*) FROM app_diary WHERE status = 1") ?: 0;
    } catch (Throwable $e) {
        diaryQueryFail($e, 'getDiaryCount');
        return 0;
    }
}

/** 获取全部日记（后台管理用） */
function getAllDiaries() {
    ensureDiaryTables();
    try {
        return db()->fetchAll("SELECT * FROM app_diary ORDER BY created_at DESC, id DESC");
    } catch (Throwable $e) {
        diaryQueryFail($e, 'getAllDiaries');
        return [];
    }
}

/** 获取单篇日记 */
function getDiary($id) {
    ensureDiaryTables();
    try {
        return db()->fetchOne("SELECT * FROM app_diary WHERE id = ?", [(int)$id]);
    } catch (Throwable $e) {
        diaryQueryFail($e, 'getDiary');
        return null;
    }
}

/**
 * 归一化图片 URL：修复历史数据里被反复 HTML 转义（&amp;amp;…）的地址
 * 仅当所有 & 都是实体形式时才解码，避免误伤正常带参 URL
 */
function diaryImageUrl($url) {
    $url = trim((string)$url);
    if ($url === '' || strpos($url, '&amp;') === false) {
        return $url;
    }
    for ($i = 0; $i < 5; $i++) {
        if (strpos($url, '&amp;') === false) {
            break;
        }
        if (substr_count($url, '&') !== substr_count($url, '&amp;')) {
            break;
        }
        $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $url) {
            break;
        }
        $url = $decoded;
    }
    return $url;
}

/**
 * 解析日记图片字段（JSON 数组或换行分隔 URL）
 * 返回去重后的原始 URL；写入数据库前不再做 HTML 转义，输出时统一 e()
 */
function parseDiaryImages($images) {
    $raw = trim((string)$images);
    if ($raw === '') {
        return [];
    }
    $candidates = [];
    $first = substr($raw, 0, 1);
    if ($first === '[' || $first === '{') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach ($decoded as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $candidates[] = trim($item);
                }
            }
        }
    }
    if (empty($candidates)) {
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $candidates[] = $line;
            }
        }
    }
    $urls = [];
    foreach ($candidates as $candidate) {
        $candidate = diaryImageUrl($candidate);
        if ($candidate !== '' && isValidImageUrl($candidate)) {
            $urls[] = $candidate;
        }
    }
    return array_values(array_unique($urls));
}

/**
 * 渲染日记正文（Markdown，长文）
 * 存储为原文，输出时经 Markdown::render 转义渲染，安全且支持标题/列表/代码/引用。
 */
function renderDiaryContent($content) {
    $content = (string)$content;
    if (trim($content) === '') return '';
    if (class_exists('Markdown')) {
        return Markdown::render($content);
    }
    return nl2br(e($content));
}

/** 日记纯文本摘要（列表页首屏用，避免全文 Markdown 渲染开销） */
function getDiaryExcerpt($content, $length = 140) {
    $text = trim(preg_replace('/\\s+/u', ' ', strip_tags(renderDiaryContent($content))));
    if (mb_strlen($text) > $length) return mb_substr($text, 0, $length) . '…';
    return $text;
}

/** 按月归档：返回 month/count 两列（仅公开，最新在前，上限240个月） */
function getDiaryMonths() {
    ensureDiaryTables();
    try {
        return db()->fetchAll(
            "SELECT DATE_FORMAT(created_at, '%Y-%m') AS month, COUNT(*) AS count FROM app_diary WHERE status = 1 GROUP BY DATE_FORMAT(created_at, '%Y-%m') ORDER BY month DESC LIMIT 240"
        );
    } catch (Throwable $e) {
        diaryQueryFail($e, 'getDiaryMonths');
        return [];
    }
}

/* ==================== Live2D 看板娘模块 ==================== */

/** 预设模型（senko 已自托管随代码部署；其余仍走 CDN 直链，纹理走 img-src 已放行 https:） */
function getLive2dPresetModels() {
    return [
        // Cubism 4（*.model3.json）：整套模型（moc3 / 贴图 / 物理 / 4 个动作）已下载到
        // /assets/live2d/senko/ 并入库随代码部署，描述文件里的相对路径原样保留，
        // 前端从本站同源加载，不再依赖 jsDelivr 直链（换默认看板娘或升级模型只需重传该目录）。
        'senko' => [
            'name' => 'Senko（默认，Cubism 4・自托管）',
            'url' => '/assets/live2d/senko/senko.model3.json',
        ],
        'mashiro-seifuku' => [
            'name' => 'mashiro-白发制服',
            'url' => 'https://cdn.jsdelivr.net/npm/live2d-widget-model-mashiro-seifuku@1.0.1/assets/seifuku.model.json',
        ],
        'shizuku' => [
            'name' => 'shizuku',
            'url' => 'https://cdn.jsdelivr.net/npm/live2d-widget-model-shizuku@1.0.5/assets/shizuku.model.json',
        ],
        'hijiki' => [
            'name' => 'hijiki',
            'url' => 'https://cdn.jsdelivr.net/npm/live2d-widget-model-hijiki@1.0.5/assets/hijiki.model.json',
        ],
        'tororo' => [
            'name' => 'tororo',
            'url' => 'https://cdn.jsdelivr.net/npm/live2d-widget-model-tororo@1.0.5/assets/tororo.model.json',
        ],
        'z16' => [
            'name' => 'z16',
            'url' => 'https://cdn.jsdelivr.net/npm/live2d-widget-model-z16@1.0.5/assets/z16.model.json',
        ],
    ];
}

/**
 * 默认预设的 key：没有选中模型、也没填自定义直链时用它。
 * 想换默认看板娘只改这一处（key 必须是 getLive2dPresetModels() 里的键）。
 */
function getLive2dDefaultPresetKey() {
    return 'senko';
}

/** 确保 Live2D 模型表存在（首次访问自动创建） */
function ensureLive2dTables() {
    static $checked = false;
    if ($checked) return;
    // 看板娘在页脚加载，若每请求都跑 CREATE TABLE 会持续申请元数据锁。
    // 与其它 ensure* 表一致，用 settings 标记挡掉 DDL，版本升级时自动复查。
    if (app_schema_fresh('live2d')) { $checked = true; return; }
    $checked = true;
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_live2d_model` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) NOT NULL,
            `model_json_url` VARCHAR(500) NOT NULL,
            `preview_url` VARCHAR(500) NOT NULL DEFAULT '',
            `enabled` TINYINT NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_enabled_sort` (`enabled`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_schema_touch('live2d');
    } catch (Throwable $e) {
        error_log('ensureLive2dTables failed: ' . $e->getMessage());
    }
}

/** 获取全部模型（后台管理用，含停用） */
function getAllLive2dModels() {
    ensureLive2dTables();
    try {
        return db()->fetchAll("SELECT * FROM app_live2d_model ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/** 获取前台可用模型（仅启用） */
function getEnabledLive2dModels() {
    ensureLive2dTables();
    try {
        return db()->fetchAll("SELECT * FROM app_live2d_model WHERE enabled = 1 ORDER BY sort_order DESC, id ASC");
    } catch (Throwable $e) {
        return [];
    }
}

/** 获取单个模型 */
function getLive2dModel($id) {
    ensureLive2dTables();
    try {
        return db()->fetchOne("SELECT * FROM app_live2d_model WHERE id = ?", [(int)$id]);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * 当前前台生效的 model.json 地址。
 * 优先级：live2d_model_id 指向的启用模型 > live2d_model_json 手填 > 内置默认预设。
 */
function getLive2dActiveModelJson() {
    $modelId = (int)getSetting('live2d_model_id', 0);
    if ($modelId > 0) {
        $m = getLive2dModel($modelId);
        if ($m && (int)($m['enabled'] ?? 0) === 1 && trim((string)($m['model_json_url'] ?? '')) !== '') {
            return html_entity_decode(trim((string)$m['model_json_url']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    $json = html_entity_decode(trim((string)getSetting('live2d_model_json', '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($json !== '') {
        return $json;
    }
    $presets = getLive2dPresetModels();
    $key = getLive2dDefaultPresetKey();
    if (isset($presets[$key]['url'])) {
        return $presets[$key]['url'];
    }
    // 兜底：默认 key 被写错时退回列表第一项，避免整个看板娘挂掉
    $first = reset($presets);
    return is_array($first) ? (string)$first['url'] : '';
}

/** 校验 model.json 地址：仅允许 http(s) 或站内 / 开头路径 */
function isValidLive2dModelUrl($url) {
    $url = trim((string)$url);
    if ($url === '') {
        return false;
    }
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
    if ($scheme !== '') {
        return in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && (stripos($url, '.json') !== false || stripos($url, 'model') !== false);
    }
    return strpos($url, '/') === 0 && strpos($url, '//') !== 0;
}

/**
 * 判断 Live2D 模型描述文件属于哪一代。
 *
 * 返回 2 = Cubism 2（*.model.json，字段在顶层：model / textures / motions）
 *      4 = Cubism 3/4/5（*.model3.json，字段在 FileReferences 下：Moc / Textures / Motions）
 *      0 = 不认识，不是模型描述文件
 *
 * 两代的字段布局完全不同（这也是历史上"合法的 model3.json 被误拒"的原因），
 * 前端渲染器（pixi-live2d-display）两代都支持，所以校验必须两代都认。
 */
function live2dModelGeneration($json) {
    if (!is_array($json)) {
        return 0;
    }
    // Cubism 3/4/5：Version + FileReferences{Moc, Textures, ...}
    if (isset($json['FileReferences']) && is_array($json['FileReferences'])) {
        $ref = $json['FileReferences'];
        if (isset($ref['Moc']) && isset($ref['Textures'])) {
            return 4;
        }
    }
    // Cubism 2：顶层 model + textures
    if (isset($json['model']) && isset($json['textures'])) {
        return 2;
    }
    return 0;
}

/**
 * 汇总模型描述文件里引用的外部资源（moc/moc3、贴图、动作、物理等），
 * 用于在后台提示"这些文件也要一起放好"。只返回相对路径（绝对 URL 由使用者自行保证）。
 */
function live2dModelAssetPaths($json, $limit = 12) {
    if (!is_array($json)) {
        return [];
    }
    $paths = [];
    $push = static function ($v) use (&$paths) {
        if (is_string($v) && trim($v) !== '') {
            $paths[] = trim($v);
        }
    };

    $ref = (isset($json['FileReferences']) && is_array($json['FileReferences'])) ? $json['FileReferences'] : null;
    if ($ref !== null) {
        foreach (['Moc', 'Physics', 'Pose', 'DisplayInfo', 'UserData'] as $k) {
            if (isset($ref[$k])) {
                $push($ref[$k]);
            }
        }
        foreach (['Textures', 'Expressions'] as $k) {
            if (!empty($ref[$k]) && is_array($ref[$k])) {
                foreach ($ref[$k] as $item) {
                    $push(is_array($item) ? ($item['File'] ?? '') : $item);
                }
            }
        }
        if (!empty($ref['Motions']) && is_array($ref['Motions'])) {
            foreach ($ref['Motions'] as $group) {
                if (!is_array($group)) {
                    continue;
                }
                foreach ($group as $motion) {
                    if (is_array($motion)) {
                        $push($motion['File'] ?? '');
                    }
                }
            }
        }
    } else {
        foreach (['model', 'physics', 'pose'] as $k) {
            if (isset($json[$k])) {
                $push($json[$k]);
            }
        }
        foreach (['textures', 'expressions'] as $k) {
            if (!empty($json[$k]) && is_array($json[$k])) {
                foreach ($json[$k] as $item) {
                    $push(is_array($item) ? ($item['file'] ?? '') : $item);
                }
            }
        }
        if (!empty($json['motions']) && is_array($json['motions'])) {
            foreach ($json['motions'] as $group) {
                if (!is_array($group)) {
                    continue;
                }
                foreach ($group as $motion) {
                    if (is_array($motion)) {
                        $push($motion['file'] ?? '');
                    }
                }
            }
        }
    }

    $paths = array_values(array_unique(array_filter($paths, static function ($p) {
        return !preg_match('#^(?:[a-z]+:)?//#i', $p) && strpos($p, '/') !== 0;
    })));

    return array_slice($paths, 0, $limit);
}

/**
 * 站点公开知识摘要（给看板娘 AI 做上下文）。
 * 只含前台可见的聚合信息：站点介绍、文章标题/分类/标签、说说/日记摘要、友链名、统计。
 * 绝不包含：用户表、评论 IP/邮箱、管理员邮箱、SMTP、API Key、.env、密钥类设置。
 */
function getLive2dSiteContext($maxChars = 3500) {
    $parts = [];
    try {
        $siteName = getSetting('site_name', '我的博客');
        $siteDesc = getSetting('site_description', '记录生活，分享技术');
        $parts[] = '站点：' . $siteName . '，介绍：' . $siteDesc;
        $parts[] = '已运行 ' . getRunningDays() . ' 天，总 PV ' . getSitePvTotal() . '，文章 ' . getArticleCount() . ' 篇，评论 ' . getCommentCount() . ' 条';

        $cats = getCategories();
        $catNames = [];
        foreach (array_slice($cats, 0, 20) as $c) {
            $catNames[] = (string)($c['name'] ?? '');
        }
        $catNames = array_values(array_filter($catNames));
        if ($catNames) {
            $parts[] = '分类有：' . implode('、', $catNames);
        }

        $tags = array_keys(array_slice(getTagCounts(2000), 0, 15));
        if ($tags) {
            $parts[] = '热门标签：' . implode('、', $tags);
        }

        $latest = getLatestArticles(10);
        if ($latest) {
            $titles = [];
            foreach ($latest as $a) {
                $titles[] = (string)($a['title'] ?? '');
            }
            $parts[] = '最新文章：' . implode('；', $titles);
        }

        $hot = getHotArticles(5);
        if ($hot) {
            $titles = [];
            foreach ($hot as $a) {
                $titles[] = (string)($a['title'] ?? '');
            }
            $parts[] = '热门文章：' . implode('；', $titles);
        }

        $shuos = getVisibleShuoshuo(3, 0);
        if ($shuos) {
            $items = [];
            foreach ($shuos as $s) {
                $t = trim(preg_replace('/\\s+/u', ' ', strip_tags((string)($s['content'] ?? ''))));
                if ($t !== '') {
                    $items[] = mb_substr($t, 0, 80, 'UTF-8');
                }
            }
            if ($items) {
                $parts[] = '近期说说：' . implode('｜', $items);
            }
        }

        $diaries = getVisibleDiaries(3, 0);
        if ($diaries) {
            $items = [];
            foreach ($diaries as $d) {
                $t = getDiaryExcerpt((string)($d['content'] ?? ''), 80);
                if ($t !== '') {
                    $items[] = $t;
                }
            }
            if ($items) {
                $parts[] = '近期日记：' . implode('｜', $items);
            }
        }

        $links = getVisibleLinks();
        if ($links) {
            $names = [];
            foreach (array_slice($links, 0, 15) as $l) {
                $names[] = (string)($l['name'] ?? '');
            }
            $names = array_values(array_filter($names));
            if ($names) {
                $parts[] = '友链有：' . implode('、', $names);
            }
        }
    } catch (Throwable $e) {
        error_log('getLive2dSiteContext failed: ' . $e->getMessage());
    }
    $ctx = implode("\n", $parts);
    if (mb_strlen($ctx, 'UTF-8') > $maxChars) {
        $ctx = mb_substr($ctx, 0, $maxChars, 'UTF-8') . '…';
    }
    return $ctx;
}


/* 商业版镜像管理：保留现有分区、软件及下载功能。 */
/**
 * 确保镜像分区 / 镜像软件两张表存在（老版本升级后首次访问后台时自建）。
 */
function ensureMirrorTables() {
    static $checked = false;
    if ($checked) return true;
    try {
        $pdo = db()->getPdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_mirror_category` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) NOT NULL,
            `description` VARCHAR(255) NOT NULL DEFAULT '',
            `icon` VARCHAR(500) NOT NULL DEFAULT '',
            `sort_order` INT NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `app_mirror_software` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `category_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `name` VARCHAR(150) NOT NULL,
            `description` VARCHAR(500) NOT NULL DEFAULT '',
            `icon_url` VARCHAR(500) NOT NULL DEFAULT '',
            `download_url` VARCHAR(500) NOT NULL DEFAULT '',
            `official_url` VARCHAR(500) NOT NULL DEFAULT '',
            `version` VARCHAR(100) NOT NULL DEFAULT '',
            `sort_order` INT NOT NULL DEFAULT 0,
            `views` INT UNSIGNED NOT NULL DEFAULT 0,
            `status` TINYINT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_category` (`category_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $checked = true;
        return true;
    } catch (Exception $e) {
        error_log('ensureMirrorTables failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * 获取镜像分区。
 * @param bool $onlyVisible true 仅返回已启用分区（前台用）
 */
function getMirrorCategories($onlyVisible = false) {
    ensureMirrorTables();
    try {
        $sql = "SELECT * FROM app_mirror_category";
        if ($onlyVisible) {
            $sql .= " WHERE status = 1";
        }
        $sql .= " ORDER BY sort_order DESC, id ASC";
        return db()->fetchAll($sql);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * 获取镜像软件。
 * @param int  $categoryId  0 表示未分类（category_id = 0）
 * @param bool $onlyVisible true 仅返回已发布软件（前台用）
 */
function getMirrorSoftwares($categoryId = 0, $onlyVisible = false) {
    ensureMirrorTables();
    try {
        $sql = "SELECT * FROM app_mirror_software WHERE category_id = ?";
        $params = [(int)$categoryId];
        if ($onlyVisible) {
            $sql .= " AND status = 1";
        }
        $sql .= " ORDER BY sort_order DESC, id ASC";
        return db()->fetchAll($sql, $params);
    } catch (Exception $e) {
        return [];
    }
}

/** 获取全部镜像软件（后台管理用，带分区名）。 */
function getAllMirrorSoftwares() {
    ensureMirrorTables();
    try {
        return db()->fetchAll(
            "SELECT s.*, c.name AS category_name
               FROM app_mirror_software s
               LEFT JOIN app_mirror_category c ON c.id = s.category_id
              ORDER BY s.sort_order DESC, s.id ASC"
        );
    } catch (Exception $e) {
        return [];
    }
}
