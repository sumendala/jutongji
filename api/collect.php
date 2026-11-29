<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/region.php';

/* 采集入口：jutongji.js 从站长自己的域名加载，跨域 POST 到这里。
 * 允许任意来源，但用 site_key + 限流 + 统一流量分类做基本防护。
 * 分类完全基于本次请求本身（UA / URL / 客户端信号），不依赖任何服务器日志：
 * 外部站长接入时只有这一条链路，日志只是我们自站的参考补充。 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 600');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('只接受 POST', 405);

$d   = body();
$key = (string)($d['site_key'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $key)) fail('site_key 无效', 401);
$site = q1('SELECT * FROM sites WHERE site_key=? AND status=?', [$key, 'active']);
if (!$site) fail('未知站点', 404);

/* site_key 绑定来源域名：挡住「脚本被复制到别的站 / key 串站」这类误用。
 * 宽松模式：没有 Origin/Referer 时放行，避免隐私插件与本地预览误杀。
 * 注意 Origin 由浏览器给出、可被刻意伪造，所以这只是防误用，不是防恶意攻击；
 * 真正的防伪靠 site_key 保密 + 限流 + 事件幂等。 */
if (UT_BIND_DOMAIN) {
    $oh = origin_host();
    if ($oh !== '' && $oh !== 'null' && !host_allowed($oh, (string)$site['domain'])) {
        fail('来源域名与站点登记不一致', 403);
    }
}
if (!rate_ok('collect:' . $key, UT_RATE_MAX, UT_RATE_WINDOW)) fail('请求过于频繁', 429);

$ua  = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
$url = substr((string)($d['url'] ?? ''), 0, 500);
/* jutongji.js 上报的客户端信号（webdriver / phantom / headless / ua_bot）只作辅助判据，
 * 可伪造；主判据是服务端看到的 UA 与 URL。信号不落盘，只影响当场分类结果。 */
$sig = substr((string)preg_replace('/[^a-z0-9_,+\-]/', '',
        strtolower((string)($d['sig'] ?? ''))), 0, 64);
$cls   = ut_traffic_class($ua, $url, $sig);
$bot   = $cls['is_bot'];
$ttype = $cls['type'];
$ref = substr((string)($d['referrer'] ?? ''), 0, 500);
$host = (string)(parse_url($url, PHP_URL_HOST) ?: $site['domain']);
[$device, $browser, $os] = ua_parse($ua);
$clean = fn($v, $n = 64) => substr((string)preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($v ?? '')), 0, $n);

/* 明文 IP 只在本次请求的内存里存在：哈希用于去重、离线库用于推断省市，
 * 两条路都走完后立刻 unset，数据库里永远不留明文 IP。 */
$ip      = client_ip();
$visitor = $clean($d['visitor_id'] ?? '');
$session = $clean($d['session_id'] ?? '');
if ($visitor === '') $visitor = ip_hash($ip);
if ($session === '') $session = $visitor;

$ts   = date('Y-m-d H:i:s');
$day  = date('Y-m-d');
$iph  = ip_hash($ip);
$reg  = ut_region($ip);   // 离线库查询；失败返回空，绝不影响 PV 写入
unset($ip);

/* 事件幂等：jutongji.js 的每条上报都带 event_id，429 / 网络失败会入队重试。
 * 没有这层去重，「服务端已写入但响应丢失」的重试会把同一 PV 记两次。
 * dedup 只在泰国本地库（北京冷备不需要它），保留 2 天由 maintenance.py 清理。 */
$eid = substr((string)($d['event_id'] ?? ''), 0, 64);
if ($eid !== '' && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $eid)) {
    ex('CREATE TABLE IF NOT EXISTS dedup(event_id TEXT PRIMARY KEY, ts TEXT NOT NULL)');
    $ins = db()->prepare('INSERT OR IGNORE INTO dedup(event_id, ts) VALUES(?, ?)');
    $ins->execute([$eid, $ts]);
    if ($ins->rowCount() === 0) ok(['duplicate' => true, 't' => $ts]);
}

$isPv = (int)($d['pv'] ?? 1);   // pv=0 是停留时长/事件上报，不能重复计入 PV
$evs  = $d['events'] ?? [];

if ($isPv) {
    // 同一会话出现第 2 个页面 -> 该会话不再是「跳出」，把此前所有 PV 的标记清零。
    // 第一页的 is_bounce=1 必须保留到会话结束，否则单页访问会被误判成非跳出。
    if (!(int)($d['is_bounce'] ?? 0)) {
        ex('UPDATE visits SET is_bounce=0 WHERE site_id=? AND session_id=? AND d=? AND src=?',
           [(int)$site['id'], $session, $day, 'js']);
    }
    // 列数用 array_fill 生成占位符，避免手工数 ? 出错（现为 28 列）。
    $vcols = 'site_id,visitor_id,session_id,ts,d,url,title,referrer,ref_domain,ref_kind,'
           . 'ip_h,ua,device,browser,os,screen,lang,is_bot,traffic_type,duration,is_bounce,'
           . 'utm_source,utm_medium,utm_campaign,src,region_country,region_province,region_city';
    $vph = implode(',', array_fill(0, 28, '?'));
    ex("INSERT INTO visits($vcols) VALUES($vph)", [
        (int)$site['id'], $visitor, $session, $ts, $day,
        $url, substr((string)($d['title'] ?? ''), 0, 200),
        $ref, (string)(parse_url($ref, PHP_URL_HOST) ?: ''), ref_kind($ref, $host),
        $iph, substr($ua, 0, 400), $device, $browser, $os,
        substr((string)($d['screen'] ?? ''), 0, 30), substr((string)($d['lang'] ?? ''), 0, 20),
        $bot, $ttype, 0, (int)($d['is_bounce'] ?? 0) ? 1 : 0,
        substr((string)($d['utm_source'] ?? ''), 0, 80), substr((string)($d['utm_medium'] ?? ''), 0, 80),
        substr((string)($d['utm_campaign'] ?? ''), 0, 80), 'js',
        $reg['country'], $reg['province'], $reg['city'],
    ]);
} else {
    // 只回填停留时长，不动 is_bounce（否则单页会话会被清零）。
    // 先查 id 再更新，避免 SQLite / MySQL 的「UPDATE 子查询引用同表」方言差异。
    $last = q1('SELECT id FROM visits WHERE site_id=? AND session_id=? AND d=? AND src=?
                ORDER BY id DESC LIMIT 1', [(int)$site['id'], $session, $day, 'js']);
    if ($last) {
        ex('UPDATE visits SET duration=? WHERE id=?',
           [max(0, min(86400, (int)($d['duration'] ?? 0))), (int)$last['id']]);
    }
}

// 自定义事件（不产生 PV）
if (is_array($evs)) {
    foreach (array_slice($evs, 0, 10) as $ev) {
        if (!is_array($ev)) continue;
        $name = substr((string)($ev['name'] ?? ''), 0, 80);
        if ($name === '') continue;
        ex('INSERT INTO events(site_id,visitor_id,ts,d,name,props,url) VALUES(?,?,?,?,?,?,?)', [
            (int)$site['id'], $visitor, $ts, $day, $name,
            substr(json_encode($ev['props'] ?? [], JSON_UNESCAPED_UNICODE), 0, 1000), $url,
        ]);
    }
}

// 实时在线（蜘蛛与心跳不计）
if (!$bot && $isPv) {
    // REPLACE INTO 在 SQLite / MySQL 都可用，比 ON CONFLICT 更可移植
    ex('REPLACE INTO live_sessions(site_id,visitor_id,ts,url) VALUES(?,?,?,?)',
       [(int)$site['id'], $visitor, $ts, $url]);
    ex('DELETE FROM live_sessions WHERE ts < ?', [date('Y-m-d H:i:s', time() - 3600)]);
}

ok(['t' => $ts]);
