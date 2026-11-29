<?php
declare(strict_types=1);
/* 聚统计 零依赖 SMTP 发信（邮箱验证 / 告警用）。
 * 配置放在 webroot 之外：/path/to/utongji-data/mail.json，权限 600：
 * {"host":"smtp.qq.com","port":465,"secure":"ssl","user":"you@qq.com",
 *  "pass":"授权码","from":"you@qq.com","from_name":"聚统计"}
 * 配置不存在 = 未启用发信，调用方自动降级（不阻塞注册）。
 * 不用 PHPMailer / 不装扩展：fsockopen 风格的 stream_socket_client + SMTP AUTH LOGIN。 */

function ut_mail_config(): array {
    $f = '/path/to/utongji-data/mail.json';
    if (!is_file($f)) $f = dirname(__DIR__) . '/data/mail.json'; // 本地开发
    if (!is_file($f)) return [];
    $c = json_decode((string)file_get_contents($f), true);
    return is_array($c) && !empty($c['host']) && !empty($c['user']) ? $c : [];
}

function ut_mail_enabled(): bool { return ut_mail_config() !== []; }

function ut_smtp_cmd($fp, ?string $cmd, array $expect = []): string {
    if ($cmd !== null) fwrite($fp, $cmd . "\r\n");
    $buf = '';
    while (($line = fgets($fp, 515)) !== false) {
        $buf .= $line;
        // SMTP 多行响应：第 4 个字符是空格表示最后一行
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    if ($expect) {
        $code = (int)substr($buf, 0, 3);
        if (!in_array($code, $expect, true)) {
            throw new RuntimeException('SMTP 响应异常: ' . trim(substr($buf, 0, 200)));
        }
    }
    return $buf;
}

/** @return array [bool 成功, string 说明] */
function ut_send_mail(string $to, string $subject, string $html): array {
    $c = ut_mail_config();
    if (!$c) return [false, '邮件未配置'];
    $secure = strtolower((string)($c['secure'] ?? 'ssl'));
    $host = (string)$c['host'];
    $port = (int)($c['port'] ?? ($secure === 'ssl' ? 465 : 25));
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 12,
        STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return [false, "连接 SMTP 失败: $errstr ($errno)"];
    stream_set_timeout($fp, 12);
    try {
        ut_smtp_cmd($fp, null, [220]);
        $ehlo = 'localhost';
        ut_smtp_cmd($fp, 'EHLO ' . $ehlo, [250]);
        if ($secure === 'tls') {
            ut_smtp_cmd($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS 协商失败');
            }
            ut_smtp_cmd($fp, 'EHLO ' . $ehlo, [250]);
        }
        if (!empty($c['user'])) {
            ut_smtp_cmd($fp, 'AUTH LOGIN', [334]);
            ut_smtp_cmd($fp, base64_encode((string)$c['user']), [334]);
            ut_smtp_cmd($fp, base64_encode((string)$c['pass']), [235, 250]);
        }
        $from = (string)($c['from'] ?? $c['user']);
        $name = (string)($c['from_name'] ?? '聚统计');
        ut_smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
        ut_smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        ut_smtp_cmd($fp, 'DATA', [354]);
        $b64 = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $head = implode("\r\n", [
            'From: ' . $b64($name) . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $b64($subject),
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ]);
        // 透明性：正文以点开头的行要加倍
        $body = preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $html));
        fwrite($fp, $head . "\r\n\r\n" . $body . "\r\n.\r\n");
        ut_smtp_cmd($fp, null, [250]);
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return [true, '已发送'];
    } catch (Throwable $e) {
        @fclose($fp);
        return [false, $e->getMessage()];
    }
}
