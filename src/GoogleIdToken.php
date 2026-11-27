<?php

final class AuthException extends RuntimeException
{
}

/**
 * Verifies the ID token that "Sign in with Google" hands the browser.
 * The token is a JWT signed by Google (RS256). We check the signature against
 * Google's published certificates, then the issuer, audience and expiry.
 * No Composer libraries: just the openssl extension.
 */
final class GoogleIdToken
{
    /** @var PDO */
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * @return array verified claims: sub, email, email_verified, name, picture, ...
     * @throws AuthException if anything about the token is wrong
     */
    public function verify(string $jwt): array
    {
        if (BRICKSCAN_GOOGLE_CLIENT_ID === '') {
            throw new AuthException('Sign-in isn\'t set up yet: add a Google client ID to config.php.');
        }
        if (!function_exists('openssl_verify')) {
            throw new AuthException('This server\'s PHP is missing the openssl extension.');
        }
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new AuthException('Malformed sign-in token.');
        }
        $header = json_decode(self::b64url($parts[0]), true);
        $claims = json_decode(self::b64url($parts[1]), true);
        $sig = self::b64url($parts[2]);
        if (!is_array($header) || !is_array($claims) || $sig === '') {
            throw new AuthException('Malformed sign-in token.');
        }
        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid']) || !is_string($header['kid'])) {
            throw new AuthException('Unexpected sign-in token type.');
        }

        // Signature. Google rotates keys; if the key id is new to us, refresh once.
        $certs = $this->certs(false);
        if (!isset($certs[$header['kid']])) {
            $certs = $this->certs(true);
        }
        if (!isset($certs[$header['kid']])) {
            throw new AuthException('Sign-in token was signed with an unknown key.');
        }
        $ok = openssl_verify($parts[0] . '.' . $parts[1], $sig, $certs[$header['kid']], OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new AuthException('Sign-in token signature is invalid.');
        }

        // Claims
        $iss = $claims['iss'] ?? '';
        if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') {
            throw new AuthException('Sign-in token wasn\'t issued by Google.');
        }
        $aud = $claims['aud'] ?? '';
        if (is_array($aud) ? !in_array(BRICKSCAN_GOOGLE_CLIENT_ID, $aud, true) : $aud !== BRICKSCAN_GOOGLE_CLIENT_ID) {
            throw new AuthException('Sign-in token was issued for a different app.');
        }
        $now = time();
        $skew = 120;
        if (!isset($claims['exp']) || (int)$claims['exp'] < $now - $skew) {
            throw new AuthException('Sign-in token has expired. Please try again.');
        }
        if (isset($claims['iat']) && (int)$claims['iat'] > $now + $skew) {
            throw new AuthException('Sign-in token is from the future; check the server clock.');
        }
        if (empty($claims['sub']) || empty($claims['email'])) {
            throw new AuthException('Sign-in token has no account id or email.');
        }
        if (($claims['email_verified'] ?? false) !== true && ($claims['email_verified'] ?? '') !== 'true') {
            throw new AuthException('That Google account\'s email address isn\'t verified.');
        }
        return $claims;
    }

    /** kid => PEM certificate, cached for as long as Google says. */
    private function certs(bool $refresh): array
    {
        $st = $this->db->prepare("SELECT value, expires_at FROM kv_cache WHERE key = 'google_certs'");
        $st->execute();
        $row = $st->fetch();
        if (!$refresh && $row && (int)$row['expires_at'] > time()) {
            $d = json_decode($row['value'], true);
            if (is_array($d)) {
                return $d;
            }
        }
        try {
            $res = HttpClient::get(BRICKSCAN_GOOGLE_CERTS_URL);
        } catch (UpstreamException $e) {
            throw new AuthException('Couldn\'t reach Google to check the sign-in. Try again.');
        }
        $d = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($d) || !$d) {
            throw new AuthException('Couldn\'t load Google\'s signing keys. Try again.');
        }
        $ttl = $res['max_age'] > 0 ? min($res['max_age'], 86400) : 3600;
        $up = $this->db->prepare(
            "INSERT INTO kv_cache (key, value, expires_at) VALUES ('google_certs', :v, :e)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, expires_at = excluded.expires_at"
        );
        $up->execute([':v' => json_encode($d), ':e' => time() + $ttl]);
        return $d;
    }

    private static function b64url(string $s): string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $r === false ? '' : $r;
    }
}
