<?php
declare(strict_types=1);

namespace App;

/** The journal. Nothing is ever deleted: an undo is an inverse movement linked to the original. */
final class Movements
{
    public const TYPES = [
        'carton_to_shelf', 'carton_wholesale', 'carton_to_pallet', 'carton_add', 'line_add',
        'shelf_add_manual', 'shelf_set_count', 'order_completed', 'order_reversed',
        'tag_assign', 'tag_release', 'pallet_move', 'count_session',
    ];

    /** Types whose undo is implemented so far. */
    private const UNDOABLE = [
        'carton_to_shelf', 'carton_wholesale', 'carton_to_pallet', 'carton_add', 'line_add',
        'tag_assign', 'tag_release', 'pallet_move',
    ];

    /** @param array<string,mixed> $m */
    public static function log(array $m): int
    {
        $m['ts'] = now();
        $m['device_id'] = Auth::device()['id'] ?? null;
        return Db::insert('movements', $m);
    }

    /** @return array{movement_id: int, flagged: bool} */
    public static function undo(int $id): array
    {
        return Db::tx(static function () use ($id): array {
            $m = Db::one('SELECT * FROM movements WHERE id = ? FOR UPDATE', [$id]);
            if ($m === null) {
                throw new ApiError(404, 'movement_not_found', 'התנועה לא נמצאה.');
            }
            if ($m['undone_by_movement_id'] !== null) {
                throw new ApiError(409, 'already_undone', 'התנועה כבר בוטלה.');
            }
            if ($m['undo_of_movement_id'] !== null) {
                throw new ApiError(409, 'not_undoable', 'אי אפשר לבטל ביטול. בצעו את הפעולה מחדש.');
            }
            if (!in_array($m['type'], self::UNDOABLE, true)) {
                throw new ApiError(409, 'not_undoable', 'אי אפשר לבטל תנועה מהסוג הזה.');
            }

            $type = (string)$m['type'];
            $qty = (int)$m['qty'];
            $productId = $m['product_id'] !== null ? (int)$m['product_id'] : null;
            $fromP = $m['from_pallet_id'] !== null ? (int)$m['from_pallet_id'] : null;
            $toP = $m['to_pallet_id'] !== null ? (int)$m['to_pallet_id'] : null;
            $flagged = false;

            // The inverse row mirrors the original: negative qty, from/to swapped.
            $inverse = [
                'type' => $type,
                'product_id' => $productId,
                'from_pallet_id' => $toP,
                'to_pallet_id' => $fromP,
                'from_slot' => $m['to_slot'],
                'to_slot' => $m['from_slot'],
                'swapped_pallet_id' => $m['swapped_pallet_id'],
                'cell_id' => $m['cell_id'],
                'tag_id' => $m['tag_id'],
                'qty' => -$qty,
                'unit' => $m['unit'],
                'spools' => $m['spools'],
                'undo_of_movement_id' => $id,
                'note' => 'ביטול',
            ];

            // Lock every pallet involved, in id order.
            $ids = array_values(array_unique(array_filter([$fromP, $toP, $m['swapped_pallet_id'] !== null ? (int)$m['swapped_pallet_id'] : null])));
            sort($ids);
            $pallets = [];
            if ($type === 'pallet_move' || $type === 'tag_release') {
                Db::all("SELECT id FROM pallets WHERE status = 'active' FOR UPDATE");
            }
            foreach ($ids as $pid) {
                $pallets[$pid] = Pallets::lock($pid);
            }

            switch ($type) {
                case 'carton_to_shelf':
                    Pallets::assertNotArchived($pallets[$fromP]);
                    self::lineDelta((int)$fromP, (int)$productId, +1);
                    $flagged = self::shelfDelta((int)$productId, -(int)$m['spools']);
                    break;

                case 'carton_wholesale':
                    Pallets::assertNotArchived($pallets[$fromP]);
                    self::lineDelta((int)$fromP, (int)$productId, +1);
                    break;

                case 'carton_to_pallet':
                    Pallets::assertNotArchived($pallets[$fromP]);
                    Pallets::assertNotArchived($pallets[$toP]);
                    self::lineDelta((int)$toP, (int)$productId, -1);
                    self::lineDelta((int)$fromP, (int)$productId, +1);
                    break;

                case 'carton_add':
                case 'line_add':
                    Pallets::assertNotArchived($pallets[$toP]);
                    self::lineDelta((int)$toP, (int)$productId, -$qty);
                    break;

                case 'tag_assign':
                    $p = $pallets[$toP];
                    if ($p['status'] !== 'active' || (int)$p['tag_id'] !== (int)$m['tag_id']) {
                        throw new ApiError(409, 'state_changed', 'המשטח כבר לא מחזיק בתגית הזו.');
                    }
                    $inverse['from_slot'] = $p['slot_id'];
                    Db::run('UPDATE tags SET pallet_id = NULL WHERE id = ?', [$m['tag_id']]);
                    Db::run("UPDATE pallets SET status = 'waiting_tag', tag_id = NULL, slot_id = NULL WHERE id = ?", [$toP]);
                    break;

                case 'tag_release':
                    $p = $pallets[$fromP];
                    if ($p['status'] !== 'archived') {
                        throw new ApiError(409, 'state_changed', 'המשטח כבר לא בארכיון.');
                    }
                    $tag = Db::one('SELECT pallet_id FROM tags WHERE id = ? FOR UPDATE', [$m['tag_id']]);
                    if ($tag === null || $tag['pallet_id'] !== null) {
                        throw new ApiError(409, 'tag_taken', 'התגית כבר משויכת למשטח אחר. שחררו אותה קודם.');
                    }
                    // Back to its old slot if that is still free, otherwise to receiving.
                    $slot = $m['from_slot'];
                    if ($slot !== null && Db::val("SELECT id FROM pallets WHERE slot_id = ?", [$slot]) !== null) {
                        $slot = null;
                    }
                    $inverse['to_slot'] = $slot;
                    Db::run("UPDATE pallets SET status = 'active', tag_id = ?, slot_id = ? WHERE id = ?", [$m['tag_id'], $slot, $fromP]);
                    Db::run('UPDATE tags SET pallet_id = ? WHERE id = ?', [$fromP, $m['tag_id']]);
                    break;

                case 'pallet_move':
                    $p = $pallets[$toP];
                    $swapId = $m['swapped_pallet_id'] !== null ? (int)$m['swapped_pallet_id'] : null;
                    $stale = new ApiError(409, 'state_changed', 'המשטח כבר הוזז מאז. הזיזו אותו ידנית.');
                    if ($p['status'] !== 'active' || $p['slot_id'] !== $m['to_slot']) {
                        throw $stale;
                    }
                    if ($swapId !== null) {
                        $o = $pallets[$swapId];
                        if ($o['status'] !== 'active' || $o['slot_id'] !== $m['from_slot']) {
                            throw $stale;
                        }
                    } elseif ($m['from_slot'] !== null
                        && Db::val('SELECT id FROM pallets WHERE slot_id = ?', [$m['from_slot']]) !== null) {
                        throw new ApiError(409, 'slot_occupied', 'המקום הקודם כבר תפוס. הזיזו את המשטח ידנית.');
                    }
                    Db::run('UPDATE pallets SET slot_id = NULL WHERE id = ?', [$toP]);
                    if ($swapId !== null) {
                        Db::run('UPDATE pallets SET slot_id = ? WHERE id = ?', [$m['to_slot'], $swapId]);
                    }
                    Db::run('UPDATE pallets SET slot_id = ? WHERE id = ?', [$m['from_slot'], $toP]);
                    // A move keeps the pallet in to_pallet_id on both rows.
                    $inverse['from_pallet_id'] = null;
                    $inverse['to_pallet_id'] = $toP;
                    break;
            }

            if ($flagged) {
                $inverse['flagged'] = 1;
                $inverse['note'] = 'ביטול · המלאי במדף היה נמוך מהכמות, אופס ל-0';
            }
            $newId = self::log($inverse);
            Db::run('UPDATE movements SET undone_by_movement_id = ? WHERE id = ?', [$newId, $id]);
            return ['movement_id' => $newId, 'flagged' => $flagged];
        });
    }

    /**
     * "שנה יעד": the carton that just went to the shelf goes somewhere else instead.
     * @return array<string,mixed>
     */
    public static function redirect(int $id, string $dest, ?int $toPalletId): array
    {
        return Db::tx(static function () use ($id, $dest, $toPalletId): array {
            $m = Db::one('SELECT * FROM movements WHERE id = ? FOR UPDATE', [$id]);
            if ($m === null || $m['type'] !== 'carton_to_shelf' || $m['undo_of_movement_id'] !== null) {
                throw new ApiError(409, 'not_redirectable', 'אפשר לשנות יעד רק לקרטון שירד למדף.');
            }
            if (!in_array($dest, ['wholesale', 'pallet'], true)) {
                throw new ApiError(422, 'invalid_input', 'יעד לא תקין.');
            }
            self::undo($id);
            $lineId = Db::val(
                'SELECT id FROM pallet_lines WHERE pallet_id = ? AND product_id = ?',
                [$m['from_pallet_id'], $m['product_id']]
            );
            return Pallets::removeCarton((int)$lineId, $dest, $toPalletId);
        });
    }

    private static function lineDelta(int $palletId, int $productId, int $delta): void
    {
        $line = Db::one('SELECT id, cartons FROM pallet_lines WHERE pallet_id = ? AND product_id = ? FOR UPDATE', [$palletId, $productId]);
        if ($line === null) {
            throw new ApiError(409, 'state_changed', 'השורה כבר לא קיימת במשטח.');
        }
        $new = (int)$line['cartons'] + $delta;
        if ($new < 0) {
            throw new ApiError(409, 'no_cartons', 'אין מספיק קרטונים במשטח כדי לבטל.');
        }
        Db::run('UPDATE pallet_lines SET cartons = ? WHERE id = ?', [$new, $line['id']]);
    }

    /** shelf_count never goes below 0. Returns true when it had to be clamped. */
    public static function shelfDelta(int $productId, int $delta): bool
    {
        $cur = Db::val('SELECT shelf_count FROM products WHERE id = ? FOR UPDATE', [$productId]);
        if ($cur === null) {
            throw new ApiError(404, 'product_not_found', 'המוצר לא נמצא.');
        }
        $new = (int)$cur + $delta;
        Db::run('UPDATE products SET shelf_count = ? WHERE id = ?', [max(0, $new), $productId]);
        return $new < 0;
    }

    /**
     * @param array<string,mixed> $q
     * @return array{items: array<int,array<string,mixed>>, next_before: int|null}
     */
    public static function list(array $q): array
    {
        $where = ['1=1'];
        $params = [];
        $type = (string)($q['type'] ?? '');
        if ($type !== '') {
            if (!in_array($type, self::TYPES, true)) {
                throw new ApiError(422, 'invalid_input', 'סוג תנועה לא תקין.');
            }
            $where[] = 'm.type = ?';
            $params[] = $type;
        }
        if (($pid = Http::intOrNull($q, 'pallet_id', 1)) !== null) {
            $where[] = '(m.from_pallet_id = ? OR m.to_pallet_id = ? OR m.swapped_pallet_id = ?)';
            array_push($params, $pid, $pid, $pid);
        }
        if (($prod = Http::intOrNull($q, 'product_id', 1)) !== null) {
            $where[] = 'm.product_id = ?';
            $params[] = $prod;
        }
        if (($before = Http::intOrNull($q, 'before', 1)) !== null) {
            $where[] = 'm.id < ?';
            $params[] = $before;
        }
        $limit = 50;
        $rows = Db::all(
            "SELECT m.*, d.name AS device, pr.material, pr.color, pr.display_hex, b.name AS brand,
                    t.color_name, t.color_hex, t.sub_number
             FROM movements m
             LEFT JOIN devices d ON d.id = m.device_id
             LEFT JOIN products pr ON pr.id = m.product_id
             LEFT JOIN brands b ON b.id = pr.brand_id
             LEFT JOIN tags t ON t.id = m.tag_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY m.id DESC LIMIT " . ($limit + 1),
            $params
        );
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        // Pallet names for every pallet mentioned on the page.
        $ids = [];
        foreach ($rows as $r) {
            foreach (['from_pallet_id', 'to_pallet_id', 'swapped_pallet_id'] as $k) {
                if ($r[$k] !== null) {
                    $ids[(int)$r[$k]] = true;
                }
            }
        }
        $names = [];
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (Pallets::summaries("p.id IN ($in)", array_keys($ids)) as $p) {
                $names[$p['id']] = ['id' => $p['id'], 'name' => $p['name'], 'tag' => $p['tag'], 'status' => $p['status']];
            }
        }
        $pal = static fn(mixed $pid): ?array => $pid !== null ? ($names[(int)$pid] ?? null) : null;

        $items = array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'ts' => str_replace(' ', 'T', (string)$r['ts']) . 'Z',
            'device' => $r['device'],
            'type' => (string)$r['type'],
            'product' => $r['product_id'] !== null ? [
                'id' => (int)$r['product_id'],
                'label' => trim($r['brand'] . ' ' . $r['material'] . ' ' . $r['color']),
                'display_hex' => $r['display_hex'],
            ] : null,
            'from_pallet' => $pal($r['from_pallet_id']),
            'to_pallet' => $pal($r['to_pallet_id']),
            'swapped_pallet' => $pal($r['swapped_pallet_id']),
            'from_slot' => $r['from_slot'],
            'to_slot' => $r['to_slot'],
            'from_slot_name' => Warehouse::slotName($r['from_slot']),
            'to_slot_name' => Warehouse::slotName($r['to_slot']),
            'tag' => $r['tag_id'] !== null ? [
                'id' => (int)$r['tag_id'],
                'label' => $r['color_name'] . ' ' . $r['sub_number'],
                'color_hex' => $r['color_hex'],
            ] : null,
            'qty' => (int)$r['qty'],
            'unit' => $r['unit'],
            'spools' => $r['spools'] !== null ? (int)$r['spools'] : null,
            'is_undo' => $r['undo_of_movement_id'] !== null,
            'undone' => $r['undone_by_movement_id'] !== null,
            'undoable' => $r['undo_of_movement_id'] === null && $r['undone_by_movement_id'] === null
                && in_array($r['type'], self::UNDOABLE, true),
            'flagged' => (bool)$r['flagged'],
            'note' => $r['note'],
        ], $rows);

        return ['items' => $items, 'next_before' => $more && $items ? $items[count($items) - 1]['id'] : null];
    }
}
