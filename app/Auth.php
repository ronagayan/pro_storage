<?php
declare(strict_types=1);

namespace App;

/**
 * Device pairing. A device is paired once with the app password and gets a
 * long-lived random token in an httpOnly cookie; only sha256(token) is stored.
 */
final class Auth
{
    public const COOKIE = 'stock_device';
    private const LIFETIME = 60 * 60 * 24 * 365 * 5; // 5 years, until revoked
    private const MAX_ATTEMPTS = 8;                  // per IP per 15 minutes
    private const WINDOW_MIN = 15;

    /** @var array<string,mixed>|null */
    private static ?array $device = null;
    private static string $rawToken = '';

    /** @return array<string,mixed>|null */
    public static function device(): ?array
    {
        if (self::$device !== null) {
            return self::$device;
        }
        $raw = (string)($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
            return null;
        }
        $row = Db::one(
            'SELECT id, name, created_at, last_seen FROM devices WHERE token_hash = ? AND revoked = 0',
            [hash('sha256', $raw)]
        );
        if ($row === null) {
            return null;
        }
        // Touch last_seen at most once a minute.
        if ($row['last_seen'] === null || strtotime((string)$row['last_seen'] . ' UTC') < time() - 60) {
            Db::run('UPDATE devices SET last_seen = ? WHERE id = ?', [now(), $row['id']]);
        }
        self::$rawToken = $raw;
        self::$device = $row;
        return $row;
    }

    public static function deviceId(): int
    {
        $d = self::device();
        if ($d === null) {
            throw new ApiError(401, 'unauthorized', 'המכשיר לא מחובר.');
        }
        return (int)$d['id'];
    }

    public static function requireDevice(): void
    {
        self::deviceId();
    }

    /** CSRF token bound to the device token; handed to the SPA by /api/me. */
    public static function csrfToken(): string
    {
        return hash_hmac('sha256', 'csrf|' . self::$rawToken, self::secret());
    }

    /** Every state-changing call: same-origin + custom header (+ CSRF token once paired). */
    public static function checkCsrf(bool $paired): void
    {
        if (Http::header('X-Requested-With') !== 'stock-app') {
            throw new ApiError(403, 'csrf', 'בקשה נדחתה (CSRF).');
        }
        $origin = Http::header('Origin');
        if ($origin !== '') {
            $host = (string)parse_url($origin, PHP_URL_HOST);
            $port = parse_url($origin, PHP_URL_PORT);
            $originHost = $port ? "$host:$port" : $host;
            $own = (string)($_SERVER['HTTP_HOST'] ?? '');
            $base = (string)parse_url((string)Config::get('base_url', ''), PHP_URL_HOST);
            if (strcasecmp($originHost, $own) !== 0 && strcasecmp($host, $base) !== 0) {
                throw new ApiError(403, 'csrf', 'בקשה נדחתה (מקור זר).');
            }
        }
        if ($paired && !hash_equals(self::csrfToken(), Http::header('X-CSRF-Token'))) {
            throw new ApiError(403, 'csrf', 'בקשה נדחתה (CSRF). רעננו את הדף.');
        }
    }

    /** @return array<string,mixed> */
    public static function pair(string $password, string $deviceName): array
    {
        $hash = (string)Config::get('app_password_hash', '');
        if ($hash === '') {
            throw new ApiError(503, 'not_configured', 'לא הוגדרה סיסמת אפליקציה ב-config.php.');
        }
        $ip = Http::ip();
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_MIN * 60);
        Db::run('DELETE FROM login_attempts WHERE ts < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
        $attempts = (int)Db::val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND ts >= ?', [$ip, $since]);
        if ($attempts >= self::MAX_ATTEMPTS) {
            throw new ApiError(429, 'too_many_attempts', 'יותר מדי ניסיונות. נסו שוב בעוד רבע שעה.');
        }
        if (!password_verify($password, $hash)) {
            Db::insert('login_attempts', ['ip' => $ip, 'ts' => now()]);
            throw new ApiError(401, 'bad_password', 'סיסמה שגויה.');
        }

        $raw = bin2hex(random_bytes(32));
        $id = Db::insert('devices', [
            'name' => $deviceName,
            'token_hash' => hash('sha256', $raw),
            'created_at' => now(),
            'last_seen' => now(),
        ]);
        self::setCookie($raw, time() + self::LIFETIME);
        self::$rawToken = $raw;
        self::$device = ['id' => $id, 'name' => $deviceName, 'created_at' => now(), 'last_seen' => now()];
        return self::$device;
    }

    public static function logout(): void
    {
        $d = self::device();
        if ($d !== null) {
            Db::run('UPDATE devices SET revoked = 1 WHERE id = ?', [$d['id']]);
        }
        self::setCookie('', time() - 3600);
        self::$device = null;
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => (bool)Config::get('cookie_secure', true),
            'httponly' => true,
            // Lax, not Strict: an NFC tap opens /t/{n} as a top-level navigation from outside.
            'samesite' => 'Lax',
        ]);
    }

    private static function secret(): string
    {
        $s = (string)Config::get('app_secret', '');
        if (strlen($s) < 32) {
            throw new ApiError(503, 'not_configured', 'app_secret חסר או קצר מדי ב-config.php.');
        }
        return $s;
    }
}
