<?php
/**
 * 日记管理
 * 长文日记：标题 + Markdown 正文 + 图片 + 心情/天气
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/includes/config.php';
require_once APP_ROOT . '/includes/Security.php';
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/functions.php';

session_start();
requireAdmin();

$pageTitle = '日记管理';
$currentPage = 'diary';

$error = '';
$success = '';

// 发布、编辑、删除前确保旧环境也能自动补齐日记表。
ensureDiaryTables();

// 表单回填数据：任何失败（校验错误 / CSRF 失效 / 上传失败）都把用户写的内容留在页面上
$form = [
    'id' => 0,
    'mode' => 'create',
    'title' => '',
    'content' => '',
    'mood' => '',
    'weather' => '',
    'images' => '',
    'created_at' => '',
    'status' => 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_diary') {
    $form['id'] = (int)($_POST['diary_id'] ?? 0);
    $form['mode'] = ($_POST['diary_mode'] ?? '') === 'edit' ? 'edit' : 'create';
    if ($form['id'] <= 0) {
        $form['mode'] = 'create';
    }
    $form['title'] = trim((string)($_POST['title'] ?? ''));
    $form['content'] = (string)($_POST['content'] ?? ''); // 不 trim，保留用户排版
    $form['mood'] = trim((string)($_POST['mood'] ?? ''));
    $form['weather'] = trim((string)($_POST['weather'] ?? ''));
    $form['images'] = trim((string)($_POST['images'] ?? ''));
    $form['created_at'] = trim((string)($_POST['created_at'] ?? ''));
    $form['status'] = isset($_POST['status']) ? 1 : 0;
}

// 处理删除
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_diary' && isset($_POST['id'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        $error = 'CSRF 校验失败，请刷新页面后重试（这篇日记未被删除）。';
    } else {
        $id = (int)$_POST['id'];
        try {
            db()->delete('app_diary', 'id = ?', [$id]);
            $success = '日记已删除';
        } catch (Throwable $e) {
            $error = '删除失败：' . $e->getMessage();
        }
    }
}

// 处理添加/编辑
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_diary') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!Security::validateToken($token)) {
        // 关键：CSRF 失效时不要丢弃正文，提示重试即可（内容已在 $form 里回填）
        $error = 'CSRF 校验失败（页面可能停留过久）。你写的内容已保留在下方表单中，请刷新页面后重新提交。';
    } else {
        $title = $form['title'];
        $content = $form['content'];
        $mood = $form['mood'];
        $weather = $form['weather'];
        $imagesRaw = $form['images'];
        $status = $form['status'];
        $createdAt = $form['created_at'];
        $id = $form['id'];
        $isEdit = ($form['mode'] === 'edit' && $id > 0);

        if (trim($content) === '') {
            $error = '正文不能为空';
        } elseif (mb_strlen($content, 'UTF-8') > 100000) {
            // 日记正文上限 10 万字：防超大 POST 拖慢 Markdown 渲染（与文章编辑页同口径）
            $error = '正文过长，最多 10 万字';
        } elseif ($title !== '' && mb_strlen($title) > 200) {
            $error = '标题最多 200 个字';
        } else {
            // 处理图片上传（上传文件会追加到图片列表）
            if (!empty($_FILES['image_file']['tmp_name'])) {
                $upload = saveUploadedImage($_FILES['image_file'], 'diary_');
                if (!$upload['success']) {
                    $error = '图片上传失败：' . $upload['message'];
                } else {
                    $imagesRaw = trim($imagesRaw . "\n" . $upload['url']);
                    $form['images'] = $imagesRaw;
                }
            }

            // 统一校验并规范化图片 URL 列表（每行一个）
            $imageUrls = [];
            if ($imagesRaw !== '' && $error === '') {
                foreach (preg_split('/\r\n|\r|\n/', $imagesRaw) as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    if (function_exists('diaryImageUrl')) {
                        $line = diaryImageUrl($line);
                    }
                    if (!isValidImageUrl($line)) {
                        $error = '图片地址格式不正确：' . $line;
                        break;
                    }
                    $imageUrls[] = $line;
                }
                $imageUrls = array_values(array_unique($imageUrls));
            }

            if ($error === '') {
                // 发布时间：留空用当前时间，填写则校验格式
                $createdAtValue = null;
                if ($createdAt !== '') {
                    $parsed = strtotime($createdAt);
                    if ($parsed === false) {
                        $error = '发布时间格式不正确';
                    } else {
                        $createdAtValue = date('Y-m-d H:i:s', $parsed);
                    }
                }

                if ($error === '') {
                    try {
                        $data = [
                            'title' => Security::xssClean(mb_substr($title, 0, 200)),
                            'content' => $content,
                            'mood' => Security::xssClean(mb_substr($mood, 0, 30)),
                            'weather' => Security::xssClean(mb_substr($weather, 0, 30)),
                            // 图片存原始 URL（输出时再 e() 转义），避免每次保存多叠一层 &amp;
                            'images' => implode("\n", $imageUrls),
                            'status' => $status,
                        ];
                        if ($createdAtValue !== null) {
                            $data['created_at'] = $createdAtValue;
                        }

                        if ($isEdit) {
                            $exists = db()->fetchOne('SELECT id FROM app_diary WHERE id = ?', [$id]);
                            if (!$exists) {
                                $error = '要编辑的日记已不存在（可能已被删除）。为避免误覆盖，本次没有写入；如需新建请点「另存为新篇」。';
                            } else {
                                db()->update('app_diary', $data, 'id = ?', [$id]);
                                $success = '日记已更新';
                            }
                        } else {
                            db()->insert('app_diary', $data);
                            $success = '日记已发布';
                        }

                        if ($success !== '') {
                            // 写库成功：清空表单，防止重复提交或误覆盖
                            $form = [
                                'id' => 0,
                                'mode' => 'create',
                                'title' => '',
                                'content' => '',
                                'mood' => '',
                                'weather' => '',
                                'images' => '',
                                'created_at' => '',
                                'status' => 1,
                            ];
                        }
                    } catch (Throwable $e) {
                        $error = '保存失败：' . $e->getMessage() . '（内容仍保留在下方表单中，可重试或复制备份）';
                    }
                }
            }
        }
    }
}
// 获取全部日记（包含隐藏）
$allDiaries = getAllDiaries();
$diaryLoadError = function_exists('diaryQueryError') ? diaryQueryError() : '';

require_once APP_ROOT . '/admin/template/header.php';
?>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo e($success); ?></div>
<?php endif; ?>

<?php if ($error): ?>
<div class="alert alert-error"><?php echo e($error); ?></div>
<?php endif; ?>

<?php if ($diaryLoadError !== ''): ?>
<div class="alert alert-error">日记数据读取失败，下面列表可能不完整（<strong>不代表日记被删除</strong>）。请检查数据库连接与 app_diary 表结构。技术细节：<?php echo e($diaryLoadError); ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom: 24px;">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>写日记 / 编辑</div>
    </div>
    <div class="card-body">
        <form method="POST" action="" enctype="multipart/form-data" data-validate id="diary_form">
            <?php echo Security::csrfField(); ?>
            <input type="hidden" name="action" value="save_diary">
            <input type="hidden" name="diary_id" id="diary_id" value="<?php echo (int)$form['id']; ?>">
            <input type="hidden" name="diary_mode" id="diary_mode" value="<?php echo $form['mode'] === 'edit' ? 'edit' : 'create'; ?>">

            <div class="alert alert-info" id="diary-edit-banner" style="display: <?php echo $form['mode'] === 'edit' ? 'block' : 'none'; ?>; margin-bottom: 16px;">
                正在编辑第 <strong id="diary-edit-id"><?php echo (int)$form['id']; ?></strong> 篇日记，保存会覆盖原文；想保留原文请点「另存为新篇」。
            </div>

            <div class="alert alert-info" id="diary-draft-notice" style="display: none; margin-bottom: 16px;">
                已恢复上次未提交的草稿，确认无误后请点击保存。
            </div>

            <div class="form-group">
                <label class="form-label">标题（可选）</label>
                <input type="text" name="title" class="form-input" placeholder="给今天起个标题..." id="diary_title" maxlength="200" value="<?php echo e($form['title']); ?>">
            </div>

            <div class="form-group">
                <label class="form-label">正文 *（支持 Markdown）</label>
                <textarea name="content" class="form-input" rows="10" placeholder="今天发生了什么... 支持 # 标题、- 列表、> 引用、`代码`" required id="diary_content"><?php echo e($form['content']); ?></textarea>
                <div class="form-hint">前台用 Markdown 渲染，标题 / 列表 / 代码 / 引用都可用；输入时会自动在本机保存草稿</div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                <div class="form-group">
                    <label class="form-label">心情（可选）</label>
                    <input type="text" name="mood" class="form-input" placeholder="例如：开心、平静 🌿" id="diary_mood" maxlength="30" value="<?php echo e($form['mood']); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label">天气（可选）</label>
                    <input type="text" name="weather" class="form-input" placeholder="例如：晴、雨 ☔" id="diary_weather" maxlength="30" value="<?php echo e($form['weather']); ?>">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label">发布时间（可选）</label>
                <input type="text" name="created_at" class="form-input" placeholder="留空为当前时间，如 <?php echo date('Y-m-d H:i'); ?>" id="diary_created_at" value="<?php echo e($form['created_at']); ?>">
            </div>

            <div class="form-group">
                <label class="form-label">图片地址（每行一个，可选）</label>
                <textarea name="images" class="form-input" rows="3" placeholder="https://... 直链，每行一个，可留空" id="diary_images"><?php echo e($form['images']); ?></textarea>
            </div>

            <div class="form-group">
                <label class="form-label">上传本地图片（追加到列表）</label>
                <input type="file" name="image_file" class="form-input" accept="image/*" id="diary_image_file">
                <div class="form-hint">上传后会追加到图片列表末尾</div>
            </div>

            <div class="form-group" style="display: flex; align-items: center; gap: 8px;">
                <input type="checkbox" name="status" id="diary_status" style="width: auto;" <?php echo $form['status'] ? 'checked' : ''; ?>>
                <label for="diary_status" style="margin-bottom: 0;">公开展示</label>
            </div>

            <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary" id="diary_submit_btn"><?php echo $form['mode'] === 'edit' ? '保存修改' : '发布日记'; ?></button>
                <button type="button" class="btn btn-secondary" id="diary-save-as-new" style="display: <?php echo $form['mode'] === 'edit' ? 'inline-block' : 'none'; ?>;">另存为新篇</button>
                <button type="button" class="btn btn-secondary" id="reset-diary-form">重置</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="card-title"><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align: -3px; margin-right: 6px;"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>日记列表（<?php echo count($allDiaries); ?> 篇）</div>
    </div>
    <div class="card-body" style="padding: 0;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>标题</th>
                    <th>图片</th>
                    <th>心情/天气</th>
                    <th>发布时间</th>
                    <th>状态</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allDiaries as $d): ?>
                <?php $dImages = parseDiaryImages($d['images']); ?>
                <tr>
                    <td><?php echo (int)$d['id']; ?></td>
                    <td style="max-width: 320px;"><?php
                        $diarySnippet = trim((string)($d['title'] ?? '')) !== ''
                            ? html_entity_decode((string)$d['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                            : strip_tags(renderDiaryContent($d['content'] ?? ''));
                        echo e(truncate($diarySnippet, 40));
                    ?></td>
                    <td>
                        <?php if (!empty($dImages)): ?>
                        <div style="display: flex; gap: 4px; flex-wrap: wrap;">
                            <?php foreach (array_slice($dImages, 0, 3) as $img): ?>
                            <img src="<?php echo e($img); ?>" alt="" style="width: 40px; height: 40px; object-fit: cover; border-radius: 6px;" loading="lazy">
                            <?php endforeach; ?>
                            <?php if (count($dImages) > 3): ?>
                            <span style="font-size: 12px; color: var(--text-light, #999); align-self: center;">+<?php echo count($dImages) - 3; ?></span>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        -
                        <?php endif; ?>
                    </td>
                    <td><?php echo e_decoded(trim(trim((string)($d['mood'] ?? '')) . ' ' . trim((string)($d['weather'] ?? ''))) ?: '-'); ?></td>
                    <td><?php echo e($d['created_at']); ?></td>
                    <td>
                        <span class="badge <?php echo $d['status'] ? 'badge-success' : 'badge-danger'; ?>">
                            <?php echo $d['status'] ? '公开' : '隐藏'; ?>
                        </span>
                    </td>
                    <td>
                        <button type="button" class="btn btn-sm btn-primary"
                                data-edit-diary-id="<?php echo (int)$d['id']; ?>"
                                data-edit-diary-title="<?php echo e_decoded($d['title'] ?? ''); ?>"
                                data-edit-diary-content="<?php echo e($d['content'] ?? ''); ?>"
                                data-edit-diary-images="<?php echo e(implode("\n", $dImages)); ?>"
                                data-edit-diary-mood="<?php echo e_decoded($d['mood'] ?? ''); ?>"
                                data-edit-diary-weather="<?php echo e_decoded($d['weather'] ?? ''); ?>"
                                data-edit-diary-created="<?php echo e($d['created_at']); ?>"
                                data-edit-diary-status="<?php echo (int)$d['status']; ?>">编辑</button>
                        <form method="POST" action="" class="form-delete-diary" style="display: inline;">
                            <?php echo Security::csrfField(); ?>
                            <input type="hidden" name="action" value="delete_diary">
                            <input type="hidden" name="id" value="<?php echo (int)$d['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-danger" data-confirm="确定要删除这篇日记吗？">删除</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($allDiaries)): ?>
                <tr>
                    <td colspan="7" style="text-align: center; color: var(--text-light); padding: 40px;">暂无日记，写下第一篇吧</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script nonce="<?php echo Security::cspNonce(); ?>">
(function () {
    var form = document.getElementById('diary_form');
    if (!form) return;
    var idInput = document.getElementById('diary_id');
    var modeInput = document.getElementById('diary_mode');
    var titleInput = document.getElementById('diary_title');
    var contentInput = document.getElementById('diary_content');
    var imagesInput = document.getElementById('diary_images');
    var moodInput = document.getElementById('diary_mood');
    var weatherInput = document.getElementById('diary_weather');
    var createdAtInput = document.getElementById('diary_created_at');
    var statusInput = document.getElementById('diary_status');
    var submitBtn = document.getElementById('diary_submit_btn');
    var banner = document.getElementById('diary-edit-banner');
    var editIdLabel = document.getElementById('diary-edit-id');
    var saveAsNewBtn = document.getElementById('diary-save-as-new');
    var draftNotice = document.getElementById('diary-draft-notice');
    var DRAFT_KEY = 'app_diary_draft_v1';
    var draftTimer = null;
    var dirty = false;

    function setMode(id) {
        id = parseInt(id, 10) || 0;
        idInput.value = String(id);
        modeInput.value = id > 0 ? 'edit' : 'create';
        if (banner) banner.style.display = id > 0 ? 'block' : 'none';
        if (editIdLabel) editIdLabel.textContent = id > 0 ? String(id) : '';
        if (saveAsNewBtn) saveAsNewBtn.style.display = id > 0 ? 'inline-block' : 'none';
        if (submitBtn) submitBtn.textContent = id > 0 ? '保存修改' : '发布日记';
    }

    function collect() {
        return {
            id: parseInt(idInput.value, 10) || 0,
            mode: modeInput.value,
            title: titleInput.value,
            content: contentInput.value,
            images: imagesInput.value,
            mood: moodInput.value,
            weather: weatherInput.value,
            created_at: createdAtInput ? createdAtInput.value : '',
            status: statusInput.checked ? 1 : 0,
            at: Date.now()
        };
    }

    function saveDraft() {
        try {
            var data = collect();
            if (data.title.trim() === '' && data.content.trim() === '' && data.images.trim() === '') {
                localStorage.removeItem(DRAFT_KEY);
                return;
            }
            localStorage.setItem(DRAFT_KEY, JSON.stringify(data));
        } catch (e) { /* 隐私模式/配额满时静默失败 */ }
    }

    function clearDraft() {
        try { localStorage.removeItem(DRAFT_KEY); } catch (e) {}
    }

    function scheduleDraft() {
        dirty = true;
        if (draftTimer) clearTimeout(draftTimer);
        draftTimer = setTimeout(saveDraft, 800);
    }

    // 恢复草稿：只在「新建态且表单为空」时恢复，避免覆盖正在编辑的旧日记
    (function restoreDraft() {
        if (modeInput.value === 'edit') return;
        if (titleInput.value !== '' || contentInput.value !== '' || imagesInput.value !== '') return;
        var raw = null;
        try { raw = localStorage.getItem(DRAFT_KEY); } catch (e) { return; }
        if (!raw) return;
        var data = null;
        try { data = JSON.parse(raw); } catch (e) { return; }
        if (!data || typeof data !== 'object') return;
        titleInput.value = data.title || '';
        contentInput.value = data.content || '';
        imagesInput.value = data.images || '';
        moodInput.value = data.mood || '';
        weatherInput.value = data.weather || '';
        if (createdAtInput) createdAtInput.value = data.created_at || '';
        statusInput.checked = data.status !== 0;
        setMode(0);
        if (draftNotice) draftNotice.style.display = 'block';
    })();

    [titleInput, contentInput, imagesInput, moodInput, weatherInput, createdAtInput].forEach(function (el) {
        if (!el) return;
        el.addEventListener('input', scheduleDraft);
    });
    if (statusInput) statusInput.addEventListener('change', scheduleDraft);

    document.querySelectorAll('[data-edit-diary-id]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            setMode(btn.getAttribute('data-edit-diary-id'));
            titleInput.value = btn.getAttribute('data-edit-diary-title') || '';
            contentInput.value = btn.getAttribute('data-edit-diary-content') || '';
            imagesInput.value = btn.getAttribute('data-edit-diary-images') || '';
            moodInput.value = btn.getAttribute('data-edit-diary-mood') || '';
            weatherInput.value = btn.getAttribute('data-edit-diary-weather') || '';
            if (createdAtInput) createdAtInput.value = btn.getAttribute('data-edit-diary-created') || '';
            statusInput.checked = btn.getAttribute('data-edit-diary-status') === '1';
            dirty = false;
            if (draftNotice) draftNotice.style.display = 'none';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    });

    if (saveAsNewBtn) {
        saveAsNewBtn.addEventListener('click', function () {
            setMode(0);
            if (createdAtInput) createdAtInput.value = '';
            if (draftNotice) draftNotice.style.display = 'none';
            dirty = true;
            if (submitBtn) submitBtn.focus();
        });
    }

    var resetBtn = document.getElementById('reset-diary-form');
    if (resetBtn) {
        resetBtn.addEventListener('click', function () {
            setMode(0);
            titleInput.value = '';
            contentInput.value = '';
            imagesInput.value = '';
            moodInput.value = '';
            weatherInput.value = '';
            if (createdAtInput) createdAtInput.value = '';
            statusInput.checked = true;
            if (draftNotice) draftNotice.style.display = 'none';
            clearDraft();
            dirty = false;
        });
    }

    form.addEventListener('submit', function () {
        dirty = false;
        clearDraft();
    });

    // 有未保存内容时提醒，避免误关页面丢稿
    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
        return '';
    });
})();
</script>

<?php
// 内容变更成功后清空静态页面缓存，否则访客最长会看到 TTL（默认 300 秒）的旧内容。
if ($success !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    app_purge_page_cache();
    // 写库成功，清掉浏览器里的自动保存草稿
    echo '<script nonce="' . Security::cspNonce() . '">try{localStorage.removeItem("app_diary_draft_v1");}catch(e){}</script>';
}
?>
<?php require_once APP_ROOT . '/admin/template/footer.php'; ?>
