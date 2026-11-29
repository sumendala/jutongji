#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""把 nginx 访问日志流式导入 聚统计（src='log'）。

口径（2026-11-21 修正，A 级实测）：
  * PV 只计 2xx 的 GET 页面请求；301/302 跳转、304 缓存校验、404、静态资源、
    POST、扫描路径全部排除。早期版本把 3xx 也算 PV，会把「/a 跳转到 /a/」
    的一次访问算成两个 PV，304 缓存校验也被算成一次浏览。
  * 蜘蛛 / AI 爬虫 / 扫描器按 lib/traffic_rules.json 统一规则判 is_bot 与 traffic_type，
    与服务端采集（lib/traffic.php）口径一致。仅 UA/URL 口径、未做 PTR 反查，属 C 级线索。
    日志只是自站的参考补充：外部站长接入时分类完全由 collect.php + jutongji.js 完成。
  * 日志侧没有 cookie：visitor_id 用 IP+UA 哈希估算，不再直接等于 ip_h
    （早期版本 UV 与 IP 结构性恒等，是假指标）。仍不等于真实独立访客。
  * 会话按「同一访客 30 分钟无活动」切分，不再按 IP+小时硬切。
幂等：重跑先清掉同区间 src='log' 记录。每 2000 行一批，跳过 >20MB 日志。
用法：python3 import_logs.py --days 30 [--dry] [--include megong.com,bugeng.com]
"""
import argparse, glob, hashlib, json, os, re, secrets, sqlite3
import os
from datetime import datetime, timedelta

LINE = re.compile(r'^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+) "([^"]*)" "([^"]*)"')
# ---- 统一流量分类（与 lib/traffic.php 共用同一份规则，日志只作参考） ----
RULE_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'lib', 'traffic_rules.json')
try:
    with open(RULE_FILE, 'r', encoding='utf-8') as _f:
        TRAFFIC = json.load(_f)
except Exception:
    TRAFFIC = {'order': [], 'exempt_ua': [], 'types': {}, 'client_signals': []}


def traffic_class(ua, url=''):
    """返回 (type, is_bot)：小写子串匹配，与 PHP ut_traffic_class / SQL INSTR 完全等价。"""
    u = (ua or '').lower()
    p = (url or '').lower()
    for e in TRAFFIC.get('exempt_ua', []):
        if e and e in u:
            return 'human', 0
    for t in TRAFFIC.get('order', []):
        spec = TRAFFIC.get('types', {}).get(t, {})
        if any(k and k in u for k in spec.get('ua', [])) or \
           any(k and k in p for k in spec.get('url', [])):
            return t, 1
    return 'human', 0


STATIC = re.compile(r'\.(css|js|mjs|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|eot|map|txt|xml|json)(\?|$)', re.I)
SCAN = re.compile(r'\.env|\.git|wp-|/api/|\.well-known|appsettings|oai_config|service_account|\.php$|\.asp|\.sql|\.bak|\.zip|/admin|\.json$', re.I)
SEARCH = re.compile(r'baidu|google|bing|sogou|so\.com|360|shenma|sm\.cn|yandex|duckduckgo|toutiao', re.I)
SOCIAL = re.compile(r'weibo|weixin|qq\.com|douyin|zhihu|bilibili|xiaohongshu|facebook|twitter|linkedin', re.I)
ERROR_LOG = re.compile(r'\.error\.log$', re.I)
SESSION_GAP = 1800  # 30 分钟无活动算新会话

INSERT = '''INSERT INTO visits(site_id,visitor_id,session_id,ts,d,url,title,referrer,ref_domain,ref_kind,
 ip_h,ua,device,browser,os,screen,lang,is_bot,traffic_type,duration,is_bounce,utm_source,utm_medium,utm_campaign,src)
 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'''


def kind(ref, host):
    if not ref or ref == '-':
        return 'direct'
    h = (ref.split('/')[2] if '://' in ref else ref.split('/')[0]).lower()
    if not h or host.lower() in h:
        return 'direct'
    if SEARCH.search(h):
        return 'search'
    if SOCIAL.search(h):
        return 'social'
    return 'external'


def ua_parse(ua):
    u = ua.lower()
    dev = 'mobile' if re.search(r'mobile|android|iphone|ipod', u) else ('tablet' if 'ipad' in u else ('bot' if traffic_class(ua)[1] else 'desktop'))
    br = 'other'
    for k, v in [('micromessenger', '微信'), ('edg/', 'Edge'), ('opr/', 'Opera'), ('firefox', 'Firefox'), ('chrome', 'Chrome'), ('safari', 'Safari')]:
        if k in u:
            br = v; break
    os_ = 'other'
    for k, v in [('windows', 'Windows'), ('android', 'Android'), ('iphone', 'iOS'), ('ipad', 'iOS'), ('mac os', 'macOS'), ('linux', 'Linux')]:
        if k in u:
            os_ = v; break
    return dev, br, os_


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--db', default=os.path.join(os.path.dirname(os.path.abspath(__file__)), 'data', 'utongji.db'))
    ap.add_argument('--logs', default='./logs/*.log')
    ap.add_argument('--days', type=int, default=30)
    ap.add_argument('--max-mb', type=float, default=20, help='跳过大于该体积的日志')
    ap.add_argument('--include', default='', help='只导入这些域名，逗号分隔')
    ap.add_argument('--secret', default='')
    ap.add_argument('--dry', action='store_true')
    a = ap.parse_args()

    secret = a.secret
    if not secret:
        p = os.path.join(os.path.dirname(a.db), 'secret')
        if os.path.isfile(p):
            secret = open(p, encoding='utf-8').read().strip()
    if not os.path.isfile(a.db):
        print('DB 不存在，请先运行 php init.php:', a.db); return

    con = sqlite3.connect(a.db)
    con.execute('PRAGMA journal_mode=WAL')
    uid = con.execute('SELECT id FROM users ORDER BY id LIMIT 1').fetchone()[0]
    existing = {r[0]: r[1] for r in con.execute('SELECT domain,id FROM sites')}
    since = (datetime.now() - timedelta(days=a.days)).strftime('%Y-%m-%d')
    include = set(x.strip() for x in a.include.split(',') if x.strip())
    if not a.dry:
        # 指定 --include 时只清这些站，避免把别的站近 N 天日志删了却没重导
        if include:
            ph = ','.join('?' * len(include))
            con.execute("DELETE FROM visits WHERE src='log' AND d>=? AND site_id IN "
                        "(SELECT id FROM sites WHERE domain IN (%s))" % ph,
                        [since] + list(include))
        else:
            con.execute("DELETE FROM visits WHERE src='log' AND d>=?", (since,))
        con.commit()

    total = 0
    report = []
    for path in sorted(glob.glob(a.logs)):
        if ERROR_LOG.search(path):
            continue
        domain = os.path.basename(path)[:-4]
        if domain.startswith('www.'):
            domain = domain[4:]
        if include and domain not in include:
            continue
        if not re.match(r'^[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}$', domain):
            continue
        mb = os.path.getsize(path) / 1048576
        if mb > a.max_mb:
            report.append('%s 跳过(%.0fMB)' % (domain, mb)); continue

        sid = existing.get(domain)
        if sid is None:
            if a.dry:
                sid = -1
            else:
                con.execute('INSERT INTO sites(user_id,name,domain,site_key,status,retention_days,created_at) VALUES(?,?,?,?,?,?,?)',
                            (uid, domain, domain, secrets.token_hex(16), 'active', 90, datetime.now().strftime('%Y-%m-%d %H:%M:%S')))
                sid = con.execute('SELECT last_insert_rowid()').fetchone()[0]
                existing[domain] = sid

        n = bots = 0
        batch = []
        sessions = {}   # visitor_id -> (last_datetime, date, session_id)，每个日志文件独立
        with open(path, encoding='utf-8', errors='ignore') as f:
            for line in f:
                m = LINE.match(line)
                if not m:
                    continue
                ip, dt, method, url, status, size, ref, ua = m.groups()
                # 只算 2xx：3xx 是跳转/缓存校验，不是一次页面浏览
                if method != 'GET' or not status.startswith('2') or STATIC.search(url):
                    continue
                try:
                    t = datetime.strptime(dt.split(' ')[0], '%d/%b/%Y:%H:%M:%S')
                except ValueError:
                    continue
                d = t.strftime('%Y-%m-%d')
                if d < since:
                    continue
                ttype, bot = traffic_class(ua, url)
                if not bot and SCAN.search(url):
                    continue
                ts = t.strftime('%Y-%m-%d %H:%M:%S')
                iph = hashlib.sha256((ip + '|' + secret).encode()).hexdigest()[:20]
                # 日志侧无 cookie，用 IP+UA 估算访客；不要再让 visitor_id == ip_h
                vid = hashlib.sha256((ip + '|' + ua + '|' + secret).encode()).hexdigest()[:20]
                prev = sessions.get(vid)
                if prev is None or prev[1] != d or (t - prev[0]).total_seconds() > SESSION_GAP:
                    sess = vid + '-' + t.strftime('%Y%m%d%H%M%S')
                else:
                    sess = prev[2]
                sessions[vid] = (t, d, sess)
                dev, br, os_ = ua_parse(ua)
                rdom = ''
                if ref and ref != '-':
                    try:
                        rdom = ref.split('/')[2]
                    except IndexError:
                        pass
                n += 1; bots += bot
                if a.dry:
                    continue
                batch.append((sid, vid, sess, ts, d,
                              url[:500], '', ref if ref != '-' else '', rdom, kind(ref if ref != '-' else '', domain),
                              iph, ua[:400], dev, br, os_, '', '', bot, ttype, 0, 1, '', '', '', 'log'))
                if len(batch) >= 2000:
                    con.executemany(INSERT, batch); batch.clear(); con.commit()
        if batch:
            con.executemany(INSERT, batch); con.commit()
        total += n
        if n:
            report.append('%s %d条(蜘蛛%d)' % (domain, n, bots))

    if not a.dry:
        # 看板据此显示「数据更新至」，避免把未完结的今日数当成全天值
        con.execute("INSERT OR REPLACE INTO settings(k,v) VALUES('last_import_at',?)",
                    (datetime.now().strftime('%Y-%m-%d %H:%M:%S'),))
    con.commit()
    # 脚本常以 root 跑，但 PHP-FPM 以 www 运行，写回后必须把 DB 归属还给 www
    try:
        import pwd
        u = pwd.getpwnam('www')
        for p in (a.db, a.db + '-wal', a.db + '-shm'):
            if os.path.exists(p):
                os.chown(p, u.pw_uid, u.pw_gid)
    except Exception:
        pass
    print('导入区间 >=', since, '| 合计', total, '条')
    for r in report:
        print('  ', r)
    print('模式:', 'DRY RUN 未写库' if a.dry else '已写入 ' + a.db)


if __name__ == '__main__':
    main()
