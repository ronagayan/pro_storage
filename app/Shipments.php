<?php
declare(strict_types=1);

namespace App;

final class Shipments
{
    /**
     * Manual shipment (no PDF): typed-in pallets and lines. Pallets start as waiting_tag.
     * @param array<string,mixed> $in
     * @return array{shipment_id: int, pallet_ids: array<int,int>}
     */
    public static function createManual(array $in): array
    {
        $brandId = Http::int($in, 'brand_id', 1);
        $date = Http::date($in, 'arrival_date');
        $brand = Db::one('SELECT * FROM brands WHERE id = ?', [$brandId]);
        if ($brand === null) {
            throw new ApiError(404, 'brand_not_found', 'המותג לא נמצא.');
        }
        $defWeight = Http::int($in, 'default_weight_g', 1, 100000, (int)$brand['default_weight_g']);
        $defDiameter = Http::decimal($in, 'default_diameter_mm', 0.5, 10, (float)$brand['default_diameter_mm']);

        $palletsIn = $in['pallets'] ?? null;
        if (!is_array($palletsIn) || $palletsIn === [] || count($palletsIn) > 60) {
            throw new ApiError(422, 'invalid_input', 'צריך לפחות משטח אחד.');
        }

        // Validate everything before touching the DB.
        $pallets = [];
        $seenDocs = [];
        foreach ($palletsIn as $i => $p) {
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
                ];
            }
            $pallets[] = ['doc_number' => $doc, 'lines' => $lines];
        }

        return Db::tx(static function () use ($brandId, $date, $defWeight, $defDiameter, $pallets): array {
            $shipmentId = Db::insert('shipments', [
                'brand_id' => $brandId,
                'arrival_date' => $date,
                'default_weight_g' => $defWeight,
                'default_diameter_mm' => $defDiameter,
                'is_manual' => 1,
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
                    $pid = Catalog::findOrCreateProduct($brandId, $l['material'], $l['color'], $l['weight_g'], $l['diameter_mm']);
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
}
