<?php
/**
 * 登录页面
 */
define('APP_ROOT', __DIR__);

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
Security::setSecurityHeaders();

// 携带 remember_token 的访客尝试自动登录（“记住我”）
app_attempt_remember_login();

// 已登录则跳转
if (isLoggedIn()) {
    Security::redirect('/');
}

$error = '';

// 读取 Turnstile 配置（登录专用密钥，留空回退到通用密钥）
$turnstileEnabled = (getSetting('turnstile_login_enabled', '0') === '1');
$turnstileSiteKey = getSetting('turnstile_login_site_key', '') ?: getSetting('turnstile_site_key', '');
$turnstileSecretKey = getSetting('turnstile_login_secret_key', '') ?: getSetting('turnstile_secret_key', '');
$turnstileConfigured = $turnstileEnabled && $turnstileSiteKey !== '' && $turnstileSecretKey !== '';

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

// 读取 LINUX DO 登录配置
$linuxdoEnabled = (getSetting('linuxdo_oauth_enabled', '0') === '1');
$linuxdoClientId = getSetting('linuxdo_client_id', '');
$linuxdoClientSecret = getSetting('linuxdo_client_secret', '');
$linuxdoLoginEnabled = $linuxdoEnabled && !empty($linuxdoClientId) && !empty($linuxdoClientSecret);

// 是否显示任一第三方登录入口
$oauthLoginEnabled = $githubLoginEnabled || $gitcodeLoginEnabled || $giteeLoginEnabled || $linuxdoLoginEnabled;

// 显示 GitHub / GitCode / Gitee / LINUX DO OAuth 错误
if (!empty($_SESSION['github_oauth_error'])) {
    $error = $_SESSION['github_oauth_error'];
    unset($_SESSION['github_oauth_error']);
} elseif (!empty($_SESSION['gitcode_oauth_error'])) {
    $error = $_SESSION['gitcode_oauth_error'];
    unset($_SESSION['gitcode_oauth_error']);
} elseif (!empty($_SESSION['gitee_oauth_error'])) {
    $error = $_SESSION['gitee_oauth_error'];
    unset($_SESSION['gitee_oauth_error']);
} elseif (!empty($_SESSION['linuxdo_oauth_error'])) {
    $error = $_SESSION['linuxdo_oauth_error'];
    unset($_SESSION['linuxdo_oauth_error']);
}

// 会话超时提示（requireLogin/requireAdmin 超时跳转带 msg=timeout，不回显原始 URL 防开放重定向）
if ($error === '' && ($_GET['msg'] ?? '') === 'timeout') {
    $error = '登录已超时，请重新登录';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 验证CSRF
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!is_string($token) || !Security::validateToken($token)) {
        $error = '安全验证失败，请刷新页面重试';
    } elseif (!is_string($_POST['username'] ?? '')
        || !is_string($_POST['password'] ?? '')
        || !is_string($_POST['enc_password'] ?? '')) {
        // PHP 会将 username[]=... 解析为数组，不能传给 trim/strtr/strlen。
        $error = '用户名或密码错误';
    } else {
        // 验证 Cloudflare Turnstile 人机验证（fail-closed：启用但缺密钥时拒绝登录并告警，不允许跳过）
        if ($turnstileEnabled && ($turnstileSiteKey === '' || $turnstileSecretKey === '')) {
            error_log('Turnstile misconfigured: login enabled but site/secret key missing, fail-closed');
            $error = '人机验证配置异常，请联系管理员';
        } elseif ($turnstileEnabled && $turnstileSiteKey !== '' && $turnstileSecretKey !== '') {
            // Turnstile 校验是 5 秒级的外部请求；登录锁定在验证之后才检查，
            // 这里先按 IP 限流，避免无效 token 被用来耗尽 PHP worker。
            if (!Security::checkRateLimit(Security::getClientIp(), 'login_captcha', 20, 600)) {
                $error = '人机验证请求过于频繁，请稍后再试';
            } else {
                $turnstileToken = $_POST['cf-turnstile-response'] ?? '';
                $turnstileResult = Security::verifyTurnstileToken(
                    $turnstileToken,
                    $turnstileSecretKey,
                    Security::getClientIp()
                );
                if (!$turnstileResult['success']) {
                    $error = '人机验证失败：' . $turnstileResult['error'];
                }
            }
        }

        if ($error === '') {
            // 截断超长输入，避免锁定标识/日志字段超出数据库列宽导致插入失败
            $username = mb_substr(trim($_POST['username'] ?? ''), 0, 100);
            // 优先使用 base64url 编码的密码字段（绕过服务器 WAF 对密码中特殊字符的拦截，避免 HTTP 444）
            $encPassword = $_POST['enc_password'] ?? '';
            if ($encPassword !== '') {
                // base64url 还原为标准 base64 再解码
                $decoded = base64_decode(strtr($encPassword, '-_', '+/'), true);
                $password = $decoded !== false ? $decoded : ($_POST['password'] ?? '');
            } else {
                // 回退：未启用 JS 或编码失败时使用原始字段
                $password = $_POST['password'] ?? '';
            }
            // bcrypt 上限：超长密码直接按失败处理（防长输入触发 bcrypt 截断/DoS），
            // 统一报通用错误，不泄露"超长/为空"等校验细节
            $passwordTooLong = strlen($password) > 256;
            if ($passwordTooLong) {
                $password = '';
            }
            $remember = isset($_POST['remember']);
            
            if ($passwordTooLong) {
                $error = '用户名或密码错误';
            } elseif (empty($username) || empty($password)) {
                $error = '请填写用户名和密码';
            } else {
                $ip = Security::getClientIp();

            // 双维度锁定：
            // - 用户名+IP 维度（默认 5 次）：防单 IP 爆破
            // - 纯用户名维度（20 次）：防攻击者轮换 IP 对同一账号分布式爆破
            // 账号查询本身大小写不敏感（MySQL 默认 *_ci 排序规则），锁定标识必须同步
            // 规范化为小写，否则 admin / Admin / ADMIN 会各自独立计数而绕过锁定。
            $lockKey = strtolower($username);
            $lockIdIp = $lockKey . '_' . $ip;
            $lockIdUser = 'user_' . $lockKey;
            $lockCheckIp = ['locked' => false, 'remaining' => 0];
            $lockCheckUser = ['locked' => false, 'remaining' => 0];
            try {
                $lockCheckIp = Security::checkLoginLock($lockIdIp);
                $lockCheckUser = Security::checkLoginLock($lockIdUser);
            } catch (RuntimeException $e) {
                $error = '登录服务暂时不可用，请稍后重试';
            } catch (Throwable $e) {
                $error = '登录失败，请稍后重试';
            }
            if ($error === '') {
                if ($lockCheckIp['locked'] || $lockCheckUser['locked']) {
                $remaining = ceil(max($lockCheckIp['remaining'] ?? 0, $lockCheckUser['remaining'] ?? 0) / 60);
                $error = "登录尝试过多，请 {$remaining} 分钟后重试";
            } else {
                try {
                    $user = db()->fetchOne(
                        "SELECT * FROM app_admin WHERE username = ? AND status = 1",
                        [$username]
                    );

                    // 账号不存在时也执行一次同强度（cost 12）哈希校验，
                    // 避免"存在/不存在"的响应时间差异被用于枚举用户名
                    if (!$user) {
                        Security::verifyPassword($password, '$2y$12$Ak1vsvI7Khh.clPAN1MRpOZ0g0RZpU.dIUHZMAR3ktz1889Z49PTG');
                    }

                    if ($user && Security::verifyPassword($password, $user['password'])) {
                        // 登录成功
                        Security::clearLoginFail($lockIdIp);
                        Security::clearLoginFail($lockIdUser);
                        
                        // 更新最后登录信息
                        db()->update('app_admin', [
                            'last_login' => date('Y-m-d H:i:s'),
                            'last_ip' => $ip,
                            'login_fail_count' => 0,
                            'lock_until' => null
                        ], 'id = ?', [$user['id']]);
                        
                        // 记录登录日志
                        db()->insert('app_login_log', [
                            'user_id' => $user['id'],
                            'username' => $user['username'],
                            'ip' => $ip,
                            'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                            'status' => 'success'
                        ]);

                        // 所有数据库写操作成功后再写会话：避免 update/日志失败时
                        // 页面提示“登录失败”，但用户已经被置为登录态。
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['role'] = $user['role'];
                        $_SESSION['is_admin'] = ($user['role'] === 'admin');
                        // 会话超时起点（空闲/绝对超时的基准）
                        $_SESSION['login_time'] = time();
                        $_SESSION['last_activity'] = time();
                        app_store_session_password((string)$user['password']);
                        
                        // 重新生成session ID防止会话固定攻击
                        session_regenerate_id(true);
                        
                        if ($remember) {
                            $rememberToken = Security::randomString(32);
                            // 将token哈希存储到数据库
                            db()->update('app_admin', [
                                'remember_token' => hash('sha256', $rememberToken)
                            ], 'id = ?', [$user['id']]);
                            
                            setcookie('remember_token', $rememberToken, [
                                'expires' => time() + 30 * 86400,
                                'path' => '/',
                                'httponly' => true,
                                'secure' => app_is_https(),
                                'samesite' => 'Lax'
                            ]);
                        }
                        
                        Security::redirect('/');
                    } else {
                        // 登录失败：两个维度同时计数（用户名维度阈值放宽到 20 次）
                        $isLocked = Security::recordLoginFail($lockIdIp);
                        $isLockedUser = Security::recordLoginFail($lockIdUser, 20);

                        // 记录失败日志
                        db()->insert('app_login_log', [
                            'user_id' => $user ? $user['id'] : null,
                            'username' => $username,
                            'ip' => $ip,
                            'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                            'status' => 'fail',
                            'fail_reason' => $user ? '密码错误' : '用户不存在'
                        ]);

                        if ($isLocked || $isLockedUser) {
                            $error = '登录尝试过多，账号已锁定30分钟';
                        } else {
                            $error = '用户名或密码错误';
                        }
                    }
                } catch (RuntimeException $e) {
                    $error = '登录服务暂时不可用，请稍后重试';
                } catch (Throwable $e) {
                    $error = '登录失败，请稍后重试';
                }
            }
            }
        }
    }
}
}

$pageTitle = '登录';
$defaultTheme = getSetting('site_theme', 'auto');
if (!in_array($defaultTheme, ['auto', 'light', 'dark'], true)) {
    $defaultTheme = 'auto';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitle); ?> - <?php echo e(getSetting('site_name', '我的博客')); ?></title>
    <link rel="stylesheet" href="/assets/css/style.css?v=<?php echo APP_VERSION; ?>">
    <link rel="stylesheet" href="/assets/css/design-system.css?v=<?php echo APP_VERSION; ?>">
    <link rel="stylesheet" href="/assets/css/theme-refresh.css?v=<?php echo APP_VERSION; ?>">
    <link rel="stylesheet" href="/assets/css/admin-theme.css?v=<?php echo APP_VERSION; ?>">
    <script nonce="<?php echo Security::cspNonce(); ?>">
    // 与后台一致的主题初始化：在首帧绘制前写入 data-theme，避免闪烁
    (function() {
        var theme = <?php echo json_encode($defaultTheme, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        try {
            theme = localStorage.getItem('theme') || theme;
        } catch (e) {
            theme = <?php echo json_encode($defaultTheme, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        }
        // 跟随系统解析成显式主题：深色令牌只挂在 [data-theme="dark"] 上
        if (theme === 'auto') {
            var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            theme = prefersDark ? 'dark' : 'light';
        }
        document.documentElement.setAttribute('data-theme', theme === 'dark' ? 'dark' : 'light');
    })();
    </script>
    <?php if ($turnstileConfigured): ?>
    <link rel="preconnect" href="https://challenges.cloudflare.com">
    <?php endif; ?>
    <script defer src="/assets/js/login-captcha.js?v=<?php echo APP_VERSION; ?>"></script>
</head>
<body>
    <div class="login-page">
        <div class="login-box">
            <div class="login-brand">
                <span class="login-brand-mark" aria-hidden="true"><?php echo e(mb_substr(getSetting('site_name', '我的博客'), 0, 1)); ?></span>
            </div>
            <div class="login-title">欢迎回来</div>
            <div class="login-subtitle">登录到 <?php echo e(getSetting('site_name', '我的博客')); ?></div>
            
            <?php if ($error): ?>
            <div class="alert alert-error" style="margin-bottom: 20px;"><?php echo e($error); ?></div>
            <?php endif; ?>
            
            <?php if ($oauthLoginEnabled): ?>
            <?php if ($githubLoginEnabled): ?>
            <a href="<?php echo e(getGithubLoginUrl()); ?>" class="btn oauth-btn oauth-btn--github">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/></svg>
                使用 GitHub 登录
            </a>
            <?php endif; ?>

            <?php if ($gitcodeLoginEnabled): ?>
            <a href="<?php echo e(getGitcodeLoginUrl()); ?>" class="btn oauth-btn oauth-btn--gitcode">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
                使用 GitCode 登录
            </a>
            <?php endif; ?>

            <?php if ($giteeLoginEnabled): ?>
            <a href="<?php echo e(getGiteeLoginUrl()); ?>" class="btn oauth-btn oauth-btn--gitee">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/></svg>
                使用 Gitee 登录
            </a>
            <?php endif; ?>

            <?php if ($linuxdoLoginEnabled): ?>
            <a href="<?php echo e(getLinuxdoLoginUrl()); ?>" class="btn oauth-btn oauth-btn--linuxdo">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="m8 9.5 2.5 2.5L8 14.5"/><path d="M13.5 14.5H16"/></svg>
                使用 LINUX DO 登录
            </a>
            <?php endif; ?>

            <div class="auth-divider">或使用账号密码登录</div>
            <?php endif; ?>

            <form method="POST" action="" id="login-form">
                <?php echo Security::csrfField(); ?>
                
                <div class="form-group">
                    <label class="form-label" for="username">用户名</label>
                    <input type="text" name="username" id="username" class="form-input" placeholder="请输入用户名" required autofocus autocomplete="username">
                </div>
                
                <div class="form-group">
                    <label class="form-label" for="password">密码</label>
                    <input type="password" name="password" id="password" class="form-input" placeholder="请输入密码" required autocomplete="current-password">
                    <!-- base64url 编码后的密码载体，由 JS 填充，绕过 WAF 对原始密码中特殊字符的拦截 -->
                    <input type="hidden" name="enc_password" id="enc_password" value="">
                </div>
                
                <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                    <input type="checkbox" name="remember" id="remember" style="width: auto;">
                    <label for="remember" style="margin-bottom: 0; font-weight: normal;">记住我</label>
                </div>

                <?php if ($turnstileConfigured): ?>
                <div class="form-group">
                    <div id="turnstile-widget" data-sitekey="<?php echo e($turnstileSiteKey); ?>" aria-describedby="turnstile-status"></div>
                    <input type="hidden" name="cf-turnstile-response" id="turnstile-response" value="">
                    <p id="turnstile-status" role="status" aria-live="polite" style="font-size: 0.875rem; margin-top: 8px;">正在加载人机验证…</p>
                    <button type="button" id="turnstile-retry" class="btn" style="margin-top: 8px;" hidden>重新加载验证</button>
                    <noscript><p class="alert alert-error">登录需要 JavaScript，请启用后刷新页面。</p></noscript>
                </div>
                <?php elseif ($turnstileEnabled): ?>
                <p class="alert alert-error" role="alert">人机验证配置异常，请联系管理员。当前无法完成人机验证，登录将被服务器拒绝，请修复配置后重试。</p>
                <?php endif; ?>
                
                <button type="submit" id="login-submit" class="btn btn-primary btn-block"<?php echo $turnstileConfigured ? ' disabled' : ''; ?>>登录</button>
            </form>
            
            <div style="text-align: center; margin-top: 24px; color: var(--text-light); font-size: 0.875rem;">
                <p>没有账号？<a href="/register.php">申请注册</a></p>
                <p style="margin-top: 8px;"><a href="/">← 返回首页</a></p>
            </div>
        </div>
    </div>
    
</body>
</html>
