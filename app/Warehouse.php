<?php
declare(strict_types=1);

namespace App;

/** Pallet floor: slot names, access rules, and the bootstrap state for the SPA. */
final class Warehouse
{
    public const RECEIVING = 'קליטה';

    private const LEVEL = ['B' => 'תחתון', 'T' => 'עליון'];
    private const POS = [
        'FR' => 'קדמי ימין', 'FL' => 'קדמי שמאל', 'BR' => 'אחורי ימין', 'BL' => 'אחורי שמאל',
        'R' => 'ימין', 'M' => 'אמצע', 'L' => 'שמאל',
    ];

    /** "3 · תחתון · קדמי ימין" / "קליטה" */
    public static function slotName(?string $slotId): string
    {
        if ($slotId === null) {
            return self::RECEIVING;
        }
        $p = explode('-', $slotId);
        if (count($p) !== 3 || !isset(self::LEVEL[$p[1]], self::POS[$p[2]])) {
            return $slotId;
        }
        return $p[0] . ' · ' . self::LEVEL[$p[1]] . ' · ' . self::POS[$p[2]];
    }

    /**
     * Access score: front 0, receiving 0.5, back unblocked 1, overhead 2, back blocked 3.
     * @param array<string,bool> $occupied slot_id => true
     * @return array{score: float, key: string, label: string}
     */
    public static function access(?string $slotId, array $occupied): array
    {
        if ($slotId === null) {
            return ['score' => 0.5, 'key' => 'receiving', 'label' => 'בקליטה'];
        }
        [$seg, $level, $pos] = explode('-', $slotId) + [null, null, null];
        if ($level === 'T') {
            return ['score' => 2.0, 'key' => 'forklift', 'label' => 'מלגזה'];
        }
        if ($pos === 'BR' || $pos === 'BL') {
            $front = $seg . '-B-F' . substr((string)$pos, 1);
            if (isset($occupied[$front])) {
                return ['score' => 3.0, 'key' => 'blocked', 'label' => 'חסום'];
            }
            return ['score' => 1.0, 'key' => 'ok', 'label' => 'נגיש'];
        }
        return ['score' => 0.0, 'key' => 'ok', 'label' => 'נגיש'];
    }

    /** @return array<string,bool> */
    public static function occupied(): array
    {
        $out = [];
        foreach (Db::all("SELECT slot_id FROM pallets WHERE status = 'active' AND slot_id IS NOT NULL") as $r) {
            $out[(string)$r['slot_id']] = true;
        }
        return $out;
    }

    /** @param array<string,mixed> $t */
    public static function tagJson(array $t): array
    {
        return [
            'id' => (int)$t['id'],
            'color_name' => (string)$t['color_name'],
            'color_hex' => (string)$t['color_hex'],
            'sub_number' => (int)$t['sub_number'],
            'label' => $t['color_name'] . ' ' . $t['sub_number'],
            'pallet_id' => $t['pallet_id'] !== null ? (int)$t['pallet_id'] : null,
        ];
    }

    /** Everything the home screen, the map and the pickers need, in one call. */
    public static function state(): array
    {
        $segments = array_map(static fn(array $s): array => [
            'id' => (int)$s['id'],
            'is_corner' => (bool)$s['is_corner'],
            'map_col' => (int)$s['map_col'],
            'map_row' => (int)$s['map_row'],
        ], Db::all('SELECT * FROM segments ORDER BY id'));

        $slots = array_map(static fn(array $s): array => [
            'id' => (string)$s['id'],
            'segment_id' => (int)$s['segment_id'],
            'level' => (string)$s['level'],
            'pos' => (string)$s['pos'],
            'name' => self::slotName((string)$s['id']),
        ], Db::all('SELECT * FROM slots ORDER BY segment_id, level, pos'));

        $tags = array_map([self::class, 'tagJson'], Db::all('SELECT * FROM tags ORDER BY id'));

        $settings = [];
        foreach (Db::all('SELECT `key`, `value` FROM settings') as $r) {
            $settings[(string)$r['key']] = $r['value'];
        }

        return [
            'segments' => $segments,
            'slots' => $slots,
            'tags' => $tags,
            'pallets' => Pallets::summaries("p.status IN ('active','waiting_tag')"),
            'brands' => Catalog::brands(),
            'settings' => $settings,
            'replenish_count' => 0, // cells at/below threshold — stage 3
        ];
    }
}
