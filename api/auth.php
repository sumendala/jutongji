<?php
declare(strict_types=1);
require __DIR__ . '/../config.php';
require_once __DIR__ . '/mailer.php';

$a = s('a', s('action', 'me'));
switch ($a) {
    case 'me':
        $u = uid();
        if (!$u) ok(['logged_in' => false]);
        ok(['logged_in' => true,
            'user' => q1('SELECT id,email,role,plan,created_at FROM users WHERE id=?', [$u]),
            'verify_required' => UT_REQUIRE_EMAIL_VERIFY,
            'verified' => is_verified($u)]);

    /* 前端据此决定是否显示注册入口 / 预约演示入口 / 公告，开关只在这一处维护。 */
    case 'regconf':
        ok(['enabled' => UT_ALLOW_REGISTER,
            'beta' => UT_BETA_MODE,
            'notice' => UT_BETA_MODE ? UT_BETA_NOTICE : '',
            'consult_email' => UT_CONSULT_EMAIL,
            'terms_version' => UT_TERMS_VERSION,
            'verify_required' => UT_REQUIRE_EMAIL_VERIFY]);

    case 'register':
        if (!UT_ALLOW_REGISTER) fail('本站不开放自助注册。如需查看后台演示或私有化部署，请通过页面公示的联系方式咨询。', 403);
        $d      = body();
        $cap    = trim((string)($d['captcha'] ?? ''));
        $expect = (string)($_SESSION['captcha'] ?? '');
        unset($_SESSION['captcha']);
        if ($expect === '' || !hash_equals($expect, $cap)) fail('验证码错误');
        // 验证码过了才计数，防止无成本刷接口；同一 IP 24 小时最多 5 次
        if (!rate_ok('register:' . client_ip(), 5, 86400)) fail('注册过于频繁，请 24 小时后再试', 429);
        if (!($d['agree'] ?? false)) fail('请先阅读并同意《服务条款》与《隐私政策》');
        $email = strtolower(trim((string)($d['email'] ?? '')));
        $pass  = (string)($d['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail('邮箱格式不正确');
        if (strlen($pass) < 8 || strlen($pass) > 128) fail('密码需 8-128 位');
        if (!preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) fail('密码需同时包含字母和数字');
        if (q1('SELECT id FROM users WHERE email=?', [$email])) fail('该邮箱已注册', 409);
        try {
            ex('INSERT INTO users(email,password_hash,role,plan,created_at) VALUES(?,?,?,?,?)',
               [$email, password_hash($pass, PASSWORD_DEFAULT), 'user', 'free', date('Y-m-d H:i:s')]);
        } catch (PDOException $e) {
            fail('该邮箱已注册', 409); // 并发撞 UNIQUE 时给正常提示
        }
        $newUid = (int)db()->lastInsertId();
        // 注册后直接登录，省掉再输一遍
        $_SESSION['uid'] = $newUid;
        session_regenerate_id(true);

        // 邮箱验证：只有配置了 SMTP 才启用。发信失败不把账号锁死（降级为未强制验证）。
        $mailState = 'skipped';
        if (UT_REQUIRE_EMAIL_VERIFY) {
            $token = bin2hex(random_bytes(16));
            ex('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['pending_verify:' . $newUid, $token]);
            ex('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['verify:' . $token, $newUid . '|' . (time() + 86400)]);
            $link = UT_ENDPOINT . '/api/auth.php?a=verify&token=' . $token . '&html=1';
            [$sent, $why] = ut_send_mail($email, '聚统计 - 验证你的邮箱',
                '<p>你好，</p><p>请点击下面的链接完成邮箱验证（24 小时内有效）：</p>' .
                '<p><a href="' . $link . '">' . $link . '</a></p><p>聚统计（JuTongJi） · your-domain.example</p>');
            $mailState = $sent ? 'sent' : 'failed:' . $why;
            if (!$sent) {
                // 发不出去就别把用户锁在门外，管理员可在账号页重发
                ex('DELETE FROM settings WHERE k=?', ['pending_verify:' . $newUid]);
            }
        }
        ok(['message' => '注册成功，已自动登录',
            'user' => ['email' => $email, 'plan' => 'free'],
            'verify_required' => UT_REQUIRE_EMAIL_VERIFY,
            'mail' => $mailState]);

    case 'verify':
        $t = (string)($_GET['token'] ?? '');
        $r = q1('SELECT v FROM settings WHERE k=?', ['verify:' . $t]);
        $good = false;
        if ($r) {
            [$vid, $exp] = array_pad(explode('|', (string)$r['v'], 2), 2, 0);
            if ((int)$exp >= time()) {
                ex('DELETE FROM settings WHERE k=?', ['pending_verify:' . (int)$vid]);
                ex('DELETE FROM settings WHERE k=?', ['verify:' . $t]);
                $good = true;
            }
        }
        if (isset($_GET['html'])) {
            header('Content-Type: text/html; charset=utf-8');
            echo $good
                ? '<meta charset="utf-8"><p>邮箱验证成功，可以关闭本页并<a href="/data.html">进入控制台</a>。</p>'
                : '<meta charset="utf-8"><p>链接无效或已过期，请在<a href="/account.html">账号与数据</a>页重发验证邮件。</p>';
            exit;
        }
        if (!$good) fail('链接无效或已过期', 400);
        ok(['message' => '邮箱验证成功']);

    case 'resend_verify':
        $u = uid();
        if (!$u) fail('请先登录', 401);
        if (!UT_REQUIRE_EMAIL_VERIFY) fail('当前未启用邮箱验证');
        if (is_verified($u)) ok(['message' => '邮箱已验证']);
        $usr = q1('SELECT email FROM users WHERE id=?', [$u]);
        $t = bin2hex(random_bytes(16));
        ex('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['verify:' . $t, $u . '|' . (time() + 86400)]);
        $link = UT_ENDPOINT . '/api/auth.php?a=verify&token=' . $t . '&html=1';
        [$sent, $why] = ut_send_mail((string)$usr['email'], '聚统计 - 验证你的邮箱',
            '<p>请点击链接完成邮箱验证（24 小时内有效）：</p><p><a href="' . $link . '">' . $link . '</a></p>');
        if (!$sent) fail('邮件发送失败：' . $why, 500);
        ok(['message' => '验证邮件已发送']);

    case 'login':
        $d      = body();
        $cap    = trim((string)($d['captcha'] ?? ''));
        $expect = (string)($_SESSION['captcha'] ?? '');
        unset($_SESSION['captcha']);
        if ($expect === '' || !hash_equals($expect, $cap)) fail('验证码错误');
        if (!rate_ok('login:' . client_ip(), 10, 300)) fail('尝试过于频繁，请稍后再试', 429);
        $email = trim((string)($d['email'] ?? ''));
        $pass  = (string)($d['password'] ?? '');
        $r = q1('SELECT * FROM users WHERE email=?', [$email]);
        if (!$r || !password_verify($pass, $r['password_hash'])) fail('邮箱或密码错误', 401);
        $_SESSION['uid'] = (int)$r['id'];
        session_regenerate_id(true);
        ok(['message' => '登录成功', 'verified' => is_verified((int)$r['id'])]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        ok();

    case 'passwd':
        $u = need_login();
        $d = body();
        $old = (string)($d['old'] ?? '');
        $new = (string)($d['new'] ?? '');
        if (strlen($new) < 8) fail('新密码至少 8 位');
        $r = q1('SELECT password_hash FROM users WHERE id=?', [$u]);
        if (!$r || !password_verify($old, $r['password_hash'])) fail('原密码错误', 401);
        ex('UPDATE users SET password_hash=? WHERE id=?', [password_hash($new, PASSWORD_DEFAULT), $u]);
        ok(['message' => '密码已修改']);

    /* ===== 账号与数据（account.html） ===== */
    case 'account':
        $u = uid();
        if (!$u) ok(['logged_in' => false]);
        $usr = q1('SELECT id,email,role,plan,created_at FROM users WHERE id=?', [$u]);
        $cnt = (int)q1('SELECT COUNT(*) c FROM sites WHERE user_id=?', [$u])['c'];
        ok(['logged_in' => true, 'user' => $usr, 'site_count' => $cnt,
            'limit' => plan_limit((string)$usr['plan']),
            'verify_required' => UT_REQUIRE_EMAIL_VERIFY, 'verified' => is_verified($u)]);

    case 'export_sites':
        $u = uid();
        if (!$u) fail('请先登录', 401);
        $sites = q('SELECT id,name,domain,site_key,status,retention_days,created_at FROM sites WHERE user_id=? ORDER BY id', [$u]);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="jutongji-sites-' . date('Ymd') . '.json"');
        echo json_encode(['exported_at' => date('Y-m-d H:i:s'), 'brand' => UT_BRAND,
                          'endpoint' => UT_ENDPOINT, 'sites' => $sites],
                         JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;

    case 'export_all':
        $u = uid();
        if (!$u) fail('请先登录', 401);
        $ids = array_column(q('SELECT id FROM sites WHERE user_id=?', [$u]), 'id');
        $visits = $events = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $visits = q("SELECT * FROM visits WHERE site_id IN ($in) ORDER BY id DESC LIMIT 200000", $ids);
            $events = q("SELECT * FROM events WHERE site_id IN ($in) ORDER BY id DESC LIMIT 50000", $ids);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="jutongji-all-' . date('Ymd') . '.json"');
        echo json_encode(['exported_at' => date('Y-m-d H:i:s'), 'brand' => UT_BRAND,
                          'note' => 'visits 最多 20 万行、events 最多 5 万行；不含服务器原始日志',
                          'sites' => q('SELECT id,name,domain,retention_days,created_at FROM sites WHERE user_id=? ORDER BY id', [$u]),
                          'visits' => $visits, 'events' => $events],
                         JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;

    case 'delete_account':
        $u = uid();
        if (!$u) fail('请先登录', 401);
        $usr = q1('SELECT email,role FROM users WHERE id=?', [$u]);
        if ($usr['role'] === 'admin') fail('管理员账号请在服务器端处理，不走自助注销');
        if (strtolower(trim((string)(body()['confirm'] ?? ''))) !== strtolower((string)$usr['email'])) {
            fail('确认邮箱不匹配');
        }
        $ids = array_column(q('SELECT id FROM sites WHERE user_id=?', [$u]), 'id');
        foreach ($ids as $sid) {
            foreach (['visits', 'events', 'live_sessions'] as $t) ex("DELETE FROM $t WHERE site_id=?", [$sid]);
        }
        ex('DELETE FROM sites WHERE user_id=?', [$u]);
        ex('DELETE FROM users WHERE id=?', [$u]);
        ex('DELETE FROM settings WHERE k=?', ['pending_verify:' . $u]);
        // 北京冷备由 maintenance.py cleanup 的孤儿站点对账在每日清理时删除（最长 1 天）
        $_SESSION = [];
        session_destroy();
        ok(['message' => '账号及全部数据已删除', 'sites_deleted' => count($ids)]);

    /* ===== 管理员：套餐升级通道 ===== */
    case 'users':
        need_login();
        if ((q1('SELECT role FROM users WHERE id=?', [uid()])['role'] ?? '') !== 'admin') fail('无权限', 403);
        $rows = q('SELECT u.id,u.email,u.role,u.plan,u.created_at,
                   (SELECT COUNT(*) FROM sites s WHERE s.user_id=u.id) site_count
                   FROM users u ORDER BY u.id');
        ok(['users' => $rows]);

    case 'set_plan':
        need_login();
        if ((q1('SELECT role FROM users WHERE id=?', [uid()])['role'] ?? '') !== 'admin') fail('无权限', 403);
        $d = body();
        $target = (int)($d['user_id'] ?? 0);
        $plan = (string)($d['plan'] ?? '');
        if (!in_array($plan, ['free', 'pro', 'admin'], true)) fail('套餐不合法');
        if (!q1('SELECT id FROM users WHERE id=?', [$target])) fail('用户不存在', 404);
        ex('UPDATE users SET plan=? WHERE id=?', [$plan, $target]);
        ok(['message' => '套餐已更新']);

    default:
        fail('未知操作', 404);
}
