<?php
declare(strict_types=1);

namespace App;

/** Request parsing + input validation helpers. */
final class Http
{
    /** @var array<string,mixed>|null */
    private static ?array $body = null;

    public static function method(): string
    {
        return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    public static function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($_SERVER[$key]) ? (string)$_SERVER[$key] : '';
    }

    public static function ip(): string
    {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    /** @return array<string,mixed> */
    public static function body(): array
    {
        if (self::$body === null) {
            $raw = (string)file_get_contents('php://input');
            if ($raw === '') {
                self::$body = [];
            } else {
                if (strlen($raw) > 2_000_000) {
                    throw new ApiError(413, 'too_large', 'הבקשה גדולה מדי.');
                }
                try {
                    $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new ApiError(400, 'bad_json', 'בקשה לא תקינה.');
                }
                if (!is_array($data)) {
                    throw new ApiError(400, 'bad_json', 'בקשה לא תקינה.');
                }
                self::$body = $data;
            }
        }
        return self::$body;
    }

    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    // ---- validation -------------------------------------------------------

    private static function bad(string $field): ApiError
    {
        return new ApiError(422, 'invalid_input', "שדה לא תקין: $field", ['field' => $field]);
    }

    /** @param array<string,mixed> $src */
    public static function int(array $src, string $field, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX, ?int $default = null): int
    {
        if (!array_key_exists($field, $src) || $src[$field] === null || $src[$field] === '') {
            if ($default !== null) {
                return $default;
            }
            throw self::bad($field);
        }
        $v = filter_var($src[$field], FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) {
            throw self::bad($field);
        }
        return $v;
    }

    /** @param array<string,mixed> $src */
    public static function intOrNull(array $src, string $field, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        if (!array_key_exists($field, $src) || $src[$field] === null || $src[$field] === '') {
            return null;
        }
        return self::int($src, $field, $min, $max);
    }

    /** @param array<string,mixed> $src */
    public static function str(array $src, string $field, int $maxLen = 255, bool $required = true): string
    {
        $v = $src[$field] ?? '';
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            throw self::bad($field);
        }
        $v = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? '');
        if (($required && $v === '') || mb_strlen($v) > $maxLen) {
            throw self::bad($field);
        }
        return $v;
    }

    /** @param array<string,mixed> $src */
    public static function decimal(array $src, string $field, float $min, float $max, ?float $default = null): float
    {
        if (!array_key_exists($field, $src) || $src[$field] === null || $src[$field] === '') {
            if ($default !== null) {
                return $default;
            }
            throw self::bad($field);
        }
        $v = filter_var($src[$field], FILTER_VALIDATE_FLOAT);
        if ($v === false || $v < $min || $v > $max) {
            throw self::bad($field);
        }
        return round($v, 2);
    }

    /** @param array<string,mixed> $src */
    public static function bool(array $src, string $field): bool
    {
        return filter_var($src[$field] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<string,mixed> $src */
    public static function date(array $src, string $field): string
    {
        $v = (string)($src[$field] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw self::bad($field);
        }
        return $v;
    }

    /** @param array<string,mixed> $src */
    public static function hexOrNull(array $src, string $field): ?string
    {
        $v = $src[$field] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
            throw self::bad($field);
        }
        return strtolower($v);
    }
}
