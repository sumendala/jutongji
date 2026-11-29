<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';

$u = need_login();
$a = s('a', s('action', 'overview'));

if ($a === 'system_status') {
    $mem = ['MemTotal' => 0, 'MemAvailable' => 0];
    if (is_readable('/proc/meminfo')) {
        foreach (file('/proc/meminfo') as $line) {
            if (preg_match('/^(MemTotal|MemAvailable):\s+(\d+)/', $line, $m)) $mem[$m[1]] = (int)$m[2] * 1024;
        }
    }
    $tables = [];
    foreach (['visits', 'events', 'live_sessions', 'sites'] as $t) {
        try { $tables[] = ['t' => $t, 'rows' => (int)q1("SELECT COUNT(*) c FROM $t")['c']]; } catch (Throwable $e) {}
    }
    ok([
        'disk_total' => @disk_total_space('/') ?: 0,
        'disk_free'  => @disk_free_space('/') ?: 0,
        'mem_total'  => $mem['MemTotal'],
        'mem_free'   => $mem['MemAvailable'],
        'db_size'    => is_file(UT_DB) ? filesize(UT_DB) : 0,
        'php'        => PHP_VERSION,
        'engine'     => 'SQLite (WAL)',
        'tables'     => $tables,
    ]);
}

/* 跨站总览：一次返回当前账号所有站点的流量概况，新增/删除站点自动纳入，
 * 不需要逐个点开。口径与单站看板保持一致：该站历史有 JS 埋点就以埋点为准，
 * 否则看服务器日志；顶部的「数据源 / 访客类型」筛选同样生效。
 * 放在 my_site() 之前，因此不依赖某一具体站点的 site_id。 */
if ($a === 'overview_all') {
    $trafficReqAll = s('traffic', '');
    $validTrafficAll = ['human', 'search', 'ai', 'scanner', 'tool', 'other'];
    if ($trafficReqAll === 'bot') $trafficCondAll = " AND traffic_type<>'human'";
    elseif (in_array($trafficReqAll, $validTrafficAll, true)) $trafficCondAll = " AND traffic_type='" . $trafficReqAll . "'";
    else $trafficCondAll = '';
    [$fromAll, $toAll] = date_range();
    $todayAll = date('Y-m-d');
    $srcReqAll = s('src', '');
    // 站点列表每次现查：后期加站（或删站）无需改代码，刷新即出现。
    $sitesAll = q('SELECT id,name,domain,status FROM sites WHERE user_id=? ORDER BY id', [$u]);
    $jsSiteIds = [];
    foreach (q("SELECT DISTINCT site_id FROM visits WHERE src='js'") as $jr) $jsSiteIds[(int)$jr['site_id']] = true;
    $rowsAll = [];
    $sumAll = ['pv_today'=>0,'ip_today'=>0,'uv_today'=>0,'pv'=>0,'ip'=>0,'uv'=>0,'online'=>0];
    foreach ($sitesAll as $sa) {
        $sai = (int)$sa['id'];
        // 与单站看板同款「自动判定」：全局下拉可强制 js/log/all，否则逐站按历史埋点决定。
        if ($srcReqAll === 'js')       $srcCond = " AND src='js'";
        elseif ($srcReqAll === 'log')  $srcCond = " AND src='log'";
        elseif ($srcReqAll === 'all')  $srcCond = '';
        else                           $srcCond = isset($jsSiteIds[$sai]) ? " AND src='js'" : '';
        $hasJs = isset($jsSiteIds[$sai]);
        $ww = 'site_id=? AND d BETWEEN ? AND ?' . $srcCond . $trafficCondAll;
        $pp = [$sai, $fromAll, $toAll];
        $agg = q1("SELECT COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip,
                     SUM(CASE WHEN d=? THEN 1 ELSE 0 END) pv_today,
                     COUNT(DISTINCT CASE WHEN d=? THEN visitor_id END) uv_today,
                     COUNT(DISTINCT CASE WHEN d=? THEN ip_h END) ip_today
                  FROM visits WHERE $ww", array_merge([$todayAll, $todayAll, $todayAll], $pp));
        // 在线人数只有 JS 埋点站会写 live_sessions；纯日志站显示「—」而不是误导性的 0。
        $useOnline = ($srcReqAll === 'js') || ($srcReqAll === '' && $hasJs) || ($srcReqAll === 'all' && $hasJs);
        $online = $useOnline
            ? (int)q1('SELECT COUNT(*) c FROM live_sessions WHERE site_id=? AND ts>=?', [$sai, date('Y-m-d H:i:s', time() - 600)])['c']
            : null;
        $lastD = q1('SELECT MAX(d) d FROM visits WHERE site_id=?', [$sai])['d'];
        $row = [
            'id'=>$sai, 'name'=>$sa['name'], 'domain'=>$sa['domain'], 'status'=>$sa['status'],
            'src'=>$srcCond === " AND src='js'" ? 'js' : ($srcCond === " AND src='log'" ? 'log' : 'all'),
            'pv'=>(int)$agg['pv'], 'uv'=>(int)$agg['uv'], 'ip'=>(int)$agg['ip'],
            'pv_today'=>(int)$agg['pv_today'], 'uv_today'=>(int)$agg['uv_today'], 'ip_today'=>(int)$agg['ip_today'],
            'online'=>$online, 'last_d'=>$lastD,
        ];
        $rowsAll[] = $row;
        foreach (['pv','uv','ip','pv_today','uv_today','ip_today'] as $k) $sumAll[$k] += $row[$k];
        if ($online !== null) $sumAll['online'] += $online;
    }
    // 默认按今日 IP 排（用户最关心「今天哪些站在涨」），同分区间 IP 高的在前。
    usort($rowsAll, function ($x, $y) {
        return ($y['ip_today'] <=> $x['ip_today']) ?: ($y['pv'] <=> $x['pv']);
    });
    ok(['sites'=>$rowsAll, 'summary'=>$sumAll, 'from'=>$fromAll, 'to'=>$toAll, 'today'=>$todayAll]);
}

$sid  = (int)s('site_id', s('id', '0'));
$site = my_site($sid);
[$from, $to] = date_range();
/* 访客分类筛选：默认「全部」——不做静默过滤，所有访问都带标识。
 * 顶部下拉可切 仅有效访问 / 搜索引擎 / AI 大模型 / 扫描探测 / 工具监控 / 其他爬虫。
 * traffic_type 由采集当场写入，历史数据已用统一规则一次性回填。 */
$trafficReq = s('traffic', '');
$validTraffic = ['human', 'search', 'ai', 'scanner', 'tool', 'other'];
if ($trafficReq === 'bot') $trafficCond = " AND traffic_type<>'human'";
elseif (in_array($trafficReq, $validTraffic, true)) $trafficCond = " AND traffic_type='" . $trafficReq . "'";
else { $trafficReq = 'all'; $trafficCond = ''; }
$baseW = 'site_id=? AND d BETWEEN ? AND ?';
$baseP = [$sid, $from, $to];

// 接入 JS 埋点后，同一次访问会同时落进「服务器日志」和「JS 埋点」两行。
// 若直接相加，PV/UV 会翻倍，这是最容易骗人的假数。因此默认口径自动以埋点为准：
// 埋点用浏览器 localStorage 精确去重，且只有它能测停留时长与跳出率。
// 用户可显式选 src=log（看日志/蜘蛛）或 src=all（对照用，会重复计，界面给警告）。
// 蜘蛛、AI 爬虫、事件、实时在线等模块用独立的 site_id+日期条件，不受这里的口径影响。
// 「是否接入埋点」要按全站历史判断，不能受当前访客类型筛选影响，
// 否则切到「仅 AI 爬虫」时会误判成没埋点、把数据源切到日志。
$hasJsSite = (int)q1("SELECT COUNT(*) c FROM visits WHERE site_id=? AND src='js'", [$sid])['c'] > 0;
$srcReq = s('src', '');
if ($srcReq === 'all')                            $effSrc = '';
elseif ($srcReq === 'js' || $srcReq === 'log')    $effSrc = $srcReq;
else                                              $effSrc = $hasJsSite ? 'js' : '';
$w = $baseW . ($effSrc !== '' ? ' AND src=?' : '');
$p = $baseP;
if ($effSrc !== '') $p[] = $effSrc;

/* 页面路径归一化：上报的 url 带 ?query（UTM、页码等），直接 GROUP BY url 会把
 * 同一页拆成多行。char(63)='?'，用字符串函数可避开 PDO 对 ? 占位符的解析歧义。 */
$pathExpr = "CASE WHEN instr(url,char(63))>0 THEN substr(url,1,instr(url,char(63))-1) ELSE url END";
/* 页面下钻：点「受访页面」某一行后所有模块都带 page=，等于用任意维度交叉看这一页。
 * 纯等值比较，不用 LIKE（URL 里的 _ 和 % 会被当成通配符）。 */
$pageReq = substr(s('page', ''), 0, 500);
if ($pageReq !== '') { $w .= " AND $pathExpr=?"; $p[] = $pageReq; }

$today = date('Y-m-d');
$yest  = date('Y-m-d', strtotime('-1 day'));

switch ($a) {
    case 'overview':
        $r  = q1("SELECT COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip,
                  COUNT(DISTINCT session_id) sessions FROM visits WHERE $w $trafficCond", $p);
        // 停留时长/跳出率只有 JS 埋点能测（日志侧 duration=0、is_bounce=1 是占位值）。
        // 这几项一律基于「不含 src 过滤」的基础条件计算，用户切到日志视图时不显示，
        // 而不是被算成 0 或 100%。没有埋点数据时返回 null，前端显示「—」。
        $jsCond = "$baseW $trafficCond AND src='js'";
        $jsCount = (int)q1("SELECT COUNT(*) c FROM visits WHERE $jsCond", $baseP)['c'];
        // 跳出率按「会话」算：只有 1 个 PV 的会话才算跳出；停留时长只取回填值 >0 的行。
        $dur = q1("SELECT ROUND(AVG(duration),0) v FROM visits WHERE $jsCond AND duration>0", $baseP)['v'];
        $bnc = q1("SELECT ROUND(100.0*SUM(CASE WHEN c=1 THEN 1 ELSE 0 END)/NULLIF(COUNT(*),0),1) v
                   FROM (SELECT session_id, COUNT(*) c FROM visits WHERE $jsCond GROUP BY session_id) x", $baseP)['v'];
        $showJs = $jsCount > 0 && $effSrc !== 'log';
        $r['avg_duration'] = ($showJs && $dur !== null) ? (int)$dur : null;
        $r['bounce_rate']  = ($showJs && $bnc !== null) ? (float)$bnc : null;
        $r['js_pv']  = $jsCount;
        $r['log_pv'] = (int)q1("SELECT COUNT(*) c FROM visits WHERE $baseW $trafficCond AND src='log'", $baseP)['c'];
        // 今日/昨日 KPI 必须跟随同一口径，否则会出现「今日双计、区间不双计」的错乱
        $dayW = 'site_id=? AND d=?' . ($effSrc !== '' ? ' AND src=?' : '');
        $tp = [$sid, $today]; $yp = [$sid, $yest];
        if ($effSrc !== '') { $tp[] = $effSrc; $yp[] = $effSrc; }
        $t = q1("SELECT COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip FROM visits WHERE $dayW $trafficCond", $tp);
        $y = q1("SELECT COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip FROM visits WHERE $dayW $trafficCond", $yp);
        $online = (int)q1('SELECT COUNT(*) c FROM live_sessions WHERE site_id=? AND ts>=?', [$sid, date('Y-m-d H:i:s', time() - 600)])['c'];
        // 在线人数只有 JS 埋点会写 live_sessions；纯日志站显示「—」而不是误导性的 0
        $st = q1("SELECT v FROM settings WHERE k='last_import_at'");
        $updated = $st ? $st['v'] : null;
        if ($effSrc === 'js') {
            $pvNote = 'PV/访客以埋点为准，访客按浏览器 localStorage 精确去重，停留时长与跳出率为真实测量。';
            $uvNote = '服务器日志另存 ' . $r['log_pv'] . ' 条，不与埋点相加，避免同一次访问被记两次；可在「数据源」切到服务器日志单独查看。';
        } elseif ($effSrc === 'log') {
            $pvNote = 'PV 只计 2xx 页面请求；静态资源、301/304 跳转与缓存校验、404、非 GET 已排除。';
            $uvNote = '日志侧访客按 IP+浏览器指纹估算，不是 cookie 精确去重；停留时长、跳出率无法从日志测得，本视图已隐藏。';
        } else {
            $pvNote = $hasJsSite
                ? '注意：当前为「全部数据源」，同一次访问会被日志与埋点各记一次，PV 会偏高，仅供对拍，不用于对外口径。'
                : 'PV 只计 2xx 页面请求；静态资源、301/304 跳转与缓存校验、404、非 GET 已排除。';
            $uvNote = '日志侧访客按 IP+浏览器指纹估算，不是 cookie 精确去重，与 IP 接近属正常。';
        }
        ok(['site' => ['id'=>$site['id'],'name'=>$site['name'],'domain'=>$site['domain']],
            'overview' => array_merge($r, [
                'pv_today'=>(int)$t['pv'], 'pv_yesterday'=>(int)$y['pv'],
                'uv_today'=>(int)$t['uv'], 'uv_yesterday'=>(int)$y['uv'],
                'ip_today'=>(int)$t['ip'], 'online'=>$showJs ? $online : null,
                'has_js'=>$showJs, 'log_only'=>!$showJs,
                'effective_src'=>$effSrc !== '' ? $effSrc : 'all',
                'has_js_site'=>$hasJsSite,
                'data_updated_at'=>$updated,
                'pv_note'=>$pvNote, 'uv_note'=>$uvNote,
            ]),
            'from'=>$from, 'to'=>$to, 'retention_days'=>(int)$site['retention_days']]);

    case 'trend':
        ok(['trend' => q("SELECT d label, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip
                          FROM visits WHERE $w $trafficCond GROUP BY d ORDER BY d", $p)]);

    case 'daily_report':
        // AVG(CASE WHEN src='js' THEN duration END) 会让日志行的 NULL 被忽略，SQLite/MySQL 通用。
        ok(['rows' => q("SELECT d, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv, COUNT(DISTINCT ip_h) ip,
                         COUNT(DISTINCT session_id) sessions,
                         SUM(CASE WHEN src='js' THEN 1 ELSE 0 END) js_pv,
                         CASE WHEN SUM(CASE WHEN src='js' AND duration>0 THEN 1 ELSE 0 END)=0 THEN NULL
                              ELSE ROUND(AVG(CASE WHEN src='js' AND duration>0 THEN duration END),0) END avg_duration,
                         CASE WHEN SUM(CASE WHEN src='js' THEN 1 ELSE 0 END)=0 THEN NULL
                              ELSE ROUND(100.0*SUM(CASE WHEN src='js' AND is_bounce=1 THEN 1 ELSE 0 END)
                                   /SUM(CASE WHEN src='js' THEN 1 ELSE 0 END),1) END bounce_rate
                         FROM visits WHERE $w $trafficCond GROUP BY d ORDER BY d DESC", $p)]);

    /* 受访页面：按去掉 ?query 后的路径聚合，避免 UTM/页码把同一页拆成多行。
     * 平均停留只统计有 duration 回填的行（时长写在该会话最后一页），
     * 因此它更接近「作为退出页时的停留」，不能当成严格的逐页停留时间。 */
    case 'pages':
        $rows = q("SELECT path url, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv,
                         ROUND(AVG(CASE WHEN duration>0 THEN duration END)) avg_duration
                  FROM (SELECT $pathExpr path, visitor_id, duration FROM visits WHERE $w $trafficCond) t
                  GROUP BY path ORDER BY pv DESC LIMIT 100", $p);
        $tot = 0; foreach ($rows as $r) $tot += (int)$r['pv'];
        foreach ($rows as &$r) $r['pct'] = $tot > 0 ? round(100.0 * (int)$r['pv'] / $tot, 1) . '%' : '0%';
        unset($r);
        ok(['rows'=>$rows, 'total_pv'=>$tot,
            'note'=>'已按路径归一化；平均停留按「该页有停留记录的行」计算，接近退出页停留，不是严格的逐页停留。']);

    case 'entry_pages':
        ok(['rows' => q("SELECT path url, COUNT(*) c FROM
                  (SELECT $pathExpr path FROM
                    (SELECT session_id,url,MIN(ts) FROM visits WHERE $w $trafficCond GROUP BY session_id) x) t
                  GROUP BY path ORDER BY c DESC LIMIT 30", $p)]);

    /* 退出页面：取每个会话最后一条 PV。SQLite 在 MIN/MAX 聚合时保留同行裸列，
     * 与 entry_pages 同款写法。平均停留在这里口径最准（时长就回填在最后一页）。 */
    case 'exit_pages':
        ok(['rows' => q("SELECT path url, COUNT(*) c,
                         ROUND(AVG(CASE WHEN duration>0 THEN duration END)) avg_duration
                  FROM (SELECT $pathExpr path, duration FROM
                    (SELECT session_id,url,duration,MAX(ts) FROM visits WHERE $w $trafficCond GROUP BY session_id) x) t
                  GROUP BY path ORDER BY c DESC LIMIT 30", $p)]);

    /* 新老访客 / 回访频次：visitor_id 存浏览器 localStorage，跨设备或清缓存会算新访客。
     * 「新访客」= 全站历史里首次访问日就落在本次查询区间内。纯聚合，不加列。 */
    case 'loyalty':
        $fromSafe = preg_replace('/[^0-9\-]/', '', $from);
        $cur = "SELECT visitor_id, COUNT(*) pv FROM visits WHERE $w $trafficCond GROUP BY visitor_id";
        $qNew = "WITH cur AS ($cur),
                       hist AS (SELECT visitor_id, MIN(d) first_d FROM visits WHERE site_id=$sid GROUP BY visitor_id)
                 SELECT CASE WHEN h.first_d >= '$fromSafe' THEN '新访客' ELSE '回访访客' END label,
                        COUNT(*) visitors, SUM(c.pv) pv
                 FROM cur c JOIN hist h ON h.visitor_id=c.visitor_id GROUP BY label";
        $qFreq = "WITH cur AS ($cur)
                  SELECT CASE WHEN pv=1 THEN '频次 1 次' WHEN pv<=5 THEN '频次 2-5 次'
                              WHEN pv<=15 THEN '频次 6-15 次' ELSE '频次 16 次以上' END label,
                         COUNT(*) visitors, SUM(pv) pv
                  FROM cur GROUP BY label ORDER BY visitors DESC";
        $newRows = q($qNew, $p);
        $rows = array_merge($newRows, q($qFreq, $p));
        $tot = 0; foreach ($newRows as $r) $tot += (int)$r['visitors'];
        foreach ($rows as &$r) $r['pct'] = $tot > 0 ? round(100.0 * (int)$r['visitors'] / $tot, 1) . '%' : '0%';
        unset($r);
        ok(['rows'=>$rows, 'total_visitors'=>$tot,
            'note'=>'新访客=历史首次访问落在本区间内；访客标识存浏览器 localStorage，换设备/无痕/清缓存会被算成新访客。频次分组会互相包含，占比分母统一取区间访客总数。']);

    /* 事件属性下钻：events.props 是 JSON，把它摊成「事件 · 属性=值」计数。
     * 只查最近 3000 条，避免全表 JSON 解析拖慢接口；漏斗/目标配置留到下一批。 */
    case 'event_props':
        $evs = q("SELECT name, props FROM events WHERE site_id=? AND d BETWEEN ? AND ? ORDER BY id DESC LIMIT 3000", [$sid,$from,$to]);
        $agg = [];
        foreach ($evs as $e) {
            $props = json_decode((string)($e['props'] ?? ''), true);
            if (!is_array($props) || !$props) continue;
            foreach ($props as $k => $v) {
                if (is_array($v) || is_object($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
                $label = $e['name'] . ' · ' . $k . '=' . substr((string)$v, 0, 60);
                $agg[$label] = ($agg[$label] ?? 0) + 1;
            }
        }
        arsort($agg);
        $rows = [];
        foreach (array_slice($agg, 0, 50, true) as $label => $c) $rows[] = ['label'=>$label, 'c'=>$c];
        ok(['rows'=>$rows, 'scanned'=>count($evs),
            'note'=>'按事件名 + 属性键值摊平计数，取最近 3000 条事件。UT.track(名称, {属性:值}) 上报的属性会在这里出现。']);

    case 'referrer':
        ok(['rows' => q("SELECT COALESCE(NULLIF(ref_domain,''),'(直接访问)') label, COUNT(*) pv FROM visits WHERE $w $trafficCond GROUP BY label ORDER BY pv DESC LIMIT 30", $p)]);

    case 'ref_kind':
        ok(['rows' => q("SELECT ref_kind label, COUNT(*) pv FROM visits WHERE $w $trafficCond GROUP BY ref_kind ORDER BY pv DESC", $p)]);

    case 'device': case 'browser': case 'os': case 'screen': case 'lang':
        ok(['rows' => q("SELECT $a label, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv FROM visits WHERE $w $trafficCond GROUP BY $a ORDER BY pv DESC LIMIT 20", $p)]);

    /* 访客类型构成：始终展示全貌，不受顶部「仅看某类」筛选影响。
     * 分类是采集当场写入的标识（外部站长的访问也由服务端代码判定，不依赖日志）。 */
    case 'traffic':
        $w2 = 'site_id=? AND d BETWEEN ? AND ?' . ($effSrc !== '' ? ' AND src=?' : '');
        $p2 = $baseP;
        if ($effSrc !== '') $p2[] = $effSrc;
        $agg = q("SELECT traffic_type type, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv
                  FROM visits WHERE $w2 GROUP BY traffic_type", $p2);
        $tot = 0;
        foreach ($agg as $r) $tot += (int)$r['pv'];
        $rows = [];
        foreach (ut_traffic_types() as $k => $label) {
            $pv = $uv = 0;
            foreach ($agg as $r) if ($r['type'] === $k) { $pv = (int)$r['pv']; $uv = (int)$r['uv']; break; }
            $rows[] = ['type'=>$k, 'label'=>$label, 'pv'=>$pv, 'uv'=>$uv,
                       'pct'=>$tot > 0 ? round(100.0 * $pv / $tot, 1) . '%' : '0%'];
        }
        ok(['rows'=>$rows, 'total_pv'=>$tot,
            'note'=>'按采集当场写入的访客类型标识统计，历史数据已按同一规则回填；只按 UA/URL 与客户端信号判断，未做 PTR 反查，伪造 UA 仍可能混入。']);

    case 'spider':
        $rows = q("SELECT ua, traffic_type, COUNT(*) c FROM visits
                   WHERE site_id=? AND d BETWEEN ? AND ? AND traffic_type<>'human'
                   GROUP BY ua, traffic_type ORDER BY c DESC LIMIT 50", [$sid,$from,$to]);
        foreach ($rows as &$r) $r['traffic_label'] = ut_traffic_label((string)$r['traffic_type']);
        unset($r);
        ok(['rows'=>$rows, 'note'=>'按统一规则分类（规则见 lib/traffic_rules.json），未做 PTR 反查辨伪，属线索不是定论。']);

    case 'ai_bots':
        // 名称细分仍按 UA 展示，但「AI / 搜索引擎」总量改用采集当场写入的类型标识，
        // 这样不带 bot 字样的 GoogleOther、ChatGPT-User 等不会再被漏掉。
        $cls = "CASE
            WHEN LOWER(ua) LIKE '%azureai-searchbot%' THEN 'AzureAI-SearchBot'
            WHEN LOWER(ua) LIKE '%gptbot%' THEN 'GPTBot'
            WHEN LOWER(ua) LIKE '%claudebot%' OR LOWER(ua) LIKE '%anthropic-ai%' THEN 'ClaudeBot'
            WHEN LOWER(ua) LIKE '%perplexitybot%' THEN 'PerplexityBot'
            WHEN LOWER(ua) LIKE '%bytespider%' THEN 'Bytespider'
            WHEN LOWER(ua) LIKE '%ccbot%' THEN 'CCBot'
            WHEN LOWER(ua) LIKE '%meta-externalagent%' OR LOWER(ua) LIKE '%facebookbot%' THEN 'meta-externalagent'
            WHEN LOWER(ua) LIKE '%amazonbot%' THEN 'Amazonbot'
            WHEN LOWER(ua) LIKE '%google-extended%' THEN 'Google-Extended'
            WHEN LOWER(ua) LIKE '%googlebot%' THEN 'Googlebot'
            WHEN LOWER(ua) LIKE '%bingbot%' THEN 'bingbot'
            WHEN LOWER(ua) LIKE '%baiduspider%' THEN 'Baiduspider'
            WHEN LOWER(ua) LIKE '%petalbot%' THEN 'PetalBot'
            WHEN LOWER(ua) LIKE '%yisouspider%' THEN 'Yisouspider'
            WHEN LOWER(ua) LIKE '%googleother%' THEN 'GoogleOther'
            WHEN LOWER(ua) LIKE '%google-inspectiontool%' THEN 'Google-InspectionTool'
            WHEN LOWER(ua) LIKE '%mediapartners%' THEN 'Mediapartners-Google'
            WHEN LOWER(ua) LIKE '%feedfetcher%' THEN 'FeedFetcher'
            WHEN LOWER(ua) LIKE '%chatgpt-user%' THEN 'ChatGPT-User'
            WHEN LOWER(ua) LIKE '%anthropic-ai%' THEN 'anthropic-ai'
            WHEN LOWER(ua) LIKE '%google-extended%' THEN 'Google-Extended'
            WHEN LOWER(ua) LIKE '%semrush%' THEN 'SemrushBot'
            WHEN LOWER(ua) LIKE '%ahrefs%' THEN 'AhrefsBot'
            WHEN LOWER(ua) LIKE '%headlesschrome%' THEN 'HeadlessChrome'
            WHEN LOWER(ua) LIKE '%curl%' THEN 'curl'
            WHEN LOWER(ua) LIKE '%wget%' THEN 'Wget'
            WHEN LOWER(ua) LIKE '%python%' THEN 'Python 客户端'
            WHEN LOWER(ua) LIKE '%masscan%' OR LOWER(ua) LIKE '%nmap%' OR LOWER(ua) LIKE '%zgrab%' THEN '扫描器'
            WHEN LOWER(ua) LIKE '%lighthouse%' OR LOWER(ua) LIKE '%pingdom%' THEN '性能 / 监控'
            ELSE '其他蜘蛛' END";
        $rows = q("SELECT $cls label, traffic_type, COUNT(*) c, COUNT(DISTINCT d) days
                  FROM visits WHERE site_id=? AND d BETWEEN ? AND ? AND traffic_type<>'human'
                  GROUP BY label, traffic_type ORDER BY c DESC", [$sid,$from,$to]);
        foreach ($rows as &$r) $r['type_label'] = ut_traffic_label((string)$r['traffic_type']);
        unset($r);
        $aiTotal = (int)q1("SELECT COUNT(*) c FROM visits WHERE site_id=? AND d BETWEEN ? AND ? AND traffic_type='ai'", [$sid,$from,$to])['c'];
        $seTotal = (int)q1("SELECT COUNT(*) c FROM visits WHERE site_id=? AND d BETWEEN ? AND ? AND traffic_type='search'", [$sid,$from,$to])['c'];
        ok(['rows'=>$rows, 'ai_total'=>$aiTotal, 'search_total'=>$seTotal,
            'note'=>'总量按统一分类标识统计；下方表格按 UA 名称细分。未做 PTR 反查辨伪，可能含伪造 UA，属线索不是定论。']);

    case 'quality':
        $rows = q("SELECT src, traffic_type, COUNT(*) c FROM visits WHERE site_id=? AND d BETWEEN ? AND ? GROUP BY src,traffic_type ORDER BY c DESC", [$sid,$from,$to]);
        foreach ($rows as &$r) $r['traffic_label'] = ut_traffic_label((string)$r['traffic_type']);
        unset($r);
        ok(['rows' => $rows]);

    case 'events':
        ok(['rows' => q("SELECT name, COUNT(*) c FROM events WHERE site_id=? AND d BETWEEN ? AND ? GROUP BY name ORDER BY c DESC LIMIT 30", [$sid,$from,$to])]);

    case 'utm':
        ok(['rows' => q("SELECT COALESCE(NULLIF(utm_source,''),'(无)') source, COALESCE(NULLIF(utm_campaign,''),'(无)') campaign, COUNT(*) pv FROM visits WHERE $w $trafficCond GROUP BY source,campaign ORDER BY pv DESC LIMIT 30", $p)]);

    case 'online':
        ok(['online' => (int)q1('SELECT COUNT(*) c FROM live_sessions WHERE site_id=? AND ts>=?', [$sid, date('Y-m-d H:i:s', time() - 600)])['c']]);

    case 'realtime_visitors':
        ok(['rows' => q('SELECT ts,url,visitor_id FROM live_sessions WHERE site_id=? AND ts>=? ORDER BY ts DESC LIMIT 50', [$sid, date('Y-m-d H:i:s', time() - 600)])]);

    case 'access':
        $rows = q("SELECT ts,d,url,title,referrer,ref_kind,device,browser,os,is_bot,traffic_type,src,duration FROM visits WHERE $w $trafficCond ORDER BY id DESC LIMIT 100", $p);
        foreach ($rows as &$r) $r['traffic_label'] = ut_traffic_label((string)($r['traffic_type'] ?? 'human'));
        unset($r);
        ok(['rows' => $rows]);

    /* 地域：按采集当场用离线 IP 库推断并存下的省市名聚合。
     * 国内按省 / 市，国外统一归到国家（避免英文州名把榜单打碎）。
     * 空值 = 开启地域前的历史、IPv6 或查不到的 IP，统一显示「未知」。 */
    case 'region':
        $by = s('by', 'province');
        if (!in_array($by, ['province', 'city', 'country'], true)) $by = 'province';
        if ($by === 'country') {
            $label = "COALESCE(NULLIF(region_country,''),'未知')";
        } elseif ($by === 'city') {
            $label = "CASE WHEN region_country='中国' THEN COALESCE(NULLIF(region_city,''),'未知') "
                   . "ELSE COALESCE(NULLIF(region_country,''),'未知') END";
        } else {
            $label = "CASE WHEN region_country='中国' THEN COALESCE(NULLIF(region_province,''),'未知') "
                   . "ELSE COALESCE(NULLIF(region_country,''),'未知') END";
        }
        $rows = q("SELECT $label label, COUNT(*) pv, COUNT(DISTINCT visitor_id) uv
                   FROM visits WHERE $w $trafficCond GROUP BY label ORDER BY pv DESC LIMIT 100", $p);
        $tot  = (int)q1("SELECT COUNT(*) c FROM visits WHERE $w $trafficCond", $p)['c'];
        $cov  = (int)q1("SELECT COUNT(*) c FROM visits WHERE $w $trafficCond AND region_country IS NOT NULL AND region_country<>''", $p)['c'];
        foreach ($rows as &$r) {
            $r['pct'] = $tot > 0 ? round(100.0 * (int)$r['pv'] / $tot, 1) . '%' : '0%';
        }
        unset($r);
        ok(['rows' => $rows, 'by' => $by, 'total_pv' => $tot, 'covered_pv' => $cov,
            'note' => '按访客 IP 用离线库推断，省级可信、市级仅供参考；开启前的数据与 IPv6 记为「未知」。']);

    case 'export':
        $rows = q("SELECT ts,d,url,referrer,ref_kind,device,browser,os,is_bot,traffic_type,src FROM visits WHERE $w $trafficCond ORDER BY id DESC LIMIT 50000", $p);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="jutongji-' . $sid . '-' . $to . '.csv"');
        $f = fopen('php://output', 'w');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['时间','日期','页面','来源','来源类型','设备','浏览器','系统','蜘蛛','访客类型','数据源']);
        foreach ($rows as $r) {
            $r['traffic_type'] = ut_traffic_label((string)($r['traffic_type'] ?? 'human'));
            fputcsv($f, array_values($r));
        }
        exit;

    default:
        fail('未知操作: ' . $a, 404);
}
