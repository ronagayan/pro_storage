<?php
declare(strict_types=1);

/**
 * End-to-end API smoke test against a running dev server and an EMPTY, freshly installed DB.
 *   php -S 127.0.0.1:8080 -t public dev-router.php
 *   php tests/smoke.php http://127.0.0.1:8080 <app password>
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$password = $argv[2] ?? 'warehouse123';
$cookie = '';
$csrf = '';
$fails = 0;

function call(string $method, string $path, ?array $body = null, bool $withAuth = true): array
{
    global $base, $cookie, $csrf;
    $headers = ['Content-Type: application/json', 'X-Requested-With: stock-app'];
    if ($withAuth && $cookie !== '') {
        $headers[] = "Cookie: stock_device=$cookie";
        $headers[] = "X-CSRF-Token: $csrf";
    }
    $ch = curl_init($base . '/api' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_POSTFIELDS => $body !== null ? json_encode($body) : null,
    ]);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    if (preg_match('/^Set-Cookie: stock_device=([a-f0-9]{64})/mi', substr($raw, 0, $hs), $mm)) {
        $cookie = $mm[1];
    }
    return [$status, json_decode(substr($raw, $hs), true) ?? []];
}

function check(string $what, bool $ok, mixed $ctx = null): void
{
    global $fails;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . PHP_EOL;
    if (!$ok) {
        $fails++;
        if ($ctx !== null) {
            echo '       ' . json_encode($ctx, JSON_UNESCAPED_UNICODE) . PHP_EOL;
        }
    }
}

echo "auth\n";
[$s, $r] = call('GET', '/me');
check('unpaired /me', $s === 200 && $r['paired'] === false, $r);
[$s] = call('GET', '/state');
check('state requires a device (401)', $s === 401);
[$s] = call('POST', '/pair', ['password' => 'wrong', 'name' => 'x']);
check('wrong password rejected', $s === 401);
[$s, $r] = call('POST', '/pair', ['password' => $password, 'name' => 'smoke test']);
check('pairing works', $s === 200 && $cookie !== '', $r);
$csrf = $r['csrf'] ?? '';
$saved = $csrf;
$csrf = 'bad';
[$s] = call('POST', '/brands', ['name' => 'X']);
check('bad CSRF token rejected (403)', $s === 403);
$csrf = $saved;

echo "seed\n";
[$s, $st] = call('GET', '/state');
check('44 slots', count($st['slots']) === 44);
check('30 tags', count($st['tags']) === 30);
check('7 segments, corners 3 and 5', count($st['segments']) === 7
    && array_values(array_map(fn($x) => $x['id'], array_filter($st['segments'], fn($x) => $x['is_corner']))) === [3, 5]);
check('3 brands', count($st['brands']) === 3);
$tag17 = $st['tags'][16];
check('tag 17 = כחול 2', $tag17['label'] === 'כחול 2', $tag17);

echo "manual shipment\n";
[$s, $r] = call('POST', '/shipments', [
    'brand_id' => 1, 'arrival_date' => '2026-11-08',
    'pallets' => [
        ['doc_number' => '04', 'lines' => [
            ['material' => 'ABS', 'color' => 'BLACK', 'cartons' => 8, 'spools_per_carton' => 8],
            ['material' => 'PLA PLUS', 'color' => 'SMURF BLUE', 'cartons' => 8, 'spools_per_carton' => 8],
        ]],
        ['doc_number' => '05', 'lines' => [
            ['material' => 'PLA MATTE', 'color' => 'YELLOW', 'cartons' => 1, 'spools_per_carton' => 8],
        ]],
        ['doc_number' => '06', 'lines' => [
            ['material' => 'pla matte', 'color' => 'yellow', 'cartons' => 4, 'spools_per_carton' => 8],
        ]],
    ],
]);
check('shipment created with 3 pallets', $s === 200 && count($r['pallet_ids'] ?? []) === 3, $r);
[$A, $B, $C] = $r['pallet_ids'];
[$s, $p] = call('GET', "/pallets/$A");
check('pallet name format', $p['name'] === 'Profilament · 08.11.26 · משטח 04', $p['name'] ?? null);
check('pallet waiting for tag, 16 cartons', $p['status'] === 'waiting_tag' && $p['cartons_total'] === 16);
[$s] = call('POST', '/shipments', ['brand_id' => 1, 'arrival_date' => '2026-13-40', 'pallets' => []]);
check('invalid shipment rejected (422)', $s === 422);

echo "tags + slots\n";
[$s] = call('POST', "/pallets/$A/move", ['slot_id' => '3-B-FR']);
check('cannot place a pallet without a tag', $s === 409);
[$s, $r] = call('POST', '/tags/17/assign', ['pallet_id' => $A]);
check('assign tag 17 to pallet A', $s === 200, $r);
[$s] = call('POST', '/tags/17/assign', ['pallet_id' => $B]);
check('tag already taken (409)', $s === 409);
[$s, $p] = call('GET', "/pallets/$A");
check('A active in receiving, access 0.5', $p['status'] === 'active' && $p['slot_name'] === 'קליטה' && $p['access']['score'] == 0.5, $p['access'] ?? null);
call('POST', '/tags/10/assign', ['pallet_id' => $B]);
call('POST', '/tags/1/assign', ['pallet_id' => $C]);
[$s, $r] = call('POST', "/pallets/$A/move", ['slot_id' => '3-B-BR']);
$moveA = $r['movement_id'] ?? 0;
[$s, $p] = call('GET', "/pallets/$A");
check('A at 3 · תחתון · אחורי ימין, back unblocked = 1', $p['slot_name'] === '3 · תחתון · אחורי ימין' && $p['access']['score'] == 1, $p);
call('POST', "/pallets/$B/move", ['slot_id' => '3-B-FR']);
[$s, $p] = call('GET', "/pallets/$A");
check('A now blocked by front-right (3, חסום)', $p['access']['score'] == 3 && $p['access']['label'] === 'חסום', $p['access']);
[$s, $p] = call('GET', "/pallets/$B");
check('B front = 0 נגיש', $p['access']['score'] == 0 && $p['access']['label'] === 'נגיש');
[$s, $r] = call('POST', "/pallets/$C/move", ['slot_id' => '3-B-FR']);
check('occupied slot asks to swap', $s === 409 && $r['error'] === 'slot_occupied' && str_contains($r['message'], 'ירוק 1'), $r);
[$s, $r] = call('POST', "/pallets/$C/move", ['slot_id' => '5-T-M']);
[$s, $p] = call('GET', "/pallets/$C");
check('C overhead middle = 2 מלגזה', $p['slot_name'] === '5 · עליון · אמצע' && $p['access']['score'] == 2 && $p['access']['label'] === 'מלגזה', $p);
[$s, $r] = call('POST', "/pallets/$C/move", ['slot_id' => '3-B-FR', 'swap' => true]);
$swapMove = $r['movement_id'] ?? 0;
check('swap C <-> B', $s === 200 && $r['swapped_pallet_id'] === $B, $r);
[, $pb] = call('GET', "/pallets/$B");
[, $pc] = call('GET', "/pallets/$C");
check('after swap: C in 3-B-FR, B in 5-T-M', $pc['slot_id'] === '3-B-FR' && $pb['slot_id'] === '5-T-M');
[$s, $r] = call('POST', "/movements/$swapMove/undo");
[, $pb] = call('GET', "/pallets/$B");
[, $pc] = call('GET', "/pallets/$C");
check('undo swap restores both', $s === 200 && $pc['slot_id'] === '5-T-M' && $pb['slot_id'] === '3-B-FR', $r);
[$s] = call('POST', "/movements/$swapMove/undo");
check('cannot undo twice (409)', $s === 409);
[$s] = call('POST', "/movements/$moveA/undo");
[, $pa] = call('GET', "/pallets/$A");
check('undo placement -> back to receiving', $s === 200 && $pa['slot_id'] === null);
call('POST', "/pallets/$A/move", ['slot_id' => '3-B-BR']);

echo "cartons\n";
[, $pa] = call('GET', "/pallets/$A");
$line = $pa['lines'][0];
[$s, $r] = call('POST', "/lines/{$line['id']}/remove-carton", ['dest' => 'shelf']);
$m1 = $r['movement_id'] ?? 0;
check('-1 carton -> shelf (+8 spools)', $s === 200 && $r['spools'] === 8 && $r['pallet_empty'] === false, $r);
[, $pa] = call('GET', "/pallets/$A");
check('line 7 cartons, shelf 8', $pa['lines'][0]['cartons'] === 7 && $pa['lines'][0]['shelf_count'] === 8);
[$s, $r] = call('POST', "/movements/$m1/redirect", ['dest' => 'wholesale']);
[, $pa] = call('GET', "/pallets/$A");
check('redirect to wholesale: line 7, shelf back to 0', $s === 200 && $pa['lines'][0]['cartons'] === 7 && $pa['lines'][0]['shelf_count'] === 0, $r);
[$s, $r] = call('POST', "/lines/{$line['id']}/remove-carton", ['dest' => 'pallet', 'to_pallet_id' => $B]);
[, $pb] = call('GET', "/pallets/$B");
check('carton to another pallet creates the line there', $s === 200 && count($pb['lines']) === 2 && $pb['cartons_total'] === 2, $pb['lines'] ?? null);
[$s, $r2] = call('POST', "/movements/{$r['movement_id']}/undo");
[, $pb] = call('GET', "/pallets/$B");
[, $pa] = call('GET', "/pallets/$A");
check('undo carton_to_pallet', $s === 200 && $pb['cartons_total'] === 1 && $pa['lines'][0]['cartons'] === 7, [$pa['lines'][0]['cartons'], $pb['cartons_total']]);
[$s] = call('POST', "/lines/{$line['id']}/add-carton");
[, $pa] = call('GET', "/pallets/$A");
$before = $pa['lines'][0]['cartons'];
check('+1 carton', $s === 200);
[$s, $r] = call('POST', "/pallets/$A/lines", ['material' => 'PETG', 'color' => 'Clear', 'cartons' => 2, 'spools_per_carton' => 10]);
[, $pa] = call('GET', "/pallets/$A");
check('+ add product to pallet', $s === 200 && count($pa['lines']) === 3, $r);

echo "empty pallet -> release\n";
[, $pb] = call('GET', "/pallets/$B");
$bl = array_values(array_filter($pb['lines'], fn($l) => $l['cartons'] > 0))[0];
[$s, $r] = call('POST', "/lines/{$bl['id']}/remove-carton", ['dest' => 'shelf']);
check('last carton reports pallet_empty', $s === 200 && $r['pallet_empty'] === true, $r);
$lastCarton = $r['movement_id'];
[$s] = call('POST', "/lines/{$bl['id']}/remove-carton", ['dest' => 'shelf']);
check('cannot go below 0 cartons (409)', $s === 409);
[$s, $r] = call('POST', "/pallets/$B/release");
$rel = $r['movement_id'] ?? 0;
[, $st] = call('GET', '/state');
check('release frees tag 10 and slot 3-B-FR', $s === 200 && $st['tags'][9]['pallet_id'] === null
    && !in_array('3-B-FR', array_column($st['pallets'], 'slot_id'), true));
[, $pa] = call('GET', "/pallets/$A");
check('A unblocked again (1)', $pa['access']['score'] == 1);
[$s] = call('POST', "/movements/$lastCarton/undo");
check('carton undo refused while pallet is archived (409)', $s === 409);
[$s] = call('POST', "/movements/$rel/undo");
[, $pb] = call('GET', "/pallets/$B");
check('undo release: active again with tag and slot', $s === 200 && $pb['status'] === 'active' && $pb['tag']['id'] === 10 && $pb['slot_id'] === '3-B-FR', $pb);

echo "journal + search\n";
[$s, $j] = call('GET', '/movements');
check('journal newest first', $s === 200 && count($j['items']) > 10 && $j['items'][0]['id'] > $j['items'][1]['id']);
[$s, $j] = call('GET', '/movements?type=pallet_move');
check('journal filter by type', $s === 200 && count(array_unique(array_column($j['items'], 'type'))) === 1);
[$s, $r] = call('GET', '/search?q=' . urlencode('yellow matte'));
check('search finds PLA MATTE YELLOW on a pallet', $s === 200 && count($r['items']) === 1 && count($r['items'][0]['pallets']) >= 1, $r);

echo "matching (PDF intake)\n";
$m = fn(array $rows) => call('POST', '/match', ['brand_id' => 1, 'rows' => $rows])[1]['items'] ?? [];
$r = $m([['material' => 'pla plus', 'color' => 'smurf  blue']]);
check('identical text matches automatically (exact)', ($r[0]['via'] ?? null) === 'exact' && $r[0]['auto']['color'] === 'SMURF BLUE', $r);
$r = $m([['material' => 'PLA PLUS', 'color' => 'SMARF BLUE'], ['material' => 'PLA+', 'color' => 'Smurf-Blue'], ['material' => 'PC', 'color' => 'BLACK']]);
$top = $r[0]['suggestions'][0] ?? null;
check('typo SMARF is suggested, not auto-matched', $r[0]['auto'] === null && $top && $top['kind'] === 'product' && $top['product']['color'] === 'SMURF BLUE' && $top['score'] > 0.8, $r[0]);
check('"PLA+ Smurf-Blue" normalizes to the same product', ($r[1]['via'] ?? null) === 'exact', $r[1]);
check('PC BLACK does not auto-match ABS BLACK', $r[2]['auto'] === null, $r[2]);
$smurfId = $top['product']['id'] ?? 0;
[$s, $r] = call('POST', '/shipments', ['source' => 'pdf', 'brand_id' => 1, 'arrival_date' => '2026-11-09', 'pallets' => [[
    'doc_number' => '11', 'lines' => [
        ['material' => 'PLA PLUS', 'color' => 'SMARF BLUE', 'cartons' => 2, 'spools_per_carton' => 8, 'product_id' => $smurfId, 'alias_text' => 'PLA PLUS SMARF BLUE'],
        ['material' => 'PLA PLUS', 'color' => 'SMURF BLUE', 'cartons' => 3, 'spools_per_carton' => 8, 'alias_text' => 'PLA PLUS SMURF BLUE'],
        ['material' => 'PA CARBON CORE', 'color' => 'BLACK', 'cartons' => 1, 'spools_per_carton' => 4, 'not_on_site' => true, 'alias_text' => 'PA CARBON CORE BLACK'],
    ],
]]]);
check('PDF-source shipment saved', $s === 200, $r);
[, $pp] = call('GET', '/pallets/' . ($r['pallet_ids'][0] ?? 0));
check('two rows of the same product merge into one line (5 cartons)', count($pp['lines']) === 2 && max(array_column($pp['lines'], 'cartons')) === 5, $pp['lines'] ?? null);
$r = $m([['material' => 'PLA PLUS', 'color' => 'SMARF BLUE'], ['material' => 'PLA PLUS', 'color' => 'SMARF BLUE', 'weight_g' => 5000]]);
check('manual pick remembered as alias', ($r[0]['via'] ?? null) === 'alias' && $r[0]['auto']['id'] === $smurfId, $r[0]);
check('alias is not applied to a different weight', $r[1]['auto'] === null && count($r[1]['suggestions']) > 0, $r[1]);
[, $r] = call('GET', '/products?q=' . urlencode('carbon core'));
check('"not on site" product flagged', count($r['items']) === 1 && $r['items'][0]['not_on_site'] === true, $r);
[$s] = call('POST', '/shipments', ['source' => 'pdf', 'brand_id' => 2, 'arrival_date' => '2026-11-09', 'pallets' => [['doc_number' => '1', 'lines' => [
    ['material' => 'X', 'color' => 'Y', 'cartons' => 1, 'spools_per_carton' => 1, 'product_id' => $smurfId]]]]]);
check('product of another brand rejected (422)', $s === 422);

echo "devices\n";
[$s, $r] = call('GET', '/devices');
$me = array_values(array_filter($r['items'], fn($d) => $d['current']))[0]['id'];
[$s] = call('POST', "/devices/$me/revoke");
[$s2] = call('GET', '/state');
check('revoked device is locked out', $s === 200 && $s2 === 401);

echo $fails === 0 ? "\nALL PASSED\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
