/**
 * 子代理管理页交互：AI/真人字段切换、复制提示词。
 */
(function () {
    'use strict';

    function toggleAiFields() {
        var kind = document.getElementById('agent-kind');
        if (!kind) return;
        var isAi = kind.value === 'ai';
        document.querySelectorAll('[data-ai-only]').forEach(function (node) {
            node.style.display = isAi ? '' : 'none';
            node.querySelectorAll('select, input').forEach(function (field) {
                field.disabled = !isAi;
            });
        });
    }

    function fallbackCopy(text) {
        var area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', 'readonly');
        area.style.position = 'fixed';
        area.style.top = '-1000px';
        document.body.appendChild(area);
        area.select();
        var ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (e) {
            ok = false;
        }
        document.body.removeChild(area);
        return ok;
    }

    function setCopyStatus(message, ok) {
        var status = document.getElementById('agent-copy-status');
        if (!status) return;
        status.textContent = message;
        status.style.color = ok ? 'var(--success, #15803d)' : 'var(--danger, #b91c1c)';
        window.setTimeout(function () {
            if (status.textContent === message) status.textContent = '';
        }, 4000);
    }

    document.addEventListener('DOMContentLoaded', function () {
        toggleAiFields();
        var kind = document.getElementById('agent-kind');
        if (kind) kind.addEventListener('change', toggleAiFields);

        var copyBtn = document.getElementById('agent-copy-prompt');
        var prompt = document.getElementById('agent-prompt-text');
        if (copyBtn && prompt) {
            copyBtn.addEventListener('click', function () {
                var text = prompt.value || '';
                if (!text) {
                    setCopyStatus('没有可复制的内容', false);
                    return;
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(text).then(function () {
                        setCopyStatus('已复制到剪贴板', true);
                    }).catch(function () {
                        setCopyStatus(fallbackCopy(text) ? '已复制到剪贴板' : '复制失败，请手动全选复制', false);
                    });
                } else {
                    setCopyStatus(fallbackCopy(text) ? '已复制到剪贴板' : '复制失败，请手动全选复制', false);
                }
            });
        }

        if (window.location.hash === '#agent-form') {
            var formCard = document.getElementById('agent-form');
            if (formCard) formCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });
})();
