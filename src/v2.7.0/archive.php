<?php
/**
 * 文章归档页面 v2.0
 * 按年月归档展示文章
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

$pageTitle = '文章归档';
$currentPage = 'archive';

// 分批读取完整归档，保留商业版全部已发布文章。
$archives = [];
try {
    $articles = [];
    $archiveBatch = 500;
    for ($archiveOffset = 0; ; $archiveOffset += $archiveBatch) {
        $archiveRows = db()->fetchAll(
            "SELECT id, title, slug, created_at, views
             FROM app_article
             WHERE status = 'published'
             ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
            [$archiveBatch, $archiveOffset]
        );
        if (empty($archiveRows)) {
            break;
        }
        foreach ($archiveRows as $archiveRow) {
            $articles[] = $archiveRow;
        }
        if (count($archiveRows) < $archiveBatch) {
            break;
        }
    }
    
    foreach ($articles as $article) {
        $ts = strtotime((string)$article['created_at']);
        if ($ts <= 0) {
            continue;
        }
        $yearMonth = date('Y-m', $ts);
        $year = date('Y', $ts);
        $month = date('m', $ts);
        
        if (!isset($archives[$year])) {
            $archives[$year] = [];
        }
        if (!isset($archives[$year][$month])) {
            $archives[$year][$month] = [
                'label' => date('Y年m月', $ts),
                'articles' => []
            ];
        }
        $archives[$year][$month]['articles'][] = $article;
    }
} catch (Throwable $e) {
    error_log('archive query failed: ' . $e->getMessage());
    $archives = [];
}

require_once APP_ROOT . '/template/header.php';
?>

<div class="card">
    <div class="card-header">
        <h1 class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg> 文章归档</h1>
    </div>
    <div class="card-body">
        <?php if (!empty($archives)): ?>
            <?php foreach ($archives as $year => $months): ?>
            <div class="archive-year">
                <h2 class="archive-year-title"><?php echo (int)$year; ?>年</h2>
                <?php foreach ($months as $month => $data): ?>
                <div class="archive-month">
                    <h3 class="archive-month-title"><?php echo (int)$month; ?>月 <span class="archive-count" data-count="<?php echo (int)count($data['articles']); ?>">(<?php echo (int)count($data['articles']); ?> 篇)</span></h3>
                    <div class="archive-list">
                        <?php foreach ($data['articles'] as $article): ?>
                        <a href="/article.php?slug=<?php echo e($article['slug']); ?>" class="archive-item">
                            <span class="archive-item-date"><?php echo date('m-d', strtotime($article['created_at'])); ?></span>
                            <span class="archive-item-title"><?php echo e($article['title']); ?></span>
                            <span class="archive-item-views" data-count="<?php echo (int)$article['views']; ?>"><?php echo (int)$article['views']; ?> 阅读</span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
        <div class="empty-state" style="padding: 60px 20px;">
            <div class="empty-state-icon"><svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg></div>
            <h3>暂无文章</h3>
            <p>文章发布后将在此归档展示</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
