<?php
/**
 * 用户管理
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
// 高危页（角色/状态/删除）：跳过 60s 缓存直接查库复核管理员身份，
// 防降权/禁用窗口内继续执行破坏性操作（requireFreshAdmin 此前零调用，属死代码）。
requireFreshAdmin();

$pageTitle = '用户管理';
$currentPage = 'users';

$error = '';
$success = '';

// 处理删除
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_user' && isset($_POST['id'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        die('CSRF验证失败');
    }
    // 高危动作强制新鲜校验（防降权窗口内删用户）
    if (!isAdmin(true)) {
        $error = '管理员权限已变更，请重新登录后再试';
    } else {
    $id = (int)$_POST['id'];

    // 不能删除自己（session 里的 user_id 类型取决于驱动，统一转 int 再比）
    if ($id === (int)$_SESSION['user_id']) {
        $error = '不能删除当前登录的账号';
    } else {
        try {
            // 最后一个管理员保护：若被删用户是管理员且当前仅剩一个，拒绝
            $target = db()->fetchOne("SELECT role FROM app_admin WHERE id = ?", [$id]);
            if ($target && $target['role'] === 'admin') {
                $adminCount = (int)db()->fetchColumn("SELECT COUNT(*) FROM app_admin WHERE role = 'admin'");
                if ($adminCount <= 1) {
                    $error = '不能删除最后一个管理员，请先提升其他用户为管理员';
                }
            }
            if (empty($error)) {
                // 删除前先解除关联，避免留下孤儿数据：
                //  - 文章转交给当前操作的管理员（否则作者页 404、列表作者名空白）
                //  - 评论/图库解除 user_id 归属（保留内容与已上传文件，不误删）
                // 整段放进事务，任一步失败则回滚，不会出现"用户删了但文章没转交"的中间态。
                db()->beginTransaction();
                try {
                    db()->update(
                        'app_article',
                        ['author_id' => (int)$_SESSION['user_id']],
                        'author_id = ?',
                        [$id]
                    );
                    foreach (['app_comment', 'app_gallery'] as $table) {
                        if (db()->tableExists($table)) {
                            db()->update($table, ['user_id' => 0], 'user_id = ?', [$id]);
                        }
                    }
                    // 子代理配置随账号一起清理，避免 app_agent 留下指向已删账号的孤儿记录。
                    if (db()->tableExists('app_agent')) {
                        foreach (['app_agent_log', 'app_agent_report'] as $table) {
                            if (db()->tableExists($table)) {
                                db()->query(
                                    "DELETE t FROM {$table} t INNER JOIN app_agent a ON a.id = t.agent_id WHERE a.admin_id = ?",
                                    [$id]
                                );
                            }
                        }
                        db()->delete('app_agent', 'admin_id = ?', [$id]);
                    }
                    db()->delete('app_admin', 'id = ?', [$id]);
                    db()->commit();
                    $success = '用户已删除，其文章已转交给当前账号';
                } catch (Throwable $e) {
                    db()->rollback();
                    throw $e;
                }
            }
        } catch (Throwable $e) {
            error_log('delete user failed: ' . $e->getMessage());
            $error = '删除失败';
        }
    }
    }
}

// 处理添加/编辑用户
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_user') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $email = trim($_POST['email'] ?? '');
        $nickname = trim($_POST['nickname'] ?? '');
        // 头像入库前截断 + 协议白名单（与 profile.php / link-apply.php 对齐），输出层统一 e()
        $avatar = mb_substr(trim($_POST['avatar'] ?? ''), 0, 500);
        $role = in_array($_POST['role'] ?? '', ['admin', 'user']) ? $_POST['role'] : 'user';
        $status = isset($_POST['status']) ? 1 : 0;
        $userId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
        
        if (empty($username) || empty($email)) {
            $error = '请填写用户名和邮箱';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = '邮箱格式不正确';
        } elseif (strlen($username) < 3) {
            $error = '用户名至少3个字符';
        } elseif ($avatar !== '' && !isValidImageUrl($avatar)) {
            $error = '头像链接格式不正确（仅支持 http/https 或站内路径）';
        } else {
            try {
                // 检查用户名是否已存在
                $exists = db()->fetchColumn(
                    "SELECT COUNT(*) FROM app_admin WHERE username = ? AND id != ?",
                    [$username, $userId]
                );
                
                if ($exists) {
                    $error = '用户名已存在';
                } else {
                    $data = [
                        'username' => $username,
                        'email' => $email,
                        'nickname' => $nickname,
                        'avatar' => $avatar ? Security::xssClean($avatar) : null,
                        'role' => $role,
                        'status' => $status
                    ];

                    // 检查密码强度
                    if (!empty($password)) {
                        $strength = Security::checkPasswordStrength($password);
                        if (!$strength['strong']) {
                            $error = '密码强度不足: ' . implode(', ', $strength['errors']);
                        } else {
                            $data['password'] = Security::hashPassword($password);
                            // 重置密码同时撤销旧的“记住我”凭据，避免旧 Cookie 继续恢复登录。
                            $data['remember_token'] = null;
                        }
                    } elseif ($userId === 0) {
                        $error = '新用户必须设置密码';
                    }

                    // 最后一个管理员保护：降级为普通用户、或取消「启用账号」，
                    // 都会让站点失去可用管理员，两种情形都要拒绝
                    if (empty($error) && $userId > 0) {
                        $current = db()->fetchOne("SELECT role, status FROM app_admin WHERE id = ?", [$userId]);
                        if ($current && $current['role'] === 'admin' && (int)$current['status'] === 1
                            && ($role === 'user' || $status !== 1)) {
                            $adminCount = (int)db()->fetchColumn(
                                "SELECT COUNT(*) FROM app_admin WHERE role = 'admin' AND status = 1"
                            );
                            if ($adminCount <= 1) {
                                $error = '不能降级或禁用最后一个启用的管理员，请先提升其他用户为管理员';
                            }
                        }
                    }

                    if (empty($error)) {
                        if ($userId > 0) {
                            // 更新
                            db()->update('app_admin', $data, 'id = ?', [$userId]);
                            if (isset($data['password'])) {
                                // 与 admin/agents.php 的重置路径一致：改密即吊销关联 Agent 令牌。
                                app_revoke_agent_tokens_for_admin($userId);
                            }
                            if (isset($data['password']) && $userId === (int)($_SESSION['user_id'] ?? 0)) {
                                app_store_session_password($data['password']);
                            }
                            $success = '用户已更新';
                        } else {
                            // 新建
                            db()->insert('app_admin', $data);
                            $success = '用户已创建';
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('save user failed: ' . $e->getMessage());
                $error = '操作失败，请稍后重试';
            }
        }
    }
}

// 获取用户列表
try {
    $users = db()->fetchAll(
        "SELECT id, username, email, nickname, avatar, role, status, last_login, created_at
         FROM app_admin
         ORDER BY created_at DESC"
    );
} catch (Throwable $e) {
    $users = [];
}

require_once APP_ROOT . '/admin/template/header.php';
?>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: 6px;"><path d="M5 12h14"/><path d="M12 5v14"/></svg> 添加/编辑用户</div>
    </div>
    <div class="card-body">
        <form method="POST" action="" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="user_id" id="user_id" value="0">
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">用户名 *</label>
                    <input type="text" name="username" class="form-input" placeholder="用户名" required id="username">
                </div>
                
                <div class="form-group">
                    <label class="form-label" id="user-password-label" for="password">密码 *</label>
                    <input type="password" name="password" id="password" class="form-input" placeholder="至少8位，包含大小写字母和数字" autocomplete="new-password" required>
                </div>
            </div>
            
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">邮箱 *</label>
                    <input type="email" name="email" class="form-input" placeholder="邮箱" required id="email">
                </div>

                <div class="form-group">
                    <label class="form-label">昵称</label>
                    <input type="text" name="nickname" class="form-input" placeholder="昵称" id="nickname">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">头像</label>
                <input type="text" name="avatar" class="form-input" placeholder="头像图片链接" id="avatar">
                <div class="form-hint">支持外部图片链接</div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">角色</label>
                    <select name="role" class="form-select" id="role">
                        <option value="user">普通用户</option>
                        <option value="admin">管理员</option>
                    </select>
                </div>
                
                <div class="form-group" style="display: flex; align-items: center; gap: 8px; padding-top: 28px;">
                    <input type="checkbox" name="status" id="status" checked style="width: auto;">
                    <label for="status" style="margin-bottom: 0;">启用账号</label>
                </div>
            </div>
            
            <div style="display: flex; gap: 12px;">
                <button type="submit" class="btn btn-primary" id="submit-btn">添加用户</button>
                <button type="button" class="btn btn-secondary" id="reset-user-form">重置</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -2px; margin-right: 6px;"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg> 用户列表</div>
    </div>
    <div class="card-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>用户名</th>
                    <th>昵称</th>
                    <th>邮箱</th>
                    <th>角色</th>
                    <th>状态</th>
                    <th>最后登录</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $user): ?>
                <tr>
                    <td><?php echo $user['id']; ?></td>
                    <td><?php echo e($user['username']); ?></td>
                    <td><?php echo e($user['nickname'] ?: '-'); ?></td>
                    <td><?php echo e($user['email']); ?></td>
                    <td>
                        <span class="badge <?php echo $user['role'] === 'admin' ? 'badge-success' : 'badge-secondary'; ?>">
                            <?php echo $user['role'] === 'admin' ? '管理员' : '用户'; ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge <?php echo $user['status'] ? 'badge-success' : 'badge-danger'; ?>">
                            <?php echo $user['status'] ? '正常' : '禁用'; ?>
                        </span>
                    </td>
                    <td><?php echo $user['last_login'] ? timeAgo($user['last_login']) : '从未登录'; ?></td>
                    <td>
                        <button type="button" class="btn btn-sm btn-primary"
                                data-edit-user-id="<?php echo (int)$user['id']; ?>"
                                data-edit-user-username="<?php echo e($user['username']); ?>"
                                data-edit-user-email="<?php echo e($user['email']); ?>"
                                data-edit-user-nickname="<?php echo e($user['nickname']); ?>"
                                data-edit-user-avatar="<?php echo e_decoded($user['avatar'] ?? ''); ?>"
                                data-edit-user-role="<?php echo e($user['role']); ?>"
                                data-edit-user-status="<?php echo (int)$user['status']; ?>">编辑</button>
                        <?php if ($user['id'] !== $_SESSION['user_id']): ?>
                        <form method="POST" action="" class="form-delete-user" style="display: inline;">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="delete_user">
                            <input type="hidden" name="id" value="<?php echo (int)$user['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger" data-confirm="确定要删除该用户吗？其发布的文章将转交给当前账号，评论与图库会解除归属但内容保留。">删除</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($users)): ?>
                <tr>
                    <td colspan="8" style="text-align: center; color: var(--text-light); padding: 40px;">暂无用户</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="/assets/js/admin/admin-users.js?v=<?php echo APP_VERSION; ?>"></script>
<script nonce="<?php echo Security::cspNonce(); ?>">
// 补充填充头像字段（admin-users.js 未处理该字段，避免编辑时清空已有头像）
(function() {
    document.addEventListener('DOMContentLoaded', function() {
        var avatarInput = document.getElementById('avatar');
        document.querySelectorAll('[data-edit-user-id]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                if (avatarInput) {
                    avatarInput.value = btn.getAttribute('data-edit-user-avatar') || '';
                }
            });
        });
        var resetBtn = document.getElementById('reset-user-form');
        if (resetBtn && avatarInput) {
            resetBtn.addEventListener('click', function() {
                avatarInput.value = '';
            });
        }
    });
})();
</script>

<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
