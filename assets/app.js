'use strict';
const $  = s => document.querySelector(s);
const $$ = s => Array.from(document.querySelectorAll(s));
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const fmt = n => { n = Number(n) || 0;
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
  if (n >= 1048576)    return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024)       return (n / 1024).toFixed(1) + ' KB';
  return n + ' B'; };
function iso(off) { const d = new Date(); d.setDate(d.getDate() + off);
  return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); }

const S = { site: 0, from: iso(-29), to: iso(0), traffic: '', mod: 'allsites', sites: [], src: '', regionBy: 'province', page: '' };
function params(extra) {
  const p = { site_id: S.site, from: S.from, to: S.to, traffic: S.traffic };
  if (S.src) p.src = S.src;
  if (S.page) p.page = S.page;   // 页面下钻：所有模块统一按这一页过滤
  return new URLSearchParams(Object.assign(p, extra || {}));
}
async function get(path, p) {
  const r = await fetch(path + '?' + params(p), { credentials: 'same-origin', cache: 'no-store' });
  const d = await r.json();
  if (!d.ok) throw new Error(d.message || ('HTTP ' + r.status));
  return d;
}
async function post(path, data) {
  const r = await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json' },
    credentials: 'same-origin', body: JSON.stringify(data || {}) });
  const d = await r.json();
  if (!d.ok) throw new Error(d.message || ('HTTP ' + r.status));
  return d;
}
function card(title, inner, sub) {
  // 窄屏表格包一层横向滚动：否则 10 列硬挤，站点域名被 word-break:break-all 逐字符竖排。
  // 用字符串判断避免误伤非表格卡片（趋势图/空状态不走滚动）。
  const body = /<table[\s>]/.test(inner) ? '<div class="tbl-scroll">' + inner + '</div>' : inner;
  return '<div class="card"><h3>' + esc(title) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</h3>' + body + '</div>';
}
const TTAG = { '有效访问':'human', '搜索引擎':'search', 'AI / 大模型':'ai',
               '扫描探测':'scanner', '工具 / 监控':'tool', '其他爬虫':'other' };
function table(cols, rows, keys) {
  if (!rows || !rows.length) return '<div class="empty">该区间暂无数据</div>';
  const cell = (v, k) => {
    if (v === null || v === undefined) return '<span class="muted">—</span>';
    if (k === 'traffic_label' || k === 'type_label') {
      const c = TTAG[v] || 'other';
      return '<span class="ttag ttag-' + c + '">' + esc(v) + '</span>';
    }
    return esc(v);
  };
  return '<table><thead><tr>' + cols.map(c => '<th>' + esc(c) + '</th>').join('') + '</tr></thead><tbody>' +
    rows.map(r => '<tr>' + keys.map(k => '<td>' + cell(r[k], k) + '</td>').join('') + '</tr>').join('') +
    '</tbody></table>';
}
function chart(rows) {
  if (!rows || !rows.length) return '<div class="empty">该区间暂无趋势数据</div>';
  const w = 760, h = 190, pad = 30;
  const vals = rows.map(r => Number(r.pv) || 0);
  const max = Math.max.apply(null, vals.concat([1]));
  const step = vals.length > 1 ? (w - 2 * pad) / (vals.length - 1) : 0;
  const pts = vals.map((v, i) => [pad + i * step, h - pad - (v / max) * (h - 2 * pad)]);
  const line = pts.map(p => p[0].toFixed(1) + ',' + p[1].toFixed(1)).join(' ');
  const area = pad + ',' + (h - pad) + ' ' + line + ' ' + (pts[pts.length-1][0]).toFixed(1) + ',' + (h - pad);
  let grid = '';
  for (let i = 0; i <= 4; i++) {
    const y = pad + i * (h - 2 * pad) / 4;
    grid += '<line class="grid-line" x1="' + pad + '" y1="' + y + '" x2="' + (w - pad) + '" y2="' + y + '"/>';
    grid += '<text class="axis" x="2" y="' + (y + 3) + '">' + Math.round(max * (4 - i) / 4) + '</text>';
  }
  const labels = [0, Math.floor((rows.length - 1) / 2), rows.length - 1].filter((v, i, a) => a.indexOf(v) === i);
  let xt = '';
  labels.forEach(i => { xt += '<text class="axis" x="' + Math.max(2, pts[i][0] - 22) + '" y="' + (h - 8) + '">' + esc(rows[i].label) + '</text>'; });
  const dots = pts.map((p, i) => '<circle class="chart-dot" cx="' + p[0].toFixed(1) + '" cy="' + p[1].toFixed(1) + '" r="3"><title>' + esc(rows[i].label) + ' · ' + vals[i] + ' PV</title></circle>').join('');
  return '<svg class="chart" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none">' +
    '<defs><linearGradient id="grad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#2563eb" stop-opacity=".35"/><stop offset="100%" stop-color="#2563eb" stop-opacity="0"/></linearGradient></defs>' +
    grid + '<polygon class="chart-area" points="' + area + '"/><polyline class="chart-line" points="' + line + '"/>' + dots + xt + '</svg>';
}

const MODS = {
  trend:   {title:'趋势分析',   act:'trend',             cols:['日期','PV','UV','IP'],                       keys:['label','pv','uv','ip']},
  daily:   {title:'数据日报',   act:'daily_report',      cols:['日期','PV','UV','IP','会话','平均停留(s)','跳出率%'], keys:['d','pv','uv','ip','sessions','avg_duration','bounce_rate']},
  online:  {title:'实时访客 (10分钟内)', act:'realtime_visitors', cols:['时间','页面','访客标识'],          keys:['ts','url','visitor_id']},
  referrer:{title:'来源域名',   act:'referrer',          cols:['来源域名','PV'],                             keys:['label','pv']},
  refkind: {title:'来源类型',   act:'ref_kind',          cols:['类型','PV'],                                 keys:['label','pv']},
  utm:     {title:'UTM 营销',   act:'utm',               cols:['来源','活动','PV'],                          keys:['source','campaign','pv']},
  pages:   {title:'受访页面',   act:'pages',             cols:['页面路径','PV','UV','平均停留(s)','占比'], keys:['url','pv','uv','avg_duration','pct']},
  entry:   {title:'入口页面',   act:'entry_pages',       cols:['页面路径','次数'],                       keys:['url','c']},
  exit:    {title:'退出页面',   act:'exit_pages',        cols:['页面路径','退出次数','平均停留(s)'],      keys:['url','c','avg_duration']},
  device:  {title:'设备分布',   act:'device',            cols:['设备','PV','UV'],                            keys:['label','pv','uv']},
  browser: {title:'浏览器',     act:'browser',           cols:['浏览器','PV','UV'],                          keys:['label','pv','uv']},
  os:      {title:'操作系统',   act:'os',                cols:['系统','PV','UV'],                            keys:['label','pv','uv']},
  screen:  {title:'屏幕分辨率', act:'screen',            cols:['分辨率','PV','UV'],                          keys:['label','pv','uv']},
  traffic: {title:'访客类型构成', act:'traffic', cols:['访客类型','PV','UV','占比'], keys:['label','pv','uv','pct']},
  access:  {title:'访问明细 (最近100条)', act:'access',  cols:['时间','页面','访客类型','来源','来源类型','设备','浏览器','数据源','停留(s)'], keys:['ts','url','traffic_label','referrer','ref_kind','device','browser','src','duration']},
  spider:  {title:'蜘蛛与非人工访问',   act:'spider',   cols:['User-Agent','访客类型','次数'],            keys:['ua','traffic_label','c']},
  quality: {title:'数据质量',           act:'quality',   cols:['数据源','访客类型','条数'],                keys:['src','traffic_label','c']},
  events:  {title:'自定义事件', act:'events',            cols:['事件名','次数'],                             keys:['name','c']},
  evtprops:{title:'事件属性',   act:'event_props',       cols:['事件 · 属性=值','次数'],                     keys:['label','c']},
  loyalty: {title:'新老访客与回访频次', act:'loyalty', cols:['分组','访客数','PV','占比'],                 keys:['label','visitors','pv','pct']}
};

/* 跨站总览：一屏看全部站点的流量，新增站点自动出现（后端现查 sites 表）。
 * 口径与单站看板一致（有埋点以埋点为准，否则看日志），顶部数据源/访客类型筛选同样生效。
 * 站点名可点，点进去切到该站的「访问概况」，沿用当前日期区间。 */
async function viewAllSites() {
  const d = await get('api/stats.php', {action:'overview_all'});
  const rows = d.sites || [], sum = d.summary || {};
  const kpi = (v, l, s) => '<div class="kpi"><div class="v">' + esc(v) + '</div><div class="l">' + esc(l) + '</div><div class="s">' + esc(s || '') + '</div></div>';
  let html = '<div class="kpis">' +
    kpi(rows.length, '站点数', '自动随站点增减') +
    kpi(sum.ip_today ?? 0, '今日总 IP', '各站相加，跨站不去重') +
    kpi(sum.pv_today ?? 0, '今日总 PV', d.today || '') +
    kpi(sum.online ?? 0, '当前在线', '仅埋点站') +
    kpi(sum.ip ?? 0, '区间总 IP', d.from + ' ~ ' + d.to) +
    kpi(sum.pv ?? 0, '区间总 PV', '各站相加') + '</div>';

  const stale = s => !s || s < d.today;
  const body = rows.map(function (r) {
    const src = r.src === 'js' ? '埋点' : (r.src === 'log' ? '日志' : '全部');
    const on = (r.online === null || r.online === undefined) ? '—' : r.online;
    const last = stale(r.last_d)
      ? '<span class="muted">' + esc(r.last_d || '无') + '</span>'
      : esc(r.last_d);
    const dot = r.ip_today > 0 ? 'titem-human' : (r.ip > 0 ? 'titem-other' : '');
    return '<tr' + (dot ? ' class="' + dot + '"' : '') + '>' +
      '<td><a href="#" data-goto-site="' + r.id + '" style="color:#2563eb;text-decoration:underline;font-weight:600">' + esc(r.name) + '</a>' +
        '<div class="muted" style="font-size:11px">' + esc(r.domain) + '</div></td>' +
      '<td><b>' + esc(r.ip_today) + '</b></td>' +
      '<td>' + esc(r.pv_today) + '</td>' +
      '<td>' + esc(r.uv_today) + '</td>' +
      '<td>' + esc(on) + '</td>' +
      '<td>' + esc(r.ip) + '</td>' +
      '<td>' + esc(r.pv) + '</td>' +
      '<td>' + esc(r.uv) + '</td>' +
      '<td><span class="ttag">' + src + '</span></td>' +
      '<td>' + last + '</td></tr>';
  }).join('');
  const tbl = '<table><thead><tr>' +
    ['站点','今日 IP','今日 PV','今日访客','在线','区间 IP','区间 PV','区间访客','口径','最近数据']
      .map(c => '<th>' + c + '</th>').join('') + '</tr></thead><tbody>' + body + '</tbody></table>';
  html += card('各站流量一览 · 按今日 IP 排序', tbl, '点击站点名进入该站看板');
  html += '<div class="note"><b>口径说明：</b>' +
    '每站与单站看板一致——已接入 JS 埋点的站按埋点去重计，未接入的站看服务器日志；' +
    '顶部「数据源 / 访客类型」筛选同样生效。各站点数相加得到合计，' +
    '<b>同一访客访问多个站会被重复计入合计</b>，看单站请点站点名。' +
    '「最近数据」为灰色表示该站当天无访问，并不代表停采。</div>';
  return html;
}
function bindAllSites() {
  $$('[data-goto-site]').forEach(a => a.addEventListener('click', e => {
    e.preventDefault();
    S.site = Number(a.dataset.gotoSite); S.mod = 'overview'; S.page = '';
    const sel = $('#siteSel'); if (sel) sel.value = String(S.site);
    render(); window.scrollTo(0, 0);
  }));
}

async function viewOverview() {
  const [ov, tr, rk, pg, tfc] = await Promise.all([
    get('api/stats.php', {action:'overview'}), get('api/stats.php', {action:'trend'}),
    get('api/stats.php', {action:'ref_kind'}), get('api/stats.php', {action:'pages'}),
    get('api/stats.php', {action:'traffic'})
  ]);
  const o = ov.overview;
  const kpi = (v, l, s) => '<div class="kpi"><div class="v">' + esc(v) + '</div><div class="l">' + esc(l) + '</div><div class="s">' + esc(s || '') + '</div></div>';
  const onlineTxt = (o.online === null || o.online === undefined) ? '—' : o.online;
  // 埋点口径是浏览器 localStorage 精确去重，不需要「估算」星号；日志口径才标注。
  const star = o.effective_src === 'js' ? '' : '*';
  const srcLabel = { js: 'JS 埋点', log: '服务器日志', all: '全部数据源' }[o.effective_src] || '全部数据源';
  let html = '<div class="kpis">' +
    kpi(o.pv_today, '今日 PV', '昨日 ' + o.pv_yesterday) +
    kpi(o.uv_today, '今日访客' + star, '昨日 ' + o.uv_yesterday) +
    kpi(o.ip_today, '今日 IP', '在线 ' + onlineTxt) +
    kpi(o.pv, '区间 PV', ov.from + ' ~ ' + ov.to) +
    kpi(o.uv, '区间访客' + star, o.sessions + ' 个会话') +
    kpi(o.has_js ? (o.bounce_rate ?? 0) + '%' : '—', '跳出率',
        o.has_js ? '平均停留 ' + (o.avg_duration ?? 0) + ' 秒' : '仅 JS 埋点可统计') +
    kpi(o.js_pv, '埋点 PV', '日志 PV ' + o.log_pv) + '</div>';
  html += '<div class="note"><b>当前口径：' + esc(srcLabel) + '</b>（数据源下拉为空时自动判定：' +
    '已接入埋点的站以埋点为准，未接入的站看日志）。' +
    esc(o.pv_note || '') + ' ' + esc(o.uv_note || '') + '</div>';
  if (!o.has_js_site) html += '<div class="note">本区间只有服务器日志数据：会话按 30 分钟无活动切分。' +
    '停留时长、跳出率、在线人数只有 JS 埋点能测，这里显示「—」而不是填 0 / 100%。</div>';
  if (o.effective_src === 'log' && o.has_js_site) html += '<div class="note">正在查看日志视图，' +
    '埋点指标已隐藏；切回「自动 / 仅 JS 埋点」可看真实停留时长与跳出率。</div>';
  if (o.data_updated_at) html += '<div class="note">日志数据更新至 ' + esc(o.data_updated_at) +
    '（每 15 分钟导入；JS 埋点为实时上报；今日数字尚未完结，会随时间继续增长）。</div>';
  const trafficNames = { '':'全部访问（带标识）', human:'仅有效访问', search:'仅搜索引擎',
    ai:'仅 AI / 大模型', scanner:'仅扫描探测', tool:'仅工具 / 监控', other:'仅其他爬虫', bot:'全部非人工' };
  html += '<div class="note"><b>访客类型：' + esc(trafficNames[S.traffic] || '全部访问') + '</b>。' +
    '默认展示全部访问、不静默过滤；有效访问与搜索引擎 / AI 大模型 / 扫描探测 / 工具监控分别打标。' +
    '标识由采集代码在请求当场判定（外部站长接入同样生效），服务器日志只作参考。</div>';
  const tgrid = '<div class="tgrid">' + (tfc.rows || []).map(function (r) {
    return '<div class="titem titem-' + esc(r.type) + '">' +
      '<div class="titem-label"><span class="tdot tdot-' + esc(r.type) + '"></span>' + esc(r.label) + '</div>' +
      '<div class="titem-v">' + esc(r.pv) + '</div>' +
      '<div class="titem-s">UV ' + esc(r.uv) + ' · ' + esc(r.pct) + '</div></div>';
  }).join('') + '</div>';
  html += card('流量构成 · 有效访问 vs 爬虫 / 大模型',
    tgrid + '<p class="foot-note">' + esc(tfc.note || '') + '</p>',
    '区间合计 ' + esc(tfc.total_pv) + ' 次访问');
  html += card('PV 趋势', chart(tr.trend), ov.from + ' ~ ' + ov.to);
  html += '<div class="two">' + card('来源类型', table(['类型','PV'], rk.rows, ['label','pv'])) +
          card('热门页面', table(['页面','PV','UV'], pg.rows.slice(0,12), ['url','pv','uv'])) + '</div>';
  return html;
}
async function viewSites() {
  const d = await get('api/site.php', {action:'list'});
  S.sites = d.sites; fillSelect();
  return card('我的站点', table(['ID','站名','域名','Site Key','保留天数','创建时间'],
      d.sites, ['id','name','domain','site_key','retention_days','created_at'])) +
    card('添加站点', '<form id="addSite" class="inline-form">' +
      '<input class="form-input" name="name" placeholder="站点名称" required>' +
      '<input class="form-input" name="domain" placeholder="域名，如 robot.xin" required>' +
      '<button class="btn primary" type="submit">添加</button></form>' +
      '<p class="foot-note">免费版限 1 个站点；管理员账号为 pro 可添加多个。日志导入会自动建站。</p>');
}
function bindSites() {
  const f = $('#addSite'); if (!f) return;
  f.addEventListener('submit', async e => {
    e.preventDefault();
    try { await post('api/site.php?action=add', {name:f.name.value, domain:f.domain.value}); render(); }
    catch (err) { alert(err.message); }
  });
}
async function viewCode() {
  const d = await get('api/site.php', {action:'snippet', site_id: S.site});
  const dl = '<a class="btn primary" href="' + esc(d.sdk_url) + '" download="jutongji.js">下载站点专属 jutongji.js</a>';
  // 放在页首的主操作区：站长一进「接入代码」就能看到下载入口，不必翻到方式一卡片里找
  const hero = '<div class="sdk-hero"><div><b>最简接入：只上传一个 jutongji.js 文件</b>' +
    '<p>下载后传到网站根目录，页面只需一行 <code>&lt;script async src="/jutongji.js"&gt;&lt;/script&gt;</code>；' +
    'Site Key 与回传端点已内嵌，换域名或重置 Key 后重新下载覆盖即可。</p></div>' + dl + '</div>';
  return hero +
    '<div class="note">三种接入方式任选其一，放到全站 <b>&lt;/head&gt;</b> 前即可。' +
    '接入后默认口径自动切到 JS 埋点，避免与服务器日志双计。</div>' +
    card('方式一 · 上传一个 jutongji.js 到根目录（推荐）',
      '<p>① 点击页首按钮下载<b>站点专属 jutongji.js</b>（Site Key 与回传端点已内嵌在文件里）；② 上传到网站根目录；③ 全站模板加这一行：</p>' +
      '<pre class="snippet">' + esc(d.sdk_html) + '</pre>' +
      '<p class="foot-note">脚本同源加载，页面不出现第三方域名，更不易被广告拦截命中；数据仍 POST 回 ' +
      esc(d.endpoint) + '。换域名或重置 Site Key 后重新下载覆盖即可，模板那一行永远不用改。</p>',
      '当前站点 #' + S.site) +
    card('方式二 · 通用 jutongji.js + HTML 属性',
      '<p>把统计服务的 jutongji.js 复制到网站根目录，配置写在标签属性里：</p>' +
      '<pre class="snippet">' + esc(d.html_same_origin || d.html) + '</pre>' +
      '<p class="foot-note">同样同源加载，但换域名要改每个页面的 <code>data-endpoint</code>。</p>') +
    card('方式三 · 一行代码，脚本由服务器统一维护',
      '<pre class="snippet">' + esc(d.html) + '</pre>' +
      '<p class="foot-note">改一次脚本全站生效，无需向每个站上传文件；页面会出现统计服务域名。</p>') +
    card('回传端点', '<p>当前配置：<code>' + esc(d.endpoint) + '</code></p><p class="foot-note">' + esc(d.note) + '</p>' +
      '<p class="foot-note">自定义事件：<code>UT.track("购买", {plan:"pro"})</code></p>');
}
async function viewAiBots() {
  const d = await get('api/stats.php', {action:'ai_bots'});
  const k = (v,l,s) => '<div class="kpi"><div class="v">' + esc(v) + '</div><div class="l">' + esc(l) + '</div><div class="s">' + esc(s || '') + '</div></div>';
  const ratio = (d.ai_total && d.search_total) ? (d.ai_total / d.search_total).toFixed(2) + '×' : '—';
  return '<div class="kpis">' +
      k(d.ai_total, 'AI 爬虫抓取', 'GPT / Claude / Perplexity 等') +
      k(d.search_total, '传统搜索引擎', 'Google / Bing / 百度等') +
      k(ratio, 'AI ÷ 搜索引擎', '近区间倍数') + '</div>' +
    card('爬虫名称细分（UA 口径）', table(['爬虫','访客类型','次数','出现天数'], d.rows, ['label','type_label','c','days']), d.note);
}

async function viewStatus() {
  const d = await get('api/stats.php', {action:'system_status'});
  let html = '<div class="kpis">' +
    '<div class="kpi"><div class="v">' + fmt(d.db_size) + '</div><div class="l">数据库大小</div></div>' +
    '<div class="kpi"><div class="v">' + fmt(d.mem_total) + '</div><div class="l">主机内存</div><div class="s">可用 ' + fmt(d.mem_free) + '</div></div>' +
    '<div class="kpi"><div class="v">' + fmt(d.disk_total) + '</div><div class="l">磁盘总量</div><div class="s">可用 ' + fmt(d.disk_free) + '</div></div>' +
    '<div class="kpi"><div class="v">' + esc(d.php) + '</div><div class="l">PHP 版本</div><div class="s">' + esc(d.engine) + '</div></div></div>';
  html += card('数据表行数', table(['表','行数'], d.tables, ['t','rows']));
  return html;
}

/* 地域分布：按省 / 市 / 国家切换。数据在采集当场由离线 IP 库推断，
 * 开启前的数据、IPv6、内网 IP 没有地域，统一归到「未知」。 */
async function viewRegion() {
  const d = await get('api/stats.php', {action:'region', by:S.regionBy});
  const opts = [['province','按省份'],['city','按城市'],['country','按国家']];
  const tabs = opts.map(function (o) {
    const on = S.regionBy === o[0];
    return '<button type="button" data-rby="' + o[0] + '" style="padding:6px 13px;margin:0 8px 14px 0;' +
      'border:1px solid ' + (on ? '#2563eb' : '#cbd5e1') + ';border-radius:6px;cursor:pointer;' +
      'font-size:12px;color:' + (on ? '#fff' : '#334155') + ';background:' + (on ? '#2563eb' : '#fff') +
      '">' + o[1] + '</button>';
  }).join('');
  const covered = Number(d.covered_pv) || 0, total = Number(d.total_pv) || 0;
  const pct = total > 0 ? (100 * covered / total).toFixed(1) : '0.0';
  const note = '<div class="note" style="margin-bottom:14px">按访客 IP 用离线库推断，省级可信、市级仅供参考。' +
    '本区间有地域记录 ' + covered + '/' + total + ' 条（' + pct + '%）；' +
    '开启地域前的数据、IPv6 与内网 IP 显示为「未知」。</div>';
  return tabs + note +
    card('地域分布', table(['地域','PV','UV','占比'], d.rows, ['label','pv','uv','pct']), S.from + ' ~ ' + S.to);
}

/* 受访页面自定义视图：首列可点，点进去设置 S.page 后切到「来源域名」，
 * 之后所有模块（设备/地域/趋势/UTM…）都会只统计这一页，等于任意维度交叉下钻。 */
async function viewPages() {
  const d = await get('api/stats.php', {action:'pages'});
  const rows = d.rows || [];
  if (!rows.length) return card('受访页面', '<div class="empty">该区间暂无数据</div>');
  const body = rows.map(function (r) {
    return '<tr><td><a href="#" data-page="' + esc(r.url) + '" style="color:#2563eb;text-decoration:underline">'
      + esc(r.url) + '</a></td><td>' + esc(r.pv) + '</td><td>' + esc(r.uv) + '</td><td>'
      + (r.avg_duration === null || r.avg_duration === undefined ? '—' : esc(r.avg_duration))
      + '</td><td>' + esc(r.pct) + '</td></tr>';
  }).join('');
  const tbl = '<table><thead><tr><th>页面路径（点击下钻）</th><th>PV</th><th>UV</th><th>平均停留(s)</th><th>占比</th>'
    + '</tr></thead><tbody>' + body + '</tbody></table>';
  return card('受访页面 · 已按路径归一化', tbl, S.from + ' ~ ' + S.to)
    + '<div class="note" style="margin-top:12px">URL 里的 <code>?utm_source=…</code>、页码等参数已去掉，同一页面只算一行。'
    + '「平均停留」按该页有停留记录的行计算（时长只回填在会话最后一页），更接近「作为退出页时的停留」。'
    + '点某一行后，来源、设备、地域、趋势等模块都会只统计这一页；顶部横幅可清除下钻。</div>';
}
function pageBanner() {
  if (!S.page) return '';
  return '<div class="note" style="margin-bottom:14px;border-left:3px solid #2563eb">'
    + '正在下钻页面：<b>' + esc(S.page) + '</b> —— 流量、来源、设备、地域、趋势等模块只统计这一页'
    + '（访客类型构成仍展示全站全貌），可切其它模块交叉看。 '
    + '<button type="button" data-clear-page style="padding:4px 10px;border:1px solid #cbd5e1;border-radius:5px;'
    + 'background:#fff;cursor:pointer;font-size:12px">清除，看全站</button></div>';
}
function bindPageBar() {
  const c = $('[data-clear-page]');
  if (c) c.addEventListener('click', () => { S.page = ''; render(); });
  $$('[data-page]').forEach(a => a.addEventListener('click', e => {
    e.preventDefault(); S.page = a.dataset.page; S.mod = 'referrer'; render(); window.scrollTo(0, 0);
  }));
}

async function render() {
  const main = $('#main');
  main.innerHTML = '<div class="empty">加载中…</div>';
  $$('.side a').forEach(a => a.classList.toggle('active', a.dataset.mod === S.mod));
  try {
    if (S.mod === 'allsites')      { main.innerHTML = await viewAllSites(); bindAllSites(); }
    else if (S.mod === 'overview') main.innerHTML = await viewOverview();
    else if (S.mod === 'sites')    { main.innerHTML = await viewSites(); bindSites(); }
    else if (S.mod === 'code')     main.innerHTML = await viewCode();
    else if (S.mod === 'aibots')   main.innerHTML = await viewAiBots();
    else if (S.mod === 'status')   main.innerHTML = await viewStatus();
    else if (S.mod === 'region') {
      main.innerHTML = await viewRegion();
      $$('[data-rby]').forEach(b => b.addEventListener('click', () => {
        S.regionBy = b.dataset.rby; render();
      }));
    }
    else {
      const m = MODS[S.mod];
      if (!m) throw new Error('未知模块');
      if (S.mod === 'pages')   main.innerHTML = await viewPages();
      else {
        const d = await get('api/stats.php', {action:m.act});
        main.innerHTML = card(m.title, table(m.cols, d.rows, m.keys), S.from + ' ~ ' + S.to);
      }
    }
    main.insertAdjacentHTML('afterbegin', pageBanner());
    bindPageBar();
  } catch (e) { main.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}
function fillSelect() {
  const sel = $('#siteSel');
  sel.innerHTML = S.sites.map(s => '<option value="' + s.id + '">' + esc(s.name) + ' (' + esc(s.domain) + ')</option>').join('');
  if (S.site) sel.value = String(S.site);
}
async function loadSites() {
  const d = await get('api/site.php', {action:'list'});
  S.sites = d.sites;
  if (!S.site && S.sites.length) S.site = S.sites[0].id;
  fillSelect();
}
async function boot() {
  try {
    const me = await get('api/auth.php', {action:'me'});
    if (!me.logged_in) { location.href = 'login.html'; return; }
    $('#who').textContent = me.user.email;
    await loadSites();
    $('#from').value = S.from; $('#to').value = S.to;
    $('#siteSel').addEventListener('change', e => { S.site = Number(e.target.value); render(); });
    $('#from').addEventListener('change', e => { S.from = e.target.value; render(); });
    $('#to').addEventListener('change', e => { S.to = e.target.value; render(); });
    const trafficSel = $('#trafficSel');
    if (trafficSel) trafficSel.addEventListener('change', e => { S.traffic = e.target.value; render(); });
    const srcSel = $('#srcSel');
    if (srcSel) srcSel.addEventListener('change', e => { S.src = e.target.value; render(); });
    const range = (n) => { S.from = iso(-n); S.to = iso(0); $('#from').value = S.from; $('#to').value = S.to; render(); };
    [['d1',0],['d7',6],['d30',29]].forEach(([id,n]) => {
      const b = document.getElementById(id); if (b) b.addEventListener('click', () => range(n));
    });
    $('#refresh').addEventListener('click', render);
    $('#export').addEventListener('click', () => {
      if (!S.site) { alert('请先添加站点'); return; }
      location.href = 'api/stats.php?' + params({action:'export'});
    });
    $('#logout').addEventListener('click', async () => {
      await post('api/auth.php?action=logout', {}); location.href = 'login.html';
    });
    // 切换模块后回到页首：否则从长列表底部点「接入代码」会停在页面中间，
    // 页首的下载按钮与说明被滚过去，看起来像「只有代码、没有下载入口」。
    $$('.side a').forEach(a => a.addEventListener('click', () => {
      S.mod = a.dataset.mod; render(); window.scrollTo(0, 0);
    }));
    if (!S.sites.length) S.mod = 'sites';
    render();
  } catch (e) { $('#main').innerHTML = '<div class="empty">初始化失败：' + esc(e.message) + '</div>'; }
}
boot();
