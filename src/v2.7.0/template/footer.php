<?php
/**
 * 页脚模板（含按需脚本与统计代码）
 * 由 template/sidebar.php 尾部 include 引入，共享其变量作用域
 * （$siteName / $weatherCity / $isArticlePage / $currentPage / $extraJs）。
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}
?>
    <!-- 页脚 -->
    <footer class="footer">
        <div class="container footer-inner">
            <!-- 第一列：品牌 + 描述 -->
            <div class="footer-brand-col">
                <div class="footer-brand-title"><?php echo e($siteName); ?></div>
                <div class="footer-brand-desc"><?php echo e(getSetting('site_description', '记录生活，分享技术')); ?></div>
            </div>

            <!-- 第二列：快捷导航 -->
            <div class="footer-nav-col">
                <div class="footer-nav-title">快捷导航</div>
                <div class="footer-nav-list">
                    <a href="/archive.php">归档</a>
                    <a href="/tags.php">标签</a>
                    <a href="/guestbook.php">留言板</a>
                    <a href="/shuoshuo.php">说说</a>
                    <a href="/diary.php">日记</a>
                    <a href="/donate.php">赞助</a>
                    <a href="/links.php">友链</a>
                    <a href="/git.php">开源仓库</a>
                    <a href="/tools.php">在线工具</a>
                    <a href="/mirror.php">镜像软件</a>
                    <a href="/about.php">关于</a>
                    <a href="/link-apply.php">友链申请</a>
                </div>
            </div>

            <!-- 第三列：社交 + 备案 -->
            <div class="footer-meta-col">
                <div class="footer-nav-title">关注与联系</div>
                <div class="footer-social-row">
                    <?php if (getSetting('github_url')): ?>
                    <a href="<?php echo e(Security::sanitizeUrl(getSetting('github_url'))); ?>" target="_blank" rel="noopener noreferrer" title="GitHub" aria-label="GitHub">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.403 5.403 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/></svg>
                    </a>
                    <?php endif; ?>
                    <?php if (getSetting('bilibili_url')): ?>
                    <a href="<?php echo e(Security::sanitizeUrl(getSetting('bilibili_url'))); ?>" target="_blank" rel="noopener noreferrer" title="Bilibili" aria-label="Bilibili">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.813 4.653h.854c1.51.054 2.769.578 3.773 1.574 1.004.995 1.524 2.249 1.56 3.76v7.36c-.036 1.51-.556 2.769-1.56 3.773s-2.262 1.524-3.773 1.56H5.333c-1.51-.036-2.769-.556-3.773-1.56S.036 18.858 0 17.347v-7.36c.036-1.511.556-2.765 1.56-3.76 1.004-.996 2.262-1.52 3.773-1.574h.774l-1.174-1.12a1.234 1.234 0 0 1-.373-.906c0-.356.124-.658.373-.907l.027-.027c.267-.249.573-.373.92-.373.347 0 .653.124.92.373L9.653 4.44c.071.071.134.142.187.213h4.267a.836.836 0 0 1 .16-.213l2.853-2.747c.267-.249.573-.373.92-.373.347 0 .662.124.929.373.25.249.383.551.4.907 0 .355-.124.657-.373.906zM5.333 7.24c-.746.018-1.373.276-1.88.773-.506.498-.769 1.13-.786-1.894v7.52c.017.764.28 1.395.786 1.893.507.498 1.134.756 1.88.773h13.334c.746-.017 1.373-.275 1.88-.773.506-.498.769-1.129.786-1.893v-7.52c-.017-.765-.28-1.396-.786-1.894-.507-.497-1.134-.755-1.88-.773zM8 11.107c.373 0 .684.124.933.373.25.249.383.569.4.96v1.173c-.017.391-.15.711-.4.96-.249.25-.56.374-.933.374s-.684-.125-.933-.374c-.25-.249-.383-.569-.4-.96V12.44c.017-.391.15-.711.4-.96.249-.249.56-.373.933-.373zm8 0c.373 0 .684.124.933.373.25.249.383.569.4.96v1.173c-.017.391-.15.711-.4.96-.249.25-.56.374-.933.374s-.684-.125-.933-.374c-.25-.249-.383-.569-.4-.96V12.44c.017-.391.15-.711.4-.96.249-.249.56-.373.933-.373z"/></svg>
                    </a>
                    <?php endif; ?>
                    <?php if ($telegramUrl !== ''): ?>
                    <a href="<?php echo e($telegramUrl); ?>" target="_blank" rel="noopener noreferrer" title="Telegram" aria-label="Telegram">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21.94 4.3a1.5 1.5 0 0 0-1.6-.24L3.4 11.2c-1.1.46-1.06 2.03.06 2.43l3.9 1.4 1.5 4.7c.33 1.05 1.7 1.3 2.38.43l2.02-2.6 3.9 2.87c.86.63 2.08.16 2.29-.88l2.7-13.5a1.5 1.5 0 0 0-.21-1.15ZM9.3 14.13l-.02.02-.62 3.06-1.06-3.3 8.53-5.6-6.83 5.82Z"/></svg>
                    </a>
                    <?php endif; ?>
                    <?php if ($contactEmail !== ''): ?>
                    <a href="mailto:<?php echo e($contactEmail); ?>" title="<?php echo e($contactEmail); ?>" aria-label="邮箱">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>
                    </a>
                    <?php endif; ?>
                    <a href="/rss.php" title="RSS 订阅" aria-label="RSS 订阅">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 11a9 9 0 0 1 9 9"/><path d="M4 4a16 16 0 0 1 16 16"/><circle cx="5" cy="19" r="1" fill="currentColor" stroke="none"/></svg>
                    </a>
                </div>
                <div class="footer-contact-list">
                    <?php if ($telegramUrl !== ''): ?>
                    <a href="<?php echo e($telegramUrl); ?>" target="_blank" rel="noopener noreferrer">Telegram：<?php echo e(preg_replace('#^https?://(?:t\.me|telegram\.me)/#i', '@', $telegramUrl)); ?></a>
                    <?php endif; ?>
                    <?php if ($contactEmail !== ''): ?>
                    <a href="mailto:<?php echo e($contactEmail); ?>">邮箱：<?php echo e($contactEmail); ?></a>
                    <?php endif; ?>
                </div>
                <div class="footer-icp">
                    <?php if ($icpNumber !== ''): ?>
                    <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener noreferrer"><?php echo e($icpNumber); ?></a>
                    <?php endif; ?>
                    <?php if ($icpExtra !== ''): foreach (preg_split('/\r\n|\r|\n/', $icpExtra) as $icpLine): $icpParts = array_map('trim', explode('|', $icpLine, 2)); if (($icpParts[0] ?? '') === '') { continue; } $icpHref = $icpParts[1] ?? ''; ?>
                    <?php if ($icpHref !== ''): ?><a href="<?php echo e($icpHref); ?>" target="_blank" rel="noopener noreferrer"><?php echo e($icpParts[0]); ?></a><?php else: ?><span><?php echo e($icpParts[0]); ?></span><?php endif; ?>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <!-- 底部栏：版权 + 统计 -->
            <div class="footer-bottom-bar">
                &copy; <?php echo date('Y'); ?> <?php echo e($siteName); ?>. All rights reserved.
                <div class="footer-meta">
                    已有 <span class="visitor-count"><?php echo getVisitorCount(); ?></span> 个人访问此站 |
                    总 PV <span data-stat-value="total_pv"><?php echo getSitePvTotal(); ?></span> |
                    已安全运行 <?php echo getRunningDays(); ?> 天
                </div>
            </div>
        </div>
    </footer>
    
    <script defer src="/assets/js/main.js?v=<?php echo e(substr((string)(@hash_file('sha256', APP_ROOT . '/assets/js/main.js') ?: APP_VERSION), 0, 16)); ?>"></script>
    <script defer src="/assets/js/ui-enhancements.js?v=<?php echo e(substr((string)(@hash_file('sha256', APP_ROOT . '/assets/js/ui-enhancements.js') ?: APP_VERSION), 0, 16)); ?>"></script>

    <?php
    // 按需加载：仅在对应容器存在时加载脚本，减少不必要的下载
    // weather-widget.js: 侧栏天气组件
    // weather-popup.js: 天气欢迎弹窗 + 实时天气背景
    // Prism.js: 文章详情页（含代码块）
    // hitokoto.js: 一言组件（侧栏底部）
    // creation-calendar.js: 侧栏创作日历翻月交互（sidebar 含日历挂件时加载，
    //   页面可设 $skipCalendar = true 显式跳过）
    $needWeather   = !empty($weatherCity);
    $needWeatherPopup = getSetting('weather_popup_enabled', '0') === '1';
    $needCalendar  = empty($skipCalendar);
    $needPrism     = !empty($isArticlePage) || $currentPage === 'about';
    $needHitokoto  = $currentPage === 'home' || !empty($isArticlePage);
    $deferredComponents = [];
    if ($needPrism) {
        // 动态加载不延迟 DOMContentLoaded，保留依赖顺序与 CDN 完整性校验。
        $deferredComponents[] = [
            'css' => [
                'src' => 'https://cdn.jsdelivr.net/npm/prismjs@1.29.0/themes/prism-tomorrow.min.css',
                'integrity' => 'sha384-wFjoQjtV1y5jVHbt0p35Ui8aV8GVpEZkyF99OXWqP/eNJDU93D3Ugxkoyh6Y2I4A',
            ],
            'scripts' => [
                [
                    'src' => 'https://cdn.jsdelivr.net/npm/prismjs@1.29.0/prism.min.js',
                    'integrity' => 'sha384-BGaNxfftg+9+TtC098wxawPFVEUpKYvaiCgbB0iqAMjK/4jDdmUY+oGxrPNvnXEf',
                    'manual' => true,
                ],
                [
                    'src' => 'https://cdn.jsdelivr.net/npm/prismjs@1.29.0/plugins/autoloader/prism-autoloader.min.js',
                    'integrity' => 'sha384-Uq05+JLko69eOiPr39ta9bh7kld5PKZoU+fF7g0EXTAriEollhZ+DrN8Q/Oi8J2Q',
                ],
            ],
            'src' => '/assets/js/code-highlight.js?v=' . APP_VERSION,
            'target' => 'pre code',
        ];
    }
    if ($needWeather) {
        $deferredComponents[] = ['src' => '/assets/js/weather-widget.js?v=' . APP_VERSION, 'target' => '.weather-widget'];
    }
    if ($needWeatherPopup) {
        $deferredComponents[] = ['src' => '/assets/js/weather-popup.js?v=' . APP_VERSION, 'delay' => 1500];
    }
    if ($needCalendar) {
        $deferredComponents[] = ['src' => '/assets/js/creation-calendar.js?v=' . APP_VERSION, 'target' => '.creation-calendar'];
    }
    if ($needHitokoto) {
        $deferredComponents[] = ['src' => '/assets/js/hitokoto.js?v=' . APP_VERSION, 'target' => '#hitokoto-text'];
    }
    ?>

    <?php if (!empty($extraJs)): ?>
        <?php foreach ($extraJs as $js): ?>
        <script defer src="<?php echo e($js); ?>"></script>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php
    // Live2D 看板娘：后台开关控制，仅在启用且有可用 model.json 时加载。
    // Widget 主脚本走 jsDelivr（CSP script-src/connect-src 已放行），Key 不经过前端。
    $live2dModelJson = '';
    $live2dModelsForFront = [];
    if (getSetting('live2d_enabled', '1') === '1') {
        try {
            $live2dModelJson = getLive2dActiveModelJson();
            foreach (getEnabledLive2dModels() as $lm) {
                $u = html_entity_decode(trim((string)($lm['model_json_url'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($u !== '') {
                    $live2dModelsForFront[] = [
                        'name' => html_entity_decode((string)($lm['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'url' => $u,
                    ];
                }
            }
        } catch (Throwable $e) {
            $live2dModelJson = '';
        }
    }
    ?>
    <?php if ($live2dModelJson !== ''): ?>
    <?php
    /*
     * 看板娘：主页面不加载任何 Live2D 运行时。
     * 画布跑在 /live2d-frame.php 的隔离 iframe 里（只有那个文档放宽 CSP 的 unsafe-eval，
     * 因为 PIXI 渲染需要它，而主站 script-src 故意不含），PIXI 与模型运行时都由该文档自行加载。
     * 本页面只放 live2d.js，负责摆放 iframe 与处理它 postMessage 回传的事件。
     */
    ?>
    <script nonce="<?php echo Security::cspNonce(); ?>">
    window.APP_BASE_PATH = <?php echo json_encode(rtrim((string)SITE_PATH, '/'), JSON_UNESCAPED_SLASHES); ?>;
    window.LIVE2D_CONFIG = <?php echo json_encode([
        'modelJson' => $live2dModelJson,
        'models' => $live2dModelsForFront,
        'width' => max(120, min(300, (int)getSetting('live2d_width', '160'))),
        'height' => max(160, min(400, (int)getSetting('live2d_height', '210'))),
        'mobileShow' => getSetting('live2d_mobile_show', '0') === '1',
        'greeting' => (string)getSetting('live2d_greeting', '你好呀，我是本站看板娘，点击我可以聊天哦～'),
        'aiEnabled' => getSetting('live2d_ai_enabled', '0') === '1',
        'basePath' => rtrim((string)SITE_PATH, '/'),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <?php
    $deferredComponents[] = [
        // 内容指纹避免 CDN 中同一发布版本号的旧脚本、样式继续命中。
        'src' => '/assets/js/live2d.js?v=' . substr((string)(@hash_file('sha256', APP_ROOT . '/assets/js/live2d.js') ?: APP_VERSION), 0, 16),
        'css' => '/assets/css/live2d.css?v=' . substr((string)(@hash_file('sha256', APP_ROOT . '/assets/css/live2d.css') ?: APP_VERSION), 0, 16),
        'delay' => 1,
        'media' => getSetting('live2d_mobile_show', '0') === '1' ? '' : '(min-width: 769px)',
    ];
    ?>
    <?php endif; ?>

    <?php if ($deferredComponents): ?>
    <script defer src="/assets/js/component-loader.js?v=<?php echo e(substr((string)(@hash_file('sha256', APP_ROOT . '/assets/js/component-loader.js') ?: APP_VERSION), 0, 16)); ?>" data-components="<?php echo e(json_encode($deferredComponents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>"></script>
    <?php endif; ?>

    <?php
    /*
     * 站点统计代码（后台「统计代码」设置）。
     * 写入时已由 isValidAnalyticsCode() 校验过域名与标签白名单，
     * 这里再校验一次，防止备份还原等旁路写入的旧数据直接输出。
     * 白名单只放行带 src 的外链脚本，因此无需注入 CSP nonce。
     */
    $analyticsCode = trim((string)getSetting('site_analytics', ''));
    if ($analyticsCode !== '' && isValidAnalyticsCode($analyticsCode)) {
        echo "\n<!-- 站点统计代码 -->\n" . $analyticsCode . "\n";
    }
    ?>
</body>
</html>
