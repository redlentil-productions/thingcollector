<?php

/**
 * Who pays for reading a photo, and what it cost. In order:
 *
 *   1. The person's own API key, if they've saved one: Anthropic bills them directly,
 *      the site charges nothing and no cap applies.
 *   2. The site's key (TC_ANTHROPIC_KEY):
 *      - with TC_PHOTO_BILLING on, paid from the person's credit: what the API charged
 *        plus TC_PHOTO_MARKUP (40%). Site admins (TC_ADMIN_EMAILS) read free.
 *      - with it off (a private copy), free, capped by TC_PHOTO_READS_PER_DAY.
 *   3. Otherwise photo reading isn't available to them.
 *
 * Every photo is written to credit_ledger, whoever paid, so people can see its cost.
 * A photo row starts as a hold for the most a photo could cost (so two photos at once
 * can't overspend), then is settled to the real cost. A photo that comes back unreadable
 * is free: the site absorbs what the API charged for it.
 */
final class PhotoBilling
{
    const MICROS = 1000000;
    /** Most input tokens a label photo plus instructions should take (a 1568 px photo is about 2,500). */
    const INPUT_ESTIMATE = 5000;
    /**
     * US dollars per million input / output tokens. TC_MODEL_PRICES in the settings file
     * overrides or adds to these. Check them when Anthropic changes prices.
     */
    const PRICES = [
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-opus-5' => [5.00, 25.00],
        'claude-opus-4-8' => [5.00, 25.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-sonnet-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50],
        'claude-fable-5-2' => [8.00, 40.00],
        'claude-fable-5-1' => [10.00, 50.00],
    ];

    /** @var PDO */
    private $db;
    /** @var int */
    private $userId;
    /** @var string */
    private $email;

    public function __construct(PDO $db, int $userId, string $email)
    {
        $this->db = $db;
        $this->userId = $userId;
        $this->email = $email;
    }

    // ------------------------------------------------------------ settings

    public static function siteKey(): string
    {
        return defined('TC_ANTHROPIC_KEY') && is_string(TC_ANTHROPIC_KEY) ? TC_ANTHROPIC_KEY : '';
    }

    public static function billingOn(): bool
    {
        return defined('TC_PHOTO_BILLING') && TC_PHOTO_BILLING === true;
    }

    public static function markup(): float
    {
        return defined('TC_PHOTO_MARKUP') ? max(0.0, (float)TC_PHOTO_MARKUP) : 0.40;
    }

    public static function model(): string
    {
        return defined('TC_PHOTO_MODEL') && TC_PHOTO_MODEL !== '' ? (string)TC_PHOTO_MODEL : 'claude-opus-5-5';
    }

    /** People can save their own keys (the site can encrypt them). */
    public static function ownKeysAllowed(): bool
    {
        return Secrets::available();
    }

    public function isAdmin(): bool
    {
        $admins = defined('TC_ADMIN_EMAILS') && is_array(TC_ADMIN_EMAILS) ? TC_ADMIN_EMAILS : [];
        foreach ($admins as $a) {
            if (strcasecmp(trim((string)$a), $this->email) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0:float,1:float} dollars per million input, output tokens */
    public static function price(string $model): array
    {
        $prices = self::PRICES;
        if (defined('TC_MODEL_PRICES') && is_array(TC_MODEL_PRICES)) {
            $prices = TC_MODEL_PRICES + $prices;
        }
        if (isset($prices[$model])) {
            return [(float)$prices[$model][0], (float)$prices[$model][1]];
        }
        // A model with no listed price (a fallback we didn't expect): charge as the dearest one.
        error_log('[ThingCollector] no price for model ' . $model . '; using the highest listed');
        $in = 0.0;
        $out = 0.0;
        foreach ($prices as $p) {
            $in = max($in, (float)$p[0]);
            $out = max($out, (float)$p[1]);
        }
        return [$in, $out];
    }

    /**
     * What the API charged, in micro-dollars, from a response's usage. With a refusal
     * fallback, usage.iterations lists each attempt with the model that ran it.
     * @param array $usage ['model' => string, 'usage' => the response's usage object]
     */
    public static function apiCost(array $usage): int
    {
        $u = is_array($usage['usage'] ?? null) ? $usage['usage'] : [];
        $parts = (is_array($u['iterations'] ?? null) && $u['iterations']) ? $u['iterations'] : [$u];
        $micros = 0.0;
        foreach ($parts as $p) {
            if (!is_array($p)) {
                continue;
            }
            list($in, $out) = self::price((string)($p['model'] ?? $usage['model'] ?? self::model()));
            $inTok = (int)($p['input_tokens'] ?? 0) + (int)($p['cache_read_input_tokens'] ?? 0) + (int)($p['cache_creation_input_tokens'] ?? 0);
            $micros += $inTok * $in + (int)($p['output_tokens'] ?? 0) * $out; // $/MTok * tokens = micro-dollars
        }
        return (int)ceil($micros);
    }

    /** What the person is charged for an API cost: plus the markup, rounded up. */
    public static function withMarkup(int $apiMicros): int
    {
        return (int)ceil($apiMicros * (1 + self::markup()));
    }

    /**
     * The most one read can cost on credit: held before reading, so a balance can't run out mid-read.
     * One label photo by default; identifying sends up to Kinds::PHOTO_MAX photos and has a longer answer.
     */
    public static function reserve(int $photos = 1, bool $identify = false): int
    {
        list($in, $out) = self::price(self::model());
        $maxOut = $identify ? LabelReader::MAX_TOKENS_IDENTIFY : LabelReader::MAX_TOKENS;
        return self::withMarkup((int)ceil(self::INPUT_ESTIMATE * max(1, $photos) * $in + $maxOut * $out));
    }

    // ------------------------------------------------------------ the person's key

    public function keyHint()
    {
        $st = $this->db->prepare('SELECT key_hint FROM user_api_keys WHERE user_id = :u');
        $st->execute([':u' => $this->userId]);
        $h = $st->fetchColumn();
        return $h === false ? null : (string)$h;
    }

    /** Their key, or null (none saved, or TC_SECRET_KEY changed since). */
    public function ownKey()
    {
        $st = $this->db->prepare('SELECT key_enc FROM user_api_keys WHERE user_id = :u');
        $st->execute([':u' => $this->userId]);
        $enc = $st->fetchColumn();
        return $enc === false ? null : Secrets::decrypt((string)$enc, $this->userId);
    }

    /** "sk-ant-…a1b2" */
    public static function hint(string $key): string
    {
        return 'sk-ant-…' . substr($key, -4);
    }

    /** Looks like an Anthropic API key (it is then checked with Anthropic before saving). */
    public static function plausibleKey(string $key): bool
    {
        return (bool)preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,250}$/', $key);
    }

    public function saveKey(string $key): void
    {
        $this->db->prepare('INSERT INTO user_api_keys (user_id, key_enc, key_hint) VALUES (:u, :e, :h)
            ON CONFLICT(user_id) DO UPDATE SET key_enc = excluded.key_enc, key_hint = excluded.key_hint, created_at = excluded.created_at')
            ->execute([':u' => $this->userId, ':e' => Secrets::encrypt($key, $this->userId), ':h' => self::hint($key)]);
    }

    public function removeKey(): void
    {
        $this->db->prepare('DELETE FROM user_api_keys WHERE user_id = :u')->execute([':u' => $this->userId]);
    }

    // ------------------------------------------------------------ credit

    public function balance(): int
    {
        $st = $this->db->prepare('SELECT COALESCE(SUM(amount_micros), 0) FROM credit_ledger WHERE user_id = :u');
        $st->execute([':u' => $this->userId]);
        return (int)$st->fetchColumn();
    }

    /**
     * Which key pays for this person's next photo.
     * @return array{mode:string,key:string} mode 'own_key', 'credit' or 'site'
     * @throws UpstreamException with what to do instead
     */
    public function payer(): array
    {
        $own = self::ownKeysAllowed() ? $this->ownKey() : null;
        if ($own !== null) {
            return ['mode' => 'own_key', 'key' => $own];
        }
        $site = self::siteKey();
        if ($site !== '') {
            if (!self::billingOn() || $this->isAdmin()) {
                return ['mode' => 'site', 'key' => $site];
            }
            if ($this->balance() >= self::reserve()) {
                return ['mode' => 'credit', 'key' => $site];
            }
            throw new UpstreamException(self::ownKeysAllowed()
                ? 'Not enough photo credit. Add credit, or your own API key, in Account.'
                : 'Not enough photo credit. Add credit in Account.');
        }
        throw new UpstreamException(self::ownKeysAllowed()
            ? 'Reading photos needs an API key. Add yours in Account.'
            : 'Reading photos isn\'t set up on this site.');
    }

    /** For the page: can this person read photos now, and how. */
    public function availability(): array
    {
        try {
            LookupLimits::checkBlocked($this->db, $this->userId, time()); // paused after blocked photos
            $p = $this->payer();
            $out = ['available' => true, 'via' => $p['mode'], 'reason' => null];
        } catch (UpstreamException $e) {
            $out = ['available' => false, 'via' => null, 'reason' => $e->getMessage()];
        }
        // Worth offering the button at all: there's some way for this person to get it working.
        $out['offered'] = $out['available'] || self::ownKeysAllowed() || self::siteKey() !== '';
        return $out;
    }

    /**
     * Start a photo: a ledger row holding the most it could cost (nothing, unless paid from
     * credit). The balance is checked again inside the same write, so photos read at the
     * same moment can't overspend.
     * @throws UpstreamException
     */
    public function hold(string $mode, ?int $collectionId, int $photos = 1, bool $identify = false): int
    {
        $amount = $mode === 'credit' ? -self::reserve($photos, $identify) : 0;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($mode === 'credit' && $this->balance() + $amount < 0) {
                throw new UpstreamException('Not enough photo credit. Add credit in Account.');
            }
            $this->db->prepare("INSERT INTO credit_ledger (user_id, entry, status, paid_by, amount_micros, model, collection_id)
                VALUES (:u, 'photo', 'hold', :p, :a, :m, :c)")
                ->execute([':u' => $this->userId, ':p' => $mode, ':a' => $amount, ':m' => self::model(), ':c' => $collectionId]);
            $id = (int)$this->db->lastInsertId();
            $this->db->exec('COMMIT');
            return $id;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Finish a photo. $note replaces the usual one (a blocked photo says why). $usage is what LabelReader saw (null if the API never answered, which
     * the API doesn't bill: the row is dropped). Only a readable photo paid from credit is
     * charged; anything else costs the person nothing.
     * @return int what the person was charged, in micro-dollars
     */
    public function settle(int $holdId, $usage, bool $readable, ?string $note = null): int
    {
        if ($usage === null) {
            $this->db->prepare("DELETE FROM credit_ledger WHERE id = :id AND user_id = :u AND status = 'hold'")
                ->execute([':id' => $holdId, ':u' => $this->userId]);
            return 0;
        }
        $st = $this->db->prepare('SELECT paid_by FROM credit_ledger WHERE id = :id AND user_id = :u');
        $st->execute([':id' => $holdId, ':u' => $this->userId]);
        $mode = (string)$st->fetchColumn();
        $cost = self::apiCost($usage);
        $charge = ($mode === 'credit' && $readable) ? self::withMarkup($cost) : 0;
        $u = is_array($usage['usage'] ?? null) ? $usage['usage'] : [];
        $this->db->prepare("UPDATE credit_ledger SET status = 'done', amount_micros = :a, api_cost_micros = :c, model = :m,
                input_tokens = :i, output_tokens = :o, note = :n WHERE id = :id AND user_id = :u")
            ->execute([
                ':a' => -$charge, ':c' => $cost, ':m' => (string)($usage['model'] ?? self::model()),
                ':i' => (int)($u['input_tokens'] ?? 0), ':o' => (int)($u['output_tokens'] ?? 0),
                ':n' => $note ?? ($readable ? null : 'Couldn\'t be read: not charged'), ':id' => $holdId, ':u' => $this->userId,
            ]);
        return $charge;
    }

    /** Recent photos and credit, newest first, for the account page and the data export. */
    public function history(int $limit = 50): array
    {
        $st = $this->db->prepare('SELECT l.id, l.entry, l.status, l.paid_by, l.amount_micros, l.api_cost_micros, l.model,
                l.input_tokens, l.output_tokens, l.note, l.created_at, c.name AS collection, c.kind
              FROM credit_ledger l LEFT JOIN collections c ON c.id = l.collection_id
             WHERE l.user_id = :u ORDER BY l.id DESC LIMIT ' . max(1, min(10000, $limit)));
        $st->execute([':u' => $this->userId]);
        return $st->fetchAll();
    }

    /**
     * An admin adds credit by hand (or takes it back, with a negative amount).
     * @throws InvalidArgumentException with a message for the admin
     */
    public static function grant(PDO $db, int $adminId, string $email, int $micros, string $note): int
    {
        if ($micros === 0 || abs($micros) > 1000 * self::MICROS) {
            throw new InvalidArgumentException('Enter an amount between -$1000 and $1000, not zero.');
        }
        $st = $db->prepare('SELECT id FROM users WHERE email = :e');
        $st->execute([':e' => trim($email)]);
        $uid = $st->fetchColumn();
        if ($uid === false) {
            throw new InvalidArgumentException('Nobody with that email address has signed in yet.');
        }
        $db->prepare("INSERT INTO credit_ledger (user_id, entry, amount_micros, note, created_by) VALUES (:u, 'grant', :a, :n, :by)")
            ->execute([':u' => (int)$uid, ':a' => $micros, ':n' => $note !== '' ? $note : null, ':by' => $adminId]);
        return (int)$uid;
    }
}
