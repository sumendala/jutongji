#!/bin/bash
# 在项目目录运行一次：bash deploy/install.sh（按需修改下面的 ROOT / DATA）
set -e
ROOT=$(cd "$(dirname "$0")/.." && pwd)
DATA="${UT_DATA_DIR:-$(dirname "$ROOT")/utongji-data}"

mkdir -p "$DATA"
chmod 750 "$DATA"
if [ ! -f "$DATA/secret" ]; then
  openssl rand -hex 24 | tr -d '\n' > "$DATA/secret"
  chmod 600 "$DATA/secret"
fi
SECRET=$(cat "$DATA/secret")
if grep -q 'CHANGE_ME_ON_INSTALL' "$ROOT/config.php" 2>/dev/null; then
  sed -i "s|CHANGE_ME_ON_INSTALL|$SECRET|" "$ROOT/config.php"
fi

find "$ROOT" -type d -exec chmod 755 {} \;
find "$ROOT" -type f -exec chmod 644 {} \;
# web 运行用户按你的系统调整（Debian/Ubuntu 是 www-data，CentOS/宝塔是 www）
WEB_USER="${WEB_USER:-www-data}"
if id "$WEB_USER" >/dev/null 2>&1; then
  chown -R "$WEB_USER":"$WEB_USER" "$ROOT" "$DATA"
  chown "$WEB_USER":"$WEB_USER" "$ROOT/config.php" "$DATA/secret"
fi
chmod 600 "$ROOT/config.php" "$DATA/secret"

echo "=== PHP 语法检查 ==="
find "$ROOT" -name '*.php' -print0 | xargs -0 -n1 php -l

echo "=== 初始化数据库 ==="
cd "$ROOT"
UT_ADMIN_EMAIL=admin@example.com php init.php
echo "=== 完成 ==="
