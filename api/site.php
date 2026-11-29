<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';

$u = need_login();
$a = s('a', s('action', 'list'));
switch ($a) {
    case 'list':
        ok(['sites' => q('SELECT id,name,domain,site_key,status,retention_days,created_at FROM sites WHERE user_id=? ORDER BY id', [$u])]);

    case 'add':
        $d      = body();
        $name   = trim((string)($d['name'] ?? ''));
        // 域名会被 collect.php 用来校验 Origin/Referer，填错等于把采集全挡掉。
        // 统一规范化：去协议/路径/端口/www，支持逗号分隔多个域名。
        $domain = domain_clean((string)($d['domain'] ?? ''));
        if ($name === '' || $domain === '') fail('站名和域名不能为空（域名如 example.com 或 a.com,b.com）');
        $plan = (string)(q1('SELECT plan FROM users WHERE id=?', [$u])['plan'] ?? 'free');
        $cnt  = (int)q1('SELECT COUNT(*) c FROM sites WHERE user_id=?', [$u])['c'];
        $lim  = plan_limit($plan);
        if ($cnt >= $lim) {
            fail('当前套餐（' . $plan . '）限 ' . $lim . ' 个站点，更多配额请联系管理员',
                 403, ['code' => 'PLAN_REQUIRED']);
        }
        $key = bin2hex(random_bytes(16));
        ex('INSERT INTO sites(user_id,name,domain,site_key,status,retention_days,created_at) VALUES(?,?,?,?,?,?,?)',
           [$u, $name, $domain, $key, 'active', UT_RETENTION, date('Y-m-d H:i:s')]);
        $id = (int)db()->lastInsertId();
        ok(['site' => q1('SELECT * FROM sites WHERE id=?', [$id])]);

    case 'update':
        $d   = body();
        $sid = (int)($d['id'] ?? 0);
        my_site($sid);
        $name   = trim((string)($d['name'] ?? ''));
        $domain = domain_clean((string)($d['domain'] ?? ''));
        $ret    = max(7, min(730, (int)($d['retention_days'] ?? UT_RETENTION)));
        if ($name === '' || $domain === '') fail('站名和域名不能为空');
        ex('UPDATE sites SET name=?,domain=?,retention_days=? WHERE id=?', [$name, $domain, $ret, $sid]);
        ok();

    case 'reset_key':
        $sid = (int)(body()['id'] ?? 0);
        my_site($sid);
        $key = bin2hex(random_bytes(16));
        ex('UPDATE sites SET site_key=? WHERE id=?', [$key, $sid]);
        ok(['site_key' => $key]);

    case 'delete':
        $sid = (int)(body()['id'] ?? 0);
        my_site($sid);
        foreach (['visits','events','live_sessions'] as $t) {
            ex("DELETE FROM $t WHERE site_id=?", [$sid]);
        }
        ex('DELETE FROM sites WHERE id=?', [$sid]);
        ok();

    case 'snippet':
        $sid  = (int)($_GET['site_id'] ?? 0);
        $site = my_site($sid);
        $key  = $site['site_key'];
        ok([
            'endpoint' => UT_ENDPOINT,
            // 前端「方式三」：脚本由统计服务器统一维护，改一次全站生效，不用给每个站传文件。
            'html'     => '<script async src="' . UT_ENDPOINT . '/jutongji.js" data-site-key="' . $key . '" data-endpoint="' . UT_ENDPOINT . '"></script>',
            // 前端「方式二」：通用脚本同源加载，页面里不出现第三方域名，但 data-* 仍写在 HTML 里。
            'html_same_origin' => '<script async src="/jutongji.js" data-site-key="' . $key . '" data-endpoint="' . UT_ENDPOINT . '"></script>',
            // 前端「方式一」（推荐）：站点专属 jutongji.js，siteKey/endpoint 内嵌在文件里，页面只需一行纯引用。
            'sdk_html' => '<script async src="/jutongji.js"></script>',
            'sdk_url'  => 'api/site.php?action=sdk&site_id=' . $sid,
            'note'     => 'data-endpoint 写在页面上、不写死在脚本里，换域名只需改这一处。方式一的站点专属 jutongji.js 把 Site Key 与端点内嵌在文件内，换域名或重置 Site Key 后重新下载覆盖即可，模板那行永远不用改；方式三由统计服务器统一维护脚本，改一次全站生效，但页面会出现统计服务域名。',
        ]);

    // 生成「站点专属 jutongji.js」：把配置内嵌进脚本，站长下载后传到自己网站根目录，
    // 页面只需 <script async src="/jutongji.js"></script>。配置优先级见 jutongji.js 头部注释。
    case 'sdk':
        $sid  = (int)($_GET['site_id'] ?? 0);
        $site = my_site($sid);           // 归属校验，不能越权下载别人的站点脚本
        $src  = __DIR__ . '/../jutongji.js';
        if (!is_file($src)) fail('采集脚本不存在', 500);
        $cfg = 'window.__UT_CFG__=' . json_encode(
            ['siteKey' => $site['site_key'], 'endpoint' => UT_ENDPOINT],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) . ";\n";
        header('Content-Type: application/javascript; charset=utf-8');
        header('Content-Disposition: attachment; filename="jutongji.js"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        echo $cfg . file_get_contents($src);
        exit;

    default:
        fail('未知操作', 404);
}
