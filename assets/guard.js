/*!
 * CommentGuard 前端脚本
 *
 * 访客点“发表评论”时先完成人机验证，拿到凭证后再放行表单提交。
 * 不依赖任何库；到提交那一刻才处理表单，所以 PJAX 翻页后依然有效。
 */
(function (global) {
  'use strict';

  var configNode = document.getElementById('cg-config');
  if (!configNode || global.__commentGuard) {
    return;
  }
  var cfg = null;
  try {
    cfg = JSON.parse(configNode.textContent || configNode.innerHTML || 'null');
  } catch (e) {
    cfg = null;
  }
  if (!cfg || !cfg.on) {
    return;
  }
  global.__commentGuard = { version: cfg.v || '' };

  var TEXT = cfg.text || {};
  var URLS = cfg.url || {};
  var ALIYUN_SRC = 'https://o.alicdn.com/captcha-frontend/aliyunCaptcha/AliyunCaptcha.js';
  var TENCENT_SRC = 'https://turing.captcha.qcloud.com/TJCaptcha.js';
  var TURNSTILE_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
  var TOKEN_FIELD = 'cg_token';
  var PASS_FLAG = '__cgPassUntil';
  var loadedAt = Date.now();
  var busyForm = null;

  // ---------- 小工具 ----------

  function make(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) {
      node.className = cls;
    }
    if (text != null) {
      node.textContent = text;
    }
    return node;
  }

  function setHidden(form, name, value) {
    var node = form.elements ? form.elements[name] : null;
    if (!node || node.tagName !== 'INPUT' || node.type !== 'hidden') {
      node = document.createElement('input');
      node.type = 'hidden';
      node.name = name;
      form.appendChild(node);    // 放在表单最后，不打乱主题对字段顺序的假设
    }
    node.value = value;
  }

  function formAction(form) {
    var raw = form.getAttribute('action');
    if (!raw) {
      return global.location.href.split('#')[0];
    }
    var probe = document.createElement('a');
    probe.href = raw;
    return probe.href;
  }

  function isCommentForm(node) {
    if (!node || node.tagName !== 'FORM') {
      return false;
    }
    if (node.id === 'comment_form' || node.id === 'comment-form' || node.hasAttribute('data-commentguard')) {
      return true;
    }
    var action = (node.getAttribute('action') || '').split('?')[0].split('#')[0];
    return /\/comment\/?$/.test(action) || /(^|\/)action\/comment$/.test(action);
  }

  /** 评论正文还是空的：交给主题自己的校验去提示，不急着做验证 */
  function looksEmpty(form) {
    var areas = form.getElementsByTagName('textarea');
    if (areas.length === 0) {
      return false;
    }
    for (var i = 0; i < areas.length; i++) {
      if (areas[i].value.replace(/\s/g, '') !== '') {
        return false;
      }
    }
    return true;
  }

  function request(target, data, done) {
    var pairs = [];
    for (var key in data) {
      if (Object.prototype.hasOwnProperty.call(data, key)) {
        pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(data[key]));
      }
    }
    var finished = false;
    function end(err, json) {
      if (finished) {
        return;
      }
      finished = true;
      done(err, json);
    }
    var xhr = new XMLHttpRequest();
    try {
      xhr.open('POST', target, true);
    } catch (e) {
      end('net');
      return;
    }
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.timeout = 15000;
    xhr.ontimeout = function () { end('net'); };
    xhr.onerror = function () { end('net'); };
    xhr.onload = function () {
      var json = null;
      try {
        json = JSON.parse(xhr.responseText);
      } catch (e) {
        json = null;
      }
      end(json ? null : 'server', json);
    };
    xhr.send(pairs.join('&'));
  }

  function withDo(name) {
    return String(URLS.prepare || '').replace(/do=prepare/, 'do=' + name);
  }

  // ---------- 外部脚本 ----------

  var scripts = {};

  /** 丢掉某个脚本的加载状态，下次用到时会重新加载（脚本加载失败或内容不对时用） */
  function resetScript(src) {
    var st = scripts[src];
    if (st && st.node && st.node.parentNode) {
      st.node.parentNode.removeChild(st.node);
    }
    delete scripts[src];
  }

  function loadScript(src, done) {
    var st = scripts[src];
    if (st && st.state === 'ok') {
      done(true);
      return;
    }
    if (!st) {
      st = scripts[src] = { state: 'loading', queue: [], node: null, timer: null };
      var settled = false;
      var settle = function (ok) {
        if (settled) {
          return;
        }
        settled = true;
        if (st.timer) {
          global.clearTimeout(st.timer);
          st.timer = null;
        }
        st.state = ok ? 'ok' : 'failed';
        if (!ok) {
          // 加载失败：清掉失败状态，访客点“重试”时能重新加载
          if (st.node && st.node.parentNode) {
            st.node.parentNode.removeChild(st.node);
          }
          st.node = null;
          if (scripts[src] === st) {
            delete scripts[src];
          }
        }
        var queue = st.queue;
        st.queue = [];
        for (var i = 0; i < queue.length; i++) {
          queue[i](ok);
        }
      };
      var node = document.createElement('script');
      node.src = src;
      node.async = true;
      node.onload = function () { settle(true); };
      node.onerror = function () { settle(false); };
      st.node = node;
      st.timer = global.setTimeout(function () { settle(false); }, 15000);
      (document.head || document.getElementsByTagName('head')[0] || document.documentElement).appendChild(node);
    }
    st.queue.push(done);
  }

  // ---------- 面板 ----------

  var root = null;
  var currentView = null;
  function getRoot() {
    if (!root || !root.parentNode) {
      root = make('div', 'cg-root');
      root.id = 'cg-root';
      (document.body || document.documentElement).appendChild(root);
    }
    return root;
  }

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  /** kind 为 toast 时是底部的不挡操作的提示条；为 dialog 时是居中的对话框 */
  function View(kind, title) {
    var self = this;
    this.kind = kind;
    this.onClose = null;
    currentView = this;
    var host = getRoot();
    clear(host);
    this.mask = make('div', kind === 'toast' ? 'cg-mask cg-mask-toast' : 'cg-mask');
    var box = make('div', kind === 'toast' ? 'cg-box cg-box-toast' : 'cg-box');
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', kind === 'toast' ? 'false' : 'true');
    var head = make('div', 'cg-head');
    head.appendChild(make('span', 'cg-title', title || ''));
    if (kind !== 'toast') {
      var close = make('button', 'cg-close', '×');
      close.type = 'button';
      close.setAttribute('aria-label', TEXT.cancel || '取消');
      close.onclick = function () {
        if (self.onClose) {
          self.onClose();
        }
      };
      head.appendChild(close);
    }
    this.body = make('div', 'cg-body');
    this.foot = make('div', 'cg-foot');
    box.appendChild(head);
    box.appendChild(this.body);
    box.appendChild(this.foot);
    this.mask.appendChild(box);
    if (kind !== 'toast') {
      this.mask.onclick = function (e) {
        if (e.target === self.mask && self.onClose) {
          self.onClose();
        }
      };
    }
    host.appendChild(this.mask);
  }
  View.prototype.close = function () {
    if (this.mask && this.mask.parentNode) {
      this.mask.parentNode.removeChild(this.mask);
    }
    this.mask = null;
    if (currentView === this) {
      currentView = null;
    }
  };

  function button(view, text, primary, onClick) {
    var node = make('button', primary ? 'cg-btn cg-btn-primary' : 'cg-btn', text);
    node.type = 'button';
    node.onclick = onClick;
    view.foot.appendChild(node);
    return node;
  }

  // ---------- 一次提交 ----------

  function Job(form, submitter) {
    this.form = form;
    this.submitter = submitter;
    this.done = false;
    this.view = null;
    this.widget = null;
  }

  function finish(job) {
    job.done = true;
    if (job.view) {
      job.view.close();
      job.view = null;
    }
    // 腾讯云的验证窗口还开着（访客点了状态条上的取消或“改用备用验证”）时一并关掉
    if (tc.job === job) {
      destroyTencent();
    }
    if (job.widget !== null && global.turnstile) {
      try {
        global.turnstile.remove(job.widget);
      } catch (e) {
        // 忽略
      }
      job.widget = null;
    }
    if (busyForm === job.form) {
      busyForm = null;
    }
  }

  function cancel(job) {
    finish(job);
  }

  function resubmit(form, submitter) {
    var usable = submitter && submitter.form === form && submitter.type === 'submit';
    if (form.requestSubmit && form.checkValidity()) {
      try {
        form.requestSubmit(usable ? submitter : undefined);
        return;
      } catch (e) {
        // 退回到手动派发事件
      }
    }
    var event;
    try {
      event = new Event('submit', { bubbles: true, cancelable: true });
    } catch (e) {
      event = document.createEvent('Event');
      event.initEvent('submit', true, true);
    }
    form.dispatchEvent(event);
  }

  function pass(job, token) {
    var form = job.form;
    if (token) {
      setHidden(form, TOKEN_FIELD, token);
    }
    finish(job);
    form[PASS_FLAG] = Date.now() + 5000;
    global.setTimeout(function () {
      resubmit(form, job.submitter);
    }, 0);
  }

  function textFor(code) {
    if (code === 'config_error' || code === 'unsupported') {
      return TEXT.configFail;
    }
    if (code === 'ratelimit' || code === 'locked') {
      return TEXT[code];
    }
    return TEXT.serverFail;
  }

  function showError(job, message, allowRetry) {
    finish(job);
    var retry = new Job(job.form, job.submitter);
    retry.usedFallback = job.usedFallback;
    retry.canBypass = !!job.canBypass;
    var view = new View('dialog', TEXT.title);
    retry.view = view;
    view.onClose = function () { cancel(retry); };
    view.body.appendChild(make('div', 'cg-error', message));
    if (allowRetry) {
      button(view, TEXT.retry || '重试', true, function () {
        cancel(retry);
        start(retry.form, retry.submitter, retry.usedFallback, '');
      });
    }
    if (cfg.fallback && !retry.usedFallback) {
      // 已经在用备用方式时不再显示这个按钮
      button(view, TEXT.useFallback, false, function () {
        cancel(retry);
        start(retry.form, retry.submitter, true, '');
      });
    }
    if (retry.canBypass) {
      // 取不到题（服务端 404、插件已停用、网络异常）时给一个出口：
      // 直接提交，由服务端自己判断。插件正常工作时没带凭证照样会被拒。
      button(view, TEXT.submitAnyway, false, function () {
        pass(retry, '');
      });
    }
    button(view, TEXT.cancel, !allowRetry, function () { cancel(retry); });
  }

  /**
   * 第三方组件不可用时：有备用方式就自动换过去。
   * 已经在用备用方式时不能再切——否则服务端其实没有备用方式时，会在同一个组件上来回打转。
   */
  function sdkFailed(job) {
    if (job.done) {
      return;
    }
    var form = job.form;
    var submitter = job.submitter;
    var usedFallback = job.usedFallback;
    cancel(job);
    if (cfg.fallback && !usedFallback) {
      start(form, submitter, true, TEXT.fallbackNotice);
      return;
    }
    var next = new Job(form, submitter);
    next.usedFallback = usedFallback;
    showError(next, TEXT.sdkFail, true);
  }

  // 同一张表单最近 15 秒内的取题次数：万一哪里还在来回切换，到了次数就停下来提示，
  // 绝不能让页面一直转圈、访客什么都点不了。
  var startLog = [];

  function tooManyStarts(form) {
    var now = Date.now();
    var recent = [];
    var i;
    for (i = 0; i < startLog.length; i++) {
      if (now - startLog[i].at < 15000) {
        recent.push(startLog[i]);
      }
    }
    startLog = recent;
    var count = 0;
    for (i = 0; i < recent.length; i++) {
      if (recent[i].form === form) {
        count++;
      }
    }
    return count >= 5;
  }

  function start(form, submitter, useFallback, notice) {
    if (busyForm === form) {
      return;
    }
    if (tooManyStarts(form)) {
      showError(new Job(form, submitter), TEXT.serverFail, false);
      return;
    }
    startLog.push({ form: form, at: Date.now() });
    var job = new Job(form, submitter);
    job.usedFallback = !!useFallback;
    job.notice = notice || '';
    busyForm = form;
    setHidden(form, 'cg_t', String(loadedAt));
    setHidden(form, TOKEN_FIELD, '');
    if (cfg.honeypot) {
      armForms();
    }

    var view = new View('toast', TEXT.title);
    job.view = view;
    view.body.appendChild(make('div', 'cg-spin'));
    var status = make('span', 'cg-status', TEXT.powRunning);
    status.setAttribute('aria-live', 'polite');
    view.body.appendChild(status);

    var data = { action: formAction(form) };
    if (useFallback) {
      data.prefer = 'fallback';
    }
    request(withDo('prepare'), data, function (err, json) {
      if (job.done) {
        return;
      }
      if (err) {
        job.canBypass = true;    // 取不到题：允许访客选择直接提交
        showError(job, TEXT.netFail, true);
        return;
      }
      if (json.skip) {
        pass(job, '');
        return;
      }
      // 页面可能是改设置之前缓存的：有没有备用方式，以服务端当前的设置为准
      if (typeof json.fallback !== 'undefined') {
        cfg.fallback = json.fallback || '';
      }
      if (useFallback && !cfg.fallback) {
        // 本来想改用备用方式，但服务端已经没有备用方式了：直接提示，不再重复取题
        showError(job, TEXT.sdkFail, true);
        return;
      }
      if (!json.ok) {
        // 主验证方式在服务端不可用（例如密钥没填、接口返回错误）时，有备用方式就直接换过去
        if (cfg.fallback && !useFallback && (json.code === 'config_error' || json.code === 'server_error')) {
          var form = job.form;
          var submitter = job.submitter;
          cancel(job);
          start(form, submitter, true, TEXT.fallbackNotice);
          return;
        }
        showError(job, json.message || textFor(json.code), true);
        return;
      }
      run(job, json, status);
    });
  }

  /** 第三方验证时的状态条：可以取消，也可以改用备用方式 */
  function thirdPartyView(job) {
    var view = new View('toast', TEXT.title);
    job.view = view;
    if (job.notice) {
      view.body.appendChild(make('div', 'cg-notice', job.notice));
      job.notice = '';
    }
    var row = make('div', 'cg-row');
    var status = make('span', 'cg-status', TEXT.loading);
    status.setAttribute('aria-live', 'polite');
    row.appendChild(status);
    var stop = make('button', 'cg-btn cg-btn-sm', TEXT.cancel);
    stop.type = 'button';
    stop.onclick = function () { cancel(job); };
    row.appendChild(stop);
    view.body.appendChild(row);
    if (cfg.fallback && !job.usedFallback) {
      var alt = make('button', 'cg-link', TEXT.useFallback);
      alt.type = 'button';
      alt.onclick = function () {
        cancel(job);
        start(job.form, job.submitter, true, '');
      };
      view.foot.appendChild(alt);
    }
    return status;
  }

  function run(job, plan, status) {
    var provider = plan.provider;
    if (job.usedFallback && provider !== 'pow' && provider !== 'math') {
      // 要的是备用方式，服务端却还是给了第三方组件：说明现在没有可用的备用方式，别再切了
      showError(job, TEXT.sdkFail, true);
      return;
    }
    if (provider === 'pow') {
      runPow(job, plan.challenge, status);
    } else if (provider === 'math') {
      runMath(job, plan.challenge);
    } else if (provider === 'aliyun') {
      runAliyun(job, thirdPartyView(job));
    } else if (provider === 'tencent') {
      runTencent(job, thirdPartyView(job));
    } else if (provider === 'turnstile') {
      runTurnstile(job);
    } else {
      showError(job, TEXT.serverFail, true);
    }
  }

  // ---------- 自建：工作量证明 ----------

  var K = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
  ];
  var IV = [
    0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19
  ];
  var DIGIT = [48, 49, 50, 51, 52, 53, 54, 55, 56, 57, 97, 98, 99, 100, 101, 102];    // '0'..'9','a'..'f'

  /** 对一个已填好 w[0..15] 的块做一次压缩，结果累加进 state */
  function compress(state, w) {
    var i, x, y, t1, t2;
    for (i = 16; i < 64; i++) {
      x = w[i - 15];
      y = w[i - 2];
      w[i] = (w[i - 16] + (((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3))
        + w[i - 7] + (((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10))) | 0;
    }
    var a = state[0], b = state[1], c = state[2], d = state[3];
    var e = state[4], f = state[5], g = state[6], h = state[7];
    for (i = 0; i < 64; i++) {
      t1 = (h + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7)))
        + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0;
      t2 = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10)))
        + ((a & b) ^ (a & c) ^ (b & c))) | 0;
      h = g;
      g = f;
      f = e;
      e = (d + t1) | 0;
      d = c;
      c = b;
      b = a;
      a = (t1 + t2) | 0;
    }
    state[0] = (state[0] + a) | 0;
    state[1] = (state[1] + b) | 0;
    state[2] = (state[2] + c) | 0;
    state[3] = (state[3] + d) | 0;
    state[4] = (state[4] + e) | 0;
    state[5] = (state[5] + f) | 0;
    state[6] = (state[6] + g) | 0;
    state[7] = (state[7] + h) | 0;
  }

  /**
   * 找一个计数器 k，使 SHA-256(题目固定部分 + k 的 8 位十六进制) 开头有 zeros 个 0。
   * 固定部分恰好 64 字节，所以先把它算成一个中间状态，之后每试一个 k 只需一次压缩。
   * 分片执行，不卡住页面。
   */
  function solvePow(challenge, onDone, cancelled) {
    var fixed = String(challenge.n) + '|' + String(challenge.e) + '|' + String(challenge.s) + '|';
    var zeros = parseInt(challenge.b, 10) | 0;
    if (fixed.length > 64 || zeros < 1 || zeros > 8) {
      onDone(new Error('bad challenge'));
      return;
    }
    while (fixed.length < 64) {
      fixed += '.';
    }
    var i;
    var first = new Int32Array(64);    // 压缩要用满 64 个字（16 个原始字 + 48 个扩展字）
    for (i = 0; i < 16; i++) {
      first[i] = ((fixed.charCodeAt(i * 4) & 0x7f) << 24) | ((fixed.charCodeAt(i * 4 + 1) & 0x7f) << 16)
        | ((fixed.charCodeAt(i * 4 + 2) & 0x7f) << 8) | (fixed.charCodeAt(i * 4 + 3) & 0x7f);
    }
    var mid = new Int32Array(IV);
    compress(mid, first);

    var w = new Int32Array(64);
    w[2] = 0x80000000;
    w[15] = 576;    // 72 字节 × 8
    var shift = 32 - 4 * zeros;
    var k = (Math.random() * 0x100000000) >>> 0;
    var tries = 0;
    var limit = 1 << 26;
    var deadline = Date.now() + 30000;

    function chunk() {
      if (cancelled && cancelled()) {
        return;
      }
      var hit = -1;
      var round = 0;
      var a, b, c, d, e, f, g, h, v, t1, t2;
      do {
        k = (k + 1) >>> 0;
        tries++;
        v = k >>> 16;
        w[0] = (DIGIT[v >>> 12] << 24) | (DIGIT[(v >>> 8) & 15] << 16) | (DIGIT[(v >>> 4) & 15] << 8) | DIGIT[v & 15];
        v = k & 0xffff;
        w[1] = (DIGIT[v >>> 12] << 24) | (DIGIT[(v >>> 8) & 15] << 16) | (DIGIT[(v >>> 4) & 15] << 8) | DIGIT[v & 15];
        for (i = 16; i < 64; i++) {
          v = w[i - 15];
          h = w[i - 2];
          w[i] = (w[i - 16] + (((v >>> 7) | (v << 25)) ^ ((v >>> 18) | (v << 14)) ^ (v >>> 3))
            + w[i - 7] + (((h >>> 17) | (h << 15)) ^ ((h >>> 19) | (h << 13)) ^ (h >>> 10))) | 0;
        }
        a = mid[0];
        b = mid[1];
        c = mid[2];
        d = mid[3];
        e = mid[4];
        f = mid[5];
        g = mid[6];
        h = mid[7];
        for (i = 0; i < 64; i++) {
          t1 = (h + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7)))
            + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0;
          t2 = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10)))
            + ((a & b) ^ (a & c) ^ (b & c))) | 0;
          h = g;
          g = f;
          f = e;
          e = (d + t1) | 0;
          d = c;
          c = b;
          b = a;
          a = (t1 + t2) | 0;
        }
        if (((mid[0] + a) | 0) >>> shift === 0) {
          hit = k;
        }
        round++;
      } while (hit < 0 && round < 4096 && tries < limit);
      if (hit >= 0) {
        onDone(null, hit);
      } else if (tries >= limit || Date.now() > deadline) {
        onDone(new Error('timeout'));
      } else {
        global.setTimeout(chunk, 0);
      }
    }
    global.setTimeout(chunk, 0);
  }

  function b64url(text) {
    return global.btoa(text).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function runPow(job, challenge, status) {
    if (!challenge) {
      showError(job, TEXT.serverFail, true);
      return;
    }
    if (job.view) {
      var stop = button(job.view, TEXT.cancel, false, function () { cancel(job); });
      stop.className = 'cg-btn cg-btn-sm';
    }
    var slow = global.setTimeout(function () {
      if (!job.done && status) {
        status.textContent = TEXT.powSlow;
      }
    }, 1500);
    solvePow(challenge, function (err, counter) {
      global.clearTimeout(slow);
      if (job.done) {
        return;
      }
      if (err) {
        // 运气不好、设备太慢算不出来：还有备用方式就换过去，否则明确提示是验证超时
        if (cfg.fallback && !job.usedFallback) {
          sdkFailed(job);
        } else {
          showError(job, TEXT.powTimeout || TEXT.serverFail, true);
        }
        return;
      }
      var token = b64url(JSON.stringify({
        n: challenge.n, e: challenge.e, b: challenge.b, s: challenge.s, k: counter
      }));
      pass(job, 'pow:' + token);
    }, function () { return job.done; });
  }

  // ---------- 自建：算术图片 ----------

  function fetchChallenge(job, useFallback, done) {
    request(withDo('prepare'), { action: formAction(job.form), prefer: useFallback ? 'fallback' : '' }, function (err, json) {
      if (job.done) {
        return;
      }
      if (err || !json || !json.ok || !json.challenge) {
        var message = (json && json.message) || (err ? TEXT.netFail : TEXT.serverFail);
        showError(job, message, true);
        return;
      }
      done(json.challenge);
    });
  }

  function runMath(job, challenge) {
    var view = new View('dialog', TEXT.title);
    job.view = view;
    view.onClose = function () { cancel(job); };
    if (job.notice) {
      view.body.appendChild(make('div', 'cg-notice', job.notice));
      job.notice = '';
    }
    view.body.appendChild(make('div', 'cg-tip', TEXT.mathTip));

    var img = make('img', 'cg-img');
    img.alt = TEXT.mathTip;
    img.title = TEXT.mathRefresh;
    var input = make('input', 'cg-input');
    input.type = 'text';
    input.inputMode = 'numeric';
    input.autocomplete = 'off';
    input.maxLength = 4;
    input.placeholder = '＝ ?';
    var msg = make('div', 'cg-msg');
    view.body.appendChild(img);
    view.body.appendChild(input);
    view.body.appendChild(msg);
    var current = { id: '', busy: false };

    function draw(item) {
      current.id = item.id;
      img.src = item.image + '&_=' + Date.now();
      input.value = '';
      input.focus();
    }
    function refresh() {
      if (current.busy) {
        return;
      }
      clear(msg);
      // 算术图片本身是备用方式时，换题也要继续要备用方式
      fetchChallenge(job, !!job.usedFallback, function (item) {
        draw(item);
      });
    }
    img.onclick = refresh;
    input.onkeydown = function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        submit();
      }
    };
    button(view, TEXT.mathRefresh, false, refresh);
    if (cfg.fallback === 'pow') {
      button(view, TEXT.mathSwitch, false, function () {
        cancel(job);
        start(job.form, job.submitter, true, '');
      });
    }
    button(view, TEXT.mathSubmit, true, submit);
    button(view, TEXT.cancel, false, function () { cancel(job); });

    function submit() {
      if (current.busy || job.done) {
        return;
      }
      var answer = input.value.replace(/\s/g, '');
      if (answer === '') {
        input.focus();
        return;
      }
      current.busy = true;
      clear(msg);
      request(withDo('answer'), { id: current.id, answer: answer }, function (err, json) {
        current.busy = false;
        if (job.done) {
          return;
        }
        if (err || !json) {
          msg.className = 'cg-msg cg-msg-error';
          msg.textContent = TEXT.netFail;
          return;
        }
        if (json.ok && json.token) {
          pass(job, json.token);
          return;
        }
        if (json.code === 'wrong' && json.retry) {
          msg.className = 'cg-msg cg-msg-error';
          msg.textContent = TEXT.mathWrong.replace('%d', json.triesLeft);
          input.value = '';
          input.focus();
          return;
        }
        // 这道题不能再用（答错太多次或过期）：换一道
        msg.className = 'cg-msg cg-msg-error';
        msg.textContent = TEXT.mathExpired;
        fetchChallenge(job, !!job.usedFallback, function (item) {
          draw(item);
        });
      });
    }

    draw(challenge);
  }

  // ---------- 阿里云验证码 ----------

  var ali = { state: 'none', instance: null, job: null, readyAt: 0 };

  function initAliyun() {
    if (ali.state === 'loading' || ali.state === 'ready') {
      return;
    }
    if (ali.state === 'failed' && ali.instance) {
      // 上次只是等待实例超时，实例其实已经拿到了
      ali.state = 'ready';
      ali.readyAt = Date.now();
      return;
    }
    ali.state = 'loading';
    global.AliyunCaptchaConfig = { region: 'cn', prefix: (cfg.ali && cfg.ali.prefix) || '' };
    var trigger = document.getElementById('cg-ali-trigger');
    var box = document.getElementById('cg-ali-box');
    if (!trigger) {
      trigger = make('button', 'cg-offscreen');
      trigger.id = 'cg-ali-trigger';
      trigger.type = 'button';
      trigger.tabIndex = -1;
      trigger.setAttribute('aria-hidden', 'true');
      (document.body || document.documentElement).appendChild(trigger);
    }
    if (!box) {
      box = make('div');
      box.id = 'cg-ali-box';
      (document.body || document.documentElement).appendChild(box);
    }
    loadScript(ALIYUN_SRC, function (ok) {
      if (!ok || typeof global.initAliyunCaptcha !== 'function') {
        if (ok) {
          resetScript(ALIYUN_SRC);
        }
        ali.state = 'failed';
        return;
      }
      try {
        global.initAliyunCaptcha({
          SceneId: (cfg.ali && cfg.ali.scene) || '',
          mode: 'popup',
          element: '#cg-ali-box',
          button: '#cg-ali-trigger',
          success: function (param) {
            var job = ali.job;
            ali.job = null;
            if (job && !job.done) {
              pass(job, 'ali:' + param);
            }
          },
          fail: function () {
            // 用户没通过时组件会让他继续试，这里不动
          },
          getInstance: function (instance) {
            if (instance && (typeof instance.show === 'function' || typeof instance.startTracelessVerification === 'function')) {
              ali.instance = instance;
            }
          },
          slideStyle: { width: 320, height: 40 },
          language: 'cn'
        });
        ali.state = 'ready';
        ali.readyAt = Date.now();
      } catch (e) {
        ali.state = 'failed';
      }
    });
  }

  function runAliyun(job, status) {
    status.textContent = TEXT.thirdParty;
    initAliyun();
    var waited = 0;
    (function wait() {
      if (job.done) {
        return;
      }
      if (ali.state === 'failed') {
        sdkFailed(job);
        return;
      }
      if (ali.state !== 'ready') {
        if (waited >= 12000) {
          ali.state = 'failed';
          sdkFailed(job);
          return;
        }
        waited += 200;
        global.setTimeout(wait, 200);
        return;
      }
      var instance = ali.instance;
      if (!instance) {
        status.textContent = TEXT.loading;
        if (waited >= 12000) {
          ali.state = 'failed';
          sdkFailed(job);
          return;
        }
        waited += 200;
        global.setTimeout(wait, 200);
        return;
      }
      ali.job = job;
      var show = function () {
        if (job.done) {
          return;
        }
        try {
          if (cfg.ali && cfg.ali.mode === 'invisible' && typeof instance.startTracelessVerification === 'function') {
            instance.startTracelessVerification();
          } else {
            instance.show();
          }
          status.textContent = TEXT.thirdParty;
        } catch (e) {
          ali.job = null;
          sdkFailed(job);
        }
      };
      // 阿里云要求脚本加载完成到触发验证间隔 2 秒以上
      var remain = 2500 - (Date.now() - ali.readyAt);
      if (remain > 0) {
        status.textContent = TEXT.loading;
        global.setTimeout(show, remain);
      } else {
        show();
      }
    })();
  }

  // ---------- 腾讯云验证码 ----------

  var tc = { instance: null, job: null };

  /**
   * 腾讯的回调在“组件自己出错”时也会返回 ret=0，但带着 errorCode 和 trerror_ 开头的假票据
   * （入口脚本加载失败、弹出超时、服务不可用等），所以不能只看 ret===0 和有没有 ticket。
   */
  function tcPassed(res) {
    return !!(res && res.ret === 0 && res.ticket && !res.errorCode
      && String(res.ticket).indexOf('trerror_') !== 0);
  }

  function destroyTencent() {
    var instance = tc.instance;
    tc.instance = null;
    tc.job = null;
    if (instance && typeof instance.destroy === 'function') {
      try {
        instance.destroy();
      } catch (e) {
        // 忽略
      }
    }
  }

  function runTencent(job, status) {
    status.textContent = TEXT.loading;
    loadScript(TENCENT_SRC, function (ok) {
      if (job.done) {
        return;
      }
      // TJCaptcha.js 执行完就会定义 window.TencentCaptcha（真正的界面脚本由它接着异步加载，show() 会等它）
      if (!ok || typeof global.TencentCaptcha !== 'function') {
        if (ok) {
          resetScript(TENCENT_SRC);
        }
        sdkFailed(job);
        return;
      }
      try {
        if (!tc.instance) {
          // appId 必须按字符串传：SDK 里是 typeof appId !== 'string' 就抛“构造参数不正确”
          tc.instance = new global.TencentCaptcha(String((cfg.tc && cfg.tc.appId) || ''), function (res) {
            var current = tc.job;
            tc.job = null;
            if (!current || current.done) {
              return;
            }
            if (tcPassed(res)) {
              pass(current, 'tc:' + res.ticket + '|' + (res.randstr || ''));
            } else if (res && res.ret === 2) {
              cancel(current);    // 访客关掉了验证窗口
            } else {
              // 组件自身出错：有备用方式就换过去，否则提示重试
              destroyTencent();
              sdkFailed(current);
            }
          });
        }
        tc.job = job;
        tc.instance.show();
        status.textContent = TEXT.thirdParty;
      } catch (e) {
        destroyTencent();
        sdkFailed(job);
      }
    });
  }

  // ---------- Cloudflare Turnstile ----------

  function runTurnstile(job, status) {
    var view = new View('dialog', TEXT.title);
    job.view = view;
    view.onClose = function () { cancel(job); };
    if (job.notice) {
      view.body.appendChild(make('div', 'cg-notice', job.notice));
      job.notice = '';
    }
    view.body.appendChild(make('div', 'cg-tip', TEXT.thirdParty));
    var holder = make('div', 'cg-cf');
    view.body.appendChild(holder);
    var msg = make('div', 'cg-msg');
    view.body.appendChild(msg);
    button(view, TEXT.cancel, false, function () { cancel(job); });
    if (cfg.fallback) {
      // 组件出错（域名不对、网络不通）时不用让访客关掉对话框再重试，直接给一个出口
      button(view, TEXT.useFallback, false, function () {
        cancel(job);
        start(job.form, job.submitter, true, '');
      });
    }

    loadScript(TURNSTILE_SRC, function (ok) {
      if (job.done) {
        return;
      }
      if (!ok || !global.turnstile || typeof global.turnstile.render !== 'function') {
        if (ok) {
          resetScript(TURNSTILE_SRC);
        }
        sdkFailed(job);
        return;
      }
      try {
        job.widget = global.turnstile.render(holder, {
          sitekey: (cfg.cf && cfg.cf.siteKey) || '',
          callback: function (token) {
            if (!job.done) {
              pass(job, 'cf:' + token);
            }
          },
          'error-callback': function () {
            if (job.done) {
              return;
            }
            msg.className = 'cg-msg cg-msg-error';
            msg.textContent = TEXT.sdkFail;
          },
          'expired-callback': function () {
            msg.className = 'cg-msg';
            msg.textContent = TEXT.loading;
          },
          theme: 'auto',
          language: 'zh-cn',
          appearance: 'always',
          execution: 'render'
        });
      } catch (e) {
        sdkFailed(job);
      }
    });
  }

  // ---------- 提交入口 ----------

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!isCommentForm(form)) {
      return;
    }
    if (form[PASS_FLAG] && form[PASS_FLAG] > Date.now()) {
      form[PASS_FLAG] = 0;    // 放行这一次
      return;
    }
    if (looksEmpty(form)) {
      return;    // 交给主题自己的校验
    }
    e.preventDefault();
    e.stopImmediatePropagation();
    start(form, e.submitter || null, false, '');
  }, true);

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && currentView && currentView.kind !== 'toast' && currentView.onClose) {
      currentView.onClose();
    }
  });

  // ---------- 蜜罐 ----------

  function armForms() {
    var forms = document.forms;
    for (var i = 0; i < forms.length; i++) {
      var form = forms[i];
      if (!isCommentForm(form) || (form.elements && form.elements['cg_hp'])) {
        continue;
      }
      var hp = document.createElement('input');
      hp.type = 'text';
      hp.name = 'cg_hp';
      hp.className = cfg.honeypotClass || 'cg-hp';
      hp.tabIndex = -1;
      hp.autocomplete = 'off';
      hp.setAttribute('aria-hidden', 'true');
      form.appendChild(hp);
    }
  }
  if (cfg.honeypot) {
    armForms();
    if (typeof global.MutationObserver === 'function') {
      var timer = null;
      new global.MutationObserver(function () {
        if (timer) {
          global.clearTimeout(timer);
        }
        timer = global.setTimeout(function () {
          timer = null;
          armForms();
        }, 200);
      }).observe(document.documentElement, { childList: true, subtree: true });
    }
  }

  // ---------- 第三方组件提前加载 ----------

  if (cfg.provider === 'aliyun') {
    initAliyun();
  } else if (cfg.provider === 'tencent') {
    loadScript(TENCENT_SRC, function () {});
  } else if (cfg.provider === 'turnstile') {
    loadScript(TURNSTILE_SRC, function () {});
  }
})(window);
