<?php
declare(strict_types=1);

namespace App;

final class Shipments
{
    private const MAX_PDF_BYTES = 15 * 1024 * 1024;

    /**
     * Create a shipment with its pallets and lines. Pallets start as waiting_tag.
     * Used by the manual form and by the PDF intake (source = "pdf").
     *
     * A line resolves to a product in this order:
     *   product_id                      -> an existing product picked in the matching screen
     *   woo_product_id (+ variation)    -> the product linked to that store item, created if missing
     *   otherwise                       -> find-or-create by brand + material + color + weight + diameter
     *                                      (not_on_site = true marks a newly created product)
     * alias_text (the text as printed in the document) is remembered for the next shipment.
     *
     * @param array<string,mixed> $in
     * @return array{shipment_id: int, pallet_ids: array<int,int>}
     */
    public static function create(array $in): array
    {
        $brandId = Http::int($in, 'brand_id', 1);
        $date = Http::date($in, 'arrival_date');
        $brand = Db::one('SELECT * FROM brands WHERE id = ?', [$brandId]);
        if ($brand === null) {
            throw new ApiError(404, 'brand_not_found', 'המותג לא נמצא.');
        }
        $isManual = ($in['source'] ?? 'manual') !== 'pdf';
        $defWeight = Http::int($in, 'default_weight_g', 1, 100000, (int)$brand['default_weight_g']);
        $defDiameter = Http::decimal($in, 'default_diameter_mm', 0.5, 10, (float)$brand['default_diameter_mm']);

        $palletsIn = $in['pallets'] ?? null;
        if (!is_array($palletsIn) || $palletsIn === [] || count($palletsIn) > 60) {
            throw new ApiError(422, 'invalid_input', 'צריך לפחות משטח אחד.');
        }

        // Validate everything before touching the DB.
        $pallets = [];
        $seenDocs = [];
        foreach ($palletsIn as $p) {
            if (!is_array($p)) {
                throw new ApiError(422, 'invalid_input', 'משטח לא תקין.');
            }
            $doc = Http::str($p, 'doc_number', 16);
            if (isset($seenDocs[$doc])) {
                throw new ApiError(422, 'invalid_input', "מספר משטח כפול: $doc");
            }
            $seenDocs[$doc] = true;
            $linesIn = $p['lines'] ?? null;
            if (!is_array($linesIn) || $linesIn === [] || count($linesIn) > 200) {
                throw new ApiError(422, 'invalid_input', "במשטח $doc אין שורות.");
            }
            $lines = [];
            foreach ($linesIn as $l) {
                if (!is_array($l)) {
                    throw new ApiError(422, 'invalid_input', 'שורה לא תקינה.');
                }
                $lines[] = [
                    'material' => Http::str($l, 'material', 80),
                    'color' => Http::str($l, 'color', 120),
                    'cartons' => Http::int($l, 'cartons', 1, 10000),
                    'spools_per_carton' => Http::int($l, 'spools_per_carton', 1, 1000),
                    'weight_g' => Http::int($l, 'weight_g', 1, 100000, $defWeight),
                    'diameter_mm' => Http::decimal($l, 'diameter_mm', 0.5, 10, $defDiameter),
                    'product_id' => Http::intOrNull($l, 'product_id', 1),
                    'woo_product_id' => Http::intOrNull($l, 'woo_product_id', 1),
                    'woo_variation_id' => Http::intOrNull($l, 'woo_variation_id', 0) ?? 0,
                    'not_on_site' => Http::bool($l, 'not_on_site'),
                    'alias_text' => Http::str($l, 'alias_text', 190, false),
                ];
            }
            $pallets[] = ['doc_number' => $doc, 'lines' => $lines];
        }

        return Db::tx(static function () use ($brandId, $date, $defWeight, $defDiameter, $isManual, $pallets): array {
            $shipmentId = Db::insert('shipments', [
                'brand_id' => $brandId,
                'arrival_date' => $date,
                'default_weight_g' => $defWeight,
                'default_diameter_mm' => $defDiameter,
                'is_manual' => (int)$isManual,
                'created_at' => now(),
            ]);
            $ids = [];
            foreach ($pallets as $p) {
                $palletId = Db::insert('pallets', [
                    'shipment_id' => $shipmentId,
                    'doc_number' => $p['doc_number'],
                    'status' => 'waiting_tag',
                    'created_at' => now(),
                ]);
                $ids[] = $palletId;
                // Merge rows that resolve to the same product.
                $merged = [];
                foreach ($p['lines'] as $l) {
                    $pid = self::resolveProduct($brandId, $l);
                    if ($l['alias_text'] !== '') {
                        self::saveAlias($brandId, $l['alias_text'], $pid);
                    }
                    if (isset($merged[$pid])) {
                        $merged[$pid]['cartons'] += $l['cartons'];
                    } else {
                        $merged[$pid] = ['cartons' => $l['cartons'], 'spc' => $l['spools_per_carton']];
                    }
                }
                foreach ($merged as $pid => $l) {
                    Db::insert('pallet_lines', [
                        'pallet_id' => $palletId, 'product_id' => $pid,
                        'cartons' => $l['cartons'], 'spools_per_carton' => $l['spc'],
                    ]);
                    Movements::log([
                        'type' => 'line_add', 'product_id' => $pid, 'to_pallet_id' => $palletId,
                        'qty' => $l['cartons'], 'unit' => 'carton', 'spools' => $l['spc'], 'note' => 'קליטת משלוח',
                    ]);
                }
            }
            return ['shipment_id' => $shipmentId, 'pallet_ids' => $ids];
        });
    }

    /** @param array<string,mixed> $l */
    private static function resolveProduct(int $brandId, array $l): int
    {
        if ($l['product_id'] !== null) {
            $p = Db::one('SELECT id, brand_id FROM products WHERE id = ?', [$l['product_id']]);
            if ($p === null || (int)$p['brand_id'] !== $brandId) {
                throw new ApiError(422, 'invalid_input', 'מוצר שנבחר בהתאמה לא שייך למותג הזה.');
            }
            return (int)$p['id'];
        }
        if ($l['woo_product_id'] !== null) {
            $existing = Db::val(
                'SELECT id FROM products WHERE woo_product_id = ? AND COALESCE(woo_variation_id, 0) = ?',
                [$l['woo_product_id'], $l['woo_variation_id']]
            );
            if ($existing !== null) {
                return (int)$existing;
            }
            if (Db::val('SELECT id FROM woo_items WHERE woo_product_id = ? AND woo_variation_id = ?', [$l['woo_product_id'], $l['woo_variation_id']]) === null) {
                throw new ApiError(422, 'invalid_input', 'פריט החנות שנבחר כבר לא קיים.');
            }
            $pid = Catalog::findOrCreateProduct($brandId, $l['material'], $l['color'], $l['weight_g'], $l['diameter_mm']);
            // Link only a product that has no store link yet.
            Db::run(
                'UPDATE products SET woo_product_id = ?, woo_variation_id = ?, not_on_site = 0 WHERE id = ? AND woo_product_id IS NULL',
                [$l['woo_product_id'], $l['woo_variation_id'] ?: null, $pid]
            );
            return $pid;
        }
        $before = (int)Db::val('SELECT COALESCE(MAX(id), 0) FROM products');
        $pid = Catalog::findOrCreateProduct($brandId, $l['material'], $l['color'], $l['weight_g'], $l['diameter_mm']);
        if ($l['not_on_site'] && $pid > $before) {
            Db::run('UPDATE products SET not_on_site = 1 WHERE id = ?', [$pid]);
        }
        return $pid;
    }

    private static function saveAlias(int $brandId, string $text, int $productId): void
    {
        $norm = Catalog::normalize($text);
        if ($norm === '') {
            return;
        }
        Db::run(
            'INSERT INTO aliases (brand_id, normalized_text, product_id) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE product_id = VALUES(product_id)',
            [$brandId, mb_substr($norm, 0, 190), $productId]
        );
    }

    /** Keep the original packing list next to the shipment (non-public storage). */
    public static function attachPdf(int $shipmentId): array
    {
        if (Db::val('SELECT id FROM shipments WHERE id = ?', [$shipmentId]) === null) {
            throw new ApiError(404, 'shipment_not_found', 'המשלוח לא נמצא.');
        }
        $f = $_FILES['pdf'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            throw new ApiError(422, 'invalid_input', 'הקובץ לא הועלה (אולי גדול מדי לשרת).');
        }
        if ((int)$f['size'] > self::MAX_PDF_BYTES) {
            throw new ApiError(413, 'too_large', 'הקובץ גדול מ-15MB.');
        }
        $head = (string)file_get_contents((string)$f['tmp_name'], false, null, 0, 5);
        if ($head !== '%PDF-') {
            throw new ApiError(422, 'invalid_input', 'הקובץ אינו PDF.');
        }
        $dir = self::storageDir() . '/shipments';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new ApiError(500, 'storage', 'אין הרשאת כתיבה לתיקיית storage.');
        }
        // Server-chosen name: nothing from the client reaches the filesystem path.
        $name = sprintf('shipment-%d-%s.pdf', $shipmentId, bin2hex(random_bytes(6)));
        if (!move_uploaded_file((string)$f['tmp_name'], "$dir/$name")) {
            throw new ApiError(500, 'storage', 'שמירת הקובץ נכשלה.');
        }
        Db::run('UPDATE shipments SET pdf_path = ? WHERE id = ?', ["shipments/$name", $shipmentId]);
        return ['ok' => true];
    }

    public static function storageDir(): string
    {
        $dir = Config::get('storage_dir');
        return is_string($dir) && $dir !== '' ? rtrim($dir, '/') : APP_ROOT . '/storage';
    }
}
