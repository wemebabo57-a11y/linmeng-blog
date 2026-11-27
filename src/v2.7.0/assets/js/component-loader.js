/** 非关键组件在接近视口或首屏绘制后加载，不阻塞导航与正文。 */
(function () {
    'use strict';
    var script = document.currentScript;
    var components;
    try { components = JSON.parse(script.getAttribute('data-components') || '[]'); }
    catch (error) { return; }
    if (!Array.isArray(components)) return;
    var requests = Object.create(null);

    function load(resource, stylesheet) {
        var options = typeof resource === 'string' ? { src: resource } : resource;
        var src = options && options.src;
        if (!src) return Promise.reject(new Error('组件资源地址为空'));
        var key = (stylesheet ? 'css:' : 'js:') + src;
        if (requests[key]) return requests[key];
        requests[key] = new Promise(function (resolve, reject) {
            var node = document.createElement(stylesheet ? 'link' : 'script');
            if (stylesheet) { node.rel = 'stylesheet'; node.href = src; }
            else { node.src = src; node.async = true; }
            if (options.integrity) {
                node.integrity = options.integrity;
                node.crossOrigin = 'anonymous';
                node.referrerPolicy = 'no-referrer';
            }
            if (options.manual) node.setAttribute('data-manual', '');
            var settled = false;
            var timer = window.setTimeout(function () { finish(false); }, 12000);
            function finish(success) {
                if (settled) return;
                settled = true;
                window.clearTimeout(timer);
                node.onload = node.onerror = null;
                if (success) { resolve(); return; }
                if (node.parentNode) node.parentNode.removeChild(node);
                delete requests[key];
                reject(new Error('组件资源加载失败或超时: ' + src));
            }
            node.onload = function () { finish(true); };
            node.onerror = function () { finish(false); };
            document.head.appendChild(node);
        });
        return requests[key];
    }

    function idle(callback, delay) {
        window.setTimeout(function () {
            if ('requestIdleCallback' in window) {
                window.requestIdleCallback(callback, { timeout: 2000 });
            } else { callback(); }
        }, delay || 0);
    }

    function schedule(component) {
        var started = false;
        function start() {
            if (started) return;
            started = true;
            // 可选样式失败不应让组件脚本和其他组件一同停止。
            var ready = component.css ? load(component.css, true).catch(function (error) {
                console.warn('[组件]', error.message);
            }) : Promise.resolve();
            (component.scripts || []).concat([component.src]).forEach(function (resource) {
                ready = ready.then(function () { return load(resource, false); });
            });
            ready.catch(function (error) {
                console.warn('[组件]', error.message);
            });
        }
        if (component.media && window.matchMedia) {
            var media = window.matchMedia(component.media);
            if (!media.matches) {
                var onChange = function () {
                    if (!media.matches) return;
                    if (media.removeEventListener) media.removeEventListener('change', onChange);
                    else if (media.removeListener) media.removeListener(onChange);
                    schedule(component);
                };
                if (media.addEventListener) media.addEventListener('change', onChange);
                else if (media.addListener) media.addListener(onChange);
                return;
            }
        }
        if (component.target) {
            var targets = document.querySelectorAll(component.target);
            if (!targets.length) return;
            if ('IntersectionObserver' in window) {
                var observer = new IntersectionObserver(function (entries) {
                    if (!entries.some(function (entry) { return entry.isIntersecting; })) return;
                    observer.disconnect();
                    idle(start);
                }, { rootMargin: '240px 0px' });
                targets.forEach(function (target) { observer.observe(target); });
                return;
            }
        }
        idle(start, component.delay || 500);
    }

    function init() {
        // 两帧后再调度，让浏览器先呈现服务端已经输出的内容。
        var frame = window.requestAnimationFrame || function (callback) { window.setTimeout(callback, 16); };
        frame.call(window, function () {
            frame.call(window, function () {
                components.forEach(function (component) {
                    try { schedule(component); }
                    catch (error) { console.warn('[组件]', error.message); }
                });
            });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
})();
