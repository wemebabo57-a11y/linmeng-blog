<?php
/** 仅后台使用；测活结果不参与友链的显示状态。 */
if (!defined('APP_ROOT') || !isAdmin()) {
    return;
}
$linkHealthSnapshot = ['summary' => ['total' => 0, 'checked' => 0, 'suspected' => 0, 'unverified' => 0, 'last_checked' => null], 'suspects' => []];
$linkHealthError = '';
try {
    require_once APP_ROOT . '/includes/LinkHealth.php';
    $linkHealthSnapshot = LinkHealth::snapshot();
} catch (Throwable $exception) {
    error_log('Friend link health snapshot failed: ' . $exception->getMessage());
    $linkHealthError = '暂时无法读取检测结果，稍后将自动重试。';
}
$linkHealthSummary = $linkHealthSnapshot['summary'];
?>
<section class="card link-health" id="link-health" aria-labelledby="link-health-title">
    <div class="card-header link-health-header">
        <div class="card-title" id="link-health-title">疑似失效友链 <span class="badge badge-danger" id="link-health-count"><?php echo (int)$linkHealthSummary['suspected']; ?></span></div>
        <button type="button" class="btn btn-sm btn-secondary" id="link-health-recheck">重新检测全部</button>
    </div>
    <div class="card-body link-health-description">
        <p>进入后台时自动检查到期的友链；以下网站访问异常，供管理员复核。检测不会隐藏或删除友链，前台展示保持原样。</p>
        <div class="link-health-summary" id="link-health-summary">共 <?php echo (int)$linkHealthSummary['total']; ?> 个友链，已检测 <?php echo (int)$linkHealthSummary['checked']; ?> 个，待检测 <?php echo (int)$linkHealthSummary['unverified']; ?> 个。最近检测：<?php echo e($linkHealthSummary['last_checked'] ?: '暂无'); ?></div>
        <div class="link-health-progress" id="link-health-progress" role="status" aria-live="polite"><?php echo e($linkHealthError ?: '正在检查是否有友链需要检测…'); ?></div>
    </div>
    <div class="link-health-table-wrap" id="link-health-table-wrap"<?php echo empty($linkHealthSnapshot['suspects']) ? ' hidden' : ''; ?>>
        <table class="data-table link-health-table">
            <thead><tr><th>友链</th><th>异常情况</th><th>连续异常</th><th>最近检测</th><th>最近正常</th><th>操作</th></tr></thead>
            <tbody id="link-health-rows">
                <?php foreach ($linkHealthSnapshot['suspects'] as $healthLink): ?>
                <tr>
                    <td><strong><?php echo e($healthLink['name']); ?></strong><a class="link-health-url" href="<?php echo e($healthLink['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo e($healthLink['url']); ?></a></td>
                    <td><span class="badge <?php echo $healthLink['state'] === 'suspect' ? 'badge-danger' : 'badge-warning'; ?>"><?php echo $healthLink['state'] === 'suspect' ? '疑似失效' : '首次异常，待复核'; ?></span><div class="link-health-reason"><?php echo e($healthLink['message']); ?></div></td>
                    <td><?php echo (int)$healthLink['failures']; ?> 次</td>
                    <td><?php echo e($healthLink['checked_at'] ?: '暂无'); ?></td>
                    <td><?php echo e($healthLink['last_success_at'] ?: '暂无'); ?></td>
                    <td><div class="link-health-actions"><button type="button" class="btn btn-sm btn-secondary" data-link-health-recheck="<?php echo (int)$healthLink['id']; ?>">复测</button><a class="btn btn-sm btn-primary" href="#admin-link-<?php echo (int)$healthLink['id']; ?>">管理</a></div></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="link-health-empty" id="link-health-empty"<?php echo !empty($linkHealthSnapshot['suspects']) ? ' hidden' : ''; ?>><?php echo (int)$linkHealthSummary['unverified'] > 0 ? '暂无异常记录，还有友链等待检测。' : '暂未发现疑似失效的友链。'; ?></div>
    <noscript><div class="link-health-empty">启用 JavaScript 后，进入后台即可自动测活；上方为最近保存的结果。</div></noscript>
</section>
