<?php
/**
 * 日记页
 * 时间线形式展示站长写的日记（标题 + Markdown 长文 + 图片 + 心情/天气）
 * 支持 ?id= 单篇、?month=YYYY-MM 按月筛选、?page= 分页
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

// 参数先归一化再决定缓存键：?id=007 / ?page=99999 / ?month=乱写 这些 URI 变体
// 全部折叠到同一个规范键，避免任意变体各生成一份缓存文件（缓存键爆炸）。
$singleId = (isset($_GET['id']) && is_string($_GET['id'])) ? (int)$_GET['id'] : 0;
$rawMonth = (isset($_GET['month']) && is_string($_GET['month'])) ? trim($_GET['month']) : '';
$month = normalizeDiaryMonth($rawMonth);
$invalidMonth = ($rawMonth !== '' && $month === '');
$rawPage = (isset($_GET['page']) && is_string($_GET['page'])) ? (int)$_GET['page'] : 1;
$deepPage = $rawPage > 20; // 与 index.php 同口径：深分页不进文件缓存
$cacheUri = $singleId > 0
    ? '/diary.php?id=' . $singleId
    : '/diary.php?page=' . max(1, $rawPage) . ($month !== '' ? '&month=' . rawurlencode($month) : '');
PageCache::start(['page', 'month', 'id'], $cacheUri);
if ($invalidMonth || $deepPage) {
    PageCache::disable(); // 无界/非法参数不进缓存
}

if ($singleId > 0) {
    $single = getDiary($singleId);
    $singleLoadError = function_exists('diaryQueryError') ? diaryQueryError() : '';
    if ($singleLoadError !== '') {
        PageCache::disable(); // 读取失败时不落盘，避免把错误页缓存给访客
    }
    if (!$single || (int)($single['status'] ?? 0) !== 1) {
        if ($singleLoadError === '') {
            // 不存在/已隐藏的单篇：404 且不落盘，避免 ?id=任意整数 无限生成缓存文件
            http_response_code(404);
            PageCache::disable();
        }
        $single = null;
    }
    $pageTitle = $single ? (trim((string)($single['title'] ?? '')) !== '' ? $single['title'] : '日记') : '日记';
    $currentPage = 'diary';
    $bodyClass = 'page-diary';
    $extraCss = ['/assets/css/diary.css?v=' . APP_VERSION];
    $seoDescription = $single ? mb_substr(getDiaryExcerpt($single['content'] ?? '', 120), 0, 120, 'UTF-8') : '记录生活的日记本';
    require_once APP_ROOT . '/template/header.php';
    ?>
    <?php if ($single): ?>
    <?php
        $images = parseDiaryImages($single['images'] ?? '');
        $mood = trim((string)($single['mood'] ?? ''));
        $weather = trim((string)($single['weather'] ?? ''));
        $title = trim((string)($single['title'] ?? ''));
    ?>
    <div class="card diary-hero diary-hero--single">
        <a class="diary-back" href="/diary.php">← 返回日记</a>
        <?php if ($title !== ''): ?><h1 class="diary-single-title"><?php echo e_decoded($title); ?></h1><?php endif; ?>
        <div class="diary-single-meta">
            <time datetime="<?php echo e(date('c', applyTimeOffset($single['created_at']))); ?>"><?php echo formatDate($single['created_at']); ?></time>
            <span> · <?php echo timeAgo($single['created_at']); ?></span>
            <?php if ($mood !== ''): ?><span class="diary-tag"><?php echo e_decoded($mood); ?></span><?php endif; ?>
            <?php if ($weather !== ''): ?><span class="diary-tag diary-tag--weather"><?php echo e_decoded($weather); ?></span><?php endif; ?>
        </div>
    </div>
    <article class="card diary-item">
        <div class="diary-body"><?php echo renderDiaryContent($single['content'] ?? ''); ?></div>
        <?php if (!empty($images)): ?>
        <div class="diary-images<?php echo count($images) === 1 ? ' diary-images--single' : ''; ?>">
            <?php foreach ($images as $img): ?>
            <img src="<?php echo e($img); ?>" alt="日记配图" class="diary-image" loading="lazy" decoding="async">
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="diary-footer"><?php echo formatDate($single['created_at']); ?></div>
    </article>
    <?php else: ?>
    <div class="empty-state card">
        <div class="empty-state-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
        </div>
        <h3><?php echo $singleLoadError !== '' ? '日记读取失败' : '这篇日记不存在'; ?></h3>
        <p><?php echo $singleLoadError !== '' ? '数据库查询出错，请稍后重试（不代表日记被删除）' : '可能已被隐藏或删除～'; ?></p>
        <a href="/diary.php" class="btn btn-primary" style="margin-top:16px;">回日记看看</a>
    </div>
    <?php endif; ?>
    <?php
    require_once APP_ROOT . '/template/sidebar.php';
    return;
}

$pageTitle = '日记';
$currentPage = 'diary';
$bodyClass = 'page-diary';
$extraCss = ['/assets/css/diary.css?v=' . APP_VERSION];
$seoDescription = '记录生活的日记本';

$perPage = 5;
$totalDiaries = getDiaryCount($month);
$totalPages = max(1, (int)ceil($totalDiaries / $perPage));
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$items = getVisibleDiaries($perPage, $offset, $month);
$months = getDiaryMonths();
$diaryLoadError = function_exists('diaryQueryError') ? diaryQueryError() : '';
if ($diaryLoadError !== '') {
    PageCache::disable(); // 空态页是 200 正常响应，绝不能被缓存 300 秒
}
$avatar = getSetting('site_avatar', '') ?: getSetting('site_logo', '');
$diaryAuthor = getSetting('site_author', '') ?: getSetting('site_name', '我的博客');

require_once APP_ROOT . '/template/header.php';
?>

<?php if ($diaryLoadError !== ''): ?>
<div class="card" style="padding:16px;margin-bottom:20px;border-left:4px solid #e5484d;background:#fff5f5;color:#8a1c1f;">
    日记数据读取失败，下面列表可能不完整（<strong>不代表日记被删除</strong>）。请检查数据库连接后刷新重试。
</div>
<?php endif; ?>

<!-- Hero 区域 -->
<div class="card diary-hero">
    <h1 class="diary-hero-title">日记</h1>
    <p class="diary-hero-subtitle">记录生活，一天一页</p>
    <div class="diary-hero-stats">
        <div class="diary-hero-stat">
            <div class="diary-hero-stat-value"><?php echo (int)getDiaryCount(); ?></div>
            <div class="diary-hero-stat-label">篇日记</div>
        </div>
    </div>
    <?php if (!empty($months)): ?>
    <div class="diary-months">
        <a href="/diary.php" class="diary-month<?php echo $month === '' ? ' active' : ''; ?>">全部</a>
        <?php foreach ($months as $m): ?>
        <a href="/diary.php?month=<?php echo e($m['month']); ?>" class="diary-month<?php echo $month === $m['month'] ? ' active' : ''; ?>"><?php echo e($m['month']); ?>（<?php echo (int)$m['count']; ?>）</a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<?php if (!empty($items)): ?>
<!-- 日记时间线 -->
<div class="diary-timeline">
    <?php foreach ($items as $item): ?>
    <?php
        $images = parseDiaryImages($item['images'] ?? '');
        $mood = trim((string)($item['mood'] ?? ''));
        $weather = trim((string)($item['weather'] ?? ''));
        $title = trim((string)($item['title'] ?? ''));
    ?>
    <article class="card diary-item">
        <div class="diary-item-header">
            <img src="<?php echo e($avatar ?: '/assets/images/default-avatar.svg'); ?>" alt="<?php echo e($diaryAuthor); ?>的头像" class="diary-avatar" width="48" height="48" loading="lazy" decoding="async">
            <div class="diary-item-meta">
                <div class="diary-item-author"><?php echo e($diaryAuthor); ?></div>
                <time class="diary-item-time" datetime="<?php echo e(date('c', applyTimeOffset($item['created_at']))); ?>"><?php echo timeAgo($item['created_at']); ?> · <?php echo formatDate($item['created_at']); ?></time>
            </div>
            <?php if ($mood !== ''): ?>
            <span class="diary-tag"><?php echo e_decoded($mood); ?></span>
            <?php endif; ?>
            <?php if ($weather !== ''): ?>
            <span class="diary-tag diary-tag--weather"><?php echo e_decoded($weather); ?></span>
            <?php endif; ?>
        </div>
        <?php if ($title !== ''): ?>
        <h2 class="diary-item-title"><a href="/diary.php?id=<?php echo (int)$item['id']; ?>"><?php echo e_decoded($title); ?></a></h2>
        <?php endif; ?>
        <div class="diary-body"><?php echo renderDiaryContent($item['content'] ?? ''); ?></div>
        <?php if (!empty($images)): ?>
        <div class="diary-images<?php echo count($images) === 1 ? ' diary-images--single' : ''; ?>">
            <?php foreach ($images as $img): ?>
            <img src="<?php echo e($img); ?>" alt="日记配图" class="diary-image" loading="lazy" decoding="async">
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="diary-footer">
            <a href="/diary.php?id=<?php echo (int)$item['id']; ?>">阅读全文 →</a>
        </div>
    </article>
    <?php endforeach; ?>
</div>

<?php
$base = '/diary.php?' . ($month !== '' ? 'month=' . urlencode($month) . '&' : '') . 'page=%d';
echo pagination($page, $totalPages, $base);
?>

<?php else: ?>
<!-- 空状态 -->
<div class="empty-state card">
    <div class="empty-state-icon">
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
    </div>
    <h3><?php echo $diaryLoadError !== '' ? '日记读取失败' : '还没有日记'; ?></h3>
    <p><?php echo $diaryLoadError !== '' ? '数据库查询出错，请稍后重试（不代表日记被删除）' : ($month !== '' ? '这个月还没有记录～' : '博主还没有写下第一篇～'); ?></p>
    <a href="/" class="btn btn-primary" style="margin-top:16px;">回首页看看</a>
</div>
<?php endif; ?>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
