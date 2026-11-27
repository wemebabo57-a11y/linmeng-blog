<?php
/**
 * 评论渲染与提交统一入口
 * article.php / guestbook.php 共用，避免双份 POST 逻辑漂移。
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}
require_once __DIR__ . '/Markdown.php';

/**
 * 评论、留言及回复共用 Markdown 渲染；兼容入库时已经转义的存量正文。
 * 只解码一次，原始 HTML 仍由 Markdown 渲染器转义，禁止直接输出。
 */
function renderCommentContent($content) {
    return Markdown::render(html_entity_decode((string)$content, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

// app_purge_comment_related_pages() 已移至 includes/functions.php，前后台统一调用，避免两份实现漂移。

/**
 * 统一处理评论/留言 POST。
 *
 * @param string $scene 'article' 或 'guestbook'
 * @param int $contextId article 场景为文章 id，guestbook 场景忽略（传 0）
 * @return string 错误文案；非评论 POST 返回 ''；成功时 303 重定向并 exit（不返回）。
 */
function handleCommentPost($scene, $contextId = 0) {
    $scene = ($scene === 'guestbook') ? 'guestbook' : 'article';
    $expectedAction = ($scene === 'guestbook') ? 'guestbook' : 'comment';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return '';
    }
    if (!isset($_POST['action']) || $_POST['action'] !== $expectedAction) {
        return '';
    }

    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        return '安全验证失败，请刷新页面重试';
    }

    $rateKey = ($scene === 'guestbook') ? 'guestbook_post' : 'comment_post';
    if (!Security::checkRateLimit(Security::getClientIp(), $rateKey, 10, 600)) {
        return ($scene === 'guestbook') ? '留言过于频繁，请稍后再试' : '评论过于频繁，请稍后再试';
    }

    // Turnstile（与留言板共用同一套开关/密钥）
    $turnstileEnabled = (getSetting('turnstile_guestbook_enabled', '0') === '1');
    $turnstileSiteKey = getSetting('turnstile_guestbook_site_key', '') ?: getSetting('turnstile_site_key', '');
    $turnstileSecretKey = getSetting('turnstile_guestbook_secret_key', '') ?: getSetting('turnstile_secret_key', '');
    $turnstileActive = $turnstileEnabled && $turnstileSiteKey !== '' && $turnstileSecretKey !== '';
    if ($turnstileActive) {
        $turnstileToken = $_POST['cf-turnstile-response'] ?? '';
        $turnstileResult = Security::verifyTurnstileToken(
            $turnstileToken,
            $turnstileSecretKey,
            Security::getClientIp()
        );
        if (!$turnstileResult['success']) {
            return '人机验证失败：' . $turnstileResult['error'];
        }
    }

    $nickname = trim($_POST['nickname'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $website = trim($_POST['website'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $parentId = ($scene === 'article' && isset($_POST['parent_id'])) ? (int)$_POST['parent_id'] : 0;

    if ($website !== '') {
        $website = Security::sanitizeUrl($website);
        if ($website === '#') {
            $website = '';
        }
    }

    $tooShortMsg = ($scene === 'guestbook') ? '留言内容太短' : '评论内容太短';
    $tooLongMsg = ($scene === 'guestbook') ? '留言内容太长' : '评论内容太长';
    if (empty($nickname) || empty($email) || empty($content)) {
        return '请填写必填项';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return '邮箱格式不正确';
    }
    if (mb_strlen($content, 'UTF-8') < 2) {
        return $tooShortMsg;
    }
    if (mb_strlen($content, 'UTF-8') > 5000) {
        return $tooLongMsg;
    }

    $commentIp = Security::getClientIp();
    $needApprove = getSetting('comment_need_approve', '0') === '1';
    $msgParam = $needApprove ? 'pending' : 'ok';

    if ($scene === 'guestbook') {
        if (app_is_recent_comment_duplicate($commentIp, $email, $content)) {
            header('Location: /guestbook.php?msg=' . $msgParam, true, 303);
            exit;
        }
        try {
            $userId = isLoggedIn() ? $_SESSION['user_id'] : 0;
            $isAdmin = isAdmin() ? 1 : 0;
            $commentUa = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $commentMeta = buildCommentMetaFields($commentIp, $commentUa);
            insertCommentRow([
                'article_id' => 0,
                'parent_id' => 0,
                'user_id' => $userId,
                'nickname' => Security::xssClean($nickname),
                'email' => Security::xssClean($email),
                'website' => $website ? Security::xssClean($website) : null,
                'content' => Security::xssClean($content),
                'ip' => $commentIp,
                'user_agent' => $commentUa,
                'city' => $commentMeta['city'],
                'browser' => $commentMeta['browser'],
                'status' => $needApprove ? 0 : 1,
                'is_admin' => $isAdmin
            ]);
            if ($msgParam === 'ok') {
                app_purge_comment_related_pages();
            }
            header('Location: /guestbook.php?msg=' . $msgParam, true, 303);
            exit;
        } catch (Throwable $e) {
            error_log('Guestbook post failed: ' . $e->getMessage());
            return '留言发表失败，请稍后重试';
        }
    }

    // article 场景
    $articleId = (int)$contextId;
    try {
        $articleRow = db()->fetchOne(
            "SELECT id, slug, title FROM app_article WHERE id = ? LIMIT 1",
            [$articleId]
        );
    } catch (Throwable $e) {
        $articleRow = null;
    }
    if (!$articleRow) {
        return '评论发表失败，请稍后重试';
    }
    $articleReturn = '/article.php?slug=' . rawurlencode($articleRow['slug']);
    if (app_is_recent_comment_duplicate($commentIp, $email, $content)) {
        header('Location: ' . $articleReturn . '&msg=' . $msgParam . '#comments', true, 303);
        exit;
    }

    try {
        $userId = isLoggedIn() ? $_SESSION['user_id'] : 0;
        $isAdmin = isAdmin() ? 1 : 0;

        if ($parentId > 0) {
            $parent = db()->fetchOne(
                "SELECT * FROM app_comment WHERE id = ? AND article_id = ? AND status = 1",
                [$parentId, $articleId]
            );
            if (!$parent) {
                $parentId = 0;
            }
        }

        $commentUa = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $commentMeta = buildCommentMetaFields($commentIp, $commentUa);

        $parentComment = null;
        if ($parentId > 0) {
            $parentComment = db()->fetchOne("SELECT * FROM app_comment WHERE id = ?", [$parentId]);
        }

        insertCommentRow([
            'article_id' => $articleId,
            'parent_id' => $parentId,
            'user_id' => $userId,
            'nickname' => Security::xssClean($nickname),
            'email' => Security::xssClean($email),
            'website' => $website ? Security::xssClean($website) : null,
            'content' => Security::xssClean($content),
            'ip' => $commentIp,
            'user_agent' => $commentUa,
            'city' => $commentMeta['city'],
            'browser' => $commentMeta['browser'],
            'status' => $needApprove ? 0 : 1,
            'is_admin' => $isAdmin
        ]);

        if (!$needApprove) {
            app_purge_comment_related_pages();
        }

        if ($parentComment && !$isAdmin && !$needApprove) {
            $replyName = Security::xssClean($nickname);
            app_notify_comment_reply(
                $parentComment,
                Security::xssClean($content),
                html_entity_decode($replyName, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                $articleRow['title'],
                rtrim(SITE_URL, '/') . '/article.php?slug=' . rawurlencode($articleRow['slug']) . '#comments'
            );
        }

        header('Location: ' . $articleReturn . '&msg=' . $msgParam . '#comments', true, 303);
        exit;
    } catch (Throwable $e) {
        error_log('Comment post failed: ' . $e->getMessage());
        return '评论发表失败，请稍后重试';
    }

    return '';
}
