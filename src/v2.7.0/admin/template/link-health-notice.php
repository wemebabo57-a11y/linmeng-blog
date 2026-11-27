<?php
if (!defined('APP_ROOT') || !isAdmin()) {
    return;
}
if (!isset($linkHealthSnapshot)) {
    $linkHealthSnapshot = ['summary' => ['suspected' => 0]];
    try {
        require_once APP_ROOT . '/includes/LinkHealth.php';
        $linkHealthSnapshot = LinkHealth::snapshot();
    } catch (Throwable $exception) {
        error_log('Friend link health notice failed: ' . $exception->getMessage());
    }
}
$linkHealthNoticeCount = (int)$linkHealthSnapshot['summary']['suspected'];
?>
<?php if (($currentPage ?? '') !== 'links'): ?>
<div class="alert alert-warning link-health-notice" id="link-health-notice" role="status"<?php echo $linkHealthNoticeCount === 0 ? ' hidden' : ''; ?>>
    <span id="link-health-notice-text">有 <?php echo $linkHealthNoticeCount; ?> 个友链访问异常，请复核。</span>
    <a href="/admin/links.php#link-health">查看疑似失效友链</a>
</div>
<?php endif; ?>
