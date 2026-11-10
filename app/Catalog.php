<?php
declare(strict_types=1);

namespace App;

/** Brands and products. */
final class Catalog
{
    /** @return array<int,array<string,mixed>> */
    public static function brands(): array
    {
        return array_map(static fn(array $b): array => [
            'id' => (int)$b['id'],
            'name' => (string)$b['name'],
            'default_weight_g' => (int)$b['default_weight_g'],
            'default_diameter_mm' => (float)$b['default_diameter_mm'],
        ], Db::all('SELECT * FROM brands ORDER BY id'));
    }

    /** @return array<string,mixed> */
    public static function addBrand(string $name, int $weight, float $diameter): array
    {
        if (Db::val('SELECT id FROM brands WHERE name = ?', [$name]) !== null) {
            throw new ApiError(409, 'brand_exists', 'מותג בשם הזה כבר קיים.');
        }
        $id = Db::insert('brands', [
            'name' => $name,
            'default_weight_g' => $weight,
            'default_diameter_mm' => $diameter,
        ]);
        return ['id' => $id, 'name' => $name, 'default_weight_g' => $weight, 'default_diameter_mm' => $diameter];
    }

    /** Alias normalization: lowercase, trim, collapse spaces, strip punctuation. */
    public static function normalize(string $text): string
    {
        $t = str_replace('+', ' plus ', mb_strtolower($text)); // "PLA+" == "PLA PLUS"
        $t = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $t) ?? '');
    }

    /** Canonical spelling for supplier text: "pla  plus" -> "PLA PLUS". */
    public static function canon(string $text): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
    }

    /**
     * Find a product by identity or create it. Must run inside a transaction.
     */
    public static function findOrCreateProduct(
        int $brandId,
        string $material,
        string $color,
        int $weight,
        float $diameter,
        ?string $hex = null
    ): int {
        $material = self::canon($material);
        $color = self::canon($color);
        $id = Db::val(
            'SELECT id FROM products WHERE brand_id = ? AND material = ? AND color = ? AND weight_g = ? AND diameter_mm = ?',
            [$brandId, $material, $color, $weight, $diameter]
        );
        if ($id !== null) {
            return (int)$id;
        }
        return Db::insert('products', [
            'brand_id' => $brandId,
            'material' => $material,
            'color' => $color,
            'weight_g' => $weight,
            'diameter_mm' => $diameter,
            'display_hex' => $hex ?? self::guessHex($color),
            'created_at' => now(),
        ]);
    }

    /** A rough display color from the color name; editable later. */
    public static function guessHex(string $color): ?string
    {
        static $map = [
            'BLACK' => '#1a1a1a', 'WHITE' => '#f5f5f5', 'GREY' => '#8a8f98', 'GRAY' => '#8a8f98',
            'SILVER' => '#c0c4cc', 'RED' => '#d92b2b', 'ORANGE' => '#f08a1c', 'YELLOW' => '#f2cf1d',
            'GREEN' => '#2e9e4f', 'BLUE' => '#2563c9', 'PURPLE' => '#7b3fc4', 'VIOLET' => '#7b3fc4',
            'PINK' => '#ef6fa8', 'BROWN' => '#7a4a2b', 'GOLD' => '#c9a227', 'BEIGE' => '#d9c7a3',
            'CYAN' => '#19b5c9', 'TEAL' => '#12908a', 'TURQUOISE' => '#1fc1b3', 'MAGENTA' => '#c9258f',
            'NATURAL' => '#eee6d3', 'CLEAR' => '#e6eef2', 'TRANSPARENT' => '#e6eef2', 'WOOD' => '#a8794a',
            'BRONZE' => '#9a6a3a', 'COPPER' => '#b5683c', 'SKIN' => '#e8b796', 'OLIVE' => '#6b7a2e',
            'NAVY' => '#1b2a5c', 'LIME' => '#9bd22c', 'MINT' => '#9be0c0', 'CREAM' => '#f1e7c9',
        ];
        $found = null;
        foreach (explode(' ', mb_strtoupper($color)) as $word) {
            if (isset($map[$word])) {
                $found = $map[$word]; // the last color word wins: "SMURF BLUE" -> blue
            }
        }
        return $found;
    }

    /** @param array<string,mixed> $p */
    public static function productJson(array $p): array
    {
        return [
            'id' => (int)$p['id'],
            'brand_id' => (int)$p['brand_id'],
            'brand' => (string)($p['brand'] ?? ''),
            'material' => (string)$p['material'],
            'color' => (string)$p['color'],
            'weight_g' => (int)$p['weight_g'],
            'diameter_mm' => (float)$p['diameter_mm'],
            'display_hex' => $p['display_hex'] !== null ? (string)$p['display_hex'] : null,
            'shelf_count' => (int)$p['shelf_count'],
            'cell' => $p['cell_id'] !== null && isset($p['cell_addr']) ? (string)$p['cell_addr'] : null,
            'not_on_site' => (bool)$p['not_on_site'],
        ];
    }

    public const PRODUCT_SELECT = "
        SELECT pr.*, b.name AS brand,
               CONCAT(cab.code, '-', c.col_idx, '-', c.row_letter) AS cell_addr
        FROM products pr
        JOIN brands b ON b.id = pr.brand_id
        LEFT JOIN cells c ON c.id = pr.cell_id
        LEFT JOIN cabinets cab ON cab.id = c.cabinet_id";

    /** @return array<int,array<string,mixed>> */
    public static function search(string $q, ?int $brandId, int $limit = 30): array
    {
        $where = [];
        $params = [];
        foreach (array_slice(array_filter(explode(' ', self::normalize($q))), 0, 6) as $word) {
            $where[] = "CONCAT_WS(' ', b.name, pr.material, pr.color) LIKE ?";
            $params[] = '%' . addcslashes($word, '%_\\') . '%';
        }
        if ($brandId !== null) {
            $where[] = 'pr.brand_id = ?';
            $params[] = $brandId;
        }
        $sql = self::PRODUCT_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY b.name, pr.material, pr.color LIMIT ' . $limit;
        return array_map([self::class, 'productJson'], Db::all($sql, $params));
    }

    /**
     * "Where is it": products + the active pallets holding them, best access first.
     * @return array<int,array<string,mixed>>
     */
    public static function whereIs(string $q): array
    {
        $products = self::search($q, null, 20);
        if ($products === []) {
            return [];
        }
        $ids = array_column($products, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT l.product_id, l.cartons, l.spools_per_carton, l.pallet_id
             FROM pallet_lines l JOIN pallets p ON p.id = l.pallet_id
             WHERE p.status = 'active' AND l.cartons > 0 AND l.product_id IN ($in)",
            $ids
        );
        $pallets = [];
        foreach (Pallets::summaries("p.status = 'active'") as $p) {
            $pallets[$p['id']] = $p;
        }
        $byProduct = [];
        foreach ($rows as $r) {
            $p = $pallets[(int)$r['pallet_id']] ?? null;
            if ($p === null) {
                continue;
            }
            $byProduct[(int)$r['product_id']][] = [
                'pallet' => $p,
                'cartons' => (int)$r['cartons'],
                'spools_per_carton' => (int)$r['spools_per_carton'],
            ];
        }
        foreach ($products as &$prod) {
            $list = $byProduct[$prod['id']] ?? [];
            usort($list, static fn(array $a, array $b): int =>
                [$a['pallet']['access']['score'], -$a['cartons']] <=> [$b['pallet']['access']['score'], -$b['cartons']]);
            $prod['pallets'] = $list;
        }
        return $products;
    }
}
