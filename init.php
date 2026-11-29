<?php
declare(strict_types=1);
/* 初始化数据库。仅在命令行运行：php init.php
 * 已存在管理员时不会重复创建，也不会覆盖任何数据。 */
require __DIR__ . '/config.php';

$sql = <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT UNIQUE NOT NULL,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'user',
  plan TEXT NOT NULL DEFAULT 'free',
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS sites (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  domain TEXT NOT NULL,
  site_key TEXT UNIQUE NOT NULL,
  status TEXT NOT NULL DEFAULT 'active',
  retention_days INTEGER NOT NULL DEFAULT 90,
  created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS visits (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  site_id INTEGER NOT NULL,
  visitor_id TEXT NOT NULL,
  session_id TEXT NOT NULL,
  ts TEXT NOT NULL,
  d TEXT NOT NULL,
  url TEXT, title TEXT, referrer TEXT, ref_domain TEXT, ref_kind TEXT,
  ip_h TEXT, ua TEXT, device TEXT, browser TEXT, os TEXT, screen TEXT, lang TEXT,
  is_bot INTEGER NOT NULL DEFAULT 0,
  /* 统一流量分类标识：human / search / ai / scanner / tool / other
   * 规则见 lib/traffic_rules.json；历史数据由部署脚本一次性回填。 */
  traffic_type TEXT NOT NULL DEFAULT 'human',
  duration INTEGER NOT NULL DEFAULT 0,
  is_bounce INTEGER NOT NULL DEFAULT 0,
  utm_source TEXT, utm_medium TEXT, utm_campaign TEXT,
  src TEXT NOT NULL DEFAULT 'js',
  region_country TEXT, region_province TEXT, region_city TEXT
);
CREATE INDEX IF NOT EXISTS ix_visits_site_d ON visits(site_id,d);
CREATE INDEX IF NOT EXISTS ix_visits_bot ON visits(is_bot);
CREATE INDEX IF NOT EXISTS ix_visits_traffic ON visits(site_id,d,traffic_type);
CREATE INDEX IF NOT EXISTS ix_visits_url ON visits(site_id,url);
CREATE TABLE IF NOT EXISTS events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  site_id INTEGER NOT NULL, visitor_id TEXT, ts TEXT NOT NULL, d TEXT NOT NULL,
  name TEXT NOT NULL, props TEXT, url TEXT
);
CREATE INDEX IF NOT EXISTS ix_events_site_d ON events(site_id,d);
CREATE TABLE IF NOT EXISTS live_sessions (
  site_id INTEGER NOT NULL, visitor_id TEXT NOT NULL, ts TEXT NOT NULL, url TEXT,
  UNIQUE(site_id,visitor_id)
);
CREATE TABLE IF NOT EXISTS rate_limits (k TEXT PRIMARY KEY, n INTEGER NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT);
SQL;

$pdo = db();
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
    if ($stmt !== '') $pdo->exec($stmt);
}

$n = (int)q1('SELECT COUNT(*) c FROM users')['c'];
if ($n > 0) {
    echo "数据库已就绪，现有用户 {$n} 个，不重复初始化。\n";
    echo 'DB: ' . UT_DB . "\n";
    exit;
}

$email = getenv('UT_ADMIN_EMAIL') ?: 'admin@example.com';
$pass  = getenv('UT_ADMIN_PASS') ?: substr(bin2hex(random_bytes(9)), 0, 14);
ex('INSERT INTO users(email,password_hash,role,plan,created_at) VALUES(?,?,?,?,?)',
   [$email, password_hash($pass, PASSWORD_DEFAULT), 'admin', 'pro', date('Y-m-d H:i:s')]);
echo "=== 聚统计 初始化完成 ===\nDB: " . UT_DB . "\n管理员: {$email}\n初始密码: {$pass}\n请登录后立刻修改密码。\n";
