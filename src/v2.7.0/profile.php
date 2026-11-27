<?php
/**
 * 用户资料编辑
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/Agent.php';

session_start();
Security::setSecurityHeaders();
requireLogin();

$pageTitle = '编辑资料';
$currentPage = 'profile';

$user = currentUser();
if (!$user) {
    Security::redirect('/login.php');
}

$error = '';
$success = '';

// 第三方账号绑定状态（下方「第三方账号绑定」卡片使用）
$oauthProviders = getOAuthBindProviders();
$oauthBindings = getOAuthBindings((int)$user['id']);

// 当前账号若已开通子代理，资料页顶部给出工作台入口与存活状态。
$agentAccount = null;
$agentHealth = null;
try {
    $agentAccount = Agent::findByAdmin((int)$user['id']);
    if ($agentAccount) {
        $agentHealth = Agent::health($agentAccount);
    }
} catch (Throwable $e) {
    $agentAccount = null;
}
$formAction = (string)($_POST['action'] ?? '');

// 账号是否已有可用密码（第三方登录建号的账号 password 为空串，见 functions.php）
$passwordHash = '';
$passwordStateKnown = false;
try {
    $passwordRow = db()->fetchOne("SELECT password FROM app_admin WHERE id = ? LIMIT 1", [$user['id']]);
    // 只有读到明确的字符串（包括真正的空密码）才可决定是否需要验证旧密码。
    // 查询失败、账号消失或结果异常不能被当成第三方账号的“尚未设置密码”。
    if (is_array($passwordRow) && isset($passwordRow['password']) && is_string($passwordRow['password'])) {
        $passwordHash = $passwordRow['password'];
        $passwordStateKnown = true;
    }
} catch (Throwable $e) {
    error_log('Password state lookup failed for user ' . $user['id'] . ': ' . $e->getMessage());
}
$hasUsablePassword = accountHasUsablePassword($passwordHash);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['updated'] ?? '') === '1') {
    $success = '资料已更新';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['bound'] ?? '') === '1') {
    $success = '已绑定该第三方账号';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['unbound'] ?? '') === '1') {
    $success = '已解绑该第三方账号';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['password_updated'] ?? '') === '1') {
    $success = '登录密码已保存';
}

// ---------- 解绑第三方账号（POST + CSRF，防跨站触发） ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $formAction === 'unbind_oauth') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST[CSRF_TOKEN_NAME] ?? '');
    $provider = (string)($_POST['provider'] ?? '');
    if (!Security::validateToken($token)) {
        $error = '安全验证失败，请刷新页面重试';
    } elseif (!Security::checkRateLimit($user['id'], 'oauth_unbind', 10, 600)) {
        $error = '操作过于频繁，请稍后再试';
    } elseif (!isset($oauthProviders[$provider])) {
        $error = '不支持的第三方账号';
    } elseif (empty($oauthBindings[$oauthProviders[$provider]['id_column']])) {
        $error = '该第三方账号尚未绑定';
    } else {
        // 解绑前确认还剩可用的登录方式，避免把账号锁死（见 functions.php 注释）
        $blockedReason = oauthUnbindBlockedReason($user['email'] ?? '', $oauthBindings, $provider, $oauthProviders, $passwordHash);
        if ($blockedReason !== '') {
            $error = $blockedReason;
        } else {
            try {
                db()->update('app_admin', [
                    $oauthProviders[$provider]['id_column'] => null,
                    $oauthProviders[$provider]['login_column'] => null,
                ], 'id = ?', [$user['id']]);
                header('Location: /profile.php?unbound=1', true, 303);
                exit;
            } catch (Throwable $e) {
                error_log('OAuth unbind failed for user ' . $user['id'] . ': ' . $e->getMessage());
                $error = '解绑失败，请稍后重试';
            }
        }
    }
}

// ---------- 设置 / 修改登录密码 ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $formAction === 'set_password') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST[CSRF_TOKEN_NAME] ?? '');
    $newPassword = (string)($_POST['new_password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');
    $currentPassword = (string)($_POST['current_password'] ?? '');
    if (!Security::validateToken($token)) {
        $error = '安全验证失败，请刷新页面重试';
    } elseif (!$passwordStateKnown) {
        $error = '无法确认当前密码状态，请稍后重试';
    } elseif (!Security::checkRateLimit($user['id'], 'password_set', 5, 600)) {
        $error = '操作过于频繁，请稍后再试';
    } elseif ($newPassword !== $confirmPassword) {
        $error = '两次输入的密码不一致';
    } elseif (strlen($newPassword) < 8) {
        $error = '密码长度至少8位';
    } elseif (strlen($newPassword) > 256) {
        $error = '密码过长，请重新输入';
    } else {
        $strength = Security::checkPasswordStrength($newPassword);
        if (!$strength['strong']) {
            $error = '密码强度不足：' . implode('；', $strength['errors']);
        }
    }
    // 已有密码的账号改密前必须验当前密码，防会话劫持后静默改密；
    // 还没有密码的账号（第三方登录建号）直接允许设置
    if (empty($error) && $hasUsablePassword) {
        if ($currentPassword === '') {
            $error = '请输入当前密码';
        } elseif (!Security::verifyPassword($currentPassword, $passwordHash)) {
            $error = '当前密码不正确';
        }
    }
    if (empty($error)) {
        try {
            $newPasswordHash = Security::hashPassword($newPassword);
            db()->update('app_admin', [
                'password' => $newPasswordHash,
                // 改密后让其它设备上的「记住我」令牌失效
                'remember_token' => null,
            ], 'id = ?', [$user['id']]);
            // 改密后吊销该账号关联 Agent 的 API 令牌，避免旧令牌继续写入。
            app_revoke_agent_tokens_for_admin($user['id']);
            // 当前会话同步新指纹，避免本人改密后被自己的会话踢出。
            app_store_session_password($newPasswordHash);
            session_regenerate_id(true);
            header('Location: /profile.php?password_updated=1', true, 303);
            exit;
        } catch (Throwable $e) {
            error_log('Password update failed for user ' . $user['id'] . ': ' . $e->getMessage());
            $error = '保存失败，请稍后重试';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $formAction === '') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST[CSRF_TOKEN_NAME] ?? '');
    if (!Security::validateToken($token)) {
        $error = '安全验证失败，请刷新页面重试';
    } elseif (!Security::checkRateLimit($user['id'], 'profile_update', 10, 600)) {
        // 限速：每用户 10 次/10 分钟，防头像上传等耗 CPU 操作被刷
        $error = '操作过于频繁，请稍后再试';
    } else {
        $nickname = trim($_POST['nickname'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $website = trim($_POST['website'] ?? '');
        $bio = trim($_POST['bio'] ?? '');
        // 头像入库前截断防超长（与 link-apply site_avatar 500 上限对齐），输出时仍用 e()
        $avatar = mb_substr(trim($_POST['avatar'] ?? ''), 0, 500);

        if (empty($nickname)) {
            $error = '请填写昵称';
        } elseif (empty($email)) {
            $error = '请填写邮箱';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = '邮箱格式不正确';
        } elseif ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL) || !in_array(parse_url($website, PHP_URL_SCHEME), ['http', 'https'], true))) {
            // 与 link-apply.php / admin/user-apply.php 对齐：仅允许 http/https。
            // 输出层 user.php 的 sanitizeUrl 虽会把 ftp: 降级为 #，此处直接拒收更干净。
            $error = '个人网站地址格式不正确（仅支持 http/https）';
        } elseif ($avatar !== '' && !isValidImageUrl($avatar)) {
            // 协议白名单：仅允许 http/https 与站内相对路径（/ 开头且非 //），
            // 与 link-apply.php:41-46 对齐并兼容本地上传的 /assets/uploads/...；
            // javascript:/data:/ftp: 等一律拒收。输出层仍用 e() 转义。
            $error = '头像链接格式不正确（仅支持 http/https 或站内路径）';
        } else {
            // M8：更换邮箱须验证当前密码（防会话劫持后静默接管账号邮箱）
            $emailChanged = strcasecmp((string)$email, (string)($user['email'] ?? '')) !== 0;
            if ($emailChanged) {
                $currentPassword = $_POST['current_password'] ?? '';
                if (!is_string($currentPassword)) {
                    $error = '当前密码格式不正确';
                } elseif (!$hasUsablePassword) {
                    $error = '该账号还没有设置登录密码，请先在下方「登录密码」卡片设置密码，再更换邮箱';
                } elseif ($currentPassword === '') {
                    $error = '更换邮箱需输入当前密码确认';
                } elseif (!Security::verifyPassword($currentPassword, $passwordHash)) {
                    $error = '当前密码不正确，邮箱未更换';
                }
            }
            // 邮箱唯一性校验：排除自己后仍命中即该邮箱被其他账号占用
            try {
                if (db()->fetchColumn("SELECT id FROM app_admin WHERE email = ? AND id <> ?", [$email, $user['id']])) {
                    $error = '邮箱已被使用';
                }
            } catch (Throwable $e) {
                error_log('Email uniqueness check failed for user ' . $user['id'] . ': ' . $e->getMessage());
                $error = '保存失败，请稍后重试';
            }

            // 处理头像上传
            if (empty($error) && isset($_FILES['avatar_upload']) && $_FILES['avatar_upload']['error'] === UPLOAD_ERR_OK) {
                $uploadResult = saveUploadedImage($_FILES['avatar_upload'], 'avatar_');
                if ($uploadResult['success']) {
                    $avatar = $uploadResult['url'];
                } else {
                    $error = '头像上传失败：' . $uploadResult['message'];
                }
            }

            if (empty($error)) {
                try {
                    db()->update('app_admin', [
                        'nickname' => $nickname,
                        'email' => $email,
                        'website' => $website ? $website : null,
                        'bio' => $bio,
                        'avatar' => $avatar ? $avatar : null
                    ], 'id = ?', [$user['id']]);

                    // 刷新 session 显示（nickname 独立于 username，勿覆盖登录名）
                    $_SESSION['nickname'] = $nickname;
                    // PRG：重定向后 currentUser() 的请求级 memo 会重新加载，
                    // 避免保存成功但页面仍显示旧昵称/头像。
                    header('Location: /profile.php?updated=1', true, 303);
                    exit;
                } catch (Throwable $e) {
                    // 不向用户暴露 SQL 错误细节
                    error_log('Profile update failed for user ' . $user['id'] . ': ' . $e->getMessage());
                    $error = '保存失败，请稍后重试';
                }
            }
        }
    }
}

require_once APP_ROOT . '/template/header.php';

// 提示渲染在触发操作的那张卡片里，避免提交底部表单后要滚回顶部找报错
$alertInProfile = !in_array($formAction, ['unbind_oauth', 'set_password'], true);
?>

<?php if ($agentAccount): ?>
<div class="card" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title">子代理工作台</div>
        <span class="badge <?php echo e((string)($agentHealth['badge'] ?? 'badge-secondary')); ?>"><?php echo e((string)($agentHealth['label'] ?? '')); ?></span>
    </div>
    <div class="card-body">
        <p style="margin-top: 0;">
            当前账号是<?php echo e(Agent::kindLabel((string)($agentAccount['kind'] ?? ''))); ?>，
            管理员已勾选权限：<?php echo e(implode('、', array_values(Agent::permissionLabels(Agent::normalizePermissions($agentAccount['permissions'] ?? '')))) ?: '无'); ?>。
            可以打开工作台查看巡查快照、回复评论并检测友链。
        </p>
        <a href="/agent-console.php" class="btn btn-primary">进入子代理工作台</a>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg> 编辑个人资料</div>
    </div>
    <div class="card-body">
        <?php if ($alertInProfile && $success): ?>
        <div class="alert alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>

        <?php if ($alertInProfile && $error): ?>
        <div class="alert alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data" data-validate>
            <?php echo Security::csrfField(); ?>

            <div style="text-align: center; margin-bottom: 24px;">
                <img src="<?php echo e_decoded($user['avatar'] ?: '/assets/images/default-avatar.svg'); ?>" alt="" style="width: 100px; height: 100px; border-radius: 50%; object-fit: cover; margin-bottom: 12px;">
            </div>

            <div class="form-group">
                <label class="form-label">昵称 *</label>
                <input type="text" name="nickname" class="form-input" required
                       value="<?php echo e($user['nickname'] ?? ''); ?>">
            </div>

            <div class="form-group">
                <label class="form-label">邮箱 *</label>
                <input type="email" name="email" class="form-input" required
                       value="<?php echo e($user['email'] ?? ''); ?>">
            </div>

            <div class="form-group">
                <label class="form-label">当前密码（仅更换邮箱时必填）</label>
                <input type="password" name="current_password" class="form-input" autocomplete="current-password"
                       placeholder="更换邮箱时请输入当前密码确认">
                <?php if (!$hasUsablePassword): ?>
                <div class="form-hint">该账号还没有设置登录密码，更换邮箱前请先在下方「登录密码」卡片设置密码。</div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label">个人网站</label>
                <input type="url" name="website" class="form-input" placeholder="https://example.com"
                       value="<?php echo e($user['website'] ?? ''); ?>">
            </div>

            <div class="form-group">
                <label class="form-label">头像</label>
                <div style="display: flex; gap: 12px; align-items: flex-start;">
                    <div style="flex: 1;">
                        <input type="text" name="avatar" class="form-input" placeholder="头像图片链接或上传"
                               value="<?php echo e_decoded($user['avatar'] ?? ''); ?>">
                        <div class="form-hint">支持外部图片链接或本地上传</div>
                    </div>
                    <div>
                        <input type="file" name="avatar_upload" class="form-input" accept="image/*" style="padding: 8px;">
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">个人简介</label>
                <textarea name="bio" class="form-textarea" placeholder="介绍一下自己..." style="min-height: 120px;"><?php echo e($user['bio'] ?? ''); ?></textarea>
            </div>

            <div style="display: flex; gap: 12px;">
                <button type="submit" class="btn btn-primary">保存资料</button>
                <a href="/user.php?id=<?php echo (int)$user['id']; ?>" class="btn btn-secondary">查看主页</a>
            </div>
        </form>
    </div>
</div>

<div class="card" style="margin-top: 24px;">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 0 1 0 10h-2"/><line x1="8" y1="12" x2="16" y2="12"/></svg> 第三方账号绑定</div>
    </div>
    <div class="card-body">
        <?php if ($formAction === 'unbind_oauth' && $success): ?>
        <div class="alert alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>
        <?php if ($formAction === 'unbind_oauth' && $error): ?>
        <div class="alert alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <p class="form-hint" style="margin-bottom: 16px;">绑定后可以直接用第三方账号登录本站，无需再输入密码。</p>

        <div class="oauth-bind-list">
            <?php foreach ($oauthProviders as $providerKey => $provider): ?>
            <?php
                $boundLogin = (string)($oauthBindings[$provider['login_column']] ?? '');
                $isBound = !empty($oauthBindings[$provider['id_column']]);
            ?>
            <div class="oauth-bind-row">
                <div class="oauth-bind-label"><?php echo e($provider['label']); ?></div>
                <div class="oauth-bind-state">
                    <?php if ($isBound): ?>
                    <span class="oauth-bind-bound">已绑定<?php echo $boundLogin !== '' ? '：' . e($boundLogin) : ''; ?></span>
                    <?php elseif ($provider['enabled']): ?>
                    <span class="oauth-bind-muted">未绑定</span>
                    <?php else: ?>
                    <span class="oauth-bind-muted">后台未启用</span>
                    <?php endif; ?>
                </div>
                <div class="oauth-bind-actions">
                    <?php if ($isBound): ?>
                    <form method="POST" action="" class="oauth-bind-form">
                        <?php echo Security::csrfField(); ?>
                        <input type="hidden" name="action" value="unbind_oauth">
                        <input type="hidden" name="provider" value="<?php echo e($providerKey); ?>">
                        <button type="submit" class="btn btn-secondary btn-sm" data-confirm="确定解绑 <?php echo e($provider['label']); ?> 账号吗？解绑后需要重新绑定才能用它登录。">解绑</button>
                    </form>
                    <?php elseif ($provider['enabled']): ?>
                    <a class="btn btn-primary btn-sm" href="<?php echo e(getOAuthBindUrl($providerKey, (int)$user['id'])); ?>">绑定</a>
                    <?php else: ?>
                    <button type="button" class="btn btn-secondary btn-sm" disabled>暂不可用</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="card" style="margin-top: 24px;">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg> 登录密码</div>
    </div>
    <div class="card-body">
        <?php if ($formAction === 'set_password' && $success): ?>
        <div class="alert alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>
        <?php if ($formAction === 'set_password' && $error): ?>
        <div class="alert alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if (!$hasUsablePassword): ?>
        <p class="form-hint" style="margin-bottom: 16px;">你的账号还没有登录密码。设置密码后就可以用「用户名 + 密码」登录，也可以把邮箱换成自己的常用邮箱。</p>
        <?php else: ?>
        <p class="form-hint" style="margin-bottom: 16px;">修改后其它设备上的登录状态会失效，需要重新登录。</p>
        <?php endif; ?>

        <form method="POST" action="" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="set_password">

            <?php if ($hasUsablePassword): ?>
            <div class="form-group">
                <label class="form-label">当前密码 *</label>
                <input type="password" name="current_password" class="form-input" autocomplete="current-password" required>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <label class="form-label">新密码 *</label>
                <input type="password" name="new_password" class="form-input" autocomplete="new-password"
                       required minlength="8" placeholder="至少 8 位，建议包含大小写字母、数字或符号">
            </div>

            <div class="form-group">
                <label class="form-label">确认新密码 *</label>
                <input type="password" name="confirm_password" class="form-input" autocomplete="new-password"
                       required minlength="8">
            </div>

            <button type="submit" class="btn btn-primary"><?php echo $hasUsablePassword ? '修改密码' : '设置登录密码'; ?></button>
        </form>
    </div>
</div>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
