<?php
declare(strict_types=1);
/* 聚统计 · 统一流量分类
 * ============================================================
 * 目标：把「有效访问」和「搜索引擎 / AI 大模型 / 扫描探测 / 工具监控」
 *       区别出来打标识，而不是简单过滤掉。
 *
 * 规则只在 lib/traffic_rules.json 一处维护（小写子串，不用正则），
 * 三处执行口径严格一致：
 *   1) PHP 采集：api/collect.php 用 ut_traffic_class() 写 is_bot / traffic_type
 *   2) SQL     ：ut_traffic_sql_case() 用 INSTR() 做历史数据一次性回填
 *   3) Python  ：import_logs.py 读同一个 JSON（日志只作参考，不参与主判断）
 * 用 INSTR 而不是 LIKE，是因为 _ 和 % 在 LIKE 里有通配符语义，
 * 会让 SQL 口径与 PHP strpos / Python in 不一致。
 *
 * 铁律：规则文件缺失 / 损坏时降级到内置最小规则，绝不让分类失败影响 PV 写入。
 * CLI 自测：php lib/traffic.php "Mozilla/5.0 ... GPTBot/1.0 ..." [/some/url] [sig]
 */
define('UT_TRAFFIC_FALLBACK', [
    'labels' => ['human'=>'有效访问','search'=>'搜索引擎','ai'=>'AI / 大模型',
                 'scanner'=>'扫描探测','tool'=>'工具 / 监控','other'=>'其他爬虫'],
    'order'  => ['scanner','ai','search','tool','other'],
    'exempt_ua' => ['robot-cleaner'],
    'types' => [
        'scanner' => ['ua'=>['masscan','nmap','wpscan','zgrab','sqlmap'], 'url'=>['.env','.git/','wp-','/admin']],
        'ai'      => ['ua'=>['gptbot','chatgpt-user','claudebot','anthropic-ai','perplexitybot','bytespider','ccbot','meta-externalagent','google-extended','oai-searchbot'], 'url'=>[]],
        'search'  => ['ua'=>['baiduspider','googlebot','bingbot','360spider','sogou','yisouspider','petalbot','googleother','google-inspectiontool','mediapartners','feedfetcher'], 'url'=>[]],
        'tool'    => ['ua'=>['curl','wget','python','headlesschrome','headless','lighthouse','pingdom','semrush','ahrefs'], 'url'=>[]],
        'other'   => ['ua'=>['bot','spider','crawl','slurp','archiver','crawler','+http'], 'url'=>[]],
    ],
    'client_signals' => ['webdriver','phantom','headless','ua_bot'],
]);

function ut_rules(): array {
    static $r = null;
    if ($r !== null) return $r;
    $f = __DIR__ . '/traffic_rules.json';
    $j = is_readable($f) ? json_decode((string)file_get_contents($f), true) : null;
    $r = (is_array($j) && isset($j['types'], $j['order'], $j['labels']))
        ? $j : UT_TRAFFIC_FALLBACK;
    return $r;
}

function ut_traffic_label(string $t): string {
    $m = ut_rules()['labels'] ?? [];
    return $m[$t] ?? $t;
}

function ut_traffic_types(): array {
    return ut_rules()['labels'] ?? [];
}

/** 小写子串匹配：与 Python 的 in、SQL 的 INSTR 完全等价。 */
function ut_hit(string $hay, array $needles): bool {
    if ($hay === '') return false;
    foreach ($needles as $n) {
        if ($n !== '' && strpos($hay, $n) !== false) return true;
    }
    return false;
}

/**
 * 唯一的分类入口。
 * @return array{type:string,label:string,is_bot:int,note:string}
 */
function ut_traffic_class(string $ua, string $url = '', string $sig = ''): array {
    $r = ut_rules();
    $u = strtolower($ua);
    $p = strtolower($url);
    $g = strtolower($sig);

    // 1) 豁免优先：真人 UA 偶尔含 bot/robot 字样，不能误杀
    if (ut_hit($u, $r['exempt_ua'] ?? [])) {
        return ['type'=>'human','label'=>ut_traffic_label('human'),'is_bot'=>0,'note'=>'豁免词'];
    }
    // 2) 按优先级逐类匹配（UA 为主，URL 探测路径为辅）
    foreach ($r['order'] as $t) {
        $spec = $r['types'][$t] ?? [];
        if (ut_hit($u, $spec['ua'] ?? []) || ut_hit($p, $spec['url'] ?? [])) {
            return ['type'=>$t,'label'=>ut_traffic_label($t),'is_bot'=>1,'note'=>'规则匹配'];
        }
    }
    // 3) 客户端信号只作辅助：可伪造，且 UA 已命中时不会走到这里
    if ($g !== '' && ut_hit($g, $r['client_signals'] ?? [])) {
        return ['type'=>'tool','label'=>ut_traffic_label('tool'),'is_bot'=>1,'note'=>'客户端信号'];
    }
    return ['type'=>'human','label'=>ut_traffic_label('human'),'is_bot'=>0,'note'=>''];
}

/** 向后兼容：老代码里的 is_bot($ua) 保持不变，行为改为走新分类器。 */
function ut_is_bot(string $ua, string $url = '', string $sig = ''): bool {
    return ut_traffic_class($ua, $url, $sig)['is_bot'] === 1;
}

/**
 * 生成 SQL CASE 表达式，供「历史数据一次性回填」使用。
 * 回填之后所有查询直接用 traffic_type 列，不再每次扫全表算分类。
 * INSTR 在 SQLite 与 MariaDB 都可用，且是精确子串（无通配符语义）。
 */
function ut_traffic_sql_case(string $uaCol = 'ua', string $urlCol = 'url'): string {
    $r = ut_rules();
    $lit = function ($s) { return "'" . str_replace("'", "''", $s) . "'"; };
    $cond = function ($col, $k) use ($lit) {
        return 'INSTR(LOWER(' . $col . '), ' . $lit($k) . ') > 0';
    };
    $out = 'CASE';
    foreach ($r['exempt_ua'] ?? [] as $e) {
        $out .= ' WHEN ' . $cond($uaCol, $e) . " THEN 'human'";
    }
    foreach ($r['order'] as $t) {
        $spec = $r['types'][$t] ?? [];
        $cs = [];
        foreach ($spec['ua'] ?? [] as $k)  $cs[] = $cond($uaCol, $k);
        foreach ($spec['url'] ?? [] as $k) $cs[] = $cond($urlCol, $k);
        if ($cs) $out .= ' WHEN ' . implode(' OR ', $cs) . ' THEN ' . $lit($t);
    }
    return $out . " ELSE 'human' END";
}

/* ---- CLI 自测 ---- */
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][1])) {
    $args = $_SERVER['argv'];
    if ($args[1] === '--sql') { echo ut_traffic_sql_case(), "\n"; exit; }
    if ($args[1] === '--rules') {
        $r = ut_rules();
        echo 'version=', $r['version'] ?? '?', ' labels=', json_encode($r['labels'], JSON_UNESCAPED_UNICODE), "\n";
        foreach ($r['order'] as $t) {
            echo '  ', $t, ': ', count($r['types'][$t]['ua'] ?? []), ' UA / ',
                 count($r['types'][$t]['url'] ?? []), " URL\n";
        }
        exit;
    }
    foreach (array_slice($args, 1) as $ua) {
        $c = ut_traffic_class($ua, (string)($args[2] ?? ''), (string)($args[3] ?? ''));
        echo substr($ua, 0, 90), ' => ', $c['type'], ' (', $c['label'], ') is_bot=', $c['is_bot'], "\n";
    }
}
