<?php
declare(strict_types=1);

namespace App;

/** JSON API front controller: /api/... */
final class Api
{
    public static function handle(): never
    {
        try {
            $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $path = '/' . trim((string)preg_replace('#^.*?/api(/index\.php)?#', '', $path), '/');
            $method = Http::method();
            if ($method !== 'GET' && $method !== 'POST') {
                throw new ApiError(405, 'method_not_allowed', 'שיטה לא נתמכת.');
            }
            Config::all();
            Http::json(self::route($method, $path));
        } catch (ApiError $e) {
            Http::json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra, $e->status);
        } catch (\Throwable $e) {
            error_log('[stock] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $debug = false;
            try {
                $debug = (bool)Config::get('debug', false);
            } catch (\Throwable) {
            }
            Http::json([
                'error' => 'server_error',
                'message' => 'שגיאת שרת. נסו שוב.',
            ] + ($debug ? ['debug' => $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()] : []), 500);
        }
    }

    private static function route(string $method, string $path): mixed
    {
        $post = $method === 'POST';
        $in = $post ? Http::body() : [];

        // ---- public (unpaired) ----
        if ($path === '/me' && !$post) {
            $d = Auth::device();
            if ($d === null) {
                return ['paired' => false];
            }
            return ['paired' => true, 'device' => ['id' => (int)$d['id'], 'name' => $d['name']], 'csrf' => Auth::csrfToken()];
        }
        if ($path === '/pair' && $post) {
            Auth::checkCsrf(false);
            $password = (string)($in['password'] ?? '');
            if ($password === '' || strlen($password) > 200) {
                throw new ApiError(401, 'bad_password', 'סיסמה שגויה.');
            }
            $name = Http::str($in, 'name', 80, false);
            $d = Auth::pair($password, $name !== '' ? $name : 'מכשיר');
            return ['paired' => true, 'device' => ['id' => (int)$d['id'], 'name' => $d['name']], 'csrf' => Auth::csrfToken()];
        }

        // ---- everything else needs a paired device ----
        Auth::requireDevice();
        if ($post) {
            Auth::checkCsrf(true);
        }
        $m = [];
        $is = static function (string $pattern) use ($path, &$m): bool {
            return preg_match('#^' . $pattern . '$#', $path, $m) === 1;
        };

        if (!$post) {
            if ($path === '/state') {
                return Warehouse::state();
            }
            if ($is('/pallets/(\d+)')) {
                return Pallets::detail((int)$m[1]);
            }
            if ($is('/tags/(\d+)')) {
                $t = Db::one('SELECT * FROM tags WHERE id = ?', [(int)$m[1]]);
                if ($t === null) {
                    throw new ApiError(404, 'tag_not_found', 'התגית לא קיימת.');
                }
                return Warehouse::tagJson($t);
            }
            if ($path === '/products') {
                return ['items' => Catalog::search((string)($_GET['q'] ?? ''), Http::intOrNull($_GET, 'brand_id', 1))];
            }
            if ($path === '/search') {
                return ['items' => Catalog::whereIs((string)($_GET['q'] ?? ''))];
            }
            if ($path === '/movements') {
                return Movements::list($_GET);
            }
            if ($path === '/devices') {
                $me = Auth::deviceId();
                return ['items' => array_map(static fn(array $d): array => [
                    'id' => (int)$d['id'],
                    'name' => $d['name'],
                    'created_at' => str_replace(' ', 'T', (string)$d['created_at']) . 'Z',
                    'last_seen' => $d['last_seen'] !== null ? str_replace(' ', 'T', (string)$d['last_seen']) . 'Z' : null,
                    'revoked' => (bool)$d['revoked'],
                    'current' => (int)$d['id'] === $me,
                ], Db::all('SELECT id, name, created_at, last_seen, revoked FROM devices ORDER BY revoked, id DESC'))];
            }
            throw new ApiError(404, 'not_found', 'לא נמצא.');
        }

        // ---- POST ----
        if ($path === '/logout') {
            Auth::logout();
            return ['ok' => true];
        }
        if ($is('/devices/(\d+)/revoke')) {
            Db::run('UPDATE devices SET revoked = 1 WHERE id = ?', [(int)$m[1]]);
            return ['ok' => true];
        }
        if ($path === '/brands') {
            return Catalog::addBrand(
                Http::str($in, 'name', 80),
                Http::int($in, 'default_weight_g', 1, 100000, 1000),
                Http::decimal($in, 'default_diameter_mm', 0.5, 10, 1.75)
            );
        }
        if ($path === '/settings') {
            $out = [];
            if (array_key_exists('threshold', $in)) {
                $out['threshold'] = (string)Http::int($in, 'threshold', 0, 1000);
            }
            foreach ($out as $k => $v) {
                Db::run('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$k, $v]);
            }
            return ['ok' => true];
        }
        if ($path === '/shipments') {
            return Shipments::create($in);
        }
        if ($is('/shipments/(\d+)/pdf')) {
            return Shipments::attachPdf((int)$m[1]);
        }
        if ($path === '/match') {
            $rows = $in['rows'] ?? null;
            if (!is_array($rows)) {
                throw new ApiError(422, 'invalid_input', 'חסרות שורות.');
            }
            return ['items' => Matching::match(Http::int($in, 'brand_id', 1), array_values($rows))];
        }
        if ($is('/tags/(\d+)/assign')) {
            $mid = Pallets::assignTag((int)$m[1], Http::int($in, 'pallet_id', 1));
            return ['movement_id' => $mid];
        }
        if ($is('/pallets/(\d+)/move')) {
            $slot = $in['slot_id'] ?? null;
            if ($slot !== null && (!is_string($slot) || !preg_match('/^[1-9]-[BT]-[A-Z]{1,2}$/', $slot))) {
                throw new ApiError(422, 'invalid_input', 'מקום לא תקין.');
            }
            return Pallets::move((int)$m[1], $slot, Http::bool($in, 'swap'));
        }
        if ($is('/pallets/(\d+)/release')) {
            return ['movement_id' => Pallets::release((int)$m[1])];
        }
        if ($is('/pallets/(\d+)/lines')) {
            $palletId = (int)$m[1];
            return Db::tx(static function () use ($in, $palletId): array {
                $productId = Http::intOrNull($in, 'product_id', 1);
                if ($productId === null) {
                    $p = Pallets::summary($palletId);
                    $ship = Db::one(
                        'SELECT s.default_weight_g, s.default_diameter_mm FROM shipments s JOIN pallets p ON p.shipment_id = s.id WHERE p.id = ?',
                        [$palletId]
                    );
                    $productId = Catalog::findOrCreateProduct(
                        Http::int($in, 'brand_id', 1, PHP_INT_MAX, (int)$p['brand_id']),
                        Http::str($in, 'material', 80),
                        Http::str($in, 'color', 120),
                        Http::int($in, 'weight_g', 1, 100000, (int)($ship['default_weight_g'] ?? 1000)),
                        Http::decimal($in, 'diameter_mm', 0.5, 10, (float)($ship['default_diameter_mm'] ?? 1.75)),
                        Http::hexOrNull($in, 'display_hex')
                    );
                }
                $mid = Pallets::addLine(
                    $palletId,
                    $productId,
                    Http::int($in, 'cartons', 1, 10000),
                    Http::int($in, 'spools_per_carton', 1, 1000)
                );
                return ['movement_id' => $mid, 'product_id' => $productId];
            });
        }
        if ($is('/lines/(\d+)/remove-carton')) {
            $dest = (string)($in['dest'] ?? 'shelf');
            return Pallets::removeCarton((int)$m[1], $dest, Http::intOrNull($in, 'to_pallet_id', 1));
        }
        if ($is('/lines/(\d+)/add-carton')) {
            return ['movement_id' => Pallets::addCarton((int)$m[1])];
        }
        if ($is('/lines/(\d+)/spools')) {
            Pallets::setSpoolsPerCarton((int)$m[1], Http::int($in, 'spools_per_carton', 1, 1000));
            return ['ok' => true];
        }
        if ($is('/movements/(\d+)/undo')) {
            return Movements::undo((int)$m[1]);
        }
        if ($is('/movements/(\d+)/redirect')) {
            return Movements::redirect((int)$m[1], (string)($in['dest'] ?? ''), Http::intOrNull($in, 'to_pallet_id', 1));
        }
        throw new ApiError(404, 'not_found', 'לא נמצא.');
    }
}
