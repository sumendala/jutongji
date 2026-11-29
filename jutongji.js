/* 聚统计（JuTongJi） 采集脚本 v0.1 · jutongji.js
 * 文件名带自有标识，避免与别的统计站通用的 t.js 在站长根目录互相覆盖。
 * 两种配置方式，优先级：script 标签 data-* 属性 > 文件内嵌的 window.__UT_CFG__。
 *  A) 通用脚本：把本文件放到网站根目录，页面里加
 *     <script async src="/jutongji.js" data-site-key="你的site_key" data-endpoint="https://your-domain.example"></script>
 *  B) 站点专属脚本：站点管理页下载的 jutongji.js 已内嵌 siteKey/endpoint，页面只需
 *     <script async src="/jutongji.js"></script>
 * 端点地址不写死在脚本逻辑里，换域名可重新下载专属脚本或改 data-endpoint。
 * 不使用 cookie，visitor_id 存 localStorage；不采集表单内容。
 *
 * 访客类型：脚本上报少量客户端自动化信号（sig），服务端结合 UA / URL 用统一规则
 * 判定「有效访问 / 搜索引擎 / AI 大模型 / 扫描探测 / 工具监控」。信号可伪造，
 * 只作辅助；主判据在服务端，外部站长接入时同样生效，不依赖服务器日志。
 *
 * 可靠性：每条上报带 event_id，服务端按 id 幂等去重；
 * 429 / 网络失败不再直接丢数，写入 localStorage 队列，下次页面加载重试。
 * 注意：重试必须搭配服务端幂等，否则「请求成功但响应丢失」会造成 PV 重复计数。 */
(function () {
  'use strict';
  var s = document.currentScript;
  if (!s) {
    var all = document.getElementsByTagName('script');
    for (var i = all.length - 1; i >= 0; i--) {
      if (all[i].src && (all[i].src.indexOf('jutongji.js') !== -1 || all[i].src.indexOf('/t.js') !== -1)) {
        s = all[i]; break;
      }
    }
  }
  var cfg = window.__UT_CFG__ || {};
  var siteKey = (s && s.getAttribute('data-site-key')) || cfg.siteKey || '';
  var base = ((s && s.getAttribute('data-endpoint')) || cfg.endpoint || '').replace(/\/$/, '');
  if (!siteKey || !base) return;
  var endpoint = base + '/api/collect.php';
  var debug = s && s.getAttribute('data-debug') === '1';
  var QKEY = 'ut_queue', RKEY = 'ut_retry_at', MAXQ = 20;

  function ls(k, v) {
    try {
      if (v === undefined) return localStorage.getItem(k);
      localStorage.setItem(k, v);
    } catch (e) { return null; }
  }
  function ss(k, v) {
    try {
      if (v === undefined) return sessionStorage.getItem(k);
      sessionStorage.setItem(k, v);
    } catch (e) { return null; }
  }
  function rand() {
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  }
  function log() { if (debug && window.console) console.log.apply(console, ['[聚统计]'].concat([].slice.call(arguments))); }

  // 客户端自动化信号：只作服务端分类的辅助输入，信号本身不落盘。
  var SIG = (function () {
    var a = [];
    try {
      if (navigator.webdriver) a.push('webdriver');
      if (window.__phantom || window._phantom || window.callPhantom || window.__nightmare) a.push('phantom');
      if (/headless|phantomjs|electron/i.test(navigator.userAgent)) a.push('headless');
      if (/bot|spider|crawl/i.test(navigator.userAgent)) a.push('ua_bot');
    } catch (e) { /* 隐私模式禁读 navigator 时不影响采集 */ }
    return a.join(',');
  })();

  var vid = ls('ut_vid');
  if (!vid) { vid = rand(); ls('ut_vid', vid); }
  var sid = ss('ut_sid');
  var sidTime = parseInt(ss('ut_sid_t') || '0', 10);
  if (!sid || Date.now() - sidTime > 30 * 60 * 1000) {
    sid = rand(); ss('ut_sid', sid);
    ss('ut_sent', '0');           // 新会话从 0 开始计 PV
  }
  ss('ut_sid_t', String(Date.now()));

  var q = new URLSearchParams(location.search);
  var start = Date.now();
  // PV 计数必须跨整页导航保留：普通多页站每打开一页 sent 重置会让跳出率虚高。
  var sent = parseInt(ss('ut_sent') || '0', 10);
  var lastUrl = location.pathname + location.search;

  function payload(extra, eid) {
    var o = {
      event_id: eid,
      site_key: siteKey,
      visitor_id: vid,
      session_id: sid,
      url: location.protocol + '//' + location.host + location.pathname + location.search,
      title: document.title || '',
      referrer: document.referrer || '',
      screen: (screen.width || 0) + 'x' + (screen.height || 0),
      lang: navigator.language || '',
      sig: SIG,
      utm_source: q.get('utm_source') || '',
      utm_medium: q.get('utm_medium') || '',
      utm_campaign: q.get('utm_campaign') || ''
    };
    for (var k in extra) if (Object.prototype.hasOwnProperty.call(extra, k)) o[k] = extra[k];
    return o;
  }

  // CORS-safelisted 的 text/plain：跨站上报不触发 OPTIONS 预检。
  // 预检要多一次跨境往返；pagehide 时预检没回来页面就被卸载会整个丢掉停留时长。
  var CT = 'text/plain;charset=UTF-8';

  function readQueue() {
    try { var a = JSON.parse(ls(QKEY) || '[]'); return Array.isArray(a) ? a : []; }
    catch (e) { return []; }
  }
  function writeQueue(a) { ls(QKEY, JSON.stringify(a.slice(-MAXQ))); }
  function enqueue(body) {
    var a = readQueue();
    a.push({ b: body, t: Date.now(), n: 0 });
    writeQueue(a);
    log('入队待重试，队列长度', a.length);
  }

  function post(body, keepalive) {
    return fetch(endpoint, {
      method: 'POST', mode: 'cors', credentials: 'omit',
      headers: { 'Content-Type': CT }, body: body, keepalive: !!keepalive
    });
  }

  function send(extra, wait) {
    var body = JSON.stringify(payload(extra, rand()));
    // pagehide / unload：sendBeacon 最可靠，但拿不到响应状态；
    // 返回 false 浏览器拒绝排队时再退回 fetch keepalive，并记入重试队列。
    if (navigator.sendBeacon && wait) {
      try {
        if (navigator.sendBeacon(endpoint, new Blob([body], { type: CT }))) return;
      } catch (e) { /* 继续走 fetch */ }
    }
    post(body, !!wait).then(function (r) {
      if (r.status === 429 || r.status >= 500) { enqueue(body); log('服务端', r.status, '入队'); }
      else if (debug) log('上报', r.status, extra);
    }).catch(function (e) { enqueue(body); log('网络失败入队', e && e.message); });
  }

  // 队列重试：延迟 1.5s 避开首屏；同一 event_id 重发由服务端去重，不会多计 PV。
  // 队列里的 body 在离开原页面时生成，重发时 URL 仍是原来那一页，正是我们要补记的 PV。
  function flush() {
    var until = parseInt(ls(RKEY) || '0', 10);
    if (Date.now() < until) return;
    var a = readQueue();
    if (!a.length) return;
    var keep = [], i = 0, concurrency = 0;
    function next() {
      if (i >= a.length) {
        writeQueue(keep);
        log('重试完成，保留', keep.length, '条');
        return;
      }
      var item = a[i++];
      post(item.b, false).then(function (r) {
        if (r.status === 429 || r.status >= 500) {
          item.n++;
          if (item.n < 5 && Date.now() - item.t < 24 * 3600 * 1000) keep.push(item);
          ls(RKEY, String(Date.now() + Math.min(60000, 2000 * Math.pow(2, item.n))));
        }
        next();
      }).catch(function () {
        item.n++;
        if (item.n < 5 && Date.now() - item.t < 24 * 3600 * 1000) keep.push(item);
        ls(RKEY, String(Date.now() + Math.min(60000, 2000 * Math.pow(2, item.n))));
        next();
      });
    }
    next();
  }

  function pageview() {
    sent++;
    ss('ut_sent', String(sent));
    send({ is_bounce: sent === 1 ? 1 : 0, pv: 1 });
  }
  pageview();
  setTimeout(flush, 1500);

  window.addEventListener('pagehide', function () {
    send({ duration: Math.round((Date.now() - start) / 1000), pv: 0, is_bounce: 0 }, true);
  });

  // SPA 路由变化
  var push = history.pushState, rep = history.replaceState;
  function hook(fn) {
    return function () {
      var r = fn.apply(this, arguments);
      var now = location.pathname + location.search;
      if (now !== lastUrl) { lastUrl = now; pageview(); }
      return r;
    };
  }
  history.pushState = hook(push);
  history.replaceState = hook(rep);
  window.addEventListener('popstate', pageview);

  // 自定义事件：UT.track('购买', {plan:'pro'})
  window.UT = window.UT || {};
  window.UT.track = function (name, props) {
    if (!name) return;
    send({ events: [{ name: String(name).slice(0, 80), props: props || {} }], pv: 0, is_bounce: 0 });
  };
})();
