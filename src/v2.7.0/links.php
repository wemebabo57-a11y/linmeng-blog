<?php
/**
 * 友链展示页
 * 独立页面展示所有可见友链，支持搜索与复制站点信息
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

app_session_start();
Security::setSecurityHeaders();
app_public_cache_headers();

// 静态页面缓存（仅匿名 GET/HEAD，白名单外的 query 不缓存）
require_once APP_ROOT . '/includes/PageCache.php';
PageCache::start([]);

$pageTitle = '友链';
$currentPage = 'links';
$bodyClass = 'page-links';
$extraCss = ['/assets/css/links.css?v=' . APP_VERSION];
$extraJs = ['/assets/js/starfield.js?v=' . APP_VERSION, '/assets/js/links.js?v=' . APP_VERSION];

$links = getVisibleLinks();
$siteInfo = "名称：" . getSetting('site_name', '我的博客') . "\n"
    . "简介：" . getSetting('site_description', '') . "\n"
    . "网址：" . rtrim(SITE_URL, '/') . "\n"
    . "图片：" . (getSetting('site_avatar', '') ?: getSetting('site_logo', ''));

require_once APP_ROOT . '/template/header.php';
?>

<!-- 友链介绍 -->
<div class="card links-hero">
    <h1 class="links-hero-title">友链</h1>
    <p class="links-hero-subtitle">常来往的朋友们都在这里，点开看看他们最近写了什么。</p>
    <div class="links-stats">
        <div class="links-stat">
            <div class="links-stat-value" id="links-count"><?php echo count($links); ?></div>
            <div class="links-stat-label">位小伙伴</div>
        </div>
    </div>
</div>

<!-- 工具栏 -->
<div class="links-toolbar">
    <div class="search-box">
        <input type="text" id="links-search" class="form-input" placeholder="搜索友链名称、描述或网址..." autocomplete="off">
        <button type="button" class="btn btn-primary" id="links-search-btn">搜索</button>
    </div>
    <div class="links-actions">
        <button type="button" class="btn btn-secondary" id="copy-site-info"
                data-info="<?php echo e($siteInfo); ?>">
            复制本站信息
        </button>
        <a href="/travel.php" class="btn btn-secondary" title="随机前往一个友链">开往 · 随机造访</a>
        <a href="/link-apply.php" class="btn btn-primary">申请友链</a>
    </div>
</div>

<?php if (!empty($links)): ?>
<!-- 友链网格 -->
<div class="links-section">
    <div class="links-grid" id="links-grid">
        <?php foreach ($links as $linkIndex => $link): ?>
        <a href="<?php echo e(Security::sanitizeUrl($link['url'])); ?>" target="_blank" rel="noopener" class="link-card"
           data-keywords="<?php echo e(strtolower(html_entity_decode($link['name'] . ' ' . ($link['description'] ?? '') . ' ' . $link['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))); ?>">
            <?php if (!empty($link['logo'])): ?>
                <img src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='52' height='52'%3E%3Crect width='100%25' height='100%25' rx='12' fill='%23ececec'/%3E%3C/svg%3E" data-src="<?php echo e_decoded($link['logo']); ?>" alt="<?php echo e_decoded($link['name']); ?>头像" class="link-card-avatar lm-queue-img" loading="lazy" decoding="async" fetchpriority="low" width="52" height="52" data-lm-queue="links-grid" data-lm-order="<?php echo (int)$linkIndex; ?>">
            <?php else: ?>
            <div class="link-card-avatar link-card-avatar-placeholder">
                <?php echo e_decoded(mb_substr(html_entity_decode($link['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 1)); ?>
            </div>
            <?php endif; ?>
            <div class="link-card-body">
                <div class="link-card-name"><?php echo e_decoded($link['name']); ?></div>
                <div class="link-card-url">
                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                    <span><?php echo e(truncate(html_entity_decode($link['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 40)); ?></span>
                </div>
                <div class="link-card-desc">
                    <?php echo e_decoded($link['description'] ?: '暂无描述'); ?>
                </div>
            </div>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<?php else: ?>
<!-- 空状态 -->
<div class="empty-state card">
    <div class="empty-state-icon">
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
    </div>
    <h3>还没有友链</h3>
    <p>成为第一位小伙伴吧！</p>
    <a href="/link-apply.php" class="btn btn-primary" style="margin-top:16px;">申请友链</a>
</div>
<?php endif; ?>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
