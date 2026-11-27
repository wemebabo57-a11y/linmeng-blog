// Prism 核心与 Autoloader 均已就绪后再高亮，不让第三方资源阻塞页面交互。
(function () {
    'use strict';
    if (window.Prism && typeof window.Prism.highlightAll === 'function') {
        window.Prism.highlightAll();
    }
})();
