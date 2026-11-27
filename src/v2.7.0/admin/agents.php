<?php
/**
 * 子代理管理（AI 子代理 / 真人运营）
 *
 * 管理员在这里创建与 app_admin 关联的子代理账号、勾选权限、选择 AI/真人、
 * 绑定文本或多模态模型，并生成可直接发给 AI 的协作提示词。
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Agent.php';
require_once APP_ROOT . '/includes/AiProvider.php';

session_start();
requireFreshAdmin();

$error = '';
$success = '';

$flash = $_SESSION['app_agent_flash'] ?? null;
unset($_SESSION['app_agent_flash']);
if (is_array($flash)) {
    if (($flash['type'] ?? '') === 'success') {
        $success = (string)($flash['message'] ?? '');
    } else {
        $error = (string)($flash['message'] ?? '');
    }
}

function app_agents_flash(string $type, string $message): void
{
    $_SESSION['app_agent_flash'] = ['type' => $type, 'message' => $message];
}

function app_agents_redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function app_agents_text(string $text, int $limit): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $limit, 'UTF-8');
    }
    return substr($text, 0, $limit);
}

$postAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
$isSaveRequest = $postAction === 'save_agent';
$csrfOk = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string)($_POST[CSRF_TOKEN_NAME] ?? '');
    $csrfOk = Security::validateToken($csrfToken);
    if (!$csrfOk) {
        $error = 'CSRF 验证失败，请刷新页面后重试';
        $postAction = '';
    }
}

try {
    Agent::ensureSchema();
} catch (Throwable $e) {
    error_log('[admin-agents] schema: ' . $e->getMessage());
    $error = $error ?: '子代理数据表初始化失败，请检查数据库';
}

// ---- 保存（新建 / 编辑） ----
if ($postAction === 'save_agent' && $csrfOk) {
    $agentId = (int)($_POST['agent_id'] ?? 0);
    $existing = $agentId > 0 ? Agent::find($agentId) : null;
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $email = trim((string)($_POST['email'] ?? ''));
    $nickname = trim((string)($_POST['nickname'] ?? ''));
    $kind = ($_POST['kind'] ?? '') === Agent::KIND_HUMAN ? Agent::KIND_HUMAN : Agent::KIND_AI;
    $modelType = ($_POST['model_type'] ?? '') === Agent::MODEL_MULTIMODAL ? Agent::MODEL_MULTIMODAL : Agent::MODEL_TEXT;
    $providerId = (int)($_POST['provider_id'] ?? 0);
    $permissions = Agent::normalizePermissions($_POST['permissions'] ?? []);
    $status = isset($_POST['status']) ? 1 : 0;
    $instructions = trim((string)($_POST['instructions'] ?? ''));
    $instructions = app_agents_text($instructions, 4000);

    if ($kind !== Agent::KIND_AI) {
        $modelType = Agent::MODEL_TEXT;
        $providerId = 0;
    }

    if ($agentId < 0) {
        $error = '子代理账号参数无效，请刷新页面后重试';
    } elseif ($agentId > 0 && !$existing) {
        $error = '子代理不存在或已被删除';
    } elseif ($existing && ($existing['admin_role'] ?? '') === 'admin') {
        $error = '该子代理关联的账号是管理员，请先在「用户管理」调整角色';
    } elseif ($username === '' || $email === '') {
        $error = '请填写用户名和邮箱';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = '邮箱格式不正确';
    } elseif (strlen($username) < 3) {
        $error = '用户名至少 3 个字符';
    } elseif ($agentId === 0 && $password === '') {
        $error = '新子代理必须设置登录密码';
    } else {
        try {
            $adminId = $existing ? (int)$existing['admin_id'] : 0;
            $exists = (int)db()->fetchColumn(
                'SELECT COUNT(*) FROM app_admin WHERE username = ? AND id != ?',
                [$username, $adminId]
            );
            if ($exists > 0) {
                $error = '用户名已存在';
            }

            if (empty($error) && $password !== '') {
                $strength = Security::checkPasswordStrength($password);
                if (!$strength['strong']) {
                    $error = '密码强度不足: ' . implode(', ', $strength['errors']);
                }
            }

            if (empty($error) && $providerId > 0) {
                $providerExists = (int)db()->fetchColumn('SELECT COUNT(*) FROM app_ai_provider WHERE id = ?', [$providerId]);
                if ($providerExists === 0) {
                    $error = '选择的 AI Provider 不存在';
                }
            }

            if (empty($error)) {
                $now = date('Y-m-d H:i:s');
                $permissionString = implode(',', $permissions);
                $displayName = $nickname !== '' ? $nickname : $username;

                if ($agentId > 0 && $existing) {
                    $adminData = [
                        'username' => $username,
                        'email' => $email,
                        'nickname' => $displayName,
                        'status' => $status,
                    ];
                    $passwordChanged = ($password !== '');
                    if ($passwordChanged) {
                        $adminData['password'] = Security::hashPassword($password);
                        $adminData['remember_token'] = null;
                    }
                    $agentData = [
                        'kind' => $kind,
                        'model_type' => $modelType,
                        'provider_id' => $providerId,
                        'permissions' => $permissionString,
                        'instructions' => $instructions !== '' ? $instructions : null,
                        'status' => $status,
                        'updated_at' => $now,
                    ];
                    if ($kind === Agent::KIND_HUMAN || $passwordChanged) {
                        // 改成真人、或重置了登录密码后立刻吊销令牌：
                        // 旧密码/旧令牌一旦泄露，不能继续调用 Agent API。
                        $agentData['token_hash'] = '';
                        $agentData['token_enc'] = null;
                        $agentData['token_hint'] = '';
                    } elseif (trim((string)($existing['token_hash'] ?? '')) === '') {
                        // 从真人改为 AI、或历史数据缺令牌时，自动补一枚，避免详情页提示词只有占位符。
                        $newToken = Agent::issueToken();
                        $agentData['token_hash'] = $newToken['hash'];
                        $agentData['token_enc'] = $newToken['enc'];
                        $agentData['token_hint'] = $newToken['hint'];
                    }
                    db()->beginTransaction();
                    try {
                        db()->update('app_admin', $adminData, 'id = ?', [$adminId]);
                        db()->update('app_agent', $agentData, 'id = ?', [$agentId]);
                        db()->commit();
                    } catch (Throwable $e) {
                        db()->rollback();
                        throw $e;
                    }
                    if ($passwordChanged && (int)$adminId === (int)($_SESSION['user_id'] ?? 0)) {
                        app_store_session_password($adminData['password']);
                    }
                    app_agents_flash('success', $passwordChanged && $kind === Agent::KIND_AI
                        ? '子代理已更新；登录密码已重置，API 令牌已吊销，请重新生成令牌。'
                        : '子代理已更新');
                    app_agents_redirect('agents.php?agent=' . $agentId . '&saved=1#agent-detail');
                } else {
                    $tokenData = $kind === Agent::KIND_AI
                        ? Agent::issueToken()
                        : ['hash' => '', 'enc' => null, 'hint' => ''];
                    db()->beginTransaction();
                    try {
                        $newAdminId = (int)db()->insert('app_admin', [
                            'username' => $username,
                            'password' => Security::hashPassword($password),
                            'email' => $email,
                            'nickname' => $displayName,
                            'role' => 'user',
                            'status' => $status,
                            'created_at' => $now,
                        ]);
                        $newAgentId = (int)db()->insert('app_agent', [
                            'admin_id' => $newAdminId,
                            'kind' => $kind,
                            'model_type' => $modelType,
                            'provider_id' => $providerId,
                            'permissions' => $permissionString,
                            'token_hash' => $tokenData['hash'],
                            'token_enc' => $tokenData['enc'],
                            'token_hint' => $tokenData['hint'],
                            'instructions' => $instructions !== '' ? $instructions : null,
                            'status' => $status,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        db()->commit();
                    } catch (Throwable $e) {
                        db()->rollback();
                        throw $e;
                    }
                    app_agents_flash('success', $kind === Agent::KIND_AI
                        ? '子代理已创建，下面的提示词可直接复制发给 AI。'
                        : '子代理已创建，下面的工作说明可发给运营人员。');
                    app_agents_redirect('agents.php?agent=' . $newAgentId . '&created=1#agent-detail');
                }
            }
        } catch (Throwable $e) {
            error_log('[admin-agents] save: ' . $e->getMessage());
            $error = $error ?: '保存失败，请稍后重试';
        }
    }
}

// ---- 重置令牌 ----
if ($postAction === 'reset_token' && $csrfOk) {
    $agentId = (int)($_POST['agent_id'] ?? 0);
    try {
        $agent = Agent::find($agentId);
        if (!$agent) {
            app_agents_flash('error', '子代理不存在');
        } elseif (($agent['kind'] ?? '') !== Agent::KIND_AI) {
            app_agents_flash('error', '真人子代理不使用令牌；如需 API 访问，请先把类型改为 AI。');
            app_agents_redirect('agents.php?agent=' . $agentId . '#agent-detail');
        } else {
            $tokenData = Agent::issueToken();
            db()->update('app_agent', [
                'token_hash' => $tokenData['hash'],
                'token_enc' => $tokenData['enc'],
                'token_hint' => $tokenData['hint'],
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$agentId]);
            app_agents_flash('success', '令牌已重置，旧令牌立即失效。');
        }
    } catch (Throwable $e) {
        error_log('[admin-agents] reset token: ' . $e->getMessage());
        app_agents_flash('error', '重置令牌失败，请稍后重试');
    }
    app_agents_redirect('agents.php?agent=' . $agentId . '&token_reset=1#agent-detail');
}

// ---- 删除 ----
if ($postAction === 'delete_agent' && $csrfOk) {
    $agentId = (int)($_POST['agent_id'] ?? 0);
    try {
        $agent = Agent::find($agentId);
        if (!$agent) {
            app_agents_flash('error', '子代理不存在');
        } elseif ((int)$agent['admin_id'] === (int)$_SESSION['user_id']) {
            app_agents_flash('error', '不能删除当前登录账号关联的子代理');
        } elseif (($agent['admin_role'] ?? '') === 'admin') {
            app_agents_flash('error', '关联账号是管理员，请先在「用户管理」调整角色');
        } else {
            $adminId = (int)$agent['admin_id'];
            db()->beginTransaction();
            try {
                if (db()->tableExists('app_article')) {
                    db()->update('app_article', ['author_id' => (int)$_SESSION['user_id']], 'author_id = ?', [$adminId]);
                }
                foreach (['app_comment', 'app_gallery'] as $table) {
                    if (db()->tableExists($table)) {
                        db()->update($table, ['user_id' => 0], 'user_id = ?', [$adminId]);
                    }
                }
                db()->delete('app_agent_log', 'agent_id = ?', [$agentId]);
                db()->delete('app_agent_report', 'agent_id = ?', [$agentId]);
                db()->delete('app_agent', 'id = ?', [$agentId]);
                db()->delete('app_admin', 'id = ?', [$adminId]);
                db()->commit();
            } catch (Throwable $e) {
                db()->rollback();
                throw $e;
            }
            app_agents_flash('success', '子代理及其关联账号已删除，文章已转交给当前账号');
        }
    } catch (Throwable $e) {
        error_log('[admin-agents] delete: ' . $e->getMessage());
        app_agents_flash('error', '删除失败，请稍后重试');
    }
    app_agents_redirect('agents.php');
}

// ---- 测试模型连接 ----
if ($postAction === 'test_provider' && $csrfOk) {
    $agentId = (int)($_POST['agent_id'] ?? 0);
    $providerId = (int)($_POST['provider_id'] ?? 0);
    try {
        $provider = $providerId > 0
            ? db()->fetchOne('SELECT * FROM app_ai_provider WHERE id = ? LIMIT 1', [$providerId])
            : resolveAiProvider(0);
        if (!$provider) {
            throw new RuntimeException('没有可用的 AI Provider');
        }
        @set_time_limit(150);
        $ai = new AiProvider($provider);
        $text = $ai->request('请只回复四个字：连接正常', '你是连接测试助手，只回复用户要求的内容，不要添加解释。');
        app_agents_flash('success', '模型连接正常（' . (string)($provider['model'] ?? '') . '）：' . app_agents_text(trim($text), 120));
    } catch (Throwable $e) {
        app_agents_flash('error', '模型连接失败：' . $e->getMessage());
    }
    app_agents_redirect('agents.php' . ($agentId > 0 ? '?agent=' . $agentId . '#agent-detail' : ''));
}

// ---- 列表数据 ----
$agents = [];
try {
    $agents = Agent::listAll();
} catch (Throwable $e) {
    error_log('[admin-agents] list: ' . $e->getMessage());
    $error = $error ?: '读取子代理列表失败';
}

$counters = [
    'pending_comments' => 0,
    'awaiting_reply' => 0,
    'link_suspects' => 0,
    'pending_link_applies' => 0,
    'pending_user_applies' => 0,
];
try {
    $counters = Agent::counters();
} catch (Throwable $e) {
    // 计数失败不阻塞页面
}

$providers = [];
try {
    $providers = db()->fetchAll('SELECT id, name, model, compatibility, enabled FROM app_ai_provider ORDER BY sort_order DESC, id ASC') ?: [];
} catch (Throwable $e) {
    $providers = [];
}

$aiCount = 0;
$onlineCount = 0;
$attentionCount = 0;
foreach ($agents as $agentRow) {
    if (($agentRow['kind'] ?? '') === Agent::KIND_AI) {
        $aiCount++;
    }
    $healthKey = (string)($agentRow['health']['key'] ?? '');
    if (in_array($healthKey, ['active', 'recent'], true)) {
        $onlineCount++;
    }
    if (in_array($healthKey, ['stale', 'offline'], true)) {
        $attentionCount++;
    }
}
$todoCount = (int)$counters['pending_comments'] + (int)$counters['awaiting_reply']
    + (int)$counters['link_suspects'] + (int)$counters['pending_link_applies']
    + (int)$counters['pending_user_applies'];

// ---- 详情 / 编辑 ----
$viewId = (int)($_GET['agent'] ?? ($isSaveRequest ? ($_POST['agent_id'] ?? 0) : 0));
$viewAgent = null;
if ($viewId > 0) {
    try {
        $viewAgent = Agent::find($viewId);
    } catch (Throwable $e) {
        $viewAgent = null;
    }
}

$formAgentId = $isSaveRequest ? max(0, (int)($_POST['agent_id'] ?? 0)) : 0;
if ($formAgentId === 0 && isset($_GET['edit']) && $_GET['edit'] === '1' && $viewAgent) {
    $formAgentId = (int)$viewAgent['id'];
}

$form = [
    'agent_id' => $formAgentId,
    'username' => '',
    'email' => '',
    'nickname' => '',
    'kind' => Agent::KIND_AI,
    'model_type' => Agent::MODEL_TEXT,
    'provider_id' => 0,
    'permissions' => [],
    'status' => 1,
    'instructions' => '',
];

$sourceAgent = null;
if ($formAgentId > 0) {
    $sourceAgent = ($viewAgent && (int)$viewAgent['id'] === $formAgentId) ? $viewAgent : Agent::find($formAgentId);
    if ($sourceAgent) {
        $form = [
            'agent_id' => (int)$sourceAgent['id'],
            'username' => (string)($sourceAgent['username'] ?? ''),
            'email' => (string)($sourceAgent['email'] ?? ''),
            'nickname' => (string)($sourceAgent['nickname'] ?? ''),
            'kind' => (string)($sourceAgent['kind'] ?? Agent::KIND_AI),
            'model_type' => (string)($sourceAgent['model_type'] ?? Agent::MODEL_TEXT),
            'provider_id' => (int)($sourceAgent['provider_id'] ?? 0),
            'permissions' => Agent::normalizePermissions($sourceAgent['permissions'] ?? ''),
            'status' => (int)($sourceAgent['status'] ?? 1),
            'instructions' => (string)($sourceAgent['instructions'] ?? ''),
        ];
    }
}

if ($isSaveRequest && !empty($error)) {
    $form = [
        'agent_id' => max(0, (int)($_POST['agent_id'] ?? 0)),
        'username' => trim((string)($_POST['username'] ?? '')),
        'email' => trim((string)($_POST['email'] ?? '')),
        'nickname' => trim((string)($_POST['nickname'] ?? '')),
        'kind' => ($_POST['kind'] ?? '') === Agent::KIND_HUMAN ? Agent::KIND_HUMAN : Agent::KIND_AI,
        'model_type' => ($_POST['model_type'] ?? '') === Agent::MODEL_MULTIMODAL ? Agent::MODEL_MULTIMODAL : Agent::MODEL_TEXT,
        'provider_id' => (int)($_POST['provider_id'] ?? 0),
        'permissions' => Agent::normalizePermissions($_POST['permissions'] ?? []),
        'status' => isset($_POST['status']) ? 1 : 0,
        'instructions' => trim((string)($_POST['instructions'] ?? '')),
    ];
}

$isEditing = $form['agent_id'] > 0;
$formActionLabel = $isEditing ? '保存修改' : '创建子代理';

$viewIsAi = $viewAgent && ($viewAgent['kind'] ?? Agent::KIND_AI) === Agent::KIND_AI;
$viewHealth = $viewAgent ? (!empty($viewAgent['health']) ? $viewAgent['health'] : Agent::health($viewAgent)) : null;
$viewPermissions = $viewAgent ? Agent::normalizePermissions($viewAgent['permissions'] ?? '') : [];
$viewToken = $viewIsAi ? Agent::revealToken($viewAgent) : '';
$viewPrompt = $viewAgent ? Agent::buildPrompt($viewAgent, $viewToken) : '';
$viewReport = null;
$viewLogs = [];
if ($viewAgent) {
    try {
        $viewReport = Agent::latestReport((int)$viewAgent['id']);
    } catch (Throwable $e) {
        $viewReport = null;
    }
    try {
        $viewLogs = Agent::recentLogs((int)$viewAgent['id'], 30);
    } catch (Throwable $e) {
        $viewLogs = [];
    }
}

$providerNames = [];
foreach ($providers as $providerRow) {
    $providerNames[(int)$providerRow['id']] = (string)$providerRow['name'] . ' / ' . (string)$providerRow['model'];
}

$pageTitle = '子代理管理';
$currentPage = 'agents';

require_once APP_ROOT . '/admin/template/header.php';
?>

<style>
.agent-perm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; }
.agent-perm-item { display: flex; gap: 9px; align-items: flex-start; padding: 10px 12px; border: 1px solid var(--border-color, #e5e7eb); border-radius: 8px; }
.agent-perm-item input { margin-top: 3px; width: auto; }
.agent-perm-item strong { display: block; font-size: 13px; }
.agent-perm-item span { display: block; font-size: 12px; color: var(--text-light); line-height: 1.5; }
.agent-prompt { width: 100%; min-height: 280px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.65; resize: vertical; }
.agent-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 24px; margin: 0; }
.agent-meta dt { font-size: 12px; color: var(--text-light); margin-bottom: 3px; }
.agent-meta dd { margin: 0 0 4px; font-size: 14px; }
.agent-report-body { white-space: pre-wrap; line-height: 1.75; font-size: 14px; }
.agent-token-warn { color: #b45309; font-size: 13px; margin-bottom: 8px; }
.agent-copy-row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 10px; }
@media (max-width: 720px) { .agent-meta { grid-template-columns: 1fr; } }
</style>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="stat-cards">
    <div class="stat-card">
        <div class="stat-card-value"><?php echo count($agents); ?></div>
        <div class="stat-card-label">子代理总数</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo $aiCount; ?></div>
        <div class="stat-card-label">AI 子代理</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo $onlineCount; ?></div>
        <div class="stat-card-label">近 24h 存活</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-value"><?php echo $todoCount; ?></div>
        <div class="stat-card-label">可巡查待办<?php echo $attentionCount > 0 ? '（' . $attentionCount . ' 个需关注）' : ''; ?></div>
    </div>
</div>

<div class="card" id="agent-form" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: 6px;"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/></svg>
            <?php echo $isEditing ? '编辑子代理' : '创建子代理'; ?>
        </div>
        <?php if ($isEditing): ?>
        <a href="agents.php#agent-form" class="btn btn-sm btn-secondary">新建子代理</a>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($isEditing): ?>
        <div class="form-hint" style="margin-bottom: 16px;">正在编辑 @<?php echo e((string)$form['username']); ?>，可调整账号资料、模型、权限与启用状态。密码留空则保持不变。</div>
        <?php endif; ?>
        <form method="POST" action="<?php echo $isEditing ? 'agents.php?agent=' . (int)$form['agent_id'] . '&amp;edit=1#agent-form' : 'agents.php#agent-form'; ?>" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_agent">
            <input type="hidden" name="agent_id" value="<?php echo (int)$form['agent_id']; ?>">

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">用户名 *</label>
                    <input type="text" name="username" class="form-input" value="<?php echo e((string)$form['username']); ?>" placeholder="子代理登录名" required>
                    <div class="form-hint"><?php echo $isEditing ? '同步更新关联用户的登录名与评论身份' : '同时创建同名的普通用户账号，用于登录与评论身份'; ?></div>
                </div>
                <div class="form-group">
                    <label class="form-label"><?php echo $isEditing ? '重置密码' : '密码 *'; ?></label>
                    <input type="password" name="password" class="form-input" placeholder="<?php echo $isEditing ? '留空则不修改' : '至少8位，包含大小写字母和数字'; ?>" autocomplete="new-password" <?php echo $isEditing ? '' : 'required'; ?>>
                    <div class="form-hint">创建后需另行告知使用者；AI 提示词只含令牌，不含密码。</div>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">邮箱 *</label>
                    <input type="email" name="email" class="form-input" value="<?php echo e((string)$form['email']); ?>" placeholder="用于评论通知的邮箱" required>
                </div>
                <div class="form-group">
                    <label class="form-label">昵称</label>
                    <input type="text" name="nickname" class="form-input" value="<?php echo e((string)$form['nickname']); ?>" placeholder="展示在评论区的名字">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">使用者类型</label>
                    <select name="kind" id="agent-kind" class="form-select">
                        <option value="ai" <?php echo $form['kind'] === Agent::KIND_AI ? 'selected' : ''; ?>>AI 子代理</option>
                        <option value="human" <?php echo $form['kind'] === Agent::KIND_HUMAN ? 'selected' : ''; ?>>真人运营</option>
                    </select>
                    <div class="form-hint">AI 使用令牌调用接口；真人登录后使用工作台</div>
                </div>
                <div class="form-group" data-ai-only>
                    <label class="form-label">模型类型</label>
                    <select name="model_type" class="form-select">
                        <option value="text" <?php echo $form['model_type'] === Agent::MODEL_TEXT ? 'selected' : ''; ?>>文本模型</option>
                        <option value="multimodal" <?php echo $form['model_type'] === Agent::MODEL_MULTIMODAL ? 'selected' : ''; ?>>多模态模型（支持看图）</option>
                    </select>
                    <div class="form-hint">多模态会开放 vision 动作，用于看截图/图片评论</div>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group" data-ai-only>
                    <label class="form-label">AI Provider</label>
                    <select name="provider_id" class="form-select">
                        <option value="0">自动选择（站点默认 Provider）</option>
                        <?php foreach ($providers as $provider): ?>
                        <option value="<?php echo (int)$provider['id']; ?>" <?php echo (int)$form['provider_id'] === (int)$provider['id'] ? 'selected' : ''; ?>>
                            <?php echo e((string)$provider['name']); ?> / <?php echo e((string)$provider['model']); ?><?php echo (int)$provider['enabled'] !== 1 ? '（已停用）' : ''; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group" style="display: flex; align-items: center; gap: 8px; padding-top: 28px;">
                    <input type="checkbox" name="status" id="agent-status" value="1" <?php echo (int)$form['status'] === 1 ? 'checked' : ''; ?> style="width: auto;">
                    <label for="agent-status" style="margin-bottom: 0;">启用子代理</label>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">权限</label>
                <div class="agent-perm-grid">
                    <?php foreach (Agent::permissions() as $permKey => $permMeta): ?>
                    <label class="agent-perm-item">
                        <input type="checkbox" name="permissions[]" value="<?php echo e($permKey); ?>" <?php echo in_array($permKey, $form['permissions'], true) ? 'checked' : ''; ?>>
                        <span>
                            <strong><?php echo e((string)($permMeta['label'] ?? $permKey)); ?></strong>
                            <span><?php echo e((string)($permMeta['desc'] ?? '')); ?></span>
                        </span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <div class="form-hint">各项权限独立授权；创建后可通过「编辑账号 / 权限」调整，保存后立即生效。</div>
            </div>

            <div class="form-group">
                <label class="form-label">管理员附加指令（可选）</label>
                <textarea name="instructions" class="form-textarea" rows="3" placeholder="例如：回复评论时保持简短、优先处理技术问题；发现友链异常只报告不擅自删链。"><?php echo e((string)$form['instructions']); ?></textarea>
                <div class="form-hint">会写进生成的协作说明（AI 提示词或真人工作说明）；最多 4000 字。</div>
            </div>

            <div style="display: flex; gap: 12px;">
                <button type="submit" class="btn btn-primary"><?php echo $formActionLabel; ?></button>
                <?php if ($isEditing): ?>
                <a href="agents.php?agent=<?php echo (int)$form['agent_id']; ?>#agent-detail" class="btn btn-secondary">取消编辑</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: 6px;"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            子代理与存活度
        </div>
    </div>
    <div class="card-body" style="padding: 0; overflow-x: auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>子代理</th>
                    <th>类型 / 模型</th>
                    <th>权限</th>
                    <th>存活度</th>
                    <th>近 7 天动作</th>
                    <th>最近动作</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($agents as $agent): ?>
                <?php
                    $agentHealth = $agent['health'] ?? Agent::health($agent);
                    $agentPerms = $agent['permissions_list'] ?? Agent::normalizePermissions($agent['permissions'] ?? '');
                    $agentName = trim((string)($agent['nickname'] ?? '')) !== '' ? (string)$agent['nickname'] : (string)($agent['username'] ?? '');
                ?>
                <tr>
                    <td>
                        <strong><?php echo e($agentName); ?></strong>
                        <div style="font-size: 12px; color: var(--text-light);">@<?php echo e((string)($agent['username'] ?? '')); ?></div>
                    </td>
                    <td>
                        <span class="badge <?php echo ($agent['kind'] ?? '') === Agent::KIND_AI ? 'badge-primary' : 'badge-secondary'; ?>">
                            <?php echo e(Agent::kindLabel((string)($agent['kind'] ?? ''))); ?>
                        </span>
                        <div style="font-size: 12px; color: var(--text-light); margin-top: 4px;">
                            <?php echo ($agent['kind'] ?? '') === Agent::KIND_AI ? e(Agent::modelLabel((string)($agent['model_type'] ?? ''))) : '—'; ?>
                        </div>
                    </td>
                    <td style="font-size: 12px; line-height: 1.7;">
                        <?php if ($agentPerms): ?>
                            <?php echo e(implode('、', array_values(Agent::permissionLabels($agentPerms)))); ?>
                        <?php else: ?>
                            <span style="color: var(--text-light);">仅状态/巡查快照</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge <?php echo e((string)($agentHealth['badge'] ?? 'badge-secondary')); ?>"><?php echo e((string)($agentHealth['label'] ?? '')); ?></span>
                        <div style="font-size: 12px; color: var(--text-light); margin-top: 4px;"><?php echo e((string)($agentHealth['age_text'] ?? '')); ?></div>
                    </td>
                    <td><?php echo (int)($agent['actions_7d'] ?? 0); ?></td>
                    <td style="font-size: 12px;">
                        <?php if (!empty($agent['last_action'])): ?>
                            <?php echo e((string)$agent['last_action']); ?>
                            <div style="color: var(--text-light);"><?php echo !empty($agent['last_action_at']) ? timeAgo($agent['last_action_at']) : ''; ?></div>
                        <?php else: ?>
                            <span style="color: var(--text-light);">暂无动作</span>
                        <?php endif; ?>
                    </td>
                    <td style="white-space: nowrap;">
                        <a href="agents.php?agent=<?php echo (int)$agent['id']; ?>" class="btn btn-sm btn-secondary">查看</a>
                        <a href="agents.php?agent=<?php echo (int)$agent['id']; ?>&amp;edit=1#agent-form" class="btn btn-sm btn-primary">编辑账号 / 权限</a>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($agents)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-light); padding: 40px;">还没有子代理，在上方创建第一个。</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($viewId > 0 && !$viewAgent): ?>
<div class="alert alert-error" style="margin-top: 20px;">子代理不存在或已被删除。</div>
<?php endif; ?>

<?php if ($viewAgent): ?>
<div class="card" id="agent-detail" style="margin-top: 20px;">
    <div class="card-header">
        <div class="card-title">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: 6px;"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
            <?php echo e(trim((string)($viewAgent['nickname'] ?? '')) !== '' ? (string)$viewAgent['nickname'] : (string)$viewAgent['username']); ?>
            <span class="badge <?php echo ($viewAgent['kind'] ?? '') === Agent::KIND_AI ? 'badge-primary' : 'badge-secondary'; ?>" style="margin-left: 6px;"><?php echo e(Agent::kindLabel((string)($viewAgent['kind'] ?? ''))); ?></span>
            <?php if ($viewHealth): ?>
            <span class="badge <?php echo e((string)($viewHealth['badge'] ?? 'badge-secondary')); ?>" style="margin-left: 4px;"><?php echo e((string)($viewHealth['label'] ?? '')); ?></span>
            <?php endif; ?>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php if (($viewAgent['admin_role'] ?? '') !== 'admin'): ?>
            <a href="agents.php?agent=<?php echo (int)$viewAgent['id']; ?>&amp;edit=1#agent-form" class="btn btn-sm btn-primary">编辑账号 / 权限</a>
            <?php endif; ?>
            <?php if ($viewIsAi): ?>
            <form method="POST" action="" style="display: inline;">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="reset_token">
                <input type="hidden" name="agent_id" value="<?php echo (int)$viewAgent['id']; ?>">
                <button type="submit" class="btn btn-sm btn-secondary" data-confirm="重置后旧令牌立即失效，正在运行的 AI 需要更新提示词。确定继续吗？">重置令牌</button>
            </form>
            <?php endif; ?>
            <?php if (($viewAgent['admin_role'] ?? '') !== 'admin'): ?>
            <form method="POST" action="" style="display: inline;">
                <?php echo Security::csrfField(); ?>
                <input type="hidden" name="action" value="delete_agent">
                <input type="hidden" name="agent_id" value="<?php echo (int)$viewAgent['id']; ?>">
                <button type="submit" class="btn btn-sm btn-danger" data-confirm="确定删除该子代理及其关联账号吗？其文章将转交给当前账号，评论与图库会解除归属但内容保留。">删除</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <dl class="agent-meta">
            <div>
                <dt>登录账号</dt>
                <dd><?php echo e((string)$viewAgent['username']); ?></dd>
            </div>
            <div>
                <dt>邮箱</dt>
                <dd><?php echo e((string)($viewAgent['email'] ?? '')); ?></dd>
            </div>
            <div>
                <dt>账号状态</dt>
                <dd><?php echo (int)($viewAgent['status'] ?? 0) === 1 && (int)($viewAgent['admin_status'] ?? 0) === 1 ? '已启用' : '已停用'; ?></dd>
            </div>
            <div>
                <dt>AI 模型</dt>
                <dd>
                    <?php if (($viewAgent['kind'] ?? '') === Agent::KIND_AI): ?>
                        <?php echo e(Agent::modelLabel((string)($viewAgent['model_type'] ?? ''))); ?>
                        <span style="color: var(--text-light);">·</span>
                        <?php echo e($providerNames[(int)($viewAgent['provider_id'] ?? 0)] ?? '自动选择站点默认 Provider'); ?>
                    <?php else: ?>
                        不适用（真人）
                    <?php endif; ?>
                </dd>
            </div>
            <div>
                <dt>权限</dt>
                <dd><?php echo $viewPermissions ? e(implode('、', array_values(Agent::permissionLabels($viewPermissions)))) : '未勾选（仅状态/快照）'; ?></dd>
            </div>
            <div>
                <dt>最近心跳</dt>
                <dd><?php echo !empty($viewAgent['heartbeat_at']) ? e((string)$viewAgent['heartbeat_at']) . '（' . timeAgo($viewAgent['heartbeat_at']) . '）' : '尚未连接'; ?></dd>
            </div>
            <div>
                <dt>存活度建议</dt>
                <dd><?php echo e((string)($viewHealth['advice'] ?? '')); ?></dd>
            </div>
        </dl>

        <?php if (($viewAgent['kind'] ?? '') === Agent::KIND_HUMAN): ?>
        <div class="alert alert-warning" style="margin-top: 16px;">
            真人运营可直接访问 <a href="<?php echo e(rtrim((string)SITE_URL, '/')); ?>/agent-console.php" target="_blank" rel="noopener">子代理工作台</a>，按权限使用巡查、评论回复与友链检查。
        </div>
        <?php endif; ?>

        <div class="form-group" style="margin-top: 18px;">
            <label class="form-label" for="agent-prompt-text"><?php echo $viewIsAi ? '可直接发给 AI 的提示词' : '真人运营工作说明'; ?></label>
            <?php if (!$viewIsAi): ?>
            <div class="form-hint">把说明发给运营人员；登录工作台后按权限操作，无需令牌。</div>
            <?php elseif ($viewToken === ''): ?>
            <div class="agent-token-warn">当前令牌无法解密（可能更换过 SECRET_KEY）。请点击右上角「重置令牌」生成新令牌后再使用。</div>
            <?php else: ?>
            <div class="form-hint">令牌等同密码，只发给可信的 AI 运行环境；重置令牌会让旧提示词立即失效。</div>
            <?php endif; ?>
            <textarea id="agent-prompt-text" class="form-textarea agent-prompt" readonly><?php echo e($viewPrompt); ?></textarea>
            <div class="agent-copy-row">
                <button type="button" class="btn btn-sm btn-primary" id="agent-copy-prompt" data-target="agent-prompt-text"><?php echo $viewIsAi ? '复制提示词' : '复制工作说明'; ?></button>
                <span class="form-hint" id="agent-copy-status" aria-live="polite"></span>
            </div>
        </div>

        <?php if (($viewAgent['kind'] ?? '') === Agent::KIND_AI): ?>
        <form method="POST" action="" style="margin-top: 6px;">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="test_provider">
            <input type="hidden" name="agent_id" value="<?php echo (int)$viewAgent['id']; ?>">
            <input type="hidden" name="provider_id" value="<?php echo (int)($viewAgent['provider_id'] ?? 0); ?>">
            <button type="submit" class="btn btn-sm btn-secondary">测试模型连接</button>
            <span class="form-hint">会真实调用一次模型，确认 API Key、地址与模型名可用。</span>
        </form>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 20px; margin-top: 24px;">
            <div>
                <h4 style="margin: 0 0 10px; font-size: 15px;">最近一次巡查报告</h4>
                <?php if ($viewReport): ?>
                <div class="card" style="box-shadow: none;">
                    <div class="card-body">
                        <div style="font-size: 12px; color: var(--text-light); margin-bottom: 8px;"><?php echo e((string)$viewReport['created_at']); ?></div>
                        <div class="agent-report-body"><?php echo e((string)$viewReport['content']); ?></div>
                    </div>
                </div>
                <?php else: ?>
                <div class="alert alert-warning">还没有巡查报告。AI 首次连接后可调用 patrol_report 提交。</div>
                <?php endif; ?>
            </div>
            <div>
                <h4 style="margin: 0 0 10px; font-size: 15px;">最近动作日志</h4>
                <div style="max-height: 360px; overflow: auto; border: 1px solid var(--border-color, #e5e7eb); border-radius: 8px;">
                    <table class="data-table" style="margin: 0;">
                        <thead>
                            <tr>
                                <th>动作</th>
                                <th>结果</th>
                                <th>时间</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($viewLogs as $log): ?>
                            <tr>
                                <td>
                                    <?php echo e((string)($log['action'] ?? '')); ?>
                                    <?php if (!empty($log['message'])): ?>
                                    <div style="font-size: 12px; color: var(--text-light);"><?php echo e((string)$log['message']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $logResult = (string)($log['result'] ?? 'ok');
                                    $logBadge = $logResult === 'ok' ? 'badge-success' : ($logResult === 'busy' ? 'badge-warning' : 'badge-danger');
                                    ?>
                                    <span class="badge <?php echo $logBadge; ?>"><?php echo e($logResult); ?></span>
                                </td>
                                <td style="font-size: 12px; color: var(--text-light);"><?php echo !empty($log['created_at']) ? timeAgo($log['created_at']) : ''; ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($viewLogs)): ?>
                            <tr>
                                <td colspan="3" style="text-align: center; color: var(--text-light); padding: 24px;">暂无日志</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="/assets/js/admin/admin-agents.js?v=<?php echo APP_VERSION; ?>"></script>

<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
