<?php
/**
 * 前台账号申请/注册页面 v2.0
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
Security::setSecurityHeaders();

// 已登录则跳转
if (isLoggedIn()) {
    Security::redirect('/');
}

$pageTitle = '账号申请';
$currentPage = 'register';

// 读取 GitHub 登录配置
$githubEnabled = (getSetting('github_oauth_enabled', '0') === '1');
$githubClientId = getSetting('github_client_id', '');
$githubClientSecret = getSetting('github_client_secret', '');
$githubLoginEnabled = $githubEnabled && !empty($githubClientId) && !empty($githubClientSecret);

// 读取 GitCode 登录配置
$gitcodeEnabled = (getSetting('gitcode_oauth_enabled', '0') === '1');
$gitcodeClientId = getSetting('gitcode_client_id', '');
$gitcodeClientSecret = getSetting('gitcode_client_secret', '');
$gitcodeLoginEnabled = $gitcodeEnabled && !empty($gitcodeClientId) && !empty($gitcodeClientSecret);

// 读取 Gitee 登录配置
$giteeEnabled = (getSetting('gitee_oauth_enabled', '0') === '1');
$giteeClientId = getSetting('gitee_client_id', '');
$giteeClientSecret = getSetting('gitee_client_secret', '');
$giteeLoginEnabled = $giteeEnabled && !empty($giteeClientId) && !empty($giteeClientSecret);

// 读取 LINUX DO 登录配置（经 LINUX DO 注册的账号由 OAuth 直接建号，无需人工审核）
$linuxdoEnabled = (getSetting('linuxdo_oauth_enabled', '0') === '1');
$linuxdoClientId = getSetting('linuxdo_client_id', '');
$linuxdoClientSecret = getSetting('linuxdo_client_secret', '');
$linuxdoLoginEnabled = $linuxdoEnabled && !empty($linuxdoClientId) && !empty($linuxdoClientSecret);

// 是否显示任一第三方注册入口
$oauthRegisterEnabled = $githubLoginEnabled || $gitcodeLoginEnabled || $giteeLoginEnabled || $linuxdoLoginEnabled;

$geetestCaptchaId = getSetting('geetest_captcha_id', '');
$geetestCaptchaKey = getSetting('geetest_captcha_key', '');
$geetestEnabled = $geetestCaptchaId !== '' && $geetestCaptchaKey !== '';
// fail-closed：半配置（仅填其一）视为配置异常，拒绝注册并告警，不允许静默跳过门禁
$geetestMisconfigured = ($geetestCaptchaId === '') !== ($geetestCaptchaKey === '');
if ($geetestMisconfigured) {
    error_log('Geetest misconfigured: captcha_id/key incomplete, fail-closed');
}

// 一次性门禁 token：验证通过后生成，绑定 session，10 分钟有效
// 必须通过 URL ?gate=TOKEN 携带，且 token 与 session 中存的匹配才算通过
// 这样复制 URL（不带 token）或换浏览器（session 不同）都会重新要求验证
$gateToken = isset($_GET['gate']) ? (string)$_GET['gate'] : '';
$geetestVerified = !$geetestEnabled;
if ($geetestEnabled && !empty($_SESSION['register_geetest_token'])) {
    $t = $_SESSION['register_geetest_token'];
    if (isset($t['token'], $t['expires'])
        && $t['expires'] > time()
        && hash_equals($t['token'], $gateToken)) {
        $geetestVerified = true;
    }
}

$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['applied'] ?? '') === '1') {
    $success = '账号申请已提交，管理员审核通过后即可登录！';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['geetest_action'] ?? '') === 'verify_register_gate') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        Security::jsonResponse(['success' => false, 'message' => '安全验证失败，请刷新页面重试'], 403);
    }
    if ($geetestMisconfigured) {
        Security::jsonResponse(['success' => false, 'message' => '人机验证配置异常，请联系管理员'], 500);
    }
    if (!$geetestEnabled) {
        Security::jsonResponse(['success' => true, 'redirect' => '/register.php']);
    }
    // 极验校验会发起外部请求，先按 IP 限流，避免被刷成出站请求放大器。
    if (!Security::checkRateLimit(Security::getClientIp(), 'register_captcha', 10, 600)) {
        Security::jsonResponse(['success' => false, 'message' => '验证请求过于频繁，请稍后再试'], 429);
    }
    $verifyResult = Security::verifyGeetestCaptcha(
        $geetestCaptchaId,
        $geetestCaptchaKey,
        $_POST['lot_number'] ?? '',
        $_POST['captcha_output'] ?? '',
        $_POST['pass_token'] ?? '',
        $_POST['gen_time'] ?? ''
    );
    if (!$verifyResult['success']) {
        Security::jsonResponse(['success' => false, 'message' => $verifyResult['error']], 403);
    }
    // 生成一次性 token，绑定 session，10 分钟有效
    $newToken = bin2hex(random_bytes(32));
    $_SESSION['register_geetest_token'] = [
        'token' => $newToken,
        'expires' => time() + 600,
    ];
    Security::jsonResponse(['success' => true, 'redirect' => '/register.php?gate=' . $newToken]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    $csrfOk = Security::validateToken($token);

    // 极验门禁二次校验：POST 时基于表单 hidden gate token 重新校验
    // 防止有人直接 POST 绕过 URL 检查
    $gateOk = true;
    if ($csrfOk && $geetestEnabled) {
        $postGate = (string)($_POST['gate'] ?? '');
        $gateOk = false;
        if (!empty($_SESSION['register_geetest_token'])) {
            $t = $_SESSION['register_geetest_token'];
            if (isset($t['token'], $t['expires'])
                && $t['expires'] > time()
                && hash_equals($t['token'], $postGate)) {
                $gateOk = true;
            }
        }
    }

    if (!$csrfOk) {
        $error = '安全验证失败，请刷新页面重试';
    } elseif ($geetestMisconfigured) {
        $error = '人机验证配置异常，请联系管理员';
    } elseif (!$gateOk) {
        $error = '人机验证已失效，请刷新页面重新验证';
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $email = trim($_POST['email'] ?? '');
        $nickname = trim($_POST['nickname'] ?? '');
        $website = trim($_POST['website'] ?? '');
        $reason = trim($_POST['reason'] ?? '');

        // 校验网站 URL（与 profile.php / link-apply.php 对齐：仅 http/https，防 javascript:/ftp: 等危险协议）
        if ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL) || !in_array(parse_url($website, PHP_URL_SCHEME), ['http', 'https'], true))) {
            $website = '';
        }

        // 验证
        if (empty($username) || empty($password) || empty($confirmPassword) || empty($email)) {
            $error = '请填写所有必填项';
        } elseif (strlen($username) < 3 || strlen($username) > 20) {
            $error = '用户名长度需在3-20个字符之间';
        } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
            $error = '用户名只能包含字母、数字和下划线';
        } elseif ($password !== $confirmPassword) {
            $error = '两次输入的密码不一致';
        } elseif (strlen($password) < 8) {
            $error = '密码长度至少8位';
        } elseif (strlen($password) > 256) {
            // bcrypt 上限：超长密码直接拒绝（防长输入触发 bcrypt 截断/DoS）
            $error = '密码过长，请重新输入';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = '邮箱格式不正确';
        } elseif (mb_strlen($reason, 'UTF-8') < 10) {
            $error = '申请理由至少10个字符';
        } else {
            // 强密码策略：≥8位且包含大小写字母、数字、特殊字符，并拒绝常见弱口令
            // 与上面的长度检查分离，避免在密码短于 6 位时仍提示强度要求
            $strength = Security::checkPasswordStrength($password);
            if (!$strength['strong']) {
                $error = '密码强度不足：' . implode('；', $strength['errors']);
            }
        }

        // 限流放在字段校验之后：只有结构合法的申请才消耗配额，避免用户
        // 因填错一次表单就被锁 1 小时；数据库故障时给出可区分的提示。
        if (empty($error) && !Security::checkRateLimit(Security::getClientIp(), 'register_apply', 3, 3600)) {
            $error = !empty($GLOBALS['app_database_unavailable'])
                ? '系统繁忙，请稍后再试'
                : '申请提交过于频繁，请稍后再试';
        }

        if (empty($error)) {
            try {
                // 检查用户名是否已存在
                $exists = db()->fetchColumn(
                    "SELECT COUNT(*) FROM app_admin WHERE username = ?",
                    [$username]
                );

                if ($exists) {
                    // 防用户枚举：不透露是用户名还是邮箱命中，统一文案
                    $error = '申请已提交，如符合条件将通知审核结果';
                } else {
                    // 检查邮箱是否已存在
                    $emailExists = db()->fetchColumn(
                        "SELECT COUNT(*) FROM app_admin WHERE email = ?",
                        [$email]
                    );

                    if ($emailExists) {
                        // 防用户枚举：与用户名已存在使用同一文案
                        $error = '申请已提交，如符合条件将通知审核结果';
                    } else {
                        // 入库原文（输出层已有 e() 转义）；仅 website 在上方已做 filter_var+协议校验
                        db()->insert('app_user_apply', [
                            'username' => $username,
                            'password' => Security::hashPassword($password),
                            'email' => $email,
                            'nickname' => $nickname,
                            'website' => $website ? $website : null,
                            'reason' => $reason,
                            'ip' => Security::getClientIp(),
                            'status' => 'pending'
                        ]);

                        // 提交成功后立即失效 token，防止复用；用 303 回到 GET，
                        // 避免刷新重复提交，并让“申请已提交”提示在极验门禁分支也能显示。
                        unset($_SESSION['register_geetest_token']);
                        header('Location: /register.php?applied=1', true, 303);
                        exit;
                    }
                }
            } catch (Throwable $e) {
                error_log('Register apply failed: ' . $e->getMessage());
                $error = '申请提交失败，请稍后重试';
            }
        }
    }
}

// 追加账号申请页专用样式（在 theme-refresh.css 之后加载的覆盖层）
$extraCss = ['/assets/css/admin-theme.css?v=' . APP_VERSION];

require_once APP_ROOT . '/template/header.php';
?>

<div class="auth-apply">
<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/></svg> 账号申请</div>
    </div>
    <div class="card-body">
        <?php if ($success): ?>
        <div class="alert alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>

        <?php if ($geetestMisconfigured): ?>
        <div class="alert alert-error">人机验证配置异常，请联系管理员。</div>
        <p><a href="/login.php">返回登录</a></p>
        <?php elseif ($geetestEnabled && !$geetestVerified): ?>
        <?php if ($error): ?>
        <div class="alert alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <div id="geetest-register-gate" data-captcha-id="<?php echo e($geetestCaptchaId); ?>" data-csrf-name="<?php echo e(CSRF_TOKEN_NAME); ?>" data-csrf="<?php echo e(Security::generateToken()); ?>">
            <p style="color: var(--text-secondary); margin-bottom: 20px;">请先完成极验人机验证，通过后才能使用 GitHub 注册或提交账号申请。</p>
            <div id="geetest-container" style="margin-bottom: 16px;"></div>
            <button type="button" class="btn btn-primary btn-block" id="geetest-gate-btn" disabled>正在加载验证…</button>
            <div id="geetest-gate-message" role="status" aria-live="polite" style="margin-top: 12px; color: var(--text-light); font-size: 0.875rem;">正在加载人机验证…</div>
            <noscript><p class="alert alert-error">请启用 JavaScript 后刷新页面。</p></noscript>
        </div>
        <div style="text-align: center; margin-top: 24px; color: var(--text-light); font-size: 0.875rem;">
            <p>已有账号？<a href="/login.php">立即登录</a></p>
            <p style="margin-top: 8px;"><a href="/">← 返回首页</a></p>
        </div>
        <?php else: ?>
        <?php if ($oauthRegisterEnabled): ?>
        <?php if ($githubLoginEnabled): ?>
        <a href="<?php echo e(getGithubLoginUrl()); ?>" class="btn oauth-btn oauth-btn--github">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/></svg>
            使用 GitHub 注册
        </a>
        <?php endif; ?>

        <?php if ($gitcodeLoginEnabled): ?>
        <a href="<?php echo e(getGitcodeLoginUrl()); ?>" class="btn oauth-btn oauth-btn--gitcode">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
            使用 GitCode 注册
        </a>
        <?php endif; ?>

        <?php if ($giteeLoginEnabled): ?>
        <a href="<?php echo e(getGiteeLoginUrl()); ?>" class="btn oauth-btn oauth-btn--gitee">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
            使用 Gitee 注册
        </a>
        <?php endif; ?>

        <?php if ($linuxdoLoginEnabled): ?>
        <a href="<?php echo e(getLinuxdoLoginUrl()); ?>" class="btn oauth-btn oauth-btn--linuxdo">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="m8 9.5 2.5 2.5L8 14.5"/><path d="M13.5 14.5H16"/></svg>
            使用 LINUX DO 注册
        </a>
        <?php endif; ?>

        <div class="auth-divider">没有第三方账号？填写下方表单申请注册</div>
        <?php else: ?>
        <p style="color: var(--text-light); margin-bottom: 24px;">填写以下信息申请账号，管理员审核通过后即可登录使用。</p>
        <?php endif; ?>
        
        <?php if ($error): ?>
        <div class="alert alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        
        <form method="POST" action="" data-validate>
            <?php echo Security::csrfField(); ?>
            <?php if ($geetestEnabled && $geetestVerified): ?>
            <input type="hidden" name="gate" value="<?php echo e($gateToken); ?>">
            <?php endif; ?>
            
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">用户名 *</label>
                    <input type="text" name="username" class="form-input" placeholder="3-20位字母数字下划线" required
                           value="<?php echo isset($_POST['username']) ? e($_POST['username']) : ''; ?>">
                </div>
                
                <div class="form-group">
                    <label class="form-label">昵称</label>
                    <input type="text" name="nickname" class="form-input" placeholder="显示名称"
                           value="<?php echo isset($_POST['nickname']) ? e($_POST['nickname']) : ''; ?>">
                </div>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">密码 *</label>
                    <input type="password" name="password" class="form-input" placeholder="至少6位" required>
                    <small style="display: block; margin-top: 4px; font-size: 0.8125rem; color: var(--text-light);">建议 8 位以上，混合大小写字母、数字与特殊字符，避免常见弱口令</small>
                </div>
                
                <div class="form-group">
                    <label class="form-label">确认密码 *</label>
                    <input type="password" name="confirm_password" class="form-input" placeholder="再次输入密码" required>
                </div>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label">邮箱 *</label>
                    <input type="email" name="email" class="form-input" placeholder="your@email.com" required
                           value="<?php echo isset($_POST['email']) ? e($_POST['email']) : ''; ?>">
                </div>
                
                <div class="form-group">
                    <label class="form-label">个人网站</label>
                    <input type="url" name="website" class="form-input" placeholder="https://example.com"
                           value="<?php echo isset($_POST['website']) ? e($_POST['website']) : ''; ?>">
                </div>
            </div>
            
            <div class="form-group">
                <label class="form-label">申请理由 *</label>
                <textarea name="reason" class="form-textarea" placeholder="请简要说明您申请账号的原因和用途..." required style="min-height: 100px;"><?php echo isset($_POST['reason']) ? e($_POST['reason']) : ''; ?></textarea>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%;">提交申请</button>
        </form>
        
        <div style="text-align: center; margin-top: 24px; color: var(--text-light); font-size: 0.875rem;">
            <p>已有账号？<a href="/login.php">立即登录</a></p>
            <p style="margin-top: 8px;"><a href="/">← 返回首页</a></p>
        </div>
        <?php endif; ?>
    </div>
</div>
</div><!-- /.auth-apply -->

<?php if ($geetestEnabled && !$geetestVerified): ?>
<script defer src="/assets/js/geetest-register.js?v=<?php echo APP_VERSION; ?>"></script>
<?php endif; ?>

<?php require_once APP_ROOT . '/template/sidebar.php'; ?>
