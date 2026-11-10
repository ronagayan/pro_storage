<?php
declare(strict_types=1);

namespace App;

error_reporting(E_ALL);
ini_set('display_errors', '0');

define('APP_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Every warning/notice becomes an exception: the code must run clean.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

final class Config
{
    /** @var array<string,mixed>|null */
    private static ?array $data = null;

    public static function path(): ?string
    {
        $candidates = [
            getenv('STOCK_CONFIG') ?: '',
            dirname(APP_ROOT) . '/promaker-stock-config.php', // above the project folder
            APP_ROOT . '/config.php',                          // above the web root (public/)
            APP_ROOT . '/app/config.php',
        ];
        foreach ($candidates as $p) {
            if ($p !== '' && is_file($p)) {
                return $p;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$data === null) {
            $p = self::path();
            if ($p === null) {
                throw new ApiError(503, 'not_configured', 'config.php חסר. העתיקו את config.example.php ומלאו אותו.');
            }
            /** @var mixed $cfg */
            $cfg = require $p;
            if (!is_array($cfg)) {
                throw new ApiError(503, 'not_configured', 'config.php לא תקין.');
            }
            self::$data = $cfg;
            date_default_timezone_set((string)($cfg['timezone'] ?? 'Asia/Jerusalem'));
        }
        return self::$data;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $node = self::all();
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }
}

/** An error that is safe to show to the user (Hebrew message). */
final class ApiError extends \RuntimeException
{
    /** @param array<string,mixed> $extra */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}

/** UTC timestamp for DATETIME columns. */
function now(): string
{
    return gmdate('Y-m-d H:i:s');
}
