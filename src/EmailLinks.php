<?php

/**
 * Sign-in by emailed link. A link carries a random secret; the database keeps only its
 * SHA-256 hash. It works once, within TC_EMAIL_LINK_MINUTES, and opening it only shows a
 * "Sign in" button: the click signs in, so a mail scanner that fetches links can't use it up.
 *
 * Sending is capped per address, per IP address and for the whole site, so the form can't
 * be used to flood someone's inbox or the site's mail reputation. Counts live in kv_cache
 * under "maillink:..." like the lookup counts; IP addresses are stored only hashed.
 */
final class EmailLinks
{
    const PER_ADDRESS_PER_HOUR = 5;
    const PER_IP_PER_HOUR = 20;

    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public static function enabled(): bool
    {
        return (bool)TC_EMAIL_SIGNIN;
    }

    // ------------------------------------------------------------ links

    /** A new link's secret for this address (what goes in the URL). */
    public function create(string $email, int $now): string
    {
        $token = bin2hex(random_bytes(32));
        $this->db->prepare('INSERT INTO login_links (token_hash, email, expires_at) VALUES (:h, :e, :x)')
            ->execute([':h' => hash('sha256', $token), ':e' => strtolower($email), ':x' => $now + 60 * (int)TC_EMAIL_LINK_MINUTES]);
        if (random_int(1, 20) === 1) { // tidy up now and then
            $this->db->prepare('DELETE FROM login_links WHERE expires_at < :t')->execute([':t' => $now - 86400]);
        }
        return $token;
    }

    /** The address a link is for, if it can still be used; doesn't use it up. */
    public function peek(string $token, int $now): ?string
    {
        $row = $this->row($token);
        return $row && $row['used_at'] === null && (int)$row['expires_at'] >= $now ? (string)$row['email'] : null;
    }

    /**
     * Uses the link up and returns its address, or null if it's unknown, used or expired.
     * The other unused links for that address stop working too.
     */
    public function consume(string $token, int $now): ?string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $st = $this->db->prepare('UPDATE login_links SET used_at = :u WHERE token_hash = :h AND used_at IS NULL AND expires_at >= :t');
        $st->execute([':u' => gmdate('Y-m-d\TH:i:s.000\Z', $now), ':h' => hash('sha256', $token), ':t' => $now]);
        if ($st->rowCount() !== 1) { // a second click, even at the same moment, finds nothing to update
            return null;
        }
        $email = (string)$this->row($token)['email'];
        $this->db->prepare('DELETE FROM login_links WHERE email = :e AND used_at IS NULL')->execute([':e' => $email]);
        return $email;
    }

    public function forget(string $email): void
    {
        $this->db->prepare('DELETE FROM login_links WHERE email = :e')->execute([':e' => $email]);
    }

    private function row(string $token)
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $st = $this->db->prepare('SELECT email, expires_at, used_at FROM login_links WHERE token_hash = :h');
        $st->execute([':h' => hash('sha256', $token)]);
        return $st->fetch() ?: null;
    }

    // ------------------------------------------------------------ sending limits

    /**
     * Counts one request for a link to $email from $ip, or returns why it can't be sent now.
     * Requests for addresses that get no email ($sending false) count too, so hitting the
     * limit says nothing about whether an address may sign in; they don't use up the
     * site-wide allowance, which only real emails do.
     * @return string|null a message for the person, or null if it may be sent
     */
    public function spend(string $email, string $ip, int $now, bool $sending = true): ?string
    {
        $hour = gmdate('Y-m-d\TH', $now);
        $keys = [
            'a' => ['maillink:a:' . hash('sha256', strtolower($email)) . ':' . $hour, self::PER_ADDRESS_PER_HOUR],
            'i' => ['maillink:i:' . hash('sha256', $ip) . ':' . $hour, self::PER_IP_PER_HOUR],
        ];
        if ($sending) {
            $keys['s'] = ['maillink:s:' . $hour, (int)TC_EMAIL_LINKS_PER_HOUR];
        }
        $st = $this->db->prepare('SELECT CAST(value AS INTEGER) FROM kv_cache WHERE key = :k');
        foreach ($keys as $which => [$key, $cap]) {
            if ($cap <= 0) {
                continue;
            }
            $st->execute([':k' => $key]);
            if ((int)$st->fetchColumn() >= $cap) {
                return $which === 's'
                    ? 'Sign-in emails are busy right now. Try again in an hour, or sign in with Google.'
                    : 'That\'s a lot of sign-in emails. Use the newest one, or try again in an hour.';
            }
        }
        $up = $this->db->prepare("INSERT INTO kv_cache (key, value, expires_at) VALUES (:k, '1', :e)
            ON CONFLICT(key) DO UPDATE SET value = CAST(value AS INTEGER) + 1");
        foreach ($keys as [$key]) {
            $up->execute([':k' => $key, ':e' => $now + 7200]);
        }
        if (random_int(1, 50) === 1) {
            $this->db->prepare("DELETE FROM kv_cache WHERE key LIKE 'maillink:%' AND expires_at < :now")->execute([':now' => $now]);
        }
        return null;
    }

    // ------------------------------------------------------------ the message

    /**
     * Where links point: this request's own address when it is the configured site, or a
     * subdomain of TC_COOKIE_DOMAIN; otherwise TC_SITE_URL. Never a Host header alone,
     * or anyone could have a real link sent to someone pointing at their own server.
     */
    public static function siteUrl(): string
    {
        $site = rtrim((string)TC_SITE_URL, '/') . '/';
        $host = strtolower((string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        $siteHost = strtolower((string)parse_url($site, PHP_URL_HOST));
        if ($host !== '' && $host !== $siteHost && Accounts::cookieDomain() !== '') {
            $port = parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_PORT);
            return (Accounts::isHttps() ? 'https://' : 'http://') . $host . ($port ? ':' . $port : '') . Accounts::basePath();
        }
        return $site;
    }

    public static function configProblem(): ?string
    {
        if (!preg_match('~^https?://[^/\s]+~i', (string)TC_SITE_URL)) {
            return 'Email sign-in needs TC_SITE_URL, the site\'s address (e.g. https://example.com/).';
        }
        if (!Mailer::isAddress((string)TC_MAIL_FROM)) {
            return 'Email sign-in needs TC_MAIL_FROM, the address sign-in emails come from.';
        }
        return null;
    }

    /** @return array{0:string,1:string} subject and body */
    public static function message(string $link, string $siteHost): array
    {
        $minutes = (int)TC_EMAIL_LINK_MINUTES;
        $body = "Here is your link to sign in to Thing Collector at $siteHost:\n\n"
            . $link . "\n\n"
            . "It works once, for the next $minutes minutes. Open it on the device you want to sign in on.\n\n"
            . "If you didn't ask for this, you can ignore it: nobody can sign in without the link.\n";
        return ['Your Thing Collector sign-in link', $body];
    }
}
