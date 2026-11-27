<?php
/**
 * 赞助商管理
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
requireAdmin();

$pageTitle = '赞助商管理';
$currentPage = 'sponsors';

$error = '';
$success = '';

// 处理删除
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_sponsor' && isset($_POST['id'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        die('CSRF验证失败');
    }

    $id = (int)$_POST['id'];
    try {
        db()->delete('app_sponsor', 'id = ?', [$id]);
        $success = '赞助商已删除';
    } catch (Throwable $e) {
        $error = '删除失败';
    }
}

// 处理添加/编辑
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_sponsor') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF验证失败';
    } else {
        $name = trim($_POST['name'] ?? '');
        $url = trim($_POST['url'] ?? '');
        $detail = trim($_POST['detail'] ?? '');
        $iconUrl = trim($_POST['icon_url'] ?? '');
        $sortOrder = (int)($_POST['sort_order'] ?? 0);
        $status = isset($_POST['status']) ? 1 : 0;
        $sponsorId = isset($_POST['sponsor_id']) ? (int)$_POST['sponsor_id'] : 0;

        if (empty($name)) {
            $error = '请填写赞助商名称';
        } elseif ($url !== '' && !Security::isHttpUrl($url)) {
            $error = '跳转链接格式不正确（仅支持 http/https）';
        } else {
            $icon = $iconUrl;

            // 处理图标上传
            if (!empty($_FILES['icon_file']['tmp_name'])) {
                $upload = saveUploadedImage($_FILES['icon_file'], 'sponsor_');
                if (!$upload['success']) {
                    $error = '图标上传失败：' . $upload['message'];
                } else {
                    $icon = $upload['url'];
                }
            }

            if (empty($error) && $icon !== '' && !isValidImageUrl($icon)) {
                $error = '图标地址格式不正确（仅支持 http/https 或站内路径）';
            }

            if (empty($error)) {
                try {
                    $data = [
                        'name' => Security::xssClean($name),
                        'url' => Security::xssClean($url),
                        'detail' => Security::xssClean($detail),
                        'icon' => Security::xssClean($icon),
                        'sort_order' => $sortOrder,
                        'status' => $status
                    ];

                    if ($sponsorId > 0) {
                        db()->update('app_sponsor', $data, 'id = ?', [$sponsorId]);
                        $success = '赞助商已更新';
                    } else {
                        db()->insert('app_sponsor', $data);
                        $success = '赞助商已添加';
                    }
                } catch (Throwable $e) {
                    $error = '保存失败: ' . $e->getMessage();
                }
            }
        }
    }
}

// 获取全部赞助商（包含隐藏）
$allSponsors = getSponsors(false);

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
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M5 12h14"/><path d="M12 5v14"/></svg>添加/编辑赞助商</div>
    </div>
    <div class="card-body">
        <form method="POST" action="" enctype="multipart/form-data" data-validate>
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_sponsor">
            <input type="hidden" name="sponsor_id" id="sponsor_id" value="0">

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">赞助商名称 *</label>
                    <input type="text" name="name" class="form-input" placeholder="例如：阿里云" required id="sponsor_name">
                </div>

                <div class="form-group">
                    <label class="form-label">跳转链接</label>
                    <input type="url" name="url" class="form-input" placeholder="https://example.com" id="sponsor_url">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">详情介绍</label>
                <input type="text" name="detail" class="form-input" placeholder="一句话介绍赞助商" id="sponsor_detail">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">图标 URL</label>
                    <input type="text" name="icon_url" class="form-input" placeholder="https://example.com/logo.png 或留空上传本地图标" id="sponsor_icon_url">
                    <div class="form-hint">可直接填写图标链接，或点击下方上传本地图标</div>
                </div>

                <div class="form-group">
                    <label class="form-label">排序</label>
                    <input type="number" name="sort_order" class="form-input" value="0" id="sponsor_sort">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">上传本地图标</label>
                <input type="file" name="icon_file" class="form-input" accept="image/jpeg,image/png,image/gif,image/webp" id="sponsor_icon_file">
                <div class="form-hint">支持 jpg、png、gif、webp，不超过 5MB。上传文件会覆盖上方图标 URL</div>
            </div>

            <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" name="status" id="sponsor_status" checked style="width: auto;">
                <label for="sponsor_status" style="margin-bottom: 0;">显示</label>
            </div>

            <div style="display: flex; gap: 12px;">
                <button type="submit" class="btn btn-primary" id="sponsor_submit_btn">添加赞助商</button>
                <button type="button" class="btn btn-secondary" id="reset-sponsor-form">重置</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>赞助商列表</div>
    </div>
    <div class="card-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>图标</th>
                    <th>名称</th>
                    <th>链接</th>
                    <th>详情</th>
                    <th>排序</th>
                    <th>状态</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allSponsors as $sponsor): ?>
                <tr>
                    <td><?php echo $sponsor['id']; ?></td>
                    <td>
                        <?php if ($sponsor['icon']): ?>
                        <img src="<?php echo e_decoded($sponsor['icon']); ?>" alt="" class="sponsor-admin-thumb">
                        <?php else: ?>
                        <div class="sponsor-admin-thumb sponsor-admin-thumb-placeholder"><?php echo e_decoded(mb_substr(html_entity_decode($sponsor['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 1)); ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?php echo e_decoded($sponsor['name']); ?></td>
                    <td>
                        <?php if ($sponsor['url']): ?>
                        <a href="<?php echo e(Security::sanitizeUrl($sponsor['url'])); ?>" target="_blank" rel="noopener"><?php echo e(truncate(html_entity_decode($sponsor['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 30)); ?></a>
                        <?php else: ?>
                        -
                        <?php endif; ?>
                    </td>
                    <td><?php echo e(truncate(html_entity_decode($sponsor['detail'] ?: '-', ENT_QUOTES | ENT_HTML5, 'UTF-8'), 20)); ?></td>
                    <td><?php echo $sponsor['sort_order']; ?></td>
                    <td>
                        <span class="badge <?php echo $sponsor['status'] ? 'badge-success' : 'badge-danger'; ?>">
                            <?php echo $sponsor['status'] ? '显示' : '隐藏'; ?>
                        </span>
                    </td>
                    <td>
                        <button type="button" class="btn btn-sm btn-primary"
                                data-edit-sponsor-id="<?php echo (int)$sponsor['id']; ?>"
                                data-edit-sponsor-name="<?php echo e_decoded($sponsor['name']); ?>"
                                data-edit-sponsor-url="<?php echo e_decoded($sponsor['url']); ?>"
                                data-edit-sponsor-detail="<?php echo e_decoded($sponsor['detail']); ?>"
                                data-edit-sponsor-icon="<?php echo e_decoded($sponsor['icon']); ?>"
                                data-edit-sponsor-sort="<?php echo (int)$sponsor['sort_order']; ?>"
                                data-edit-sponsor-status="<?php echo (int)$sponsor['status']; ?>">编辑</button>
                        <form method="POST" action="" class="form-delete-sponsor" style="display: inline;">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="delete_sponsor">
                            <input type="hidden" name="id" value="<?php echo (int)$sponsor['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger" data-confirm="确定要删除该赞助商吗？">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($allSponsors)): ?>
                <tr>
                    <td colspan="8" style="text-align: center; color: var(--text-light); padding: 40px;">暂无赞助商</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="/assets/js/admin/admin-sponsors.js?v=<?php echo APP_VERSION; ?>"></script>

<?php
// 内容变更成功后清空静态页面缓存：首页/归档/标签/关于/友链都依赖这些数据，
// 否则访客最长会看到 TTL（默认 300 秒）的旧内容。
if ($success !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    app_purge_page_cache();
}
?>
<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
