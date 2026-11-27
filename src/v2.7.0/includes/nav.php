<?php
/**
 * 全站统一导航数据源
 * header（桌面 nav + 移动 drawer）与 sidebar 快捷导航共用，避免三处私有副本漂移。
 * 新增页面时只改这里：主导航放 $primary，平铺到 drawer；分组放 $groups；
 * 侧栏快捷入口放 quick（图标为 svg inner 片段）。
 */
if (!defined('APP_ROOT')) {
    die('Access Denied');
}

function app_primary_nav_items() {
    return [
        ['href' => '/', 'page' => 'home', 'label' => '首页'],
        ['href' => '/archive.php', 'page' => 'archive', 'label' => '归档'],
        ['href' => '/tags.php', 'page' => 'tags', 'label' => '标签'],
        ['href' => '/about.php', 'page' => 'about', 'label' => '关于'],
    ];
}

function app_nav_groups() {
    return [
        [
            'label' => '社交',
            'items' => [
                ['href' => '/donate.php', 'page' => 'donate', 'label' => '捐赠页'],
                ['href' => '/shuoshuo.php', 'page' => 'shuoshuo', 'label' => '说说'],
                ['href' => '/diary.php', 'page' => 'diary', 'label' => '日记'],
                ['href' => '/links.php', 'page' => 'links', 'label' => '友链'],
                ['href' => '/guestbook.php', 'page' => 'guestbook', 'label' => '留言板'],
            ],
        ],
        [
            'label' => '开发',
            'items' => [
                ['href' => '/status.php', 'page' => 'status', 'label' => '服务状态'],
                ['href' => '/git.php', 'page' => 'git', 'label' => '开源仓库'],
                ['href' => '/gallery.php', 'page' => 'gallery', 'label' => '免费图床'],
            ],
        ],
        // 这几个页面此前只存在于 sitemap，导航里没有入口，只能手敲 URL
        [
            'label' => '工具',
            'items' => [
                ['href' => '/tools.php', 'page' => 'tools', 'label' => '在线工具'],
                ['href' => '/mirror.php', 'page' => 'mirror', 'label' => '镜像软件'],
                ['href' => '/bilibili.php', 'page' => 'bilibili', 'label' => 'Bilibili'],
                ['href' => '/guide.php', 'page' => 'guide', 'label' => '新手指引'],
            ],
        ],
    ];
}

function app_quick_nav_items() {
    return [
        ['href' => '/archive.php', 'page' => 'archive', 'icon' => '<rect width="20" height="5" x="2" y="3" rx="1"/><rect width="20" height="5" x="2" y="10" rx="1"/><rect width="20" height="5" x="2" y="17" rx="1"/>', 'label' => '归档'],
        ['href' => '/tags.php', 'page' => 'tags', 'icon' => '<path d="M12 2H2v10l9.29 9.29c.94.94 2.48 1.94 3.42 0l6.58-6.58c.94-.94 0-2.48 0-3.42L12 2Z"/><path d="M7 7h.01"/>', 'label' => '标签'],
        ['href' => '/guestbook.php', 'page' => 'guestbook', 'icon' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>', 'label' => '留言'],
        ['href' => '/shuoshuo.php', 'page' => 'shuoshuo', 'icon' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/><path d="M8 12h.01"/><path d="M12 12h.01"/><path d="M16 12h.01"/>', 'label' => '说说'],
        ['href' => '/diary.php', 'page' => 'diary', 'icon' => '<path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>', 'label' => '日记'],
        ['href' => '/links.php', 'page' => 'links', 'icon' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>', 'label' => '友链'],
        ['href' => '/about.php', 'page' => 'about', 'icon' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>', 'label' => '关于'],
        ['href' => '/?all=1', 'page' => 'all', 'icon' => '<path d="M8 6h13"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M3 6h.01"/><path d="M3 12h.01"/><path d="M3 18h.01"/>', 'label' => '全部'],
    ];
}
