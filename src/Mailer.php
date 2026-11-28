<?php

final class MailException extends RuntimeException
{
}

/**
 * Sends one plain-text email. TC_MAIL_TRANSPORT picks how:
 *   'mail' - PHP's mail(), which most shared hosts set up already
 *   'smtp' - a mailbox's SMTP server (TC_SMTP_*), usually better at reaching inboxes
 *   'log'  - writes the message to the PHP error log instead; for local testing only
 */
final class Mailer
{
    /** @throws MailException */
    public static function send(string $to, string $subject, string $body): void
    {
        $from = (string)TC_MAIL_FROM;
        if (!self::isAddress($to) || !self::isAddress($from)) {
            throw new MailException('Email sign-in needs a valid TC_MAIL_FROM address and recipient.');
        }
        $subject = self::oneLine($subject);
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        switch (TC_MAIL_TRANSPORT) {
            case 'log':
                error_log("[ThingCollector] email to $to: $subject\n$body");
                return;
            case 'smtp':
                self::smtp($to, $subject, $body);
                return;
            case 'mail':
                $headers = self::headers($to, $subject, false);
                // -f sets the envelope sender, so bounces and SPF checks use our own address.
                if (!mail($to, self::encodeHeader($subject), self::wrap($body), implode("\r\n", $headers), '-f' . $from)) {
                    throw new MailException('The server\'s mail() refused the message.');
                }
                return;
            default:
                throw new MailException('TC_MAIL_TRANSPORT must be mail, smtp or log.');
        }
    }

    public static function isAddress(string $s): bool
    {
        return strlen($s) <= 254 && !preg_match('/[\r\n<>,;"]/', $s) && filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Header lines. $full adds the To and Subject lines that mail() adds by itself. */
    public static function headers(string $to, string $subject, bool $full): array
    {
        $name = self::oneLine((string)TC_MAIL_FROM_NAME);
        $from = (string)TC_MAIL_FROM;
        $h = [];
        if ($full) {
            $h[] = 'Date: ' . date('r');
            $h[] = 'To: <' . $to . '>';
            $h[] = 'Subject: ' . self::encodeHeader($subject);
        }
        $h[] = 'From: ' . ($name !== '' ? self::encodeHeader($name) . ' ' : '') . '<' . $from . '>';
        $h[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . '>';
        $h[] = 'MIME-Version: 1.0';
        $h[] = 'Content-Type: text/plain; charset=UTF-8';
        $h[] = 'Content-Transfer-Encoding: 8bit';
        $h[] = 'Auto-Submitted: auto-generated';
        return $h;
    }

    private static function oneLine(string $s): string
    {
        return trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s));
    }

    private static function encodeHeader(string $s): string
    {
        return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    }

    /** Lines under SMTP's 998-character limit, with CRLF endings. */
    private static function wrap(string $body): string
    {
        $lines = [];
        foreach (explode("\n", $body) as $line) {
            $lines[] = strlen($line) > 900 ? wordwrap($line, 900, "\r\n", true) : $line;
        }
        return implode("\r\n", $lines);
    }

    // ------------------------------------------------------------ SMTP

    /** @throws MailException */
    private static function smtp(string $to, string $subject, string $body): void
    {
        $host = (string)TC_SMTP_HOST;
        $port = (int)TC_SMTP_PORT;
        $secure = strtolower((string)TC_SMTP_SECURE); // 'ssl' (port 465) or 'tls' (STARTTLS, port 587)
        if ($host === '' || $port <= 0 || !in_array($secure, ['ssl', 'tls'], true)) {
            throw new MailException('SMTP needs TC_SMTP_HOST, TC_SMTP_PORT and TC_SMTP_SECURE (ssl or tls).');
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr,
            (float)TC_HTTP_CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new MailException("Couldn't connect to the SMTP server: $errstr");
        }
        stream_set_timeout($fp, (int)TC_HTTP_TIMEOUT);
        try {
            $self = (string)(parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST) ?: 'localhost');
            self::expect($fp, 220);
            self::cmd($fp, 'EHLO ' . $self, 250);
            if ($secure === 'tls') {
                self::cmd($fp, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new MailException('The SMTP server\'s secure connection failed.');
                }
                self::cmd($fp, 'EHLO ' . $self, 250);
            }
            if ((string)TC_SMTP_USER !== '') {
                self::cmd($fp, 'AUTH LOGIN', 334);
                self::cmd($fp, base64_encode((string)TC_SMTP_USER), 334, true);
                self::cmd($fp, base64_encode((string)TC_SMTP_PASSWORD), 235, true);
            }
            self::cmd($fp, 'MAIL FROM:<' . TC_MAIL_FROM . '>', 250);
            self::cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
            self::cmd($fp, 'DATA', 354);
            $msg = implode("\r\n", self::headers($to, $subject, true)) . "\r\n\r\n" . self::wrap($body);
            $msg = preg_replace('/^\./m', '..', $msg); // dot-stuffing
            self::cmd($fp, $msg . "\r\n.", 250);
            fwrite($fp, "QUIT\r\n");
        } finally {
            fclose($fp);
        }
    }

    /** @param int|int[] $want */
    private static function cmd($fp, string $line, $want, bool $secret = false): void
    {
        if (fwrite($fp, $line . "\r\n") === false) {
            throw new MailException('Lost the connection to the SMTP server.');
        }
        self::expect($fp, $want, $secret ? '(login)' : strtok($line, "\r\n"));
    }

    /** @param int|int[] $want */
    private static function expect($fp, $want, string $after = 'connecting'): void
    {
        $reply = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') { // last line of a multi-line reply
                break;
            }
        }
        $code = (int)substr($reply, 0, 3);
        if (!in_array($code, (array)$want, true)) {
            $what = strlen($after) > 40 ? substr($after, 0, 40) . '...' : $after;
            throw new MailException('SMTP server refused (' . $what . '): ' . trim($reply));
        }
    }
}
