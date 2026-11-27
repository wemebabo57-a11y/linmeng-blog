(function () {
    'use strict';
    var root = document.getElementById('geetest-register-gate');
    var button = document.getElementById('geetest-gate-btn');
    var message = document.getElementById('geetest-gate-message');
    if (!root || !button || !message) return;

    var captchaObj = null;
    var script = null;
    var timer = null;
    var generation = 0;
    var state = 'loading';

    function clearTimer() {
        if (timer !== null) window.clearTimeout(timer);
        timer = null;
    }
    function setMessage(text, isError) {
        message.textContent = text;
        message.style.color = isError ? 'var(--danger-color)' : 'var(--text-light)';
    }
    function fail(text) {
        clearTimer();
        state = 'error';
        button.disabled = false;
        button.textContent = '重新加载验证';
        setMessage(text, true);
    }
    function watch(delay, text) {
        clearTimer();
        timer = window.setTimeout(function () { fail(text); }, delay);
    }
    function destroy(obj) {
        try { if (obj && obj.destroy) obj.destroy(); } catch (err) { /* 失效实例 */ }
    }
    function ready() {
        clearTimer();
        state = 'ready';
        button.disabled = false;
        button.textContent = '开始验证';
        setMessage('点击按钮开始验证');
    }
    function verify(result, currentGeneration) {
        state = 'verifying';
        setMessage('正在确认验证结果…');
        var fields = {
            geetest_action: 'verify_register_gate',
            lot_number: result.lot_number,
            captcha_output: result.captcha_output,
            pass_token: result.pass_token,
            gen_time: result.gen_time
        };
        fields[root.getAttribute('data-csrf-name')] = root.getAttribute('data-csrf');
        var body = Object.keys(fields).map(function (key) {
            return encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]);
        }).join('&');
        // 有界的同源请求；避免网络断开时按钮一直卡在“正在验证”。
        var xhr = new XMLHttpRequest();
        xhr.open('POST', '/register.php', true);
        xhr.timeout = 15000;
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        xhr.onload = function () {
            if (currentGeneration !== generation) return;
            var data;
            try { data = JSON.parse(xhr.responseText); } catch (err) {
                fail('验证服务返回异常，请重新加载验证后重试。');
                return;
            }
            if (xhr.status < 200 || xhr.status >= 300 || !data || !data.success) {
                fail(data && data.message ? data.message : '人机验证失败，请重试。');
                return;
            }
            setMessage('验证通过，正在进入申请页面…');
            window.location.href = data.redirect || '/register.php';
        };
        xhr.onerror = xhr.ontimeout = function () {
            if (currentGeneration !== generation) return;
            fail('验证结果提交超时或网络中断，请重新加载验证后重试。');
        };
        xhr.send(body);
    }
    function initialize(currentGeneration) {
        if (currentGeneration !== generation) return;
        if (captchaObj) destroy(captchaObj);
        captchaObj = null;
        watch(20000, '验证组件初始化超时，请检查网络、代理或浏览器拦截设置后重试。');
        try {
            window.initGeetest4({
                captchaId: root.getAttribute('data-captcha-id') || '',
                product: 'bind',
                language: 'zho',
                timeout: 10000,
                onError: function () {
                    if (currentGeneration === generation) fail('验证组件初始化失败，请检查验证配置、网络或代理后重试。');
                }
            }, function (obj) {
                if (currentGeneration !== generation) { destroy(obj); return; }
                captchaObj = obj;
                obj.onReady(function () {
                    if (currentGeneration === generation) ready();
                }).onSuccess(function () {
                    if (currentGeneration !== generation) return;
                    clearTimer();
                    var result = obj.getValidate();
                    if (!result || !result.lot_number || !result.captcha_output || !result.pass_token || !result.gen_time) {
                        fail('未取得完整验证结果，请重新加载验证。');
                        return;
                    }
                    verify(result, currentGeneration);
                }).onError(function () {
                    if (currentGeneration === generation) fail('人机验证加载失败，请检查网络或代理后重试。');
                }).onClose(function () {
                    if (currentGeneration !== generation || state === 'verifying') return;
                    ready();
                    setMessage('验证已取消，请重新开始');
                });
            });
        } catch (err) {
            fail('验证组件初始化失败，请重新加载验证。');
        }
    }
    function load() {
        generation += 1;
        var currentGeneration = generation;
        state = 'loading';
        button.disabled = true;
        button.textContent = '正在加载验证…';
        setMessage('正在加载人机验证…');
        if (typeof window.initGeetest4 === 'function') {
            initialize(currentGeneration);
            return;
        }
        if (script && script.parentNode) script.parentNode.removeChild(script);
        script = document.createElement('script');
        script.src = 'https://static.geetest.com/v4/gt4.js';
        script.async = true;
        script.onload = function () {
            if (currentGeneration !== generation) return;
            if (typeof window.initGeetest4 !== 'function') { fail('验证脚本返回异常，请重试。'); return; }
            initialize(currentGeneration);
        };
        script.onerror = function () {
            if (currentGeneration === generation) fail('极验脚本加载失败，请检查 static.geetest.com 是否被拦截，或切换网络/代理后重试。');
        };
        watch(15000, '极验脚本加载超时，请检查网络、代理或浏览器拦截设置后重试。');
        document.head.appendChild(script);
    }
    button.addEventListener('click', function () {
        if (state === 'error') { load(); return; }
        if (state !== 'ready' || !captchaObj) return;
        state = 'showing';
        button.disabled = true;
        setMessage('正在打开验证…');
        watch(30000, '验证窗口未能及时完成操作，可重新加载验证。');
        try { captchaObj.showCaptcha(); } catch (err) { fail('验证窗口打开失败，请重新加载验证。'); }
    });
    load();
})();
