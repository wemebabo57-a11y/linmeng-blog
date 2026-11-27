(function () {
  'use strict';
  var cfg = window.LIVE2D_CONFIG || null;
  if (!cfg || !cfg.modelJson) return;

  var isMobile = window.innerWidth <= 768;
  if (isMobile && !cfg.mobileShow) return;

  // 尺寸：后台基准（120-300 / 160-400）之上再乘整体显示比例，
  // 让看板娘更收敛、不抢正文；移动端更小一档。
  var baseW = Math.max(120, Math.min(300, parseInt(cfg.width, 10) || 160));
  var baseH = Math.max(160, Math.min(400, parseInt(cfg.height, 10) || 210));
  var uiScale = isMobile ? 0.72 : 0.85;
  var displayW = Math.round(baseW * uiScale);
  var displayH = Math.round(baseH * uiScale);
  var apiBase = (cfg.basePath || window.APP_BASE_PATH || '').replace(/\/$/, '');
  var chatUrl = apiBase + '/api/live2d-chat.php';

  function $(id) { return document.getElementById(id); }

  function getCsrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    var n = document.querySelector('meta[name="csrf-token-name"]');
    return { token: m ? m.getAttribute('content') : '', name: n ? n.getAttribute('content') : 'app_csrf_token' };
  }

  // ---------- SVG 图标（内联，避免额外请求） ----------
  var ICON = {
    chat: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg>',
    change: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>',
    close: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>',
    reopen: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>'
  };

  // ---------- DOM：顺序 tip -> chat -> stage(模型) -> toolbar(按钮)，按钮固定在模型正下方 ----------
  var wrap = document.createElement('div');
  wrap.className = 'live2d-wrap';
  wrap.id = 'live2d-wrap';
  wrap.style.width = displayW + 'px';
  wrap.style.setProperty('--live2d-w', displayW + 'px');
  wrap.style.setProperty('--live2d-h', displayH + 'px');
  wrap.innerHTML = ''
    + '<div class="live2d-tip" id="live2d-tip" role="status" aria-live="polite"></div>'
    + '<div class="live2d-chat" id="live2d-chat" hidden>'
    + '<div class="live2d-chat-head"><span>看板娘</span><button type="button" id="live2d-chat-hide" aria-label="收起聊天">×</button></div>'
    + '<div class="live2d-chat-log" id="live2d-chat-log"></div>'
    + '<form class="live2d-chat-form" id="live2d-chat-form">'
    + '<input id="live2d-chat-input" type="text" maxlength="500" placeholder="和看板娘聊聊吧…" autocomplete="off">'
    + '<button type="submit" id="live2d-chat-send">发送</button>'
    + '</form></div>'
    + '<div class="live2d-stage" id="live2d-stage"></div>'
    + '<div class="live2d-toolbar">'
    + '<button type="button" class="live2d-tool-btn" id="live2d-btn-retry" aria-label="重新加载" hidden>' + ICON.change + '</button>'
    + '<button type="button" class="live2d-tool-btn" id="live2d-btn-chat" aria-label="聊天">' + ICON.chat + '</button>'
    + '<button type="button" class="live2d-tool-btn" id="live2d-btn-change" aria-label="换装">' + ICON.change + '</button>'
    + '<button type="button" class="live2d-tool-btn" id="live2d-btn-close" aria-label="关闭">' + ICON.close + '</button>'
    + '</div>';
  document.body.appendChild(wrap);

  var reopen = document.createElement('button');
  reopen.className = 'live2d-reopen';
  reopen.id = 'live2d-reopen';
  reopen.type = 'button';
  reopen.innerHTML = ICON.reopen + '<span>召唤看板娘</span>';
  reopen.hidden = true;
  document.body.appendChild(reopen);

  var tip = $('live2d-tip');
  var chatBox = $('live2d-chat');
  var chatLog = $('live2d-chat-log');
  var chatForm = $('live2d-chat-form');
  var chatInput = $('live2d-chat-input');
  var sendBtn = $('live2d-chat-send');
  var history = [];
  var chatPending = false;
  var tipTimer = null;

  function showTip(text, ms) {
    if (!tip) return;
    tip.textContent = text;
    tip.classList.add('live2d-tip--visible');
    if (tipTimer) clearTimeout(tipTimer);
    tipTimer = setTimeout(function () { tip.classList.remove('live2d-tip--visible'); }, ms || 4000);
  }

  function addMsg(role, text) {
    var div = document.createElement('div');
    div.className = 'live2d-msg ' + (role === 'user' ? 'live2d-msg-user' : 'live2d-msg-bot');
    div.textContent = text;
    chatLog.appendChild(div);
    chatLog.scrollTop = chatLog.scrollHeight;
    return div;
  }

  // ---------- 渲染器：画布跑在隔离 iframe 里 ----------
  // 主站 CSP 不含 'unsafe-eval'，而 PIXI 渲染（Cubism 2/4 都要）必须能 new Function，
  // 所以画布放进 /live2d-frame.php 这个独立文档——只有它放宽了策略，主站策略不变。
  // 本页面只负责摆放 iframe、以及处理它 postMessage 回传的事件；
  // 聊天面板 / 工具按钮 / 提示气泡仍留在父页面，交互不受影响。
  var stage = $('live2d-stage');
  var frameEl = null;
  var frameState = 'idle';
  var frameTimer = null;
  var retryBtn = $('live2d-btn-retry');

  function frameFailed(reason) {
    clearTimeout(frameTimer);
    frameState = 'error';
    stage.setAttribute('aria-busy', 'false');
    if (frameEl) frameEl.style.opacity = '0';
    retryBtn.hidden = false;
    wrap.classList.add('live2d-load-error');
    console.warn('[live2d] ' + reason);
    showTip('看板娘暂时没有加载成功，点击重试按钮再试一次吧。', 12000);
  }

  function setWidgetVisible(v) {
    if (!stage) return;
    stage.style.visibility = v ? '' : 'hidden';
  }

  function frameSrc(url) {
    return apiBase + '/live2d-frame.php'
      + '?model=' + encodeURIComponent(url)
      + '&w=' + displayW + '&h=' + displayH;
  }

  function mountFrame(url) {
    if (!stage) return;
    clearTimeout(frameTimer);
    frameState = 'loading';
    retryBtn.hidden = true;
    wrap.classList.remove('live2d-load-error');
    if (frameEl) {
      stage.removeChild(frameEl);
      frameEl = null;
    }
    frameEl = document.createElement('iframe');
    frameEl.className = 'live2d-frame';
    frameEl.setAttribute('title', '看板娘');
    frameEl.setAttribute('scrolling', 'no');
    frameEl.setAttribute('frameborder', '0');
    frameEl.setAttribute('aria-hidden', 'true');
    // 在 about:blank 阶段就与画布文档保持一致，避免暗色父页面产生不透明白底。
    frameEl.style.colorScheme = 'light';
    frameEl.style.opacity = '0';
    stage.setAttribute('aria-busy', 'true');
    showTip('看板娘加载中…', 15000);
    var mountedFrame = frameEl;
    frameEl.addEventListener('load', function () {
      if (frameEl !== mountedFrame) return;
      if (frameState !== 'loading') return;
      try {
        // 验证页/错误页也会触发 load，但不会带看板娘配置或发 ready。
        if (!frameEl.contentWindow.LIVE2D_FRAME_CONFIG) {
          frameFailed('画布地址返回了验证页或错误页：' + frameEl.src);
        }
      } catch (error) {
        frameFailed('无法读取画布文档：' + error.message);
      }
    });
    frameEl.addEventListener('error', function () {
      if (frameEl === mountedFrame) frameFailed('画布文档请求失败');
    });
    frameEl.src = frameSrc(url);
    stage.appendChild(frameEl);
    frameTimer = setTimeout(function () { frameFailed('画布加载超时'); }, 45000);
  }

  // 只接受「同一个 iframe 发来的、同源的」消息
  window.addEventListener('message', function (ev) {
    if (ev.origin !== window.location.origin) return;
    if (!frameEl || ev.source !== frameEl.contentWindow) return;
    var d = ev.data;
    if (!d || d.source !== 'lm-live2d-frame') return;
    if (d.type === 'ready') {
      clearTimeout(frameTimer);
      frameState = 'ready';
      retryBtn.hidden = true;
      wrap.classList.remove('live2d-load-error');
      frameEl.style.opacity = '1';
      stage.setAttribute('aria-busy', 'false');
      if (cfg.greeting) showTip(cfg.greeting, 4500);
      else {
        if (tipTimer) clearTimeout(tipTimer);
        tip.classList.remove('live2d-tip--visible');
      }
    } else if (d.type === 'click') {
      showTip(randomPhrase(), 3000);
    } else if (d.type === 'error') {
      frameFailed('模型加载失败：' + currentModel().url + '；' + String(d.message || '').slice(0, 300));
    }
  });

  function currentModel() {
    var idx = 0;
    try { idx = parseInt(localStorage.getItem('live2d_model_idx') || '0', 10) || 0; } catch (e) {}
    if (cfg.models && cfg.models.length > 0) {
      idx = ((idx % cfg.models.length) + cfg.models.length) % cfg.models.length;
      return { url: cfg.models[idx].url, idx: idx };
    }
    return { url: cfg.modelJson, idx: 0 };
  }

  var funPhrases = ['抱抱~', '今天也要加油哦！', '要我介绍一下本站的文章吗？点聊天按钮问我吧~', '摸摸头~', '多喝热水，早点休息~'];

  function randomPhrase() {
    return funPhrases[Math.floor(Math.random() * funPhrases.length)];
  }

  // ---------- 开关 ----------
  function hideAll() {
    wrap.style.display = 'none';
    setWidgetVisible(false);
    reopen.hidden = false;
    try { localStorage.setItem('live2d_closed', '1'); } catch (e) {}
  }
  function showAll() {
    try { localStorage.removeItem('live2d_closed'); } catch (e) {}
    reopen.hidden = true;
    wrap.style.display = '';
    setWidgetVisible(true);
    if (!frameEl) mountFrame(currentModel().url);
  }

  var closed = false;
  try { closed = localStorage.getItem('live2d_closed') === '1'; } catch (e) {}
  if (closed) {
    wrap.style.display = 'none';
    reopen.hidden = false;
  } else {
    mountFrame(currentModel().url);
  }

  reopen.addEventListener('click', showAll);
  retryBtn.addEventListener('click', function () { mountFrame(currentModel().url); });
  $('live2d-btn-close').addEventListener('click', hideAll);
  $('live2d-btn-chat').addEventListener('click', function () {
    chatBox.hidden = !chatBox.hidden;
    if (!chatBox.hidden && chatLog.children.length === 0) {
      addMsg('bot', cfg.greeting || '你好呀，我是本站看板娘，有什么想问的吗？');
    }
  });
  $('live2d-chat-hide').addEventListener('click', function () { chatBox.hidden = true; });
  $('live2d-btn-change').addEventListener('click', function () {
    if (!cfg.models || cfg.models.length < 2) {
      showTip('只有一套衣服哦，去后台再添几套吧~', 3000);
      return;
    }
    var cur = currentModel();
    var next = (cur.idx + 1) % cfg.models.length;
    try { localStorage.setItem('live2d_model_idx', String(next)); } catch (e) {}
    showTip('换好衣服啦，马上回来~', 2000);
    setTimeout(function () { window.location.reload(); }, 600);
  });

  // ---------- 聊天 ----------
  chatForm.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (chatPending) return;
    var text = (chatInput.value || '').trim();
    if (!text) return;
    addMsg('user', text);
    chatInput.value = '';
    if (!cfg.aiEnabled) {
      var reply = cannedReply(text);
      addMsg('bot', reply);
      rememberTurn(text, reply);
      showTip(reply.slice(0, 40), 3500);
      return;
    }
    chatPending = true;
    sendBtn.disabled = true;
    chatForm.setAttribute('aria-busy', 'true');
    var botBubble = addMsg('bot', '思考中…');
    streamChat(text, botBubble).finally(function () {
      chatPending = false;
      sendBtn.disabled = false;
      chatForm.removeAttribute('aria-busy');
    });
  });

  function cannedReply(text) {
    if (/你好|您好|hi|hello/i.test(text)) return '你好呀~我是本站看板娘，欢迎来玩！';
    if (/文章|博客|推荐/.test(text)) return '去看看归档页和标签页吧，有不少干货文章哦~（后台开启 AI 后我可以按内容介绍）';
    if (/友链|朋友/.test(text)) return '友链页有很多有趣的博客，欢迎互换友链~';
    if (/谢谢|再见|拜拜/.test(text)) return '不客气~常来玩呀！';
    return '我记下啦~（后台开启 AI 并配置好 Key 后，我就能真正陪你聊天了）';
  }

  function cleanReplyStart(text) {
    return String(text || '').replace(/^[\s\uFEFF\u200B]+/, '');
  }

  function rememberTurn(text, reply) {
    history.push({ role: 'user', content: text.slice(0, 300) });
    history.push({ role: 'assistant', content: reply.slice(0, 300) });
    history = history.slice(-6);
  }

  async function streamChat(text, bubble) {
    var reader = null;
    try {
      var csrf = getCsrf();
      var canStream = typeof ReadableStream !== 'undefined' && typeof TextDecoder !== 'undefined';
      var body = 'message=' + encodeURIComponent(text)
        + '&history=' + encodeURIComponent(JSON.stringify(history))
        + '&' + encodeURIComponent(csrf.name) + '=' + encodeURIComponent(csrf.token)
        + '&stream=' + (canStream ? '1' : '0');
      var response = await fetch(chatUrl, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': canStream ? 'text/event-stream, application/json' : 'application/json'
        },
        body: body
      });
      var contentType = response.headers.get('Content-Type') || '';
      if (!response.ok || contentType.indexOf('text/event-stream') === -1) {
        var raw = await response.text();
        var payload = null;
        try { payload = JSON.parse(raw); } catch (_) {}
        if (response.ok && payload && payload.success && typeof payload.reply === 'string') {
          var reply = cleanReplyStart(payload.reply).trimEnd();
          if (!reply) throw new Error('暂时没有收到回复，请再试一次。');
          bubble.textContent = reply.slice(0, 800);
          rememberTurn(text, reply);
          return;
        }
        if (response.headers.get('cf-mitigated') === 'challenge' ||
            (response.status === 403 && /cf-chl-|challenge-platform|Just a moment|Attention Required.*Cloudflare/i.test(raw))) {
          console.warn('[live2d chat] Cloudflare challenge', response.status, response.headers.get('cf-ray') || '');
          throw new Error('网站安全验证拦截了请求（403），请稍后重试或联系站长。');
        }
        if (payload && payload.message) throw new Error(String(payload.message));
        throw new Error(response.status === 403 ? '服务器拒绝了请求（403），请稍后重试。' : '服务暂时不可用（HTTP ' + response.status + '），请稍后重试。');
      }
      if (!response.body || !response.body.getReader) throw new Error('浏览器暂时无法读取回复，请稍后重试。');
      reader = response.body.getReader();
      var decoder = new TextDecoder('utf-8');
      var buffer = '';
      var received = '';
      var finished = false;

      function handleEvent(rawEvent) {
        var data = rawEvent.split(/\r\n|\n|\r/).filter(function (line) {
          return line.indexOf('data:') === 0;
        }).map(function (line) { return line.slice(5).replace(/^ /, ''); }).join('\n');
        if (!data) return;
        var payload;
        try { payload = JSON.parse(data); } catch (_) { return; }
        if (payload.success === false) throw new Error(payload.message || '生成失败，请稍后重试。');
        if (typeof payload.delta === 'string') {
          received = cleanReplyStart(received + payload.delta);
          // 纯空白增量继续等待文字，不把它们渲染成几行空白气泡。
          if (received) {
            bubble.textContent = received.slice(0, 800);
            chatLog.scrollTop = chatLog.scrollHeight;
          }
        }
        if (payload.done) finished = true;
      }
      function processBuffer(final) {
        var separator;
        while (!finished && (separator = /\r?\n\r?\n|\r\r/.exec(buffer))) {
          var rawEvent = buffer.slice(0, separator.index);
          buffer = buffer.slice(separator.index + separator[0].length);
          handleEvent(rawEvent);
        }
        if (final && !finished && buffer.trim()) { handleEvent(buffer); buffer = ''; }
      }
      while (!finished) {
        var chunk = await reader.read();
        if (chunk.done) {
          buffer += decoder.decode();
          processBuffer(true);
          break;
        }
        buffer += decoder.decode(chunk.value, { stream: true });
        processBuffer(false);
      }
      var reply = received.trimEnd();
      if (!reply) throw new Error('暂时没有收到回复，请再试一次。');
      bubble.textContent = reply.slice(0, 800);
      // done 事件与正常 EOF 共用一次收尾，完整记住成功的一问一答。
      rememberTurn(text, reply);
    } catch (error) {
      bubble.textContent = error && error.name === 'TypeError'
        ? '网络开小差了，稍后再试吧。'
        : ((error && error.message) || '网络开小差了，稍后再试吧。');
    } finally {
      if (reader) {
        try { await reader.cancel(); } catch (_) {}
        try { reader.releaseLock(); } catch (_) {}
      }
    }
  }
})();
