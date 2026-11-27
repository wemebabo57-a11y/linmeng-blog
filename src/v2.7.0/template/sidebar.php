<?php
/**
 * 侧边栏模板 v2.0
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}
?>
        </main>
        
        <!-- 侧边栏 -->
        <aside class="sidebar">
            <!-- 个人资料 -->
            <div class="widget">
                <div class="widget-body profile">
                    <?php 
                    $avatar = getSetting('site_avatar', '') ?: getSetting('site_logo', '');
                    $wechatQr = getSetting('wechat_qrcode', '');
                    $authorName = getSetting('site_author', '') ?: $siteName;
                    $contactEmail = getSetting('site_email', '') ?: getSetting('admin_email', '');
                    $telegramUrl = trim((string)getSetting('site_telegram', ''));
                    $icpNumber = trim((string)getSetting('site_icp', ''));
                    $icpExtra = trim((string)getSetting('site_icp_links', ''));
                    ?>
                    <?php if ($avatar): ?>
                    <img src="<?php echo e($avatar); ?>" alt="<?php echo e($authorName); ?>的头像" class="profile-avatar" width="88" height="88" loading="eager" fetchpriority="high" decoding="async">
                    <?php else: ?>
                    <div class="profile-avatar profile-avatar--fallback" role="img" aria-label="<?php echo e($authorName); ?>的头像"><?php echo e(mb_substr($authorName, 0, 1, 'UTF-8')); ?></div>
                    <?php endif; ?>
                    <div class="profile-name"><?php echo e($authorName); ?></div>
                    <div class="profile-desc"><?php echo e(getSetting('site_description', '记录生活，分享技术')); ?></div>
                    
                    <?php
                    // 当次请求静态缓存：同一请求内多次调用只查一次库（只改侧栏内部，不改函数定义）
                    static $appSidebarCounts = null;
                    if ($appSidebarCounts === null) {
                        $appSidebarCounts = ['article' => getArticleCount(), 'comment' => getCommentCount()];
                    }
                    ?>
                    <div class="profile-stats">
                        <div class="profile-stat">
                            <div class="profile-stat-value"><?php echo $appSidebarCounts['article']; ?></div>
                            <div class="profile-stat-label">文章</div>
                        </div>
                        <div class="profile-stat">
                            <div class="profile-stat-value"><?php echo $appSidebarCounts['comment']; ?></div>
                            <div class="profile-stat-label">评论</div>
                        </div>
                        <div class="profile-stat">
                            <div class="profile-stat-value"><?php echo getRunningDays(); ?></div>
                            <div class="profile-stat-label">运行天数</div>
                        </div>
                    </div>
                    
                    <?php if (isLoggedIn()): ?>
                    <?php $profileUser = currentUser(); ?>
                    <?php if ($profileUser): ?>
                    <div class="widget-action">
                        <a href="/user.php?id=<?php echo (int)$profileUser['id']; ?>" class="btn btn-sm btn-secondary btn-block">个人主页</a>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php if ($wechatQr): ?>
                    <div class="widget-action">
                        <button type="button" class="wechat-btn btn btn-sm btn-secondary btn-block" aria-haspopup="dialog" aria-controls="wechat-modal">微信二维码</button>
                    </div>
                    <div class="wechat-modal modal" id="wechat-modal" role="dialog" aria-modal="true" aria-label="微信二维码" aria-hidden="true">
                        <div class="modal-content">
                            <button type="button" class="modal-close" aria-label="关闭">&times;</button>
                            <h3 class="modal-heading">扫码添加微信</h3>
                            <img src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='200' height='200'%3E%3Crect width='100%25' height='100%25' rx='12' fill='%23ececec'/%3E%3C/svg%3E" data-src="<?php echo e($wechatQr); ?>" alt="微信二维码" class="modal-qr-img" loading="lazy" decoding="async" fetchpriority="low" width="200" height="200" data-lm-defer="wechat-modal">
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if ($currentPage !== 'home'): ?>
            <!-- 快捷导航 -->
            <div class="widget">
                <div class="widget-header">
                    <span>快捷导航</span>
                </div>
                <div class="widget-body">
                    <div class="quick-nav-grid">
                        <?php
                        // 快捷导航数据源见 includes/nav.php，与 header 共用。
                        $quickNavItems = app_quick_nav_items();
                        foreach ($quickNavItems as $item):
                            $isCurrent = $currentPage === $item['page'];
                        ?>
                        <a href="<?php echo e($item['href']); ?>" class="quick-nav-item<?php echo $isCurrent ? ' active' : ''; ?>"<?php echo $isCurrent ? ' aria-current="page"' : ''; ?>>
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php echo $item['icon']; ?></svg>
                            <span><?php echo e($item['label']); ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- 友链：保留完整列表，图片按视口顺序加载。 -->
            <div class="widget">
                <div class="widget-header">
                    <span>友链</span>
                    <a href="/links.php" class="widget-action-link" aria-label="查看全部友链">查看全部 →</a>
                </div>
                <div class="widget-body">
                    <div class="link-list">
                        <?php 
                        $sidebarLinks = getVisibleLinks();
                        if (!empty($sidebarLinks)): 
                            $sidebarLinkIndex = 0;
                            foreach ($sidebarLinks as $link): 
                        ?>
                        <a href="<?php echo e(Security::sanitizeUrl($link['url'])); ?>" target="_blank" rel="noopener" class="link-item">
                        <?php if (!empty($link['logo'])): ?>
                            <img src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='36' height='36'%3E%3Crect width='100%25' height='100%25' rx='10' fill='%23ececec'/%3E%3C/svg%3E" data-src="<?php echo e_decoded($link['logo']); ?>" alt="<?php echo e_decoded($link['name']); ?>头像" class="link-avatar lm-queue-img" loading="lazy" decoding="async" fetchpriority="low" width="36" height="36" data-lm-queue="sidebar-links" data-lm-order="<?php echo (int)$sidebarLinkIndex; ?>">
                            <?php $sidebarLinkIndex++; ?>
                            <?php else: ?>
                            <div class="link-avatar link-avatar--fallback">
                                <?php echo e_decoded(mb_substr(html_entity_decode($link['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 1, 'UTF-8')); ?>
                            </div>
                            <?php endif; ?>
                            <div class="link-info">
                                <div class="link-name"><?php echo e_decoded($link['name']); ?></div>
                                <?php if ($link['description']): ?>
                                <div class="link-desc"><?php echo e_decoded($link['description']); ?></div>
                                <?php endif; ?>
                            </div>
                        </a>
                        <?php 
                            endforeach;
                        else: 
                        ?>
                        <div class="empty-state empty-state--compact">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                            </div>
                            <div>暂无友链</div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="widget-action">
                        <a href="/link-apply.php" class="btn btn-sm btn-secondary btn-block">申请友链</a>
                    </div>
                    <div class="widget-action" style="margin-top: 8px;">
                        <a href="/travel.php" class="btn btn-sm btn-primary btn-block" title="随机前往一个友链">开往 · 随机造访</a>
                    </div>
                </div>
            </div>
            <!-- 站点统计 -->
            <div class="widget">
                <div class="widget-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>
                    <span>站点统计</span>
                </div>
                <div class="widget-body">
                    <div class="stats-widget-grid">
                        <div class="stats-widget-cell">
                            <div class="stats-widget-value" data-stat-value="today_pv">-</div>
                            <div class="stats-widget-label">今日 PV</div>
                        </div>
                        <div class="stats-widget-cell">
                            <div class="stats-widget-value" data-stat-value="visitors_24h">-</div>
                            <div class="stats-widget-label">24h 访客</div>
                        </div>
                        <div class="stats-widget-cell">
                            <div class="stats-widget-value" data-stat-value="pv_24h">-</div>
                            <div class="stats-widget-label">24h PV</div>
                        </div>
                        <div class="stats-widget-cell">
                            <div class="stats-widget-value" data-stat-value="total_pv">-</div>
                            <div class="stats-widget-label">总 PV</div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- 赞助商 -->
            <div class="widget sponsor-widget">
                <div class="widget-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                    <span>赞助商</span>
                </div>
                <div class="widget-body">
                    <div class="sponsor-list">
                        <?php 
                        $sponsors = getSponsors();
                        if (!empty($sponsors)): 
                            $sponsorIndex = 0;
                            foreach ($sponsors as $sponsor): 
                        ?>
                        <?php $sponsorUrl = trim((string)($sponsor['url'] ?? '')); ?>
                        <?php if ($sponsorUrl): ?>
                        <a href="<?php echo e(Security::sanitizeUrl($sponsorUrl)); ?>" target="_blank" rel="noopener noreferrer" class="sponsor-item" title="<?php echo e_decoded($sponsor['detail'] ?: $sponsor['name']); ?>">
                        <?php else: ?>
                        <div class="sponsor-item" title="<?php echo e_decoded($sponsor['detail'] ?: $sponsor['name']); ?>">
                        <?php endif; ?>
                            <?php if ($sponsor['icon']): ?>
                            <img src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='40' height='40'%3E%3Crect width='100%25' height='100%25' rx='10' fill='%23ececec'/%3E%3C/svg%3E" data-src="<?php echo e_decoded($sponsor['icon']); ?>" alt="<?php echo e_decoded($sponsor['name']); ?>" class="sponsor-icon lm-queue-img" loading="lazy" decoding="async" fetchpriority="low" width="40" height="40" data-lm-queue="sidebar-sponsors" data-lm-order="<?php echo (int)$sponsorIndex; ?>">
                            <?php $sponsorIndex++; ?>
                            <?php else: ?>
                            <div class="sponsor-icon sponsor-icon-placeholder">
                                <?php echo e_decoded(mb_substr(html_entity_decode($sponsor['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 1, 'UTF-8')); ?>
                            </div>
                            <?php endif; ?>
                            <div class="sponsor-info">
                                <div class="sponsor-name"><?php echo e_decoded($sponsor['name']); ?></div>
                                <?php if ($sponsor['detail']): ?>
                                <div class="sponsor-detail"><?php echo e_decoded($sponsor['detail']); ?></div>
                                <?php endif; ?>
                            </div>
                        <?php if ($sponsorUrl): ?>
                        </a>
                        <?php else: ?>
                        </div>
                        <?php endif; ?>
                        <?php 
                            endforeach;
                        else: 
                        ?>
                        <div class="empty-state empty-state--compact">
                            <div class="empty-state-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                            </div>
                            <div>暂无赞助商</div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- 最新文章 -->
            <div class="widget">
                <div class="widget-header">
                    <span>最新文章</span>
                </div>
                <div class="widget-body">
                    <div class="link-list">
                        <?php 
                        $latestArticles = getLatestArticles(5);
                        if (!empty($latestArticles)): 
                            foreach ($latestArticles as $article): 
                        ?>
                        <a href="/article.php?slug=<?php echo e($article['slug']); ?>" class="link-item link-item--compact">
                            <div class="link-info">
                                <div class="link-name"><?php echo e($article['title']); ?></div>
                                <div class="link-desc"><?php echo timeAgo($article['created_at']); ?></div>
                            </div>
                        </a>
                        <?php 
                            endforeach;
                        else: 
                        ?>
                        <div class="empty-text">暂无文章</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- 创作日历 -->
            <?php
            $calendarDays = getArticleCalendarDays();
            $calendarToday = date('Y-m-d', siteTime());
            $calendarMonth = date('Y-m', siteTime());
            // 最早发文月份，用于限制往前翻的边界
            $calendarMinMonth = $calendarMonth;
            if (!empty($calendarDays)) {
                $calendarMinMonth = substr(min(array_keys($calendarDays)), 0, 7);
            }
            // 本月网格：周一起始，补齐前后空格
            $calendarFirst = strtotime($calendarMonth . '-01');
            $calendarDaysInMonth = (int)date('t', $calendarFirst);
            $calendarLead = ((int)date('N', $calendarFirst)) - 1;
            $calendarCells = $calendarLead + $calendarDaysInMonth;
            $calendarCells = (int)(ceil($calendarCells / 7) * 7);
            ?>
            <div class="widget">
                <div class="widget-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/></svg>
                    <span>创作日历</span>
                </div>
                <div class="widget-body">
                    <div class="creation-calendar" data-days="<?php echo e(json_encode($calendarDays, JSON_UNESCAPED_UNICODE)); ?>" data-month="<?php echo e($calendarMonth); ?>" data-min-month="<?php echo e($calendarMinMonth); ?>" data-today="<?php echo e($calendarToday); ?>">
                        <div class="calendar-nav">
                            <button type="button" class="calendar-nav-btn" data-calendar-prev aria-label="上一个月"<?php echo $calendarMonth <= $calendarMinMonth ? ' disabled' : ''; ?>>
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                            </button>
                            <div class="calendar-title" data-calendar-title aria-live="polite"><?php echo date('Y年n月', $calendarFirst); ?></div>
                            <button type="button" class="calendar-nav-btn" data-calendar-next aria-label="下一个月" disabled>
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                            </button>
                        </div>
                        <div class="calendar-weekdays" aria-hidden="true">
                            <?php foreach (['一', '二', '三', '四', '五', '六', '日'] as $calendarWeekday): ?>
                            <span><?php echo $calendarWeekday; ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="calendar-grid" data-calendar-grid>
                            <?php for ($calendarIndex = 0; $calendarIndex < $calendarCells; $calendarIndex++): ?>
                                <?php
                                $calendarDayNum = $calendarIndex - $calendarLead + 1;
                                if ($calendarDayNum < 1 || $calendarDayNum > $calendarDaysInMonth) {
                                    echo '<span class="calendar-day is-empty"></span>';
                                    continue;
                                }
                                $calendarDate = sprintf('%s-%02d', $calendarMonth, $calendarDayNum);
                                $calendarCount = $calendarDays[$calendarDate] ?? 0;
                                $calendarClass = 'calendar-day';
                                if ($calendarCount > 0) { $calendarClass .= ' has-post'; }
                                if ($calendarDate === $calendarToday) { $calendarClass .= ' is-today'; }
                                ?>
                                <?php if ($calendarCount > 0): ?>
                                <time class="<?php echo $calendarClass; ?>" datetime="<?php echo e($calendarDate); ?>" title="<?php echo $calendarCount; ?> 篇"><?php echo $calendarDayNum; ?></time>
                                <?php else: ?>
                                <time class="<?php echo $calendarClass; ?>" datetime="<?php echo e($calendarDate); ?>"><?php echo $calendarDayNum; ?></time>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 标签云 -->
            <div class="widget">
                <div class="widget-header">
                    <span>热门标签</span>
                    <a href="/tags.php" class="widget-action-link">全部 →</a>
                </div>
                <div class="widget-body">
                    <div class="tag-cloud">
                        <?php
                        if (function_exists('getTagCounts')) {
                            $tagCounts = getTagCounts(0);
                        } else {
                            if (!isset($tagArticles)):
                            $tagArticles = db()->fetchAll("SELECT tags FROM app_article WHERE status = 'published' AND tags != ''");
                            endif;
                            $tagCounts = [];
                            foreach ($tagArticles as $ta) {
                                foreach (explode(',', $ta['tags']) as $tag) {
                                    $tag = trim($tag);
                                    if ($tag) {
                                        $tagCounts[$tag] = ($tagCounts[$tag] ?? 0) + 1;
                                    }
                                }
                            }
                            arsort($tagCounts);
                        }
                        $topTags = array_slice($tagCounts, 0, 15, true);
                        if (!empty($topTags)):
                            foreach ($topTags as $tag => $count):
                        ?>
                        <a href="/tag.php?tag=<?php echo urlencode($tag); ?>" class="tag tag--sm"><?php echo e($tag); ?></a>
                        <?php
                            endforeach;
                        else:
                        ?>
                        <span class="empty-text empty-text--inline">暂无标签</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- 天气 -->
            <?php $weatherCity = getSetting('weather_city', ''); ?>
            <?php if ($weatherCity): ?>
            <div class="widget">
                <div class="widget-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="M20 12h2"/><path d="m19.07 4.93-1.41 1.41"/><path d="M15.947 12.65a4 4 0 0 0-5.925-4.128"/><path d="M13 22H7a5 5 0 1 1 4.9-6H13a3 3 0 0 1 0 6Z"/></svg>
                    <span>天气</span>
                </div>
                <div class="widget-body">
                    <div class="weather-widget" data-city="<?php echo e($weatherCity); ?>"></div>
                </div>
            </div>
            <?php endif; ?>
        </aside>
    </div>

<?php require_once APP_ROOT . '/template/footer.php'; ?>
