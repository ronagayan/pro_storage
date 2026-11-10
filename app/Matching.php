<?php
declare(strict_types=1);

namespace App;

/**
 * Product matching for shipment intake.
 *   exact alias (or exact product identity) -> automatic
 *   otherwise fuzzy suggestions from `products` and `woo_items` of the brand
 * A manual pick is remembered as an alias when the shipment is saved.
 */
final class Matching
{
    private const MIN_SCORE = 0.55;
    private const MAX_SUGGESTIONS = 5;

    /**
     * @param array<int,mixed> $rows each: material, color, weight_g, diameter_mm
     * @return array<int,array<string,mixed>> same order as $rows
     */
    public static function match(int $brandId, array $rows): array
    {
        $brand = Db::one('SELECT * FROM brands WHERE id = ?', [$brandId]);
        if ($brand === null) {
            throw new ApiError(404, 'brand_not_found', 'המותג לא נמצא.');
        }
        if (count($rows) > 600) {
            throw new ApiError(422, 'invalid_input', 'יותר מדי שורות.');
        }

        $products = Db::all(Catalog::PRODUCT_SELECT . ' WHERE pr.brand_id = ?', [$brandId]);
        $byId = [];
        $candidates = [];
        foreach ($products as $p) {
            $byId[(int)$p['id']] = $p;
            $candidates[] = [
                'kind' => 'product',
                'tokens' => self::tokens($p['material'] . ' ' . $p['color']),
                'row' => $p,
            ];
        }
        // Woo items "of that brand": the brand name appears in the item name. Skip items already linked.
        $linked = [];
        foreach ($products as $p) {
            if ($p['woo_product_id'] !== null) {
                $linked[$p['woo_product_id'] . ':' . (int)$p['woo_variation_id']] = true;
            }
        }
        $brandNorm = Catalog::normalize((string)$brand['name']);
        $brandTokens = self::tokens($brandNorm);
        foreach (Db::all('SELECT * FROM woo_items WHERE name LIKE ?', ['%' . addcslashes((string)$brand['name'], '%_\\') . '%']) as $w) {
            if (isset($linked[$w['woo_product_id'] . ':' . (int)$w['woo_variation_id']])) {
                continue;
            }
            $candidates[] = [
                'kind' => 'woo',
                // the brand name carries no information inside one brand
                'tokens' => array_values(array_diff(self::tokens((string)$w['name']), $brandTokens)),
                'row' => $w,
            ];
        }

        $aliases = [];
        foreach (Db::all('SELECT normalized_text, product_id FROM aliases WHERE brand_id = ?', [$brandId]) as $a) {
            $aliases[(string)$a['normalized_text']] = (int)$a['product_id'];
        }

        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                throw new ApiError(422, 'invalid_input', 'שורה לא תקינה.');
            }
            $material = Http::str($r, 'material', 80);
            $color = Http::str($r, 'color', 120);
            $weight = Http::int($r, 'weight_g', 1, 100000, (int)$brand['default_weight_g']);
            $diameter = Http::decimal($r, 'diameter_mm', 0.5, 10, (float)$brand['default_diameter_mm']);
            $norm = Catalog::normalize("$material $color");

            $auto = null;
            $via = null;
            // 1. remembered alias — only when it points at a product of the same weight and diameter
            $aliasId = $aliases[$norm] ?? null;
            if ($aliasId !== null && isset($byId[$aliasId]) && self::sameSpec($byId[$aliasId], $weight, $diameter)) {
                $auto = $byId[$aliasId];
                $via = 'alias';
            }
            // 2. the very same product already exists
            if ($auto === null) {
                foreach ($products as $p) {
                    if (Catalog::normalize($p['material'] . ' ' . $p['color']) === $norm && self::sameSpec($p, $weight, $diameter)) {
                        $auto = $p;
                        $via = 'exact';
                        break;
                    }
                }
            }

            $suggestions = [];
            if ($auto === null) {
                $q = self::tokens($norm);
                foreach ($candidates as $c) {
                    $score = self::score($q, $c['tokens']);
                    if ($c['kind'] === 'product' && !self::sameSpec($c['row'], $weight, $diameter)) {
                        $score *= 0.9; // same name, other weight/diameter: still worth showing, lower
                    }
                    if ($score >= self::MIN_SCORE) {
                        $suggestions[] = ['score' => round($score, 3)] + self::candidateJson($c);
                    }
                }
                usort($suggestions, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
                $suggestions = array_slice($suggestions, 0, self::MAX_SUGGESTIONS);
            }

            $out[] = [
                'auto' => $auto !== null ? Catalog::productJson($auto) : null,
                'via' => $via,
                'suggestions' => $suggestions,
            ];
        }
        return $out;
    }

    /** @param array<string,mixed> $p */
    private static function sameSpec(array $p, int $weight, float $diameter): bool
    {
        return (int)$p['weight_g'] === $weight && abs((float)$p['diameter_mm'] - $diameter) < 0.005;
    }

    /** @param array{kind: string, tokens: array<int,string>, row: array<string,mixed>} $c */
    private static function candidateJson(array $c): array
    {
        if ($c['kind'] === 'product') {
            return ['kind' => 'product', 'product' => Catalog::productJson($c['row'])];
        }
        return [
            'kind' => 'woo',
            'woo_product_id' => (int)$c['row']['woo_product_id'],
            'woo_variation_id' => (int)$c['row']['woo_variation_id'],
            'name' => (string)$c['row']['name'],
            'sku' => $c['row']['sku'],
            'stock_status' => $c['row']['stock_status'],
        ];
    }

    /** @return array<int,string> */
    public static function tokens(string $text): array
    {
        $out = [];
        foreach (explode(' ', Catalog::normalize($text)) as $t) {
            // weights and diameters in store names ("1kg", "1.75mm") are not part of the identity text
            if ($t === '' || preg_match('/^\d+(kg|g|mm)?$/', $t) || in_array($t, ['kg', 'mm', 'filament', 'פילמנט'], true)) {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    /**
     * Token-level fuzzy similarity in 0..1. Every query token looks for its best partner in the
     * candidate (and vice versa), so word order and extra words cost little and
     * "SMURF BLUE" still finds "smarf blue".
     * @param array<int,string> $a
     * @param array<int,string> $b
     */
    public static function score(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $dir = static function (array $from, array $to): float {
            $sum = 0.0;
            foreach ($from as $x) {
                $best = 0.0;
                foreach ($to as $y) {
                    if ($x === $y) {
                        $best = 1.0;
                        break;
                    }
                    $len = max(strlen($x), strlen($y));
                    $sim = 1 - levenshtein($x, $y) / $len;
                    // short tokens (PC, PA, ABS, ASA) must match exactly: one letter changes the material
                    if ($len <= 3) {
                        $sim = 0.0;
                    }
                    $best = max($best, $sim);
                }
                $sum += $best;
            }
            return $sum / count($from);
        };
        // The query should be fully covered; unmatched extra words in the candidate cost less.
        return 0.65 * $dir($a, $b) + 0.35 * $dir($b, $a);
    }
}
