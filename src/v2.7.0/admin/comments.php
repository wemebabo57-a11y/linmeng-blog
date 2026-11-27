<?php
/**
 * 评论管理 v2.0
 * 增强审核、批量操作、管理员回复功能
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Mailer.php';
require_once APP_ROOT . '/includes/CommentRender.php';

session_start();
requireAdmin();

$pageTitle = '评论管理';
$currentPage = 'comments';

// 处理操作
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $message = 'CSRF验证失败';
        $messageType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $ids = (isset($_POST['ids']) && is_array($_POST['ids'])) ? array_map('intval', $_POST['ids']) : []; // 防标量提交导致 array_map 抛 TypeError
        
        try {
            switch ($action) {
                case 'approve':
                    if (empty($ids)) {
                        $message = '请选择要操作的评论';
                        $messageType = 'error';
                    } else {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        db()->query("UPDATE app_comment SET status = 1 WHERE id IN ($placeholders)", $ids);
                        // 审核模式下提交回复时不会发通知，批准后补发一次；
                        // 只处理“回复”，顶级评论批准不产生邮件。
                        try {
                            $approvedReplies = db()->fetchAll(
                                "SELECT c.nickname, c.content, c.article_id,
                                        p.email AS parent_email, p.nickname AS parent_nickname, p.content AS parent_content,
                                        a.title AS article_title, a.slug AS article_slug
                                 FROM app_comment c
                                 INNER JOIN app_comment p ON p.id = c.parent_id
                                 LEFT JOIN app_article a ON a.id = c.article_id
                                 WHERE c.id IN ($placeholders) AND c.parent_id > 0 AND c.status = 1",
                                $ids
                            );
                            foreach ($approvedReplies as $approvedReply) {
                                $contextTitle = (int)$approvedReply['article_id'] > 0
                                    ? ($approvedReply['article_title'] ?: '文章')
                                    : '留言板';
                                $contextUrl = (int)$approvedReply['article_id'] > 0 && !empty($approvedReply['article_slug'])
                                    ? rtrim(SITE_URL, '/') . '/article.php?slug=' . rawurlencode($approvedReply['article_slug']) . '#comments'
                                    : rtrim(SITE_URL, '/') . '/guestbook.php';
                                app_notify_comment_reply(
                                    [
                                        'nickname' => $approvedReply['parent_nickname'],
                                        'email' => $approvedReply['parent_email'],
                                        'content' => $approvedReply['parent_content'],
                                    ],
                                    $approvedReply['content'],
                                    html_entity_decode((string)$approvedReply['nickname'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                                    $contextTitle,
                                    $contextUrl
                                );
                            }
                        } catch (Throwable $notifyError) {
                            error_log('Comment approve notification failed: ' . $notifyError->getMessage());
                        }
                        $message = '已批准 ' . count($ids) . ' 条评论';
                        $messageType = 'success';
                    }
                    break;

                case 'reject':
                    if (empty($ids)) {
                        $message = '请选择要操作的评论';
                        $messageType = 'error';
                    } else {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        db()->query("UPDATE app_comment SET status = 0 WHERE id IN ($placeholders)", $ids);
                        $message = '已拒绝 ' . count($ids) . ' 条评论';
                        $messageType = 'success';
                    }
                    break;

                case 'delete':
                    if (empty($ids)) {
                        $message = '请选择要操作的评论';
                        $messageType = 'error';
                    } else {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        db()->query("DELETE FROM app_comment WHERE id IN ($placeholders)", $ids);
                        $message = '已删除 ' . count($ids) . ' 条评论';
                        $messageType = 'success';
                    }
                    break;

                case 'delete_all_pending':
                    db()->query("DELETE FROM app_comment WHERE status = 0");
                    $message = '已清空所有待审核评论';
                    $messageType = 'success';
                    break;
            }
        } catch (Throwable $e) {
            $message = '操作失败: ' . $e->getMessage();
            $messageType = 'error';
        }

        // 首页「最新动态」展示已通过审核的评论，审核/删除后要立即失效
        if ($messageType === 'success') {
            app_purge_comment_related_pages(); // 定向失效（首页/分页/归档/标签），不走无参全量清除
        }
    }
}

// 分页
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$perPage = 20;
$offset = ($page - 1) * $perPage;

// 筛选
$status = isset($_GET['status']) ? $_GET['status'] : 'all';
$articleFilter = isset($_GET['article_id']) ? (int)$_GET['article_id'] : 0;

$where = '1=1';
$params = [];

if ($status === 'pending') {
    $where .= ' AND c.status = 0';
} elseif ($status === 'approved') {
    $where .= ' AND c.status = 1';
}

if ($articleFilter > 0) {
    $where .= ' AND c.article_id = ?';
    $params[] = $articleFilter;
}

// 获取评论列表
$comments = [];
$totalPages = 0;
try {
    $totalComments = db()->fetchColumn("SELECT COUNT(*) FROM app_comment c WHERE {$where}", $params);
    $totalPages = ceil($totalComments / $perPage);
    
    $comments = db()->fetchAll(
        "SELECT c.*, a.title as article_title, a.slug as article_slug
         FROM app_comment c
         LEFT JOIN app_article a ON c.article_id = a.id
         WHERE {$where}
         ORDER BY c.created_at DESC
         LIMIT ? OFFSET ?",
        array_merge($params, [$perPage, $offset])
    );
    
    // 批量取父评论的回复（一次 IN 查询消除 N+1；无评论时跳过查询）
    $commentIds = array_map('intval', array_column($comments, 'id'));
    $repliesByParent = [];
    if (!empty($commentIds)) {
        $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
        $replyRows = db()->fetchAll(
            "SELECT c.*, u.nickname as user_nickname
             FROM app_comment c
             LEFT JOIN app_admin u ON c.user_id = u.id
             WHERE c.parent_id IN ($placeholders)
             ORDER BY c.parent_id ASC, c.created_at ASC",
            $commentIds
        );
        foreach ($replyRows as $replyRow) {
            $pid = (int)($replyRow['parent_id'] ?? 0);
            if ($pid > 0) {
                $repliesByParent[$pid][] = $replyRow;
            }
        }
    }
    foreach ($comments as &$comment) {
        $cid = (int)$comment['id'];
        $comment['replies'] = $repliesByParent[$cid] ?? [];
    }
    unset($comment);
    
    // 统计
    $stats = [
        'total' => db()->fetchColumn("SELECT COUNT(*) FROM app_comment") ?: 0,
        'pending' => db()->fetchColumn("SELECT COUNT(*) FROM app_comment WHERE status = 0") ?: 0,
        'approved' => db()->fetchColumn("SELECT COUNT(*) FROM app_comment WHERE status = 1") ?: 0,
    ];
    
} catch (Throwable $e) {
    $comments = [];
    $totalPages = 0;
    $stats = ['total' => 0, 'pending' => 0, 'approved' => 0];
}

require_once APP_ROOT . '/admin/template/header.php';
?>

<link rel="stylesheet" href="/assets/css/comment-markdown.css?v=<?php echo APP_VERSION; ?>">

<?php if ($message): ?>
<div class="alert alert-<?php echo $messageType; ?>"><?php echo e($message); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>评论管理</div>
        <div style="display: flex; gap: 8px; align-items: center;">
            <a href="?status=all" class="btn btn-sm <?php echo $status === 'all' ? 'btn-primary' : 'btn-secondary'; ?>">全部 (<?php echo $stats['total']; ?>)</a>
            <a href="?status=pending" class="btn btn-sm <?php echo $status === 'pending' ? 'btn-primary' : 'btn-secondary'; ?>">待审核 (<?php echo $stats['pending']; ?>)</a>
            <a href="?status=approved" class="btn btn-sm <?php echo $status === 'approved' ? 'btn-primary' : 'btn-secondary'; ?>">已通过 (<?php echo $stats['approved']; ?>)</a>
            <?php if ($stats['pending'] > 0): ?>
            <button type="button" id="btn-clear-pending" class="btn btn-sm btn-danger">清空待审核</button>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body" style="padding: 0;">
        <?php
        // ========= 批量操作区 =========
        // 所有操作（单行 / 批量 / 清空待审核）都走 JS fetch 提交到当前 URL，
        // 不再用 form。彻底避免 v2.0 中 batch-form 包裹整个表格、与每行独立
        // form 嵌套导致的 HTML form 嵌套违规（浏览器自动闭合外层 form，造成
        // 按钮功能错乱）。
        ?>

        <div style="padding: 16px; border-bottom: 1px solid var(--border-color); display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                <input type="checkbox" id="select-all" style="width: auto;">
                <span>全选</span>
            </label>
            <button type="button" class="btn btn-sm btn-success" data-batch-action="approve">批量通过</button>
            <button type="button" class="btn btn-sm btn-secondary" data-batch-action="reject">批量拒绝</button>
            <button type="button" class="btn btn-sm btn-danger" data-batch-action="delete">批量删除</button>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th style="width: 40px;"><input type="checkbox" id="select-all-header" style="width: auto;"></th>
                    <th>评论者</th>
                    <th>内容</th>
                    <th>文章</th>
                    <th>时间</th>
                    <th>状态</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($comments as $comment): ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?php echo $comment['id']; ?>" class="comment-checkbox" style="width: auto;"></td>
                    <td>
                        <div style="font-weight: 500;"><?php echo e_decoded($comment['nickname']); ?></div>
                        <div style="font-size: 0.8rem; color: var(--text-light);"><?php echo e_decoded($comment['email']); ?></div>
                    </td>
                    <td style="max-width: 300px;">
                        <div class="comment-content comment-markdown comment-markdown-preview" title="<?php echo e_decoded($comment['content']); ?>">
                            <?php echo renderCommentContent($comment['content']); ?>
                        </div>
                    </td>
                    <td>
                        <?php if ($comment['article_id'] > 0 && $comment['article_title']): ?>
                        <a href="/article.php?slug=<?php echo e($comment['article_slug']); ?>" target="_blank" rel="noopener">
                            <?php echo e(truncate($comment['article_title'], 20)); ?>
                        </a>
                        <?php else: ?>
                        <span style="color: var(--text-light);">留言板</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo timeAgo($comment['created_at']); ?></td>
                    <td>
                        <span class="badge <?php echo $comment['status'] ? 'badge-success' : 'badge-warning'; ?>">
                            <?php echo $comment['status'] ? '已显示' : '待审核'; ?>
                        </span>
                    </td>
                    <td>
                        <!-- 单行操作全部改为 JS fetch，不再用嵌套 form。
                             data-comment-id 指定评论 id，data-single-action 指定动作。 -->
                        <div style="display: flex; gap: 4px;">
                            <?php if (!$comment['status']): ?>
                            <button type="button" class="btn btn-sm btn-success"
                                data-single-action="approve" data-comment-id="<?php echo (int)$comment['id']; ?>"
                                data-confirm="确定通过这条评论？">通过</button>
                            <?php else: ?>
                            <button type="button" class="btn btn-sm btn-secondary"
                                data-single-action="reject" data-comment-id="<?php echo (int)$comment['id']; ?>"
                                data-confirm="确定拒绝这条评论？">拒绝</button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-primary" data-reply-id="<?php echo $comment['id']; ?>">回复</button>
                            <button type="button" class="btn btn-sm btn-danger"
                                data-single-action="delete" data-comment-id="<?php echo (int)$comment['id']; ?>"
                                data-confirm="确定删除这条评论？">删除</button>
                        </div>
                    </td>
                </tr>
                <!-- 回复表单 -->
                <tr id="reply-form-<?php echo $comment['id']; ?>" style="display: none;">
                    <td colspan="7" style="background: var(--bg-color); padding: 16px;">
                        <div class="reply-form" style="margin: 0;">
                            <textarea id="reply-content-<?php echo $comment['id']; ?>" placeholder="输入回复内容，支持 Markdown..." aria-describedby="reply-markdown-hint-<?php echo $comment['id']; ?>" rows="3"></textarea>
                            <div class="form-hint" id="reply-markdown-hint-<?php echo $comment['id']; ?>">支持 Markdown：**粗体**、[链接](https://example.com)、列表、引用和代码块，最多 5000 字。</div>
                            <div style="display: flex; gap: 8px;">
                                <button type="button" class="btn btn-sm btn-primary" data-submit-reply="<?php echo $comment['id']; ?>">发送回复</button>
                                <button type="button" class="btn btn-sm btn-secondary" data-cancel-reply="<?php echo $comment['id']; ?>">取消</button>
                            </div>
                        </div>
                    </td>
                </tr>
                <!-- 显示已有回复 -->
                <?php if (!empty($comment['replies'])): ?>
                <?php foreach ($comment['replies'] as $reply): ?>
                <tr>
                    <td colspan="7" style="background: var(--bg-color); padding: 12px 16px;">
                        <div style="display: flex; gap: 8px; align-items: flex-start; margin-left: 40px;">
                            <span style="color: var(--primary-color); font-weight: 600; font-size: 0.85rem;">管理员回复:</span>
                            <div style="flex: 1; min-width: 0;">
                                <div class="comment-content comment-markdown"><?php echo renderCommentContent($reply['content']); ?></div>
                                <div style="color: var(--text-light); font-size: 0.75rem; margin-top: 4px;"><?php echo timeAgo($reply['created_at']); ?></div>
                            </div>
                            <button type="button" class="btn btn-sm btn-danger"
                                data-single-action="delete" data-comment-id="<?php echo (int)$reply['id']; ?>"
                                data-confirm="确定删除这条回复？">删除</button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if (empty($comments)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-light); padding: 40px;">暂无评论</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <?php
        $urlPattern = '/admin/comments.php?page=%d&status=' . urlencode($status);
        echo pagination($page, $totalPages, $urlPattern);
        ?>
    </div>
</div>

<script src="/assets/js/admin/admin-comments.js?v=<?php echo APP_VERSION; ?>"></script>

<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
