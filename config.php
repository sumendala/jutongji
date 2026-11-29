<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/traffic.php';

/* 聚统计（JuTongJi） - 全局配置与公共函数
 * 换域名主改这里：UT_DOMAIN / UT_ENDPOINT（采集脚本与页面逻辑不写死域名）。
 * 部署到你的域名后，改下面 UT_DOMAIN / UT_ENDPOINT 两处即可。
 * 若用 www / 旧域做 301 归并，注意旧采集 POST 要返回 204 静默丢弃，
 * 避免 301 把 POST 变 GET 丢掉 body。 */

define('UT_BRAND',       '聚统计（JuTongJi）');
define('UT_DOMAIN',      'your-domain.example');
define('UT_ENDPOINT',    'https://your-domain.example'); // 采集回传基址；证书签发后生效
/* 采集密钥：值必须保持不变。它参与 ip_hash() 与日志侧 visitor_id 的哈希，
 * 换一个新随机值会让历史 UV / IP 去重口径断档（同一访客被算成两个）。
 * 所以只把「值」移出源码、放到 webroot 之外 600 权限的文件，不重新生成。
 * 部署：echo -n 'CHANGE_ME_ON_INSTALL' > /path/to/utongji-data/secret.key && chmod 600 */
$utSecretFile = '/path/to/utongji-data/secret.key';
$utSecret = is_file($utSecretFile) ? trim((string)file_get_contents($utSecretFile)) : '';
/* 兜底值必须与历史一致：万一文件权限/路径出问题，宁可回退到原值也绝不能
 * 悄悄换一个新随机值——那会让同一访客被算成两个、UV/IP 口径无声断档。
 * 这个常量只用于统计哈希、不参与鉴权，源码里留字面量的风险远小于口径断档。 */
define('UT_SECRET', $utSecret !== '' ? $utSecret : 'CHANGE_ME_ON_INSTALL');
define('UT_RETENTION',   90);
/* 采集限流：每站每分钟请求数。原 120（≈2 QPS）会让稍大的站频繁 429 丢 PV，
 * 提到 600（≈10 QPS），并配合 jutongji.js 的 event_id 幂等 + 重试队列兜底。 */
define('UT_RATE_MAX',    600);
define('UT_RATE_WINDOW', 60);

/* site_key 与来源域名绑定（宽松模式）：有 Origin/Referer 且与站点登记域名不符就拒绝，
 * 浏览器不给来源时放行以免误杀。注意只能防「误用 / 串站」，挡不住刻意伪造 Origin。 */
define('UT_BIND_DOMAIN', true);
/* 套餐配额：免费版 1 站，pro 20 站，管理员不限。管理员在「账号与数据」页改 plan，
 * 暂不接在线支付——先把「有升级通道」这件事做实。 */
define('UT_PLAN_LIMITS', ['free' => 1, 'pro' => 20, 'admin' => 100000]);
/* 邮箱验证：只有存在 SMTP 配置（webroot 外的 mail.json）时才强制启用；
 * 没配就保持注册即可用，不把自用/熟人阶段卡死。配置一放上去自动生效，不用改代码。 */
define('UT_REQUIRE_EMAIL_VERIFY', is_file('/path/to/utongji-data/mail.json'));
define('UT_TERMS_VERSION', '2026-11-22');

/* ===== 注册 / 演示口径（2026-11-29 改：结束内测，不做公开 SaaS） =====
 * 对外统一口径：私有化部署与后台演示走线下咨询，不开放自助注册。
 *   UT_ALLOW_REGISTER=false -> 注册接口 + 前端所有注册入口硬关（与内测开关解耦：关公告≠开注册）
 *   UT_BETA_MODE=false      -> 前端公告条按 regconf.beta 自动隐藏，不再出现"内测/邀请制"字样
 *   UT_CONSULT_EMAIL        -> 预约后台演示 / 私有化部署咨询邮箱，前端与静态页统一使用
 * 客户要看后台：管理员按需开演示账号，或私有化部署一套给他，不走公开注册。
 */
define('UT_BETA_MODE',   false);
define('UT_BETA_NOTICE', '');
define('UT_CONSULT_EMAIL', 'you@example.com');
define('UT_ALLOW_REGISTER', false);

// 线上把数据放在 webroot 之外，本地开发退回项目 data/
$dataDir = '/path/to/utongji-data';
if (!is_dir($dataDir)) { $dataDir = dirname(__DIR__) . '/data'; }
define('UT_DATA_DIR', $dataDir);
define('UT_DB', UT_DATA_DIR . '/utongji.db');

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name('utongji_sid');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(UT_DATA_DIR)) { @mkdir(UT_DATA_DIR, 0750, true); }
    $pdo = new PDO('sqlite:' . UT_DB, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('PRAGMA synchronous=NORMAL');
    return $pdo;
}

function out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ok(array $d = []): void { out(array_merge(['ok' => true], $d)); }
function fail(string $msg, int $code = 400, array $extra = []): void {
    out(array_merge(['ok' => false, 'message' => $msg], $extra), $code);
}
function body(): array {
    $d = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($d) ? $d : [];
}
function s(string $k, $default = ''): string {
    return isset($_GET[$k]) ? (string)$_GET[$k] : (string)$default;
}
function uid(): ?int { return isset($_SESSION['uid']) ? (int)$_SESSION['uid'] : null; }

/* 邮箱验证状态存在 settings 表（k/v），避免给 users 加列——
 * sync_to_mysql.py 按 PRAGMA table_info 拼 INSERT，users 一加列北京库就会报缺列。 */
function is_verified(int $u): bool {
    return !q1('SELECT v FROM settings WHERE k=?', ['pending_verify:' . $u]);
}
function need_login(): int {
    $u = uid();
    if (!$u) fail('请先登录', 401);
    if (UT_REQUIRE_EMAIL_VERIFY && !is_verified($u)) fail('邮箱未验证，请先查收验证邮件', 403);
    return $u;
}
function plan_limit(string $plan): int {
    $l = UT_PLAN_LIMITS;
    return (int)($l[$plan] ?? $l['free']);
}
function host_norm(string $h): string {
    $h = strtolower(trim($h));
    $h = preg_replace('#^https?://#', '', $h);
    $h = preg_replace('#[:/?\#].*$#', '', $h);
    return preg_replace('/^www\./', '', (string)$h);
}
function host_from(string $u): string {
    if ($u === '') return '';
    return host_norm((string)(parse_url($u, PHP_URL_HOST) ?: ''));
}
/* domains 支持逗号分隔多个登记域名；允许精确匹配与其子域。
 * 统计站自身域名（UT_DOMAIN）始终放行：便于给自己的首页/后台埋点。 */
function host_allowed(string $host, string $domains): bool {
    $host = host_norm($host);
    if ($host === '' || $host === 'null' || $host === 'localhost' || $host === '127.0.0.1') return true;
    if ($host === UT_DOMAIN || str_ends_with($host, '.' . UT_DOMAIN)) return true;
    foreach (preg_split('/[,;\s]+/', strtolower($domains)) as $d) {
        $d = host_norm($d);
        if ($d === '') continue;
        if ($host === $d || substr($host, -strlen($d) - 1) === '.' . $d) return true;
    }
    return false;
}
function origin_host(): string {
    $h = host_from((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($h !== '') return $h;
    return host_from((string)($_SERVER['HTTP_REFERER'] ?? ''));
}
function domain_clean(string $raw): string {
    $parts = [];
    foreach (preg_split('/[,;\s]+/', strtolower(trim($raw))) as $d) {
        $d = host_norm($d);
        if ($d !== '' && preg_match('/^[a-z0-9\-\.]+$/', $d) && strpos($d, '.') !== false) $parts[] = $d;
    }
    return implode(',', array_unique($parts));
}
function my_site(int $id): array {
    $st = db()->prepare('SELECT * FROM sites WHERE id = ? AND user_id = ?');
    $st->execute([$id, need_login()]);
    $r = $st->fetch();
    if (!$r) fail('网站不存在', 404);
    return $r;
}
function q(string $sql, array $p = []): array {
    $st = db()->prepare($sql); $st->execute($p); return $st->fetchAll();
}
function q1(string $sql, array $p = []) {
    $st = db()->prepare($sql); $st->execute($p); return $st->fetch();
}
function ex(string $sql, array $p = []): void {
    $st = db()->prepare($sql); $st->execute($p);
}
function ip_hash(string $ip): string {
    return substr(hash('sha256', $ip . '|' . UT_SECRET), 0, 20);
}
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? ''); }
function rate_ok(string $key, int $max = UT_RATE_MAX, int $win = UT_RATE_WINDOW): bool {
    $now = time();
    // 只按「本 key 的窗口」重置计数：早期版本用全局 DELETE ts < now-win，
    // 一次 60 秒窗口的采集限流就会把 24 小时窗口的注册计数清掉。
    // 另留一条 24 小时兜底，清掉长期不用的孤立 key，避免表无限膨胀。
    ex('DELETE FROM rate_limits WHERE ts < ?', [$now - 86400]);
    ex('DELETE FROM rate_limits WHERE k = ? AND ts < ?', [$key, $now - $win]);
    $r = q1('SELECT n FROM rate_limits WHERE k = ?', [$key]);
    if (!$r) { ex('INSERT INTO rate_limits(k, n, ts) VALUES(?, 1, ?)', [$key, $now]); return true; }
    if ((int)$r['n'] >= $max) return false;
    ex('UPDATE rate_limits SET n = n + 1 WHERE k = ?', [$key]);
    return true;
}
/** 兼容入口：统一走 lib/traffic.php 的分类器（有效访问 / 搜索引擎 / AI 大模型 /
 *  扫描探测 / 工具监控 / 其他爬虫），规则见 lib/traffic_rules.json。
 *  传 url 与客户端信号可让扫描路径、webdriver 等参与判断；旧调用只传 UA 也能工作。 */
function is_bot(string $ua): bool {
    return ut_is_bot($ua);
}
function ref_kind(string $ref, string $host): string {
    if ($ref === '') return 'direct';
    $h = strtolower((string)(parse_url($ref, PHP_URL_HOST) ?: ''));
    if ($h === '' || str_contains($h, strtolower($host))) return 'direct';
    if (preg_match('/(baidu|google|bing|sogou|so\.com|360|shenma|sm\.cn|yandex|duckduckgo|toutiao|haosou)/i', $h)) return 'search';
    if (preg_match('/(weibo|weixin|qq\.com|douyin|zhihu|bilibili|xiaohongshu|facebook|twitter|linkedin)/i', $h)) return 'social';
    return 'external';
}
function ua_parse(string $ua): array {
    $device = 'desktop';
    if (preg_match('/mobile|android|iphone|ipod|windows phone/i', $ua)) $device = 'mobile';
    elseif (preg_match('/tablet|ipad/i', $ua)) $device = 'tablet';
    elseif (ut_traffic_class($ua)['is_bot'] === 1) $device = 'bot';
    $browser = 'other';
    foreach (['MicroMessenger' => '微信', 'Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $k => $v) {
        if (stripos($ua, $k) !== false) { $browser = $v; break; }
    }
    $os = 'other';
    foreach (['Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iOS', 'iPad' => 'iOS', 'Mac OS' => 'macOS', 'Linux' => 'Linux'] as $k => $v) {
        if (stripos($ua, $k) !== false) { $os = $v; break; }
    }
    return [$device, $browser, $os];
}
function date_range(): array {
    $to = s('to', date('Y-m-d'));
    $from = s('from', date('Y-m-d', strtotime($to . ' -29 days')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d', strtotime($to . ' -29 days'));
    return [$from, $to];
}
