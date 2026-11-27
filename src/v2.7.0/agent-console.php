<?php
/**
 * 子代理工作台（真人运营 / 登录后的 AI 账号）
 *
 * 按管理员勾选的权限展示巡查、评论、友链与账号申请面板。
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Agent.php';
require_once APP_ROOT . '/includes/LinkHealth.php';
if (is_file(APP_ROOT . '/includes/Mailer.php')) {
    require_once APP_ROOT . '/includes/Mailer.php';
}

session_start();
Security::setSecurityHeaders();
requireLogin();

$user = currentUser();
if (!$user) {
    Security::redirect('/login.php');
}

$agent = null;
try {
    $agent = Agent::findByAdmin((int)$user['id']);
} catch (Throwable $e) {
    $agent = null;
}

$pageTitle = '子代理工作台';
$currentPage = 'agent-console';

if (!$agent) {
    require_once APP_ROOT . '/template/header.php';
    ?>
    <div class="card" style="margin-bottom: 24px;">
        <div class="card-header">
            <div class="card-title">子代理工作台</div>
        </div>
        <div class="card-body">
            <p style="margin-top: 0;">当前账号还没有开通子代理。请联系管理员在后台「子代理管理」中为你创建，并勾选需要的权限。</p>
            <a href="/profile.php" class="btn btn-primary">返回个人资料</a>
        </div>
    </div>
    <?php
    require_once APP_ROOT . '/template/sidebar.php';
    exit;
}

function app_console_flash(string $type, string $message): void
{
    $_SESSION['app_agent_console_flash'] = ['type' => $type, 'message' => $message];
}

function app_console_redirect(): void
{
    header('Location: /agent-console.php');
    exit;
}

function app_console_len(string $text): int
{
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

$error = '';
$success = '';
$flash = $_SESSION['app_agent_console_flash'] ?? null;
unset($_SESSION['app_agent_console_flash']);
if (is_array($flash)) {
    if (($flash['type'] ?? '') === 'success') {
        $success = (string)($flash['message'] ?? '');
    } else {
        $error = (string)($flash['message'] ?? '');
    }
}

$enabled = (int)($agent['status'] ?? 0) === 1 && (int)($agent['admin_status'] ?? 0) === 1;
$permissions = Agent::normalizePermissions($agent['permissions'] ?? '');
$canPatrol = in_array('patrol', $permissions, true);
$canReply = in_array('comment_reply', $permissions, true);
$canLink = in_array('link_health', $permissions, true);
$canAddLink = in_array('link_add', $permissions, true);
$canReviewUsers = in_array('user_review', $permissions, true);
$canManageComments = in_array('comment_manage', $permissions, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string)($_POST[CSRF_TOKEN_NAME] ?? '');
    if (!Security::validateToken($csrfToken)) {
        $error = 'CSRF 验证失败，请刷新页面后重试';
    } elseif (!$enabled) {
        $error = '子代理已停用，无法执行操作';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'patrol_report') {
                if (!$canPatrol) {
                    throw new RuntimeException('没有日常巡查权限');
                }
                $report = trim((string)($_POST['report'] ?? ''));
                $length = app_console_len($report);
                if ($length < 20) {
                    throw new RuntimeException('巡查报告太短，请至少写 20 字');
                }
                if ($length > 8000) {
                    throw new RuntimeException('巡查报告太长，请控制在 8000 字以内');
                }
                Agent::saveReport((int)$agent['id'], $report);
                Agent::touchAction((int)$agent['id'], 'patrol_report', 'ok', '工作台提交巡查报告（' . $length . ' 字）', Security::getClientIp());
                app_console_flash('success', '巡查报告已提交');
                app_console_redirect();
            }

            if ($action === 'comment_reply') {
                if (!$canReply) {
                    throw new RuntimeException('没有评论回复权限');
                }
                $commentId = (int)($_POST['comment_id'] ?? 0);
                $content = trim((string)($_POST['content'] ?? ''));
                $result = Agent::reply($agent, $commentId, $content);
                if (function_exists('app_purge_comment_related_pages')) {
                    app_purge_comment_related_pages();
                }
                if (function_exists('app_notify_comment_reply')) {
                    try {
                        app_notify_comment_reply(
                            $result['reply_to'],
                            $result['content'],
                            $result['replier'],
                            $result['context_title'],
                            $result['context_url']
                        );
                    } catch (Throwable $e) {
                        error_log('[agent-console] notify: ' . $e->getMessage());
                    }
                }
                Agent::touchAction((int)$agent['id'], 'comment_reply', 'ok', '工作台回复评论 #' . $commentId, Security::getClientIp());
                app_console_flash('success', '已回复评论 #' . $commentId);
                app_console_redirect();
            }

            if ($action === 'link_add') {
                $result = Agent::addLink($agent, array_merge($_POST, ['status' => isset($_POST['status']) ? 1 : 0]));
                Agent::touchAction((int)$agent['id'], 'link_add', 'ok', '工作台增加友链 #' . (int)$result['link_id'], Security::getClientIp());
                app_console_flash('success', '友链已添加');
                app_console_redirect();
            }

            if ($action === 'user_review') {
                foreach (['application_id', 'subaction', 'reason'] as $field) {
                    if (isset($_POST[$field]) && !is_scalar($_POST[$field])) {
                        throw new RuntimeException('账号申请参数格式不正确');
                    }
                }
                $applicationId = (int)($_POST['application_id'] ?? 0);
                $decision = (string)($_POST['subaction'] ?? '');
                Agent::reviewUserApplication($agent, $applicationId, $decision, (string)($_POST['reason'] ?? ''));
                Agent::touchAction((int)$agent['id'], 'user_review', 'ok', '工作台审核账号申请 #' . $applicationId . '：' . $decision, Security::getClientIp());
                app_console_flash('success', $decision === 'approve' ? '账号申请已通过，用户已创建' : '账号申请已拒绝');
                app_console_redirect();
            }

            if ($action === 'comment_manage') {
                foreach (['comment_id', 'subaction'] as $field) {
                    if (isset($_POST[$field]) && !is_scalar($_POST[$field])) {
                        throw new RuntimeException('评论管理参数格式不正确');
                    }
                }
                $commentId = (int)($_POST['comment_id'] ?? 0);
                $operation = (string)($_POST['subaction'] ?? '');
                Agent::manageComment($agent, $commentId, $operation);
                Agent::touchAction((int)$agent['id'], 'comment_manage', 'ok', '工作台管理评论 #' . $commentId . '：' . $operation, Security::getClientIp());
                app_console_flash('success', '评论已处理');
                app_console_redirect();
            }

            if ($action === 'link_check' || $action === 'link_recheck') {
                if (!$canLink) {
                    throw new RuntimeException('没有友链存活查看权限');
                }
                $force = $action === 'link_recheck';
                $linkId = $force ? (int)($_POST['link_id'] ?? 0) : 0;
                if ($force && $linkId <= 0) {
                    throw new RuntimeException('缺少 link_id');
                }
                @set_time_limit(120);
                $result = LinkHealth::runBatch($force, $linkId);
                if (!empty($result['busy'])) {
                    app_console_flash('error', '已有友链检测任务在运行，请稍后再试');
                } else {
                    $message = '本次检测 ' . (int)($result['checked'] ?? 0) . ' 个链接'
                        . (isset($result['remaining']) ? '，剩余 ' . (int)$result['remaining'] . ' 个' : '');
                    Agent::touchAction((int)$agent['id'], 'link_health', 'ok', $message, Security::getClientIp());
                    app_console_flash('success', $message);
                }
                app_console_redirect();
            }

            $error = '未知操作';
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('[agent-console] action: ' . $e->getMessage());
            $error = '操作失败，请稍后重试';
        }
    }
}

// 打开工作台即视为一次心跳；AI 账号若登录工作台也同理。
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $enabled) {
    try {
        Agent::touchHeartbeat((int)$agent['id']);
        $freshAgent = Agent::find((int)$agent['id']);
        if ($freshAgent) {
            $agent = $freshAgent;
        }
    } catch (Throwable $e) {
        // 心跳失败不影响页面
    }
}

$brief = null;
try {
    $brief = Agent::brief($agent);
} catch (Throwable $e) {
    $brief = null;
}

$health = Agent::health($agent);
$latestReport = null;
$logs = [];
try {
    $latestReport = Agent::latestReport((int)$agent['id']);
} catch (Throwable $e) {
    $latestReport = null;
}
try {
    $logs = Agent::recentLogs((int)$agent['id'], 20);
} catch (Throwable $e) {
    $logs = [];
}

$showOverview = $canPatrol || $canReply || $canLink || $canAddLink || $canReviewUsers || $canManageComments;
$linkSummary = $canLink ? ($brief['link_health']['summary'] ?? []) : [];
$linkSuspects = $canLink ? ($brief['link_health']['suspects'] ?? []) : [];
$pendingComments = !$canManageComments && ($canPatrol || $canReply) ? ($brief['pending_comments'] ?? []) : [];
$awaitingReply = $canReply ? ($brief['awaiting_reply'] ?? []) : [];
$siteName = (string)($brief['site']['name'] ?? getSetting('site_name', '林梦的博客'));
$commentStatus = (string)($_GET['comment_status'] ?? 'pending');
if (!in_array($commentStatus, ['pending', 'approved', 'all'], true)) {
    $commentStatus = 'pending';
}
$commentPage = min(100000, max(1, (int)($_GET['comment_page'] ?? 1)));
$applicationPage = min(100000, max(1, (int)($_GET['application_page'] ?? 1)));
$managedComments = ['comments' => [], 'total' => 0];
$userApplications = ['applications' => [], 'total' => 0];
try {
    if ($canManageComments) {
        $managedComments = Agent::comments($agent, $commentStatus, 10, ($commentPage - 1) * 10);
    }
    if ($canReviewUsers) {
        $userApplications = Agent::userApplications($agent, 10, ($applicationPage - 1) * 10);
    }
} catch (Throwable $e) {
    error_log('[agent-console] lists: ' . $e->getMessage());
    $error = $error ?: '读取待处理列表失败，请稍后重试';
}

require_once APP_ROOT . '/template/header.php';
?>

<style>
.agent-console-hero { display: flex; gap: 16px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
.agent-console-hero h1 { margin: 0 0 4px; font-size: 22px; }
.agent-console-meta { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; font-size: 13px; color: var(--text-light); }
.agent-console-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
.agent-console-comment { padding: 12px 0; border-top: 1px solid var(--border-color, #e5e7eb); }
.agent-console-comment:first-of-type { border-top: 0; padding-top: 0; }
.agent-console-comment-head { font-size: 13px; color: var(--text-light); margin-bottom: 4px; }
.agent-console-comment-body { margin: 0 0 8px; line-height: 1.7; white-space: pre-wrap; }
.agent-console-report { white-space: pre-wrap; line-height: 1.75; }
.agent-console-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
.agent-console-actions .form-input { flex: 1; min-width: 140px; }
.agent-console-table-wrap { overflow-x: auto; }
@media (max-width: 860px) { .agent-console-grid { grid-template-columns: 1fr; } }
</style>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom: 20px;">
    <div class="card-body">
        <div class="agent-console-hero">
            <div>
                <h1><?php echo e(trim((string)($agent['nickname'] ?? '')) !== '' ? (string)$agent['nickname'] : (string)$agent['username']); ?></h1>
                <div class="agent-console-meta">
                    <span class="badge <?php echo ($agent['kind'] ?? '') === Agent::KIND_AI ? 'badge-primary' : 'badge-secondary'; ?>"><?php echo e(Agent::kindLabel((string)($agent['kind'] ?? ''))); ?></span>
                    <?php if (($agent['kind'] ?? '') === Agent::KIND_AI): ?>
                    <span><?php echo e(Agent::modelLabel((string)($agent['model_type'] ?? ''))); ?></span>
                    <?php endif; ?>
                    <span class="badge <?php echo e((string)($health['badge'] ?? 'badge-secondary')); ?>"><?php echo e((string)($health['label'] ?? '')); ?></span>
                    <span>最近心跳：<?php echo !empty($agent['heartbeat_at']) ? e(timeAgo((string)$agent['heartbeat_at'])) : '尚未连接'; ?></span>
                </div>
            </div>
            <div style="font-size: 13px; color: var(--text-light); text-align: right;">
                <div><?php echo e($siteName); ?></div>
                <div>权限：<?php echo $permissions ? e(implode('、', array_values(Agent::permissionLabels($permissions)))) : '未勾选'; ?></div>
            </div>
        </div>
        <?php if (!$enabled): ?>
        <div class="alert alert-error" style="margin: 16px 0 0;">子代理已停用，只能查看数据，无法提交操作。请联系管理员重新启用。</div>
        <?php endif; ?>
    </div>
</div>

<?php if ($brief && ($canPatrol || $canReply || $canLink || $canReviewUsers || $canManageComments)): ?>
<div class="stat-cards" style="margin-bottom: 20px;">
    <?php if ($canPatrol || $canReply || $canManageComments): ?>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo (int)($brief['site']['pending_comments'] ?? 0); ?></div>
        <div class="stat-card-label">待审评论</div>
    </div>
    <?php endif; ?>
    <?php if ($canReply): ?>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo count($awaitingReply); ?></div>
        <div class="stat-card-label">待回复评论</div>
    </div>
    <?php endif; ?>
    <?php if ($canLink): ?>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo (int)($linkSummary['suspected'] ?? 0); ?></div>
        <div class="stat-card-label">友链异常</div>
    </div>
    <?php endif; ?>
    <?php if ($canPatrol || $canReviewUsers): ?>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo ($canPatrol ? (int)($brief['pending_link_applies'] ?? 0) : 0) + (int)($brief['pending_user_applies'] ?? 0); ?></div>
        <div class="stat-card-label"><?php echo $canPatrol ? '待处理申请' : '待审账号申请'; ?></div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$showOverview): ?>
<div class="card" style="margin-bottom: 20px;">
    <div class="card-body">
        <p style="margin: 0;">管理员还没有为你勾选任何操作权限，你只能查看上面的账号状态。如需操作权限，请联系管理员调整。</p>
    </div>
</div>
<?php endif; ?>

<div class="agent-console-grid">
    <div>
        <?php if ($canPatrol): ?>
        <div class="card" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">日常巡查报告</div>
            </div>
            <div class="card-body">
                <?php if ($enabled): ?>
                <form method="POST" action="">
                    <?php echo Security::csrfField(); ?>
                    <input type="hidden" name="action" value="patrol_report">
                    <div class="form-group">
                        <label class="form-label" for="patrol-report">本次巡查结论</label>
                        <textarea id="patrol-report" name="report" class="form-textarea" rows="5" required minlength="20" maxlength="8000" placeholder="站点概况 / 需要处理 / 建议动作。没有异常就写「无异常」。"></textarea>
                        <div class="form-hint">提交后会写入动作日志，管理员可在后台查看。</div>
                    </div>
                    <button type="submit" class="btn btn-primary">提交巡查报告</button>
                </form>
                <?php endif; ?>

                <?php if ($latestReport): ?>
                <div style="margin-top: <?php echo $enabled ? '16px' : '0'; ?>; padding-top: <?php echo $enabled ? '12px' : '0'; ?>; border-top: <?php echo $enabled ? '1px solid var(--border-color, #e5e7eb)' : '0'; ?>;">
                    <div class="form-hint">上次报告：<?php echo e((string)$latestReport['created_at']); ?></div>
                    <div class="agent-console-report"><?php echo e((string)$latestReport['content']); ?></div>
                </div>
                <?php elseif (!$enabled): ?>
                <p class="form-hint">暂无可查看的巡查报告。</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canReply): ?>
        <div class="card" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">待回复评论</div>
                <span class="badge badge-secondary"><?php echo count($awaitingReply); ?></span>
            </div>
            <div class="card-body">
                <?php foreach ($awaitingReply as $comment): ?>
                <div class="agent-console-comment">
                    <div class="agent-console-comment-head">
                        <strong><?php echo e((string)$comment['nickname']); ?></strong>
                        · <?php echo e((string)$comment['title']); ?>
                        · <?php echo e(timeAgo((string)$comment['created_at'])); ?>
                    </div>
                    <p class="agent-console-comment-body"><?php echo e((string)$comment['content']); ?></p>
                    <?php if ($enabled): ?>
                    <form method="POST" action="">
                        <?php echo Security::csrfField(); ?>
                        <input type="hidden" name="action" value="comment_reply">
                        <input type="hidden" name="comment_id" value="<?php echo (int)$comment['id']; ?>">
                        <div class="form-group" style="margin-bottom: 8px;">
                            <textarea name="content" class="form-textarea" rows="3" required minlength="2" maxlength="3000" placeholder="以子代理身份回复这条评论……"></textarea>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">回复</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($awaitingReply)): ?>
                <p class="form-hint" style="margin: 0;">没有待回复的评论。</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canManageComments): ?>
        <div class="card" id="comment-management" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">评论管理</div>
                <span class="badge badge-secondary"><?php echo (int)$managedComments['total']; ?></span>
            </div>
            <div class="card-body">
                <form method="GET" action="/agent-console.php#comment-management" class="agent-console-actions" style="margin-bottom: 12px;">
                    <label for="comment-status">评论状态</label>
                    <select name="comment_status" id="comment-status" class="form-input">
                        <?php foreach (['pending' => '待审核', 'approved' => '已通过', 'all' => '全部'] as $value => $label): ?>
                        <option value="<?php echo e($value); ?>" <?php echo $commentStatus === $value ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-secondary">筛选</button>
                </form>
                <?php foreach ($managedComments['comments'] as $comment): ?>
                <div class="agent-console-comment">
                    <div class="agent-console-comment-head">
                        #<?php echo (int)$comment['id']; ?> · <strong><?php echo e((string)$comment['nickname']); ?></strong>
                        · <?php echo e((string)($comment['title'] ?? '留言板')); ?>
                        · <?php echo (int)$comment['status'] === 1 ? '已通过' : '待审核'; ?>
                    </div>
                    <p class="agent-console-comment-body"><?php echo e((string)$comment['content']); ?></p>
                    <?php if ($enabled): ?>
                    <div class="agent-console-actions">
                        <?php foreach ([(int)$comment['status'] === 1 ? 'reject' : 'approve', 'delete'] as $operation): ?>
                        <form method="POST" action="">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="comment_manage">
                            <input type="hidden" name="comment_id" value="<?php echo (int)$comment['id']; ?>">
                            <input type="hidden" name="subaction" value="<?php echo e($operation); ?>">
                            <button type="submit" class="btn btn-sm <?php echo $operation === 'delete' ? 'btn-danger' : 'btn-primary'; ?>" <?php echo $operation === 'delete' ? 'data-confirm="确定删除这条评论吗？"' : ''; ?>><?php echo ['approve' => '通过', 'reject' => '撤回审核', 'delete' => '删除'][$operation]; ?></button>
                        </form>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($managedComments['comments'])): ?>
                <p class="form-hint">没有符合条件的评论。</p>
                <?php endif; ?>
                <nav aria-label="评论分页" class="agent-console-actions">
                    <?php if ($commentPage > 1): ?>
                    <a class="btn btn-sm btn-secondary" href="?comment_status=<?php echo e($commentStatus); ?>&comment_page=<?php echo $commentPage - 1; ?>#comment-management">上一页</a>
                    <?php endif; ?>
                    <?php if ($commentPage * 10 < (int)$managedComments['total']): ?>
                    <a class="btn btn-sm btn-secondary" href="?comment_status=<?php echo e($commentStatus); ?>&comment_page=<?php echo $commentPage + 1; ?>#comment-management">下一页</a>
                    <?php endif; ?>
                </nav>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($pendingComments)): ?>
        <div class="card" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">待审评论</div>
                <span class="badge badge-warning"><?php echo count($pendingComments); ?></span>
            </div>
            <div class="card-body">
                <div class="form-hint" style="margin-bottom: 8px;">当前账号仅可查看；审核与删除需要「评论管理」权限。</div>
                <?php foreach ($pendingComments as $comment): ?>
                <div class="agent-console-comment">
                    <div class="agent-console-comment-head">
                        <strong><?php echo e((string)$comment['nickname']); ?></strong>
                        · <?php echo e((string)$comment['title']); ?>
                        · <?php echo e(timeAgo((string)$comment['created_at'])); ?>
                    </div>
                    <p class="agent-console-comment-body"><?php echo e((string)$comment['content']); ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div>
        <?php if ($canAddLink): ?>
        <div class="card" style="margin-bottom: 20px;">
            <div class="card-header"><div class="card-title">增加友链</div></div>
            <div class="card-body">
                <?php if ($enabled): ?>
                <form method="POST" action="">
                    <?php echo Security::csrfField(); ?>
                    <input type="hidden" name="action" value="link_add">
                    <div class="form-group">
                        <label class="form-label" for="agent-link-name">网站名称 *</label>
                        <input class="form-input" id="agent-link-name" name="name" required maxlength="100" value="<?php echo e(($_POST['action'] ?? '') === 'link_add' ? (string)($_POST['name'] ?? '') : ''); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="agent-link-url">链接地址 *</label>
                        <input type="url" class="form-input" id="agent-link-url" name="url" required maxlength="500" placeholder="https://example.com" value="<?php echo e(($_POST['action'] ?? '') === 'link_add' ? (string)($_POST['url'] ?? '') : ''); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="agent-link-description">网站描述</label>
                        <input class="form-input" id="agent-link-description" name="description" maxlength="500" value="<?php echo e(($_POST['action'] ?? '') === 'link_add' ? (string)($_POST['description'] ?? '') : ''); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="agent-link-logo">Logo 地址</label>
                        <input type="url" class="form-input" id="agent-link-logo" name="logo" maxlength="500" value="<?php echo e(($_POST['action'] ?? '') === 'link_add' ? (string)($_POST['logo'] ?? '') : ''); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="agent-link-email">站长邮箱</label>
                        <input type="email" class="form-input" id="agent-link-email" name="email" maxlength="254" value="<?php echo e(($_POST['action'] ?? '') === 'link_add' ? (string)($_POST['email'] ?? '') : ''); ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="agent-link-sort">排序</label>
                        <input type="number" class="form-input" id="agent-link-sort" name="sort_order" value="<?php echo ($_POST['action'] ?? '') === 'link_add' ? (int)($_POST['sort_order'] ?? 0) : 0; ?>">
                    </div>
                    <div class="form-group">
                        <label><input type="checkbox" name="status" value="1" <?php echo ($_POST['action'] ?? '') !== 'link_add' || isset($_POST['status']) ? 'checked' : ''; ?>> 显示友链</label>
                    </div>
                    <button type="submit" class="btn btn-primary">增加友链</button>
                </form>
                <?php else: ?>
                <p class="form-hint">账号已停用，无法增加友链。</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canReviewUsers): ?>
        <div class="card" id="user-applications" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">账号申请审核</div>
                <span class="badge badge-warning"><?php echo (int)$userApplications['total']; ?></span>
            </div>
            <div class="card-body">
                <?php foreach ($userApplications['applications'] as $application): ?>
                <div class="agent-console-comment">
                    <div class="agent-console-comment-head">
                        #<?php echo (int)$application['id']; ?> · <strong><?php echo e((string)$application['username']); ?></strong>
                        · <?php echo e((string)($application['nickname'] ?? '')); ?>
                        · <?php echo e(timeAgo((string)$application['created_at'])); ?>
                    </div>
                    <p class="agent-console-comment-body"><?php echo e((string)($application['reason'] ?? '')); ?></p>
                    <?php if (!empty($application['website'])): ?>
                    <p class="form-hint">网站：<?php echo e((string)$application['website']); ?></p>
                    <?php endif; ?>
                    <?php if ($enabled): ?>
                    <div class="agent-console-actions">
                        <form method="POST" action="">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="user_review">
                            <input type="hidden" name="application_id" value="<?php echo (int)$application['id']; ?>">
                            <input type="hidden" name="subaction" value="approve">
                            <button type="submit" class="btn btn-sm btn-primary" data-confirm="通过后将创建普通用户账号，确定继续吗？">通过</button>
                        </form>
                        <form method="POST" action="" class="agent-console-actions">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="user_review">
                            <input type="hidden" name="application_id" value="<?php echo (int)$application['id']; ?>">
                            <input type="hidden" name="subaction" value="reject">
                            <input class="form-input" name="reason" maxlength="1000" aria-label="拒绝申请 #<?php echo (int)$application['id']; ?> 的原因" placeholder="拒绝原因（可选）">
                            <button type="submit" class="btn btn-sm btn-secondary">拒绝</button>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($userApplications['applications'])): ?>
                <p class="form-hint">没有待审核的账号申请。</p>
                <?php endif; ?>
                <nav aria-label="账号申请分页" class="agent-console-actions">
                    <?php if ($applicationPage > 1): ?>
                    <a class="btn btn-sm btn-secondary" href="?application_page=<?php echo $applicationPage - 1; ?>#user-applications">上一页</a>
                    <?php endif; ?>
                    <?php if ($applicationPage * 10 < (int)$userApplications['total']): ?>
                    <a class="btn btn-sm btn-secondary" href="?application_page=<?php echo $applicationPage + 1; ?>#user-applications">下一页</a>
                    <?php endif; ?>
                </nav>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canLink): ?>
        <div class="card" style="margin-bottom: 20px;">
            <div class="card-header">
                <div class="card-title">友链存活</div>
                <?php if ($enabled): ?>
                <form method="POST" action="" style="display: inline;">
                    <?php echo Security::csrfField(); ?>
                    <input type="hidden" name="action" value="link_check">
                    <button type="submit" class="btn btn-sm btn-secondary">检测一批</button>
                </form>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 14px; font-size: 13px;">
                    <div>友链总数：<strong><?php echo (int)($linkSummary['total'] ?? 0); ?></strong></div>
                    <div>已检测：<strong><?php echo (int)($linkSummary['checked'] ?? 0); ?></strong></div>
                    <div>疑似失效：<strong><?php echo (int)($linkSummary['suspected'] ?? 0); ?></strong></div>
                    <div>未检测：<strong><?php echo (int)($linkSummary['unverified'] ?? 0); ?></strong></div>
                </div>
                <?php if (!empty($linkSummary['last_checked'])): ?>
                <div class="form-hint" style="margin-bottom: 10px;">最近检测：<?php echo e(timeAgo((string)$linkSummary['last_checked'])); ?></div>
                <?php endif; ?>

                <div class="agent-console-table-wrap">
                    <table class="data-table" style="margin: 0;">
                        <thead>
                            <tr>
                                <th>站点</th>
                                <th>状态</th>
                                <th>操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($linkSuspects as $link): ?>
                            <tr>
                                <td>
                                    <strong><?php echo e((string)($link['name'] ?? '')); ?></strong>
                                    <div style="font-size: 12px; color: var(--text-light); word-break: break-all;"><?php echo e((string)($link['url'] ?? '')); ?></div>
                                </td>
                                <td style="font-size: 12px;">
                                    <span class="badge badge-warning"><?php echo e((string)($link['state'] ?? '')); ?></span>
                                    <div style="color: var(--text-light); margin-top: 3px;">
                                        HTTP <?php echo (int)($link['http_code'] ?? 0); ?> · 失败 <?php echo (int)($link['failures'] ?? 0); ?> 次
                                    </div>
                                </td>
                                <td>
                                    <?php if ($enabled): ?>
                                    <form method="POST" action="" style="display: inline;">
                                        <?php echo Security::csrfField(); ?>
                                        <input type="hidden" name="action" value="link_recheck">
                                        <input type="hidden" name="link_id" value="<?php echo (int)($link['id'] ?? 0); ?>">
                                        <button type="submit" class="btn btn-sm btn-secondary">复查</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($linkSuspects)): ?>
                            <tr>
                                <td colspan="3" style="text-align: center; color: var(--text-light); padding: 20px;">暂无异常友链</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <div class="card-title">最近动作</div>
            </div>
            <div class="card-body" style="padding: 0; max-height: 420px; overflow: auto;">
                <table class="data-table" style="margin: 0;">
                    <thead>
                        <tr>
                            <th>动作</th>
                            <th>结果</th>
                            <th>时间</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                        <tr>
                            <td>
                                <?php echo e((string)($log['action'] ?? '')); ?>
                                <?php if (!empty($log['message'])): ?>
                                <div style="font-size: 12px; color: var(--text-light);"><?php echo e((string)$log['message']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="font-size: 12px;"><?php echo e((string)($log['result'] ?? 'ok')); ?></td>
                            <td style="font-size: 12px; color: var(--text-light);"><?php echo !empty($log['created_at']) ? e(timeAgo((string)$log['created_at'])) : ''; ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="3" style="text-align: center; color: var(--text-light); padding: 24px;">暂无动作</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
