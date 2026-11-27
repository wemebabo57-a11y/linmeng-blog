/**
 * Live2D 看板娘画布渲染（运行在 live2d-frame.php 的 iframe 文档内）
 * ============================================================================
 * 这里才允许 eval：PIXI 渲染需要 new Function，主站 CSP 不放行，
 * 所以把渲染隔离到独立文档（详见 live2d-frame.php 顶部说明）。
 *
 * 同时支持两代模型：
 *   Cubism 2  *.model.json   顶层 model / textures / motions
 *   Cubism 4  *.model3.json  Version + FileReferences{Moc, Textures, ...}
 *
 * 加载顺序不能反：pixi-live2d-display 的插件构建【在加载时】就检查运行时，
 * 缺了直接抛 "Could not find Cubism N runtime"；而且不能用 dist/index.min.js
 * （它同时要求两代运行时，只装一个必崩），要按代次取对应构建。
 *
 * 与父页面用 postMessage 通信：
 *   本文件 → 父：{source:'lm-live2d-frame', type:'ready'|'error'|'click', message?}
 */
(function () {
  'use strict';

  var cfg = window.LIVE2D_FRAME_CONFIG || null;

  function post(type, extra) {
    var msg = { source: 'lm-live2d-frame', type: type };
    if (extra) {
      for (var k in extra) {
        if (Object.prototype.hasOwnProperty.call(extra, k)) msg[k] = extra[k];
      }
    }
    try {
      if (window.parent && window.parent !== window) {
        window.parent.postMessage(msg, window.location.origin);
      }
    } catch (e) { /* 忽略 */ }
  }

  if (!cfg || !cfg.model) {
    post('error', { message: '模型地址无效' });
    return;
  }

  var W = cfg.width || 136;
  var H = cfg.height || 178;

  var CORE_URL = {
    2: 'https://cdn.jsdelivr.net/gh/dylanNew/live2d/webgl/Live2D/lib/live2d.min.js',
    4: 'https://cdn.jsdelivr.net/npm/live2dcubismcore@1.0.0/live2dcubismcore.min.js'
  };
  var BUILD_URL = {
    2: 'https://cdn.jsdelivr.net/npm/pixi-live2d-display@0.4.0/dist/cubism2.min.js',
    4: 'https://cdn.jsdelivr.net/npm/pixi-live2d-display@0.4.0/dist/cubism4.min.js'
  };

  // SRI 哈希（与 pin 死的版本号一一对应）：CDN 侧被投毒时浏览器直接拒绝执行。
  // 注意：jsdelivr 升级版本后必须同步更新这里的哈希，否则脚本会被浏览器拦截。
  var SRI_MAP = {
    'https://cdn.jsdelivr.net/gh/dylanNew/live2d/webgl/Live2D/lib/live2d.min.js':
      'sha384-LWrKEMeBVbWko3WFDXTIBDN5SpFKepeYUI2JE6It+qbq+F+2NvN2QDO2J8H+8Y+O',
    'https://cdn.jsdelivr.net/npm/live2dcubismcore@1.0.0/live2dcubismcore.min.js':
      'sha384-22AEPPF5gktH7wGMhLIh4Z/bDqlqwudB8VbfBHupXa2RVfspuFnxXP0+CRT1qr8y',
    'https://cdn.jsdelivr.net/npm/pixi-live2d-display@0.4.0/dist/cubism2.min.js':
      'sha384-410ROfU/36nOSxh+9HKnuS7NRhqQbOIkVaSutIA+NOfjyqSXLVQ8BvTWbmHcY7Gf',
    'https://cdn.jsdelivr.net/npm/pixi-live2d-display@0.4.0/dist/cubism4.min.js':
      'sha384-x73Ez+8Lf2UpkuWDPMvQ/T8scXzifx3geDffp4EdBI2/r/z+NlTxlHA5xySHOP7n'
  };
  var scriptPromises = {};
  function loadScript(src) {
    if (scriptPromises[src]) return scriptPromises[src];
    scriptPromises[src] = new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.crossOrigin = 'anonymous';
      if (SRI_MAP[src]) s.integrity = SRI_MAP[src];
      s.referrerPolicy = 'no-referrer';
      s.onload = function () { resolve(); };
      s.onerror = function () { reject(new Error('运行时加载失败')); };
      document.head.appendChild(s);
    });
    return scriptPromises[src];
  }

  // 先取一次描述文件：既能判断代次，也能提前发现 404 / CORS / Cloudflare 验证页等问题，
  // 避免最后只报一句含糊的"加载失败"（排查成本极高）。
  // 顺带把 JSON 里引用的相对路径资源列出来——描述文件只是索引，
  // moc3/贴图/动作缺失时同样渲染不出来，这点最容易踩坑。
  function collectAssets(json) {
    var out = [];
    var push = function (v) {
      if (typeof v === 'string' && v.trim() !== '' && out.indexOf(v.trim()) === -1) out.push(v.trim());
    };
    var fr = json && json.FileReferences;
    if (fr && typeof fr === 'object') {
      ['Moc', 'Physics', 'Pose', 'DisplayInfo', 'UserData'].forEach(function (k) { push(fr[k]); });
      ['Textures', 'Expressions'].forEach(function (k) {
        (fr[k] || []).forEach(function (it) { push(it && it.File ? it.File : it); });
      });
      var mo = fr.Motions || {};
      Object.keys(mo).forEach(function (g) {
        (mo[g] || []).forEach(function (m) { if (m) push(m.File); });
      });
    } else if (json && typeof json === 'object') {
      ['model', 'physics', 'pose'].forEach(function (k) { push(json[k]); });
      ['textures', 'expressions'].forEach(function (k) {
        (json[k] || []).forEach(function (it) { push(it && it.file ? it.file : it); });
      });
      var mo2 = json.motions || {};
      Object.keys(mo2).forEach(function (g) {
        (mo2[g] || []).forEach(function (m) { if (m) push(m.file); });
      });
    }
    // 只关心相对路径；绝对地址由使用者自己保证
    return out.filter(function (p) { return !/^(?:[a-z]+:)?\/\//i.test(p) && p.charAt(0) !== '/'; });
  }

  function probeModel(url) {
    var byName = /\.model3\.json(\?|#|$)/i.test(url) ? 4 : (/\.model\.json(\?|#|$)/i.test(url) ? 2 : 0);
    return fetch(url, { credentials: 'omit' })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.text();
      })
      .then(function (text) {
        var json = null;
        try {
          json = JSON.parse(text);
        } catch (e) {
          throw new Error('返回的不是 JSON（可能是被验证页/错误页拦截）');
        }
        var gen = 0;
        if (json && (json.FileReferences || (typeof json.Version === 'number' && json.Version >= 3))) gen = 4;
        else if (json && (json.model || json.textures)) gen = 2;
        return { generation: gen || byName || 4, assets: collectAssets(json) };
      })
      .catch(function (err) {
        // 跨域读不到、404、被 Cloudflare 拦下都会走到这里
        return { error: (err && err.message) || '请求失败' };
      });
  }

  function waitForPixi() {
    return new Promise(function (resolve, reject) {
      var tries = 0;
      (function tick() {
        if (typeof PIXI !== 'undefined' && PIXI.Application) return resolve();
        if (++tries > 40) return reject(new Error('渲染器加载超时'));
        setTimeout(tick, 150);
      })();
    });
  }

  // 等比缩放到画布内并底部居中（anchor 0.5,1 → pivot 落在模型底边中点）
  function fitModel(m) {
    var im = m.internalModel || {};
    var w = im.width || m.width || 1;
    var h = im.height || m.height || 1;
    var s = Math.min(W / w, H / h);
    m.anchor.set(0.5, 1);
    m.scale.set(s);
    m.position.set(W / 2, H);
  }

  var app = null;
  var generation = 0;
  var modelAssets = [];

  waitForPixi()
    .then(function () { return probeModel(cfg.model); })
    .then(function (probe) {
      if (probe.error) {
        throw new Error('模型描述文件取不到（' + probe.error + '）。'
          + '请确认该地址能公开访问、允许跨域（CORS），且没有被 Cloudflare 之类的验证页拦截');
      }
      generation = probe.generation;
      modelAssets = probe.assets || [];
      return loadScript(CORE_URL[generation] || CORE_URL[4])
        .then(function () { return loadScript(BUILD_URL[generation] || BUILD_URL[4]); });
    })
    .then(function () {
      if (!PIXI.live2d || !PIXI.live2d.Live2DModel) throw new Error('插件未就绪');
      app = new PIXI.Application({
        width: W,
        height: H,
        backgroundAlpha: 0,
        antialias: true,
        autoDensity: true,
        resolution: Math.min(window.devicePixelRatio || 1, 2)
      });
      document.body.appendChild(app.view);
      // 不指定 idleMotionGroup：让库按代次用各自默认值（Cubism2 是 idle，Cubism4 是 Idle）
      return PIXI.live2d.Live2DModel.from(cfg.model, { autoInteract: true, autoUpdate: true });
    })
    .then(function (m) {
      app.stage.addChild(m);
      fitModel(m);
      // 首帧真正画好后再通知父页面显示 iframe，避免把空画布当作加载完成。
      app.renderer.render(app.stage);
      app.view.addEventListener('click', function () { post('click'); });
      post('ready', { generation: generation });
    })
    .catch(function (err) {
      var msg = (err && err.message) || '加载失败';
      if (modelAssets.length) {
        msg += '；该模型还引用了 ' + modelAssets.length + ' 个同级资源（如 '
          + modelAssets.slice(0, 3).join('、') + ' 等），'
          + '它们必须与描述文件放在同一目录下，缺任何一个都渲染不出来';
      }
      post('error', { message: msg, generation: generation });
    });
})();
