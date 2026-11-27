<?php
/**
 * OAuth 回调共用实现（GitHub / GitCode / Gitee / LINUX DO）
 *
 * 各回调入口原先各自维护一份近 300 行的流程，改动需同步多处、天然漂移
 *（如 GitHub 的头像变量算了却没入库）。这里收敛为唯一实现：
 *   state 校验 → 换 token → 取用户资料 → 登录态绑定 → 建号 → 写 session
 * 各渠道差异（token 交换方式、用户字段、邮箱可信策略、占位邮箱、用户名前缀）
 * 全部走 configs() 配置，回调页只保留薄包装。
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}

class OAuthCallback {

    /**
     * 各渠道差异配置。
     *
     * email.mode：
     *  - 'verified_list'：拉取邮箱列表，仅 verified===true 可用（GitHub）
     *  - 'profile_active'：资料里的邮箱仅在平台明确标记账号已激活时才可信（LINUX DO，
     *    Discourse 侧 active=true 代表邮箱已确认）
     *  - 'untrusted'：公开邮箱不含已验证语义，一律不信任（GitCode / Gitee）
     *
     * 可选扩展（缺省即不启用，保持既有渠道行为不变）：
     *  - avatar：avatar_field 不可用时回退的头像模板字段，如 Discourse 的 avatar_template
     *  - guard：建号前的准入门槛（仅新建账号时生效，已绑定账号照常登录）
     */
    private static function configs() {
        return [
            'github' => [
                'name' => 'GitHub',
                'state_key' => 'github_oauth_state',
                'error_key' => 'github_oauth_error',
                'callback_path' => '/github-callback.php',
                'settings' => [
                    'enabled' => 'github_oauth_enabled',
                    'client_id' => 'github_client_id',
                    'client_secret' => 'github_client_secret',
                ],
                'token' => [
                    'mode' => 'json',
                    'url' => 'https://github.com/login/oauth/access_token',
                ],
                'profile' => [
                    'url' => 'https://api.github.com/user',
                    'headers' => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'],
                    'id_field' => 'id',
                    'login_field' => 'login',
                    'name_field' => 'name',
                    'avatar_field' => 'avatar_url',
                    'email_field' => 'email',
                ],
                'email' => [
                    'mode' => 'verified_list',
                    'emails_url' => 'https://api.github.com/user/emails',
                    'conflict_message' => '该邮箱已注册本站账号，请先用密码登录，再在「个人中心」绑定 GitHub',
                ],
                'account' => [
                    'id_column' => 'github_id',
                    'login_column' => 'github_username',
                    'fallback_prefix' => 'gh_',
                    'fallback_len' => 16,
                    'placeholder_email_suffix' => '@github.local',
                    'bind_conflict_message' => '当前账号已绑定其他 GitHub 账号，如需更换请先解绑',
                ],
                'log_source' => 'github_oauth',
            ],
            'gitcode' => [
                'name' => 'GitCode',
                'state_key' => 'gitcode_oauth_state',
                'error_key' => 'gitcode_oauth_error',
                'callback_path' => '/gitcode-callback.php',
                'settings' => [
                    'enabled' => 'gitcode_oauth_enabled',
                    'client_id' => 'gitcode_client_id',
                    'client_secret' => 'gitcode_client_secret',
                ],
                'token' => [
                    // 官方文档：grant_type/code/client_id 走 query string，client_secret 走 body，
                    // 且不含 redirect_uri（code 置于 URL 系官方要求）。
                    'mode' => 'query_form',
                    'url' => 'https://gitcode.com/oauth/token',
                    'omit_redirect_uri' => true,
                ],
                'profile' => [
                    'url' => 'https://api.gitcode.com/api/v5/user',
                    'headers' => ['Accept: application/json'],
                    'id_field' => 'id',
                    'login_field' => 'login',
                    'name_field' => 'name',
                    'avatar_field' => 'avatar_url',
                    'email_field' => 'email',
                ],
                'email' => [
                    'mode' => 'untrusted',
                ],
                'account' => [
                    'id_column' => 'gitcode_id',
                    'login_column' => 'gitcode_username',
                    'fallback_prefix' => 'gitcode_',
                    'fallback_len' => 12,
                    'placeholder_email_suffix' => '@gitcode.local',
                    'bind_conflict_message' => '当前账号已绑定其他 GitCode 账号，如需更换请先解绑',
                ],
                'log_source' => 'gitcode_oauth',
            ],
            'gitee' => [
                'name' => 'Gitee',
                'state_key' => 'gitee_oauth_state',
                'error_key' => 'gitee_oauth_error',
                'callback_path' => '/gitee-callback.php',
                'settings' => [
                    'enabled' => 'gitee_oauth_enabled',
                    'client_id' => 'gitee_client_id',
                    'client_secret' => 'gitee_client_secret',
                ],
                'token' => [
                    'mode' => 'form',
                    'url' => 'https://gitee.com/oauth/token',
                ],
                'profile' => [
                    'url' => 'https://gitee.com/api/v5/user',
                    'headers' => ['Accept: application/json'],
                    'id_field' => 'id',
                    'login_field' => 'login',
                    'name_field' => 'name',
                    'avatar_field' => 'avatar_url',
                    'email_field' => 'email',
                ],
                'email' => [
                    'mode' => 'untrusted',
                ],
                'account' => [
                    'id_column' => 'gitee_id',
                    'login_column' => 'gitee_username',
                    'fallback_prefix' => 'gitee_',
                    'fallback_len' => 14,
                    'placeholder_email_suffix' => '@gitee.local',
                    'bind_conflict_message' => '当前账号已绑定其他 Gitee 账号，如需更换请先解绑',
                ],
                'log_source' => 'gitee_oauth',
            ],
            'linuxdo' => [
                'name' => 'LINUX DO',
                'state_key' => 'linuxdo_oauth_state',
                'error_key' => 'linuxdo_oauth_error',
                'callback_path' => '/linuxdo-callback.php',
                'settings' => [
                    'enabled' => 'linuxdo_oauth_enabled',
                    'client_id' => 'linuxdo_client_id',
                    'client_secret' => 'linuxdo_client_secret',
                ],
                'token' => [
                    // connect.linux.do 是标准 OAuth2（Discourse），支持 client_secret_post：
                    // client_id/client_secret/code/redirect_uri/grant_type 全部走 form body。
                    'mode' => 'form',
                    'url' => 'https://connect.linux.do/oauth2/token',
                ],
                'profile' => [
                    'url' => 'https://connect.linux.do/api/user',
                    'headers' => ['Accept: application/json'],
                    'id_field' => 'id',
                    'login_field' => 'username',
                    'name_field' => 'name',
                    'avatar_field' => 'avatar_url',
                    'email_field' => 'email',
                ],
                'avatar' => [
                    // avatar_url 缺失时用 avatar_template（含 {size} 占位符）
                    'field' => 'avatar_template',
                    'base' => 'https://linux.do',
                    'size' => 120,
                ],
                'email' => [
                    'mode' => 'profile_active',
                    'require_field' => 'active',
                    'conflict_message' => '该邮箱已注册本站账号，请先用密码登录，再在「个人中心」绑定 LINUX DO',
                ],
                'guard' => [
                    'active_field' => 'active',
                    'inactive_message' => 'LINUX DO 账号尚未激活（邮箱未验证），请先在 LINUX DO 完成激活后再登录',
                    'silenced_field' => 'silenced',
                    'silenced_message' => '该 LINUX DO 账号处于禁言状态，暂不能注册本站账号',
                    'trust_field' => 'trust_level',
                    'min_trust_setting' => 'linuxdo_min_trust_level',
                    'trust_message' => 'LINUX DO 信任等级不足（当前 TL%current%，本站要求 TL%required%），请先提升等级',
                ],
                'account' => [
                    'id_column' => 'linuxdo_id',
                    'login_column' => 'linuxdo_username',
                    'fallback_prefix' => 'linuxdo_',
                    'fallback_len' => 12,
                    'placeholder_email_suffix' => '@linuxdo.local',
                    'bind_conflict_message' => '当前账号已绑定其他 LINUX DO 账号，如需更换请先解绑',
                ],
                'log_source' => 'linuxdo_oauth',
            ],
        ];
    }

    /**
     * 处理一次 OAuth 回调。成功时 302 跳回首页，失败时记录会话错误并跳登录页；
     * 所有路径都会 exit（返回即代表配置键不存在，属编码错误）。
     */
    public static function handle($provider) {
        $configs = self::configs();
        if (!isset($configs[$provider])) {
            error_log('OAuthCallback: unknown provider ' . (string)$provider);
            Security::redirect('/login.php');
        }
        self::run($configs[$provider]);
    }

    private static function run(array $cfg) {
        $enabled = (getSetting($cfg['settings']['enabled'], '0') === '1');
        $clientId = (string)getSetting($cfg['settings']['client_id'], '');
        $clientSecret = (string)getSetting($cfg['settings']['client_secret'], '');

        if (!$enabled || $clientId === '' || $clientSecret === '') {
            self::fail($cfg, $cfg['name'] . ' 登录未启用或配置不完整');
        }

        $code = (string)($_GET['code'] ?? '');
        $state = (string)($_GET['state'] ?? '');
        $error = (string)($_GET['error'] ?? '');
        $errorDescription = (string)($_GET['error_description'] ?? '');

        if ($error !== '') {
            self::fail($cfg, $cfg['name'] . ' 授权失败：' . ($errorDescription !== '' ? $errorDescription : $error));
        }

        // state 校验：必须是本会话发起、未过期、hash_equals 匹配
        $savedState = $_SESSION[$cfg['state_key']] ?? null;
        $savedToken = is_array($savedState) ? (string)($savedState['token'] ?? '') : (string)$savedState;
        if ($code === '' || $state === '' || $savedToken === '') {
            self::fail($cfg, '授权参数不完整，请重试');
        }
        if ((is_array($savedState) && isset($savedState['expires']) && (int)$savedState['expires'] < time())
            || !hash_equals($savedToken, $state)) {
            unset($_SESSION[$cfg['state_key']]);
            self::fail($cfg, '安全校验失败，请重试');
        }
        unset($_SESSION[$cfg['state_key']]);

        // 绑定意图（个人中心发起）：只允许把第三方账号绑到发起绑定的那个账号上。
        // state 记录只存在于发起者的会话里，别人无法代发起，因此无需额外令牌。
        $bindUid = (int)(is_array($savedState) ? ($savedState['bind_uid'] ?? 0) : 0);
        if ($bindUid > 0 && (!isLoggedIn() || (int)($_SESSION['user_id'] ?? 0) !== $bindUid)) {
            self::fail($cfg, '绑定失败：请先用要绑定的账号登录，再重新发起绑定');
        }

        $redirectUri = rtrim(SITE_URL, '/') . $cfg['callback_path'];
        $accessToken = self::exchangeToken($cfg, $code, $clientId, $clientSecret, $redirectUri);
        $profile = self::fetchProfile($cfg, $accessToken);

        $providerUserId = (string)$profile[$cfg['profile']['id_field']];
        $providerLogin = trim((string)($profile[$cfg['profile']['login_field']] ?? ''));
        $providerName = trim((string)($profile[$cfg['profile']['name_field']] ?? ''));
        $providerAvatar = self::resolveAvatar($cfg, $profile);

        $email = '';
        $emailVerified = false;
        $emailMode = $cfg['email']['mode'] ?? 'untrusted';
        if ($emailMode === 'verified_list') {
            list($email, $emailVerified) = self::resolveVerifiedEmail($cfg, $profile, $accessToken, $providerUserId);
        } elseif ($emailMode === 'profile_active') {
            list($email, $emailVerified) = self::resolveActiveProfileEmail($cfg, $profile, $providerUserId);
        } else {
            $rawEmail = trim((string)($profile[$cfg['profile']['email_field']] ?? ''));
            if ($rawEmail !== '') {
                error_log($cfg['name'] . ' OAuth unverified email not trusted for ' . $cfg['account']['id_column'] . '=' . $providerUserId);
            }
        }

        try {
            $idColumn = $cfg['account']['id_column'];
            $loginColumn = $cfg['account']['login_column'];

            // 1) 已绑定：直接登录
            $user = db()->fetchOne("SELECT * FROM app_admin WHERE `{$idColumn}` = ?", [$providerUserId]);

            // 绑定意图下，第三方账号若已属于别的本站账号，不能把当前账号「抢」过去
            if ($bindUid > 0 && $user && (int)$user['id'] !== $bindUid) {
                self::fail($cfg, '该 ' . $cfg['name'] . ' 账号已绑定其他本站账号，无法重复绑定');
            }

            // 2) 登录态下主动绑定当前账号（优先于任何邮箱匹配，防绑定到他人的同邮箱账号）
            if (!$user && isLoggedIn() && (int)($_SESSION['user_id'] ?? 0) > 0) {
                $sessionUid = (int)$_SESSION['user_id'];
                $curBind = db()->fetchColumn("SELECT `{$idColumn}` FROM app_admin WHERE id = ?", [$sessionUid]);
                if (!empty($curBind) && $curBind !== $providerUserId) {
                    self::fail($cfg, $cfg['account']['bind_conflict_message']);
                }
                db()->update('app_admin', [
                    $idColumn => $providerUserId,
                    $loginColumn => $providerLogin,
                ], 'id = ?', [$sessionUid]);
                $user = db()->fetchOne("SELECT * FROM app_admin WHERE id = ?", [$sessionUid]);
            }

            // 3) 已验证邮箱命中已有账号：不自动绑定，提示先密码登录再主动绑定
            if (!$user && $emailVerified && $email !== '' && !empty($cfg['email']['conflict_message'])) {
                $emailOwnerId = db()->fetchColumn(
                    "SELECT id FROM app_admin WHERE email = ? ORDER BY id LIMIT 1",
                    [$email]
                );
                if ($emailOwnerId) {
                    self::fail($cfg, $cfg['email']['conflict_message']);
                }
            }

            // 4) 建号（防批量：同一 IP 每小时最多创建 5 个 OAuth 账号）
            if (!$user) {
                // 准入门槛只拦“新建账号”，已绑定账号不受影响（避免平台状态变化把老用户挡在门外）
                self::assertEligible($cfg, $profile, $providerUserId);
                if (!Security::checkRateLimit(Security::getClientIp(), 'oauth_create', 5, 3600)) {
                    self::fail($cfg, '注册过于频繁，请稍后再试');
                }

                $baseUsername = preg_replace('/[^a-zA-Z0-9_]/', '', $providerLogin);
                $baseUsername = substr((string)$baseUsername, 0, 20);
                if (strlen($baseUsername) < 3) {
                    $baseUsername = $cfg['account']['fallback_prefix'] . substr($providerUserId, 0, $cfg['account']['fallback_len']);
                }
                $username = $baseUsername;
                $counter = 1;
                while (db()->fetchColumn("SELECT COUNT(*) FROM app_admin WHERE username = ?", [$username])) {
                    $username = $baseUsername . '_' . $counter;
                    $counter++;
                    if ($counter > 100) {
                        throw new Exception('无法生成可用用户名');
                    }
                }

                // 未验证邮箱绝不直接用作账号邮箱：统一使用占位邮箱，需确认后方可更换
                $accountEmail = ($emailVerified && $email !== '')
                    ? $email
                    : $username . $cfg['account']['placeholder_email_suffix'];
                $nickname = $providerName !== '' ? $providerName : $providerLogin;

                // 第三方建号不设可用密码：存空串（见 functions.php 的 accountHasUsablePassword），
                // 用户可在个人中心自行设置密码；随机 hash 会让账号看起来"有密码"却没人知道。
                db()->insert('app_admin', [
                    'username' => $username,
                    'password' => '',
                    'email' => $accountEmail,
                    'nickname' => $nickname,
                    'avatar' => $providerAvatar,
                    'role' => 'user',
                    'status' => 1,
                    $idColumn => $providerUserId,
                    $loginColumn => $providerLogin,
                    'created_at' => date('Y-m-d H:i:s'),
                ]);

                $user = db()->fetchOne("SELECT * FROM app_admin WHERE `{$idColumn}` = ?", [$providerUserId]);
            }

            if (!$user || empty($user['id'])) {
                throw new Exception('用户创建失败');
            }

            if ((int)$user['status'] !== 1) {
                self::fail($cfg, '账号已被禁用，请联系管理员');
            }

            $ip = Security::getClientIp();

            // 写入登录信息
            db()->update('app_admin', [
                'last_login' => date('Y-m-d H:i:s'),
                'last_ip' => $ip,
                'login_fail_count' => 0,
                'lock_until' => null,
            ], 'id = ?', [$user['id']]);

            // 记录登录日志
            db()->insert('app_login_log', [
                'user_id' => $user['id'],
                'username' => $user['username'],
                'ip' => $ip,
                'user_agent' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                'status' => 'success',
                'fail_reason' => $cfg['log_source'],
            ]);

            // 写入 Session（OAuth 登录同样重置会话超时起点）
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['is_admin'] = ($user['role'] === 'admin');
            $_SESSION['login_time'] = time();
            $_SESSION['last_activity'] = time();
            app_store_session_password((string)$user['password']);

            session_regenerate_id(true);
            // 绑定意图完成后回个人中心看结果，普通登录仍回首页
            Security::redirect($bindUid > 0 ? '/profile.php?bound=1' : '/');
        } catch (Throwable $e) {
            // 详情仅进日志，不把内部错误（如数据库异常）回显给用户
            error_log($cfg['name'] . ' OAuth callback failed: ' . $e->getMessage());
            self::fail($cfg, '登录处理失败，请稍后重试');
        }
    }

    /**
     * GitHub 专用：从 /user/emails 解析“可用邮箱”。
     * 公开邮箱必须出现在列表中且 verified===true；否则回退 primary+verified；再否则为空。
     */
    private static function resolveVerifiedEmail(array $cfg, array $profile, $accessToken, $providerUserId) {
        $email = '';
        $verified = false;
        $candidate = trim((string)($profile[$cfg['profile']['email_field']] ?? ''));
        $idLog = $cfg['account']['id_column'] . '=' . $providerUserId;

        $res = self::apiGet($cfg, $cfg['email']['emails_url'], $accessToken);
        if (!($res['success'] ?? false) || ($res['http_code'] ?? 0) !== 200) {
            error_log($cfg['name'] . ' OAuth emails fetch failed for ' . $idLog);
            return ['', false];
        }

        $emails = json_decode((string)$res['response'], true);
        if (!is_array($emails)) {
            error_log($cfg['name'] . ' OAuth emails list malformed for ' . $idLog);
            return ['', false];
        }

        if ($candidate !== '') {
            foreach ($emails as $item) {
                if (is_array($item)
                    && strcasecmp(trim((string)($item['email'] ?? '')), $candidate) === 0
                    && ($item['verified'] ?? false) === true) {
                    $email = $candidate;
                    $verified = true;
                    break;
                }
            }
            if (!$verified) {
                error_log($cfg['name'] . ' OAuth unverified public email rejected for ' . $idLog);
            }
        }
        if (!$verified) {
            foreach ($emails as $item) {
                if (!empty($item['primary']) && ($item['verified'] ?? false) === true && !empty($item['email'])) {
                    $email = trim((string)$item['email']);
                    $verified = true;
                    break;
                }
            }
        }
        if (!$verified) {
            error_log($cfg['name'] . ' OAuth no verified email for ' . $idLog . '; will use placeholder email');
        }

        return [$email, $verified];
    }

    /**
     * 从资料里取“平台标记账号已激活”的邮箱（LINUX DO）。
     * 只有平台显式给出 active===true 才认为邮箱可用：Discourse 注册流程要求邮箱验证，
     * active 即代表已验证；字段缺失或为 false 一律不信任，回退占位邮箱。
     */
    private static function resolveActiveProfileEmail(array $cfg, array $profile, $providerUserId) {
        $idLog = $cfg['account']['id_column'] . '=' . $providerUserId;
        $requireField = (string)($cfg['email']['require_field'] ?? '');
        if ($requireField !== '' && ($profile[$requireField] ?? null) !== true) {
            error_log($cfg['name'] . ' OAuth profile not active; email not trusted for ' . $idLog);
            return ['', false];
        }

        $email = trim((string)($profile[$cfg['profile']['email_field']] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            error_log($cfg['name'] . ' OAuth profile email missing or malformed for ' . $idLog . '; will use placeholder email');
            return ['', false];
        }

        return [$email, true];
    }

    /**
     * 头像解析：优先 avatar_field，非法时回退 avatar 模板（如 Discourse 的 avatar_template）。
     * 仅允许 http/https 与站内相对路径，其余置空（前台渲染回退默认头像）。
     */
    private static function resolveAvatar(array $cfg, array $profile) {
        $avatar = trim((string)($profile[$cfg['profile']['avatar_field']] ?? ''));
        if ($avatar !== '' && isValidImageUrl($avatar)) {
            return $avatar;
        }

        $fallback = $cfg['avatar'] ?? null;
        if (empty($fallback['field'])) {
            return '';
        }
        $template = trim((string)($profile[$fallback['field']] ?? ''));
        if ($template === '') {
            return '';
        }
        $template = str_replace('{size}', (string)(int)($fallback['size'] ?? 120), $template);
        // 相对模板（以单个 / 开头）按平台站点拼接成绝对地址
        if (strpos($template, '/') === 0 && strpos($template, '//') !== 0) {
            $template = rtrim((string)($fallback['base'] ?? ''), '/') . $template;
        }

        return isValidImageUrl($template) ? $template : '';
    }

    /**
     * 建号前的准入门槛（guard）。各渠道按配置启用，缺省不拦截。
     * 只用于“创建新账号”，已绑定账号由既有登录分支直接放行。
     */
    private static function assertEligible(array $cfg, array $profile, $providerUserId) {
        $guard = $cfg['guard'] ?? null;
        if (empty($guard)) {
            return;
        }
        $idLog = $cfg['account']['id_column'] . '=' . $providerUserId;

        if (!empty($guard['active_field']) && ($profile[$guard['active_field']] ?? null) === false) {
            error_log($cfg['name'] . ' OAuth account inactive for ' . $idLog);
            self::fail($cfg, $guard['inactive_message']);
        }

        if (!empty($guard['silenced_field']) && ($profile[$guard['silenced_field']] ?? false) === true) {
            error_log($cfg['name'] . ' OAuth account silenced for ' . $idLog);
            self::fail($cfg, $guard['silenced_message']);
        }

        if (!empty($guard['min_trust_setting'])) {
            $required = (int)getSetting($guard['min_trust_setting'], '0');
            if ($required > 0) {
                $trustField = (string)($guard['trust_field'] ?? 'trust_level');
                $current = (int)($profile[$trustField] ?? 0);
                if ($current < $required) {
                    error_log($cfg['name'] . ' OAuth trust level ' . $current . ' below required ' . $required . ' for ' . $idLog);
                    $message = str_replace(
                        ['%current%', '%required%'],
                        [(string)$current, (string)$required],
                        (string)($guard['trust_message'] ?? '')
                    );
                    self::fail($cfg, $message);
                }
            }
        }
    }

    /**
     * 换取 access_token。三种交换方式：
     *  - json：参数走 JSON body（GitHub）
     *  - form：参数走 form-urlencoded body（Gitee）
     *  - query_form：除 client_secret 外参数走 query string（GitCode 官方要求）
     */
    private static function exchangeToken(array $cfg, $code, $clientId, $clientSecret, $redirectUri) {
        $t = $cfg['token'];
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ];
        if (empty($t['omit_redirect_uri'])) {
            $params['redirect_uri'] = $redirectUri;
        }
        $headers = $t['headers'] ?? ['Accept: application/json'];

        if ($t['mode'] === 'query_form') {
            unset($params['client_secret']);
            $url = $t['url'] . '?' . http_build_query($params);
            $result = Security::httpPostForm($url, ['client_secret' => $clientSecret], $headers, 30);
        } elseif ($t['mode'] === 'form') {
            $result = Security::httpPostForm($t['url'], $params, $headers, 30);
        } else {
            $result = Security::httpPostJson($t['url'], $params, $headers, 30);
        }

        if (!$result['success']) {
            self::fail($cfg, '获取 ' . $cfg['name'] . ' 授权信息失败');
        }

        $data = json_decode((string)$result['response'], true);
        $token = is_array($data) ? (string)($data['access_token'] ?? '') : '';
        if ($token === '') {
            $errMsg = is_array($data)
                ? ($data['error_description'] ?? ($data['error'] ?? ($data['message'] ?? '未知错误')))
                : '未知错误';
            self::fail($cfg, $cfg['name'] . ' 未返回授权凭证：' . $errMsg);
        }

        return $token;
    }

    private static function fetchProfile(array $cfg, $accessToken) {
        $res = self::apiGet($cfg, $cfg['profile']['url'], $accessToken);
        if (!($res['success'] ?? false) || ($res['http_code'] ?? 0) !== 200) {
            self::fail($cfg, '获取 ' . $cfg['name'] . ' 用户信息失败');
        }
        $data = json_decode((string)$res['response'], true);
        if (!is_array($data) || empty($data[$cfg['profile']['id_field']])) {
            self::fail($cfg, $cfg['name'] . ' 用户数据异常');
        }
        return $data;
    }

    /**
     * GET 用户接口（Authorization: Bearer，不把 token 放 URL，避免残留在日志中）
     */
    private static function apiGet(array $cfg, $url, $accessToken) {
        if (!function_exists('curl_init')) {
            return ['success' => false, 'response' => null, 'error' => 'cURL 扩展未启用'];
        }
        $headers = array_merge(
            ['Authorization: Bearer ' . $accessToken],
            $cfg['profile']['headers'] ?? ['Accept: application/json'],
            ['User-Agent: LinMeng-Blog-' . $cfg['name'] . '-OAuth']
        );

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            return ['success' => false, 'response' => null, 'error' => $error];
        }
        return ['success' => true, 'response' => $response, 'http_code' => $httpCode];
    }

    /** 记录会话错误并跳登录页（本类所有失败路径的唯一出口） */
    private static function fail(array $cfg, $message) {
        $_SESSION[$cfg['error_key']] = $message;
        Security::redirect('/login.php');
    }
}
