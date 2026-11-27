(function () {
    'use strict';

    var form = document.getElementById('login-form');
    if (!form) return;

    // 修改提交的数据而不禁用密码框；验证取消或从历史记录返回时仍可编辑。
    // 不支持 formdata/TextEncoder 的浏览器会按原有 password 字段提交。
    form.addEventListener('formdata', function (event) {
        if (!event.formData || !window.TextEncoder || !window.btoa) return;
        var password = event.formData.get('password');
        if (typeof password !== 'string' || !password) return;
        try {
            var bytes = new window.TextEncoder().encode(password);
            var binary = '';
            for (var i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
            var encoded = window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
            event.formData.set('enc_password', encoded);
            event.formData.delete('password');
        } catch (err) { /* 编码失败时保留原始字段 */ }
    });

    var container = document.getElementById('turnstile-widget');
    if (!container) return;
    var status = document.getElementById('turnstile-status');
    var retry = document.getElementById('turnstile-retry');
    var response = document.getElementById('turnstile-response');
    var submit = document.getElementById('login-submit');
    var widgetId = null;
    var script = null;
    var timer = null;
    var attempt = 0;
    var generation = 0;
    var failed = false;

    function clearTimer() {
        if (timer !== null) window.clearTimeout(timer);
        timer = null;
    }

    function setStatus(text, error, allowRetry) {
        status.textContent = text;
        status.style.color = error ? 'var(--danger-color)' : 'var(--text-light)';
        retry.hidden = !allowRetry;
    }

    function invalidate() {
        response.value = '';
        submit.disabled = true;
    }

    function fail(text) {
        clearTimer();
        failed = true;
        invalidate();
        setStatus(text, true, true);
    }

    function watch(delay, text) {
        clearTimer();
        timer = window.setTimeout(function () {
            fail(text);
        }, delay);
    }

    function errorMessage(code) {
        code = String(code || '');
        if (/^(110100|110110|400020|400070)$/.test(code)) {
            return '人机验证密钥无效或已停用，请联系管理员。（' + code + '）';
        }
        if (/^(110200|400021)$/.test(code)) {
            return '当前域名未获人机验证授权，请联系管理员。（' + code + '）';
        }
        if (code === '200100') return '验证遇到时钟或缓存问题，请检查设备时间并刷新页面。（200100）';
        if (code === '200500') return '验证窗口加载失败，请检查是否拦截 challenges.cloudflare.com，或切换网络/代理后重试。（200500）';
        if (/^1106/.test(code)) return '人机验证超时，请重新加载验证。';
        return '人机验证未能完成，请重试；若持续失败，请切换网络或代理节点。' + (code ? '（' + code + '）' : '');
    }

    function render() {
        if (!window.turnstile || typeof window.turnstile.render !== 'function' || widgetId !== null) return;
        var currentGeneration = generation;
        clearTimer();
        failed = false;
        setStatus('正在验证，请按验证窗口中的提示操作…', false, false);
        watch(30000, '验证耗时较长，可继续等待或重新加载；若未显示窗口，请检查网络、代理及浏览器拦截设置。');
        try {
            widgetId = window.turnstile.render(container, {
                sitekey: container.getAttribute('data-sitekey'),
                theme: 'auto',
                // flexible 最小 300px；手机登录卡片内空间更窄时使用紧凑布局。
                size: container.clientWidth > 0 && container.clientWidth < 300 ? 'compact' : 'flexible',
                appearance: 'always',
                'response-field': false,
                retry: 'auto',
                'retry-interval': 5000,
                'refresh-expired': 'auto',
                'refresh-timeout': 'auto',
                callback: function (token) {
                    if (currentGeneration !== generation) return;
                    clearTimer();
                    failed = false;
                    response.value = token;
                    submit.disabled = !token;
                    setStatus('人机验证已通过', false, false);
                },
                'error-callback': function (code) {
                    if (currentGeneration !== generation) return true;
                    fail(errorMessage(code));
                    return true;
                },
                'expired-callback': function () {
                    if (currentGeneration !== generation) return;
                    invalidate();
                    setStatus('验证已过期，正在重新验证…', false, true);
                },
                'timeout-callback': function () {
                    if (currentGeneration !== generation) return;
                    fail('验证操作超时，请重新加载验证。');
                },
                'unsupported-callback': function () {
                    if (currentGeneration !== generation) return;
                    fail('当前浏览器无法运行人机验证，请更新浏览器或使用其他登录方式。');
                },
                'before-interactive-callback': function () {
                    if (currentGeneration !== generation) return;
                    clearTimer();
                    setStatus('请在验证窗口中完成操作', false, true);
                }
            });
        } catch (err) {
            fail('验证组件初始化失败，请重新加载验证。');
        }
    }

    function load() {
        generation += 1;
        invalidate();
        failed = false;
        setStatus('正在加载人机验证…', false, false);
        if (window.turnstile && typeof window.turnstile.render === 'function') {
            if (widgetId !== null) {
                try {
                    window.turnstile.remove(widgetId);
                } catch (err) { /* 已失效的实例无需移除 */ }
                widgetId = null;
            }
            render();
            return;
        }
        attempt += 1;
        var currentAttempt = attempt;
        if (script && script.parentNode) script.parentNode.removeChild(script);
        script = document.createElement('script');
        // SDK 必须从官方地址获取，不代理、不在本地缓存。
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=appTurnstileLoginReady';
        script.async = true;
        script.onerror = function () {
            if (currentAttempt !== attempt) return;
            fail('人机验证脚本加载失败，请检查 challenges.cloudflare.com 是否被拦截，或切换网络/代理后重试。');
        };
        watch(15000, '人机验证脚本加载超时，请检查网络、代理或浏览器拦截设置后重试。');
        document.head.appendChild(script);
    }

    window.appTurnstileLoginReady = render;
    retry.addEventListener('click', load);
    form.addEventListener('submit', function (event) {
        var expired = false;
        try {
            expired = widgetId !== null && window.turnstile && window.turnstile.isExpired(widgetId);
        } catch (err) { expired = true; }
        if (!response.value || expired) {
            event.preventDefault();
            invalidate();
            if (!failed) setStatus('请先完成人机验证，再点击登录。', true, true);
        }
    });
    window.addEventListener('pageshow', function (event) {
        // BFCache 可能恢复已使用或过期的 token。
        if (event.persisted) load();
    });
    load();
})();
