<?php
declare(strict_types=1);

namespace App;

/** Pallet operations. Every write runs in a transaction and logs a movement. */
final class Pallets
{
    private const SELECT = "
        SELECT p.id, p.doc_number, p.status, p.slot_id, p.tag_id, p.shipment_id,
               s.arrival_date, s.brand_id, b.name AS brand,
               t.color_name, t.color_hex, t.sub_number,
               COALESCE((SELECT SUM(l.cartons) FROM pallet_lines l WHERE l.pallet_id = p.id), 0) AS cartons_total,
               (SELECT COUNT(*) FROM pallet_lines l WHERE l.pallet_id = p.id) AS lines_count
        FROM pallets p
        JOIN shipments s ON s.id = p.shipment_id
        JOIN brands b ON b.id = s.brand_id
        LEFT JOIN tags t ON t.id = p.tag_id";

    /**
     * @param array<int,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public static function summaries(string $where, array $params = []): array
    {
        $occupied = Warehouse::occupied();
        $rows = Db::all(self::SELECT . " WHERE $where ORDER BY p.id", $params);
        return array_map(static fn(array $r): array => self::summaryJson($r, $occupied), $rows);
    }

    /**
     * @param array<string,mixed> $r
     * @param array<string,bool> $occupied
     * @return array<string,mixed>
     */
    private static function summaryJson(array $r, array $occupied): array
    {
        $slot = $r['slot_id'] !== null ? (string)$r['slot_id'] : null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$r['arrival_date']);
        $active = $r['status'] === 'active';
        return [
            'id' => (int)$r['id'],
            'name' => sprintf('%s · %s · משטח %s', $r['brand'], $date ? $date->format('d.m.y') : '', $r['doc_number']),
            'doc_number' => (string)$r['doc_number'],
            'brand_id' => (int)$r['brand_id'],
            'brand' => (string)$r['brand'],
            'arrival_date' => (string)$r['arrival_date'],
            'status' => (string)$r['status'],
            'tag' => $r['tag_id'] !== null ? [
                'id' => (int)$r['tag_id'],
                'color_name' => (string)$r['color_name'],
                'color_hex' => (string)$r['color_hex'],
                'sub_number' => (int)$r['sub_number'],
                'label' => $r['color_name'] . ' ' . $r['sub_number'],
            ] : null,
            'slot_id' => $slot,
            'slot_name' => $active ? Warehouse::slotName($slot) : null,
            'access' => $active ? Warehouse::access($slot, $occupied) : null,
            'cartons_total' => (int)$r['cartons_total'],
            'lines_count' => (int)$r['lines_count'],
        ];
    }

    /** @return array<string,mixed> */
    public static function summary(int $id): array
    {
        $rows = self::summaries('p.id = ?', [$id]);
        if ($rows === []) {
            throw new ApiError(404, 'pallet_not_found', 'המשטח לא נמצא.');
        }
        return $rows[0];
    }

    /** @return array<string,mixed> */
    public static function detail(int $id): array
    {
        $p = self::summary($id);
        $lines = Db::all(
            "SELECT l.id, l.cartons, l.spools_per_carton, l.product_id,
                    pr.material, pr.color, pr.display_hex, pr.shelf_count, pr.weight_g, pr.diameter_mm,
                    CONCAT(cab.code, '-', c.col_idx, '-', c.row_letter) AS cell_addr
             FROM pallet_lines l
             JOIN products pr ON pr.id = l.product_id
             LEFT JOIN cells c ON c.id = pr.cell_id
             LEFT JOIN cabinets cab ON cab.id = c.cabinet_id
             WHERE l.pallet_id = ?
             ORDER BY pr.material, pr.color",
            [$id]
        );
        $p['lines'] = array_map(static fn(array $l): array => [
            'id' => (int)$l['id'],
            'product_id' => (int)$l['product_id'],
            'material' => (string)$l['material'],
            'color' => (string)$l['color'],
            'display_hex' => $l['display_hex'] !== null ? (string)$l['display_hex'] : null,
            'weight_g' => (int)$l['weight_g'],
            'diameter_mm' => (float)$l['diameter_mm'],
            'cartons' => (int)$l['cartons'],
            'spools_per_carton' => (int)$l['spools_per_carton'],
            'shelf_count' => (int)$l['shelf_count'],
            'cell' => $l['cell_addr'] !== null ? (string)$l['cell_addr'] : null,
        ], $lines);
        return $p;
    }

    // ---- locking helpers --------------------------------------------------

    /** @return array<string,mixed> */
    public static function lock(int $id): array
    {
        $p = Db::one('SELECT * FROM pallets WHERE id = ? FOR UPDATE', [$id]);
        if ($p === null) {
            throw new ApiError(404, 'pallet_not_found', 'המשטח לא נמצא.');
        }
        return $p;
    }

    /**
     * Lock a line together with its pallet (and optionally a second pallet).
     * Pallets are always locked before lines, in id order, so writers cannot deadlock.
     * @return array{0: array<string,mixed>, 1: array<string,mixed>, 2: array<string,mixed>|null}
     */
    public static function lockLine(int $lineId, ?int $otherPalletId = null): array
    {
        $palletId = Db::val('SELECT pallet_id FROM pallet_lines WHERE id = ?', [$lineId]);
        if ($palletId === null) {
            throw new ApiError(404, 'line_not_found', 'השורה לא נמצאה.');
        }
        $palletId = (int)$palletId;
        $other = null;
        if ($otherPalletId !== null && $otherPalletId < $palletId) {
            $other = self::lock($otherPalletId);
        }
        $pallet = self::lock($palletId);
        if ($otherPalletId !== null && $otherPalletId > $palletId) {
            $other = self::lock($otherPalletId);
        }
        $line = Db::one('SELECT * FROM pallet_lines WHERE id = ? FOR UPDATE', [$lineId]);
        if ($line === null) {
            throw new ApiError(404, 'line_not_found', 'השורה לא נמצאה.');
        }
        return [$line, $pallet, $other];
    }

    /** @param array<string,mixed> $pallet */
    public static function assertNotArchived(array $pallet): void
    {
        if ($pallet['status'] === 'archived') {
            throw new ApiError(409, 'pallet_archived', 'המשטח בארכיון. בטלו קודם את שחרור התגית ביומן.');
        }
    }

    // ---- tags -------------------------------------------------------------

    /** Free tag + waiting pallet -> active pallet, standing in receiving until placed. */
    public static function assignTag(int $tagId, int $palletId): int
    {
        return Db::tx(static function () use ($tagId, $palletId): int {
            $tag = Db::one('SELECT * FROM tags WHERE id = ? FOR UPDATE', [$tagId]);
            if ($tag === null) {
                throw new ApiError(404, 'tag_not_found', 'התגית לא קיימת.');
            }
            if ($tag['pallet_id'] !== null) {
                throw new ApiError(409, 'tag_taken', 'התגית כבר משויכת למשטח.');
            }
            $p = self::lock($palletId);
            if ($p['status'] !== 'waiting_tag') {
                throw new ApiError(409, 'pallet_not_waiting', 'המשטח כבר לא ממתין לתגית.');
            }
            Db::run("UPDATE pallets SET status = 'active', tag_id = ?, slot_id = NULL WHERE id = ?", [$tagId, $palletId]);
            Db::run('UPDATE tags SET pallet_id = ? WHERE id = ?', [$palletId, $tagId]);
            return Movements::log(['type' => 'tag_assign', 'to_pallet_id' => $palletId, 'tag_id' => $tagId]);
        });
    }

    /** Archive the pallet: frees its tag AND its slot. */
    public static function release(int $palletId): int
    {
        return Db::tx(static function () use ($palletId): int {
            $p = self::lock($palletId);
            if ($p['status'] !== 'active') {
                throw new ApiError(409, 'pallet_not_active', 'המשטח לא פעיל.');
            }
            Db::run('UPDATE tags SET pallet_id = NULL WHERE pallet_id = ?', [$palletId]);
            Db::run("UPDATE pallets SET status = 'archived', tag_id = NULL, slot_id = NULL WHERE id = ?", [$palletId]);
            return Movements::log([
                'type' => 'tag_release',
                'from_pallet_id' => $palletId,
                'tag_id' => $p['tag_id'],
                'from_slot' => $p['slot_id'],
            ]);
        });
    }

    // ---- slots ------------------------------------------------------------

    /**
     * Place / move a pallet. $slotId NULL = receiving.
     * An occupied target throws 409 slot_occupied unless $swap is true.
     * @return array{movement_id: int|null, swapped_pallet_id: int|null}
     */
    public static function move(int $palletId, ?string $slotId, bool $swap): array
    {
        return Db::tx(static function () use ($palletId, $slotId, $swap): array {
            // Lock the whole (small) set of active pallets: no deadlocks between concurrent swaps.
            Db::all("SELECT id FROM pallets WHERE status = 'active' FOR UPDATE");
            $p = self::lock($palletId);
            if ($p['status'] !== 'active') {
                throw new ApiError(409, 'pallet_not_active', 'אפשר להזיז רק משטח פעיל (עם תגית).');
            }
            $from = $p['slot_id'] !== null ? (string)$p['slot_id'] : null;
            if ($from === $slotId) {
                return ['movement_id' => null, 'swapped_pallet_id' => null];
            }
            $swappedId = null;
            if ($slotId !== null) {
                if (Db::val('SELECT id FROM slots WHERE id = ?', [$slotId]) === null) {
                    throw new ApiError(404, 'slot_not_found', 'המקום לא קיים.');
                }
                $occ = Db::one("SELECT id FROM pallets WHERE slot_id = ? AND status = 'active'", [$slotId]);
                if ($occ !== null) {
                    $swappedId = (int)$occ['id'];
                    if (!$swap) {
                        $other = self::summary($swappedId);
                        throw new ApiError(409, 'slot_occupied', sprintf(
                            'ב%s עומד %s. להחליף ביניהם?',
                            Warehouse::slotName($slotId),
                            $other['tag']['label'] ?? $other['name']
                        ), ['occupant' => $other]);
                    }
                }
            }
            // slot_id is UNIQUE: go through NULL to swap.
            Db::run('UPDATE pallets SET slot_id = NULL WHERE id = ?', [$palletId]);
            if ($swappedId !== null) {
                Db::run('UPDATE pallets SET slot_id = ? WHERE id = ?', [$from, $swappedId]);
            }
            Db::run('UPDATE pallets SET slot_id = ? WHERE id = ?', [$slotId, $palletId]);
            $mid = Movements::log([
                'type' => 'pallet_move',
                'to_pallet_id' => $palletId,
                'from_slot' => $from,
                'to_slot' => $slotId,
                'swapped_pallet_id' => $swappedId,
            ]);
            return ['movement_id' => $mid, 'swapped_pallet_id' => $swappedId];
        });
    }

    // ---- cartons ----------------------------------------------------------

    /**
     * -1 carton. $dest: shelf (default) | wholesale | pallet.
     * @return array<string,mixed>
     */
    public static function removeCarton(int $lineId, string $dest, ?int $toPalletId): array
    {
        return Db::tx(static function () use ($lineId, $dest, $toPalletId): array {
            if ($dest === 'pallet' && $toPalletId === null) {
                throw new ApiError(422, 'invalid_input', 'בחרו משטח יעד.');
            }
            [$line, $pallet, $target] = self::lockLine($lineId, $dest === 'pallet' ? $toPalletId : null);
            self::assertNotArchived($pallet);
            if ((int)$line['cartons'] < 1) {
                throw new ApiError(409, 'no_cartons', 'לא נשארו קרטונים בשורה הזו.');
            }
            $spc = (int)$line['spools_per_carton'];
            $productId = (int)$line['product_id'];
            $base = [
                'product_id' => $productId,
                'from_pallet_id' => (int)$line['pallet_id'],
                'qty' => 1,
                'unit' => 'carton',
                'spools' => $spc,
            ];
            $out = ['dest' => $dest, 'spools' => $spc, 'cell' => null, 'to_pallet' => null];

            if ($dest === 'shelf') {
                $prod = Db::one('SELECT id, cell_id, shelf_count FROM products WHERE id = ? FOR UPDATE', [$productId]);
                if ($prod === null) {
                    throw new ApiError(404, 'product_not_found', 'המוצר לא נמצא.');
                }
                Db::run('UPDATE pallet_lines SET cartons = cartons - 1 WHERE id = ?', [$lineId]);
                // No cell yet: the carton is still counted, and the product waits for a cell.
                Db::run(
                    'UPDATE products SET shelf_count = shelf_count + ?, waiting_for_cell = IF(cell_id IS NULL, 1, waiting_for_cell) WHERE id = ?',
                    [$spc, $productId]
                );
                if ($prod['cell_id'] !== null) {
                    $out['cell'] = Db::val(
                        "SELECT CONCAT(cab.code, '-', c.col_idx, '-', c.row_letter)
                         FROM cells c JOIN cabinets cab ON cab.id = c.cabinet_id WHERE c.id = ?",
                        [$prod['cell_id']]
                    );
                }
                $out['movement_id'] = Movements::log($base + ['type' => 'carton_to_shelf', 'cell_id' => $prod['cell_id']]);
            } elseif ($dest === 'wholesale') {
                Db::run('UPDATE pallet_lines SET cartons = cartons - 1 WHERE id = ?', [$lineId]);
                $out['movement_id'] = Movements::log($base + ['type' => 'carton_wholesale']);
            } elseif ($dest === 'pallet') {
                if ($target === null) {
                    throw new ApiError(422, 'invalid_input', 'בחרו משטח יעד אחר.');
                }
                self::assertNotArchived($target);
                Db::run('UPDATE pallet_lines SET cartons = cartons - 1 WHERE id = ?', [$lineId]);
                // Create the line on the target pallet if it is missing.
                $tl = Db::one('SELECT id FROM pallet_lines WHERE pallet_id = ? AND product_id = ? FOR UPDATE', [$toPalletId, $productId]);
                if ($tl === null) {
                    Db::insert('pallet_lines', [
                        'pallet_id' => $toPalletId, 'product_id' => $productId,
                        'cartons' => 1, 'spools_per_carton' => $spc,
                    ]);
                } else {
                    Db::run('UPDATE pallet_lines SET cartons = cartons + 1 WHERE id = ?', [$tl['id']]);
                }
                $out['movement_id'] = Movements::log($base + ['type' => 'carton_to_pallet', 'to_pallet_id' => $toPalletId]);
                $out['to_pallet'] = self::summary($toPalletId);
            } else {
                throw new ApiError(422, 'invalid_input', 'יעד לא תקין.');
            }

            $out['pallet_empty'] = $pallet['status'] === 'active' && self::isEmpty((int)$line['pallet_id']);
            return $out;
        });
    }

    public static function isEmpty(int $palletId): bool
    {
        return (int)Db::val('SELECT COALESCE(SUM(cartons), 0) FROM pallet_lines WHERE pallet_id = ?', [$palletId]) === 0;
    }

    /** +1 carton (correction / return). */
    public static function addCarton(int $lineId): int
    {
        return Db::tx(static function () use ($lineId): int {
            [$line, $pallet] = self::lockLine($lineId);
            self::assertNotArchived($pallet);
            Db::run('UPDATE pallet_lines SET cartons = cartons + 1 WHERE id = ?', [$lineId]);
            return Movements::log([
                'type' => 'carton_add',
                'product_id' => (int)$line['product_id'],
                'to_pallet_id' => (int)$line['pallet_id'],
                'qty' => 1, 'unit' => 'carton', 'spools' => (int)$line['spools_per_carton'],
            ]);
        });
    }

    /** + add product to a pallet (or add cartons to its existing line). */
    public static function addLine(int $palletId, int $productId, int $cartons, int $spc): int
    {
        return Db::tx(static function () use ($palletId, $productId, $cartons, $spc): int {
            self::assertNotArchived(self::lock($palletId));
            if (Db::val('SELECT id FROM products WHERE id = ?', [$productId]) === null) {
                throw new ApiError(404, 'product_not_found', 'המוצר לא נמצא.');
            }
            $line = Db::one('SELECT id FROM pallet_lines WHERE pallet_id = ? AND product_id = ? FOR UPDATE', [$palletId, $productId]);
            if ($line === null) {
                Db::insert('pallet_lines', [
                    'pallet_id' => $palletId, 'product_id' => $productId,
                    'cartons' => $cartons, 'spools_per_carton' => $spc,
                ]);
            } else {
                Db::run('UPDATE pallet_lines SET cartons = cartons + ? WHERE id = ?', [$cartons, $line['id']]);
            }
            return Movements::log([
                'type' => 'line_add',
                'product_id' => $productId,
                'to_pallet_id' => $palletId,
                'qty' => $cartons, 'unit' => 'carton', 'spools' => $spc,
            ]);
        });
    }

    public static function setSpoolsPerCarton(int $lineId, int $spc): void
    {
        Db::tx(static function () use ($lineId, $spc): void {
            [, $pallet] = self::lockLine($lineId);
            self::assertNotArchived($pallet);
            Db::run('UPDATE pallet_lines SET spools_per_carton = ? WHERE id = ?', [$spc, $lineId]);
        });
    }
}
