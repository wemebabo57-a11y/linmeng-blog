/**
 * 文章页 AI 总结交互
 * 通过服务端代理请求总结，不暴露 API Key
 * 支持流式输出（SSE），逐字显示总结
 */
(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        var generateBtn = document.getElementById('ai-generate-btn');
        var contentBox = document.getElementById('ai-summary-content');
        var loadingBox = document.getElementById('ai-summary-loading');
        var errorBox = document.getElementById('ai-summary-error');

        if (!generateBtn) return;

        // 模型下拉（服务端只接受 enabled=1 的 Provider，伪造值会被忽略并回退默认）
        var providerSelect = document.getElementById('ai-provider-select');
        var providerStorageKey = 'app_ai_provider_id';

        if (providerSelect) {
            // 恢复上次选择（该模型可能已被停用/删除，此时保留服务端选中的默认项）
            try {
                var savedProvider = window.localStorage.getItem(providerStorageKey);
                if (savedProvider) {
                    for (var i = 0; i < providerSelect.options.length; i++) {
                        if (providerSelect.options[i].value === savedProvider) {
                            providerSelect.value = savedProvider;
                            break;
                        }
                    }
                }
            } catch (err) { /* 无痕模式下 localStorage 可能抛错，忽略即可 */ }

            providerSelect.addEventListener('change', function() {
                try {
                    window.localStorage.setItem(providerStorageKey, providerSelect.value);
                } catch (err) { /* 忽略 */ }
                // 换模型后清掉上一个模型的结果，避免误以为同一份总结
                contentBox.textContent = '';
                setVisible(contentBox, false);
                setVisible(errorBox, false);
                setVisible(loadingBox, false);
            });
        }

        // AI 摘要统一使用 fetch + ReadableStream 读取 SSE。
        var streamSupported = (typeof fetch !== 'undefined')
            && (typeof ReadableStream !== 'undefined')
            && (typeof TextDecoder !== 'undefined');

        function getCsrfToken() {
            var meta = document.querySelector('meta[name="csrf-token"]');
            return meta ? meta.getAttribute('content') : '';
        }

        function getCsrfName() {
            var meta = document.querySelector('meta[name="csrf-token-name"]');
            return meta ? meta.getAttribute('content') : 'app_csrf_token';
        }

        function setVisible(el, visible) {
            if (el) el.style.display = visible ? 'block' : 'none';
        }

        function showError(msg) {
            setVisible(loadingBox, false);
            setVisible(contentBox, false);
            setVisible(errorBox, true);
            errorBox.textContent = msg;
            generateBtn.disabled = false;
        }

        function finishOk() {
            setVisible(loadingBox, false);
            generateBtn.disabled = false;
        }

        generateBtn.addEventListener('click', function() {
            var articleId = this.getAttribute('data-article-id');
            var csrfName = getCsrfName();
            var token = getCsrfToken();

            if (!articleId) {
                showError('文章信息异常');
                return;
            }
            if (!streamSupported) {
                showError('当前浏览器不支持流式摘要，请升级浏览器后重试');
                return;
            }

            setVisible(contentBox, false);
            setVisible(errorBox, false);
            setVisible(loadingBox, true);
            contentBox.textContent = '';
            generateBtn.disabled = true;

            var body = [
                'article_id=' + encodeURIComponent(articleId),
                encodeURIComponent(csrfName) + '=' + encodeURIComponent(token),
                'provider_id=' + encodeURIComponent(providerSelect ? providerSelect.value : '0'),
                'stream=1'
            ].join('&');

            // 流式读取（兼容子目录部署：优先 window.APP_BASE_PATH）
            var apiBase = (window.APP_BASE_PATH || '').replace(/\/$/, '');
            var apiUrl = apiBase + '/api/ai-summary.php';
            fetch(apiUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body
            }).then(function(response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                // 失败时后端可能返回 JSON（错误）
                var ct = response.headers.get('Content-Type') || '';
                if (ct.indexOf('text/event-stream') === -1) {
                    // 非 SSE：当作 JSON 处理
                    return response.json().then(function(data) {
                        throw new Error(data && data.message ? data.message : '生成失败');
                    });
                }
                var reader = response.body.getReader();
                var decoder = new TextDecoder('utf-8');
                var buffer = '';
                var received = '';
                var firstChunk = true;

                function processBuffer() {
                    // 按 SSE 协议解析：以 \n\n 分隔事件
                    var idx;
                    while ((idx = buffer.indexOf('\n\n')) !== -1) {
                        var rawEvent = buffer.slice(0, idx);
                        buffer = buffer.slice(idx + 2);
                        var dataLines = [];
                        rawEvent.split(/\r\n|\n|\r/).forEach(function(line) {
                            if (line.indexOf('data:') === 0 || line.indexOf('data: ') === 0) {
                                dataLines.push(line.replace(/^data:\s?/, ''));
                            }
                        });
                        if (dataLines.length === 0) continue;
                        var payload;
                        try {
                            payload = JSON.parse(dataLines.join(''));
                        } catch (e) {
                            continue;
                        }
                        handleSsePayload(payload, function(delta) {
                            if (firstChunk) {
                                firstChunk = false;
                                setVisible(loadingBox, false);
                                setVisible(contentBox, true);
                            }
                            received += delta;
                            contentBox.textContent = received;
                        });
                        if (payload.done) {
                            finishOk();
                            return true;
                        }
                        if (payload.success === false) {
                            showError(payload.message || '生成失败');
                            return true;
                        }
                    }
                    return false;
                }

                function handleSsePayload(p, onDelta) {
                    if (p.delta) {
                        onDelta(p.delta);
                    } else if (p.success === false) {
                        showError(p.message || '生成失败');
                    }
                }

                function pump() {
                    return reader.read().then(function(res) {
                        if (res.done) {
                            // 流结束：处理剩余 buffer
                            if (buffer.trim() !== '') {
                                processBuffer();
                            }
                            if (firstChunk) {
                                // 整个流读完都没收到 delta
                                showError('生成失败，未收到内容');
                            }
                            return;
                        }
                        buffer += decoder.decode(res.value, { stream: true });
                        if (processBuffer()) {
                            // 已经结束或出错，停止读取
                            return;
                        }
                        return pump();
                    });
                }

                return pump();
            }).catch(function(err) {
                showError(err && err.message ? err.message : '网络错误，请稍后重试');
            });
        });
    });
})();
