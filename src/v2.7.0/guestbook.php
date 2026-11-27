<?php
/**
 * 留言板
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/CommentRender.php';

app_session_start();
Security::setSecurityHeaders();
// 留言板内容是实时互动数据，永不进 CDN 共享缓存，留言后立即可见。
app_no_cache_headers();

$pageTitle = '留言板';
$currentPage = 'guestbook';
$extraCss = ['/assets/css/comment-markdown.css?v=' . APP_VERSION];

// 读取 Turnstile 配置（留言板专用密钥，留空回退到通用密钥）
$turnstileGuestbookEnabled = (getSetting('turnstile_guestbook_enabled', '0') === '1');
$turnstileSiteKey = getSetting('turnstile_guestbook_site_key', '') ?: getSetting('turnstile_site_key', '');
$turnstileSecretKey = getSetting('turnstile_guestbook_secret_key', '') ?: getSetting('turnstile_secret_key', '');
// 仅当三项配置齐全时才真正启用
$turnstileActive = $turnstileGuestbookEnabled && $turnstileSiteKey !== '' && $turnstileSecretKey !== '';
$guestbookEnabled = getSetting('guestbook_enable', '1') === '1';

// 获取留言（article_id = 0 表示留言板）。顶级留言分页，回复一次批量读取。
$comments = [];
$totalComments = 0;
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$totalPages = 0;

try {
    $totalComments = (int)db()->fetchColumn(
        "SELECT COUNT(*) FROM app_comment WHERE article_id = 0 AND status = 1 AND parent_id = 0"
    );
    $totalPages = max(1, (int)ceil($totalComments / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $comments = db()->fetchAll(
        "SELECT c.*, u.nickname as user_nickname, u.avatar as user_avatar
         FROM app_comment c
         LEFT JOIN app_admin u ON c.user_id = u.id
         WHERE c.article_id = 0 AND c.status = 1 AND c.parent_id = 0
         ORDER BY c.created_at DESC
         LIMIT ? OFFSET ?",
        [$perPage, $offset]
    );

    $commentIds = array_map('intval', array_column($comments, 'id'));
    $repliesByParent = [];
    if (!empty($commentIds)) {
        $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
        $replies = db()->fetchAll(
            "SELECT c.*, u.nickname as user_nickname, u.avatar as user_avatar
             FROM app_comment c
             LEFT JOIN app_admin u ON c.user_id = u.id
             WHERE c.parent_id IN ({$placeholders}) AND c.status = 1
             ORDER BY c.created_at ASC",
            $commentIds
        );
        foreach ($replies as $reply) {
            $repliesByParent[(int)$reply['parent_id']][] = $reply;
        }
    }

    foreach ($comments as &$comment) {
        $comment['replies'] = $repliesByParent[(int)$comment['id']] ?? [];
    }
    unset($comment);
} catch (Throwable $e) {
    $comments = [];
    $totalComments = 0;
    $totalPages = 0;
}

// 处理留言提交
$commentError = '';
$commentSuccess = '';
// PRG 模式：POST 成功后 302 重定向到 GET，刷新/后退不会重复提交。
// 通过 ?msg= 传递成功提示（ok=直接发布，pending=待审核）。
if (isset($_GET['msg']) && $_GET['msg'] === 'ok') {
    $commentSuccess = '留言发表成功';
} elseif (isset($_GET['msg']) && $_GET['msg'] === 'pending') {
    $commentSuccess = '留言已提交，等待审核';
}
$formUser = isLoggedIn() ? currentUser() : null;
$formNickname = $formUser ? ($formUser['nickname'] ?: $formUser['username']) : '';
$formEmail = $formUser ? ($formUser['email'] ?? '') : '';

// 留言提交统一走 includes/CommentRender.php 的 handleCommentPost()（与文章评论共用）。
$commentError = $guestbookEnabled ? handleCommentPost('guestbook') : '';

require_once APP_ROOT . '/template/header.php';
?>

<div class="card">
    <div class="card-header">
        <h1 class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg> 留言板</h1>
    </div>
    <div class="card-body">
        <p class="guestbook-intro">欢迎留下你的足迹，有任何问题或建议都可以在这里告诉我~</p>
        
        <?php if ($commentSuccess): ?>
        <div class="alert alert-success"><?php echo e($commentSuccess); ?></div>
        <?php endif; ?>
        
        <?php if ($commentError): ?>
        <div class="alert alert-error"><?php echo e($commentError); ?></div>
        <?php endif; ?>
        
        <?php if ($guestbookEnabled): ?>
        <!-- 留言表单 -->
        <form method="POST" action="" data-validate class="guestbook-form">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="guestbook">
            
            <div class="form-row">
                <div class="form-group">
                    <input type="text" name="nickname" class="form-input" placeholder="昵称 *" required
                           value="<?php echo isset($_POST['nickname']) ? e($_POST['nickname']) : e($formNickname); ?>">
                </div>
                <div class="form-group">
                    <input type="email" name="email" class="form-input" placeholder="邮箱 *" required
                           value="<?php echo isset($_POST['email']) ? e($_POST['email']) : e($formEmail); ?>">
                </div>
            </div>
            
            <div class="form-group">
                <input type="url" name="website" class="form-input" placeholder="网站（选填）"
                       value="<?php echo isset($_POST['website']) ? e($_POST['website']) : ''; ?>">
            </div>
            
            <div class="form-group">
                <label for="guestbook-content" class="visually-hidden">留言内容</label>
                <textarea id="guestbook-content" name="content" class="form-textarea" placeholder="写下你的留言，支持 Markdown..." aria-describedby="guestbook-markdown-hint" required><?php echo isset($_POST['content']) ? e($_POST['content']) : ''; ?></textarea>
                <div class="form-hint" id="guestbook-markdown-hint">留言支持 Markdown：**粗体**、[链接](https://example.com)、列表、引用和代码块，最多 5000 字。</div>
            </div>

            <?php if ($turnstileActive): ?>
            <div class="form-group">
                <div class="cf-turnstile" data-sitekey="<?php echo e($turnstileSiteKey); ?>" data-theme="auto"></div>
                <div class="form-hint">请完成上方人机验证后再提交留言</div>
            </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-primary">发表留言</button>
        </form>

        <?php if ($turnstileActive): ?>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        <?php endif; ?>
        <?php else: ?>
        <div class="alert alert-warning">留言板当前已关闭，暂时无法发表新留言。</div>
        <?php endif; ?>
        
        <!-- 留言列表 -->
        <h3 class="guestbook-count">全部留言 (<?php echo (int)$totalComments; ?>)</h3>
        
        <?php if (!empty($comments)): ?>
        <div class="comment-list">
            <?php foreach ($comments as $comment): ?>
            <div class="comment-item">
                <img src="<?php echo e_decoded($comment['user_avatar'] ?: '/assets/images/default-avatar.svg'); ?>" alt="" class="comment-avatar" loading="lazy" decoding="async" width="42" height="42">
                <div class="comment-body">
                    <div class="comment-header">
                        <span class="comment-author"><?php echo formatCommentAuthor($comment); ?></span>
                        <?php if ($comment['is_admin']): ?>
                        <span class="comment-badge">管理员</span>
                        <?php endif; ?>
                        <span class="comment-time"><?php echo timeAgo($comment['created_at']); ?></span>
                        <?php echo commentMetaHtml($comment); ?>
                    </div>
                    <!-- 兼容存量转义，新写入存原文后可去 decode -->
                    <div class="comment-content comment-markdown"><?php echo renderCommentContent($comment['content']); ?></div>
                    
                    <?php if (!empty($comment['replies'])): ?>
                        <?php foreach ($comment['replies'] as $reply): ?>
                        <div class="comment-reply">
                            <div class="comment-header">
                                <span class="comment-author"><?php echo formatCommentAuthor($reply); ?></span>
                                <?php if ($reply['is_admin']): ?>
                                <span class="comment-badge">管理员</span>
                                <?php endif; ?>
                                <span class="comment-time"><?php echo timeAgo($reply['created_at']); ?></span>
                                <?php echo commentMetaHtml($reply); ?>
                            </div>
                            <!-- 兼容存量转义，新写入存原文后可去 decode -->
                            <div class="comment-content comment-markdown"><?php echo renderCommentContent($reply['content']); ?></div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="empty-state" style="padding: 40px 20px;">
            <div class="empty-state-icon"><svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg></div>
            <p>还没有留言，来做第一个留言的人吧！</p>
        </div>
        <?php endif; ?>

        <?php if ($totalPages > 1): ?>
        <nav class="pagination" aria-label="留言分页">
            <?php if ($page > 1): ?>
            <a href="/guestbook.php?page=<?php echo $page - 1; ?>" class="page-link" rel="prev" aria-label="上一页">&lt;</a>
            <?php endif; ?>
            <?php
            $startPage = max(1, $page - 2);
            $endPage = min($totalPages, $page + 2);
            for ($pageNumber = $startPage; $pageNumber <= $endPage; $pageNumber++):
            ?>
                <?php if ($pageNumber === $page): ?>
                <span class="page-link active" aria-current="page"><?php echo $pageNumber; ?></span>
                <?php else: ?>
                <a href="/guestbook.php?page=<?php echo $pageNumber; ?>" class="page-link"><?php echo $pageNumber; ?></a>
                <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
            <a href="/guestbook.php?page=<?php echo $page + 1; ?>" class="page-link" rel="next" aria-label="下一页">&gt;</a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
</div>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
