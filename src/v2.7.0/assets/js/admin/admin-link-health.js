/** 管理员友链自动测活；仅由后台模板加载。 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var token = document.querySelector('meta[name="csrf-token"]');
        var tokenName = document.querySelector('meta[name="csrf-token-name"]');
        if (!token || !tokenName || !window.fetch) return;

        var panel = document.getElementById('link-health');
        var progress = document.getElementById('link-health-progress');
        var recheck = document.getElementById('link-health-recheck');
        var notice = document.getElementById('link-health-notice');
        var content = document.querySelector('.admin-content');
        var running = false;
        var stopped = false;
        var timer = null;
        var busyRetries = 0;
        var batchCount = 0;

        if (notice && content) content.insertBefore(notice, content.firstChild);

        function status(message, error) {
            if (!progress) return;
            progress.textContent = message;
            progress.setAttribute('data-error', error ? 'true' : 'false');
        }

        function buttons(disabled) {
            if (recheck) recheck.disabled = disabled;
            if (panel) panel.querySelectorAll('[data-link-health-recheck]').forEach(function (button) {
                button.disabled = disabled;
            });
        }

        function cell(row, text) {
            var node = document.createElement('td');
            if (text !== undefined) node.textContent = text;
            row.appendChild(node);
            return node;
        }

        function safeUrl(value) {
            try {
                var url = new URL(value);
                return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
            } catch (error) {
                return null;
            }
        }

        function render(data) {
            var summary = data.summary;
            if (!summary) return;
            var count = Number(summary.suspected) || 0;
            if (notice) {
                notice.hidden = count === 0;
                document.getElementById('link-health-notice-text').textContent = '有 ' + count + ' 个友链访问异常，请复核。';
            }
            if (!panel) return;
            document.getElementById('link-health-count').textContent = count;
            document.getElementById('link-health-summary').textContent = '共 ' + (Number(summary.total) || 0) + ' 个友链，已检测 ' + (Number(summary.checked) || 0) + ' 个，待检测 ' + (Number(summary.unverified) || 0) + ' 个。最近检测：' + (summary.last_checked || '暂无');

            var body = document.getElementById('link-health-rows');
            var fragment = document.createDocumentFragment();
            var suspects = Array.isArray(data.suspects) ? data.suspects : [];
            suspects.forEach(function (link) {
                var row = document.createElement('tr');
                var nameCell = cell(row);
                var name = document.createElement('strong');
                name.textContent = link.name || '';
                nameCell.appendChild(name);
                var href = safeUrl(link.url);
                var url = document.createElement(href ? 'a' : 'span');
                url.className = 'link-health-url';
                url.textContent = link.url || '';
                if (href) {
                    url.href = href;
                    url.target = '_blank';
                    url.rel = 'noopener noreferrer';
                }
                nameCell.appendChild(url);
                var reasonCell = cell(row);
                var badge = document.createElement('span');
                badge.className = 'badge ' + (link.state === 'suspect' ? 'badge-danger' : 'badge-warning');
                badge.textContent = link.state === 'suspect' ? '疑似失效' : '首次异常，待复核';
                reasonCell.appendChild(badge);
                var reason = document.createElement('div');
                reason.className = 'link-health-reason';
                reason.textContent = link.message || '访问异常';
                reasonCell.appendChild(reason);
                cell(row, (Number(link.failures) || 0) + ' 次');
                cell(row, link.checked_at || '暂无');
                cell(row, link.last_success_at || '暂无');
                var actionsCell = cell(row);
                var actions = document.createElement('div');
                actions.className = 'link-health-actions';
                var retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'btn btn-sm btn-secondary';
                retry.textContent = '复测';
                retry.setAttribute('data-link-health-recheck', String(Number(link.id) || 0));
                retry.disabled = running;
                actions.appendChild(retry);
                var manage = document.createElement('a');
                manage.className = 'btn btn-sm btn-primary';
                manage.textContent = '管理';
                manage.href = '#admin-link-' + (Number(link.id) || 0);
                actions.appendChild(manage);
                actionsCell.appendChild(actions);
                fragment.appendChild(row);
            });
            body.replaceChildren(fragment);
            document.getElementById('link-health-table-wrap').hidden = suspects.length === 0;
            var empty = document.getElementById('link-health-empty');
            empty.hidden = suspects.length !== 0;
            empty.textContent = Number(summary.unverified) > 0 ? '暂无异常记录，还有友链等待检测。' : '暂未发现疑似失效的友链。';
        }

        function finish() {
            running = false;
            buttons(false);
        }

        function request(action, linkId) {
            if (stopped) return;
            var form = new URLSearchParams();
            form.set(tokenName.content, token.content);
            form.set('action', action || 'check');
            if (linkId) form.set('link_id', String(linkId));
            var controller = window.AbortController ? new AbortController() : null;
            var timeout = controller ? window.setTimeout(function () { controller.abort(); }, 35000) : null;
            fetch('/api/link-health.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Accept': 'application/json'},
                body: form,
                signal: controller ? controller.signal : undefined
            }).then(function (response) {
                if (!response.ok) throw new Error('检测请求失败（HTTP ' + response.status + '），请稍后重试。');
                return response.json();
            }).then(function (data) {
                if (!data.success) throw new Error(data.message || '暂时无法检测友链，请稍后重试。');
                render(data);
                if (stopped) return;
                if (data.busy) {
                    busyRetries++;
                    if (busyRetries < 5) {
                        status('其他后台页面正在检测，等待更新…');
                        timer = window.setTimeout(function () { request('check'); }, 3000);
                        return;
                    }
                    status('其他后台页面正在检测，请稍后重新进入友链管理查看结果。');
                    finish();
                    return;
                }
                busyRetries = 0;
                batchCount++;
                if (data.remaining && batchCount < 100) {
                    status('正在自动检测友链，结果会逐批更新…');
                    timer = window.setTimeout(function () { request('check'); }, 400);
                    return;
                }
                status(data.message || (data.remaining ? '本轮检测已完成，剩余友链将在下次进入后台时继续检测。' : '检测结果已更新；到期后进入后台会自动复查。'));
                finish();
            }).catch(function (error) {
                if (!stopped) status(error.name === 'AbortError' ? '检测超时，已保留最近结果，请稍后重试。' : error.message, true);
                finish();
            }).finally(function () {
                if (timeout !== null) window.clearTimeout(timeout);
            });
        }

        function start(action, linkId) {
            if (running) return;
            running = true;
            busyRetries = 0;
            batchCount = 0;
            buttons(true);
            status(action === 'recheck' ? '正在重新检测友链…' : '正在自动检测到期的友链…');
            request(action, linkId);
        }

        if (recheck) recheck.addEventListener('click', function () { start('recheck'); });
        if (panel) panel.addEventListener('click', function (event) {
            var button = event.target.closest('[data-link-health-recheck]');
            if (button) start('recheck', Number(button.getAttribute('data-link-health-recheck')) || 0);
        });
        window.addEventListener('pagehide', function () {
            stopped = true;
            if (timer !== null) window.clearTimeout(timer);
        });
        start('check');
    });
})();
