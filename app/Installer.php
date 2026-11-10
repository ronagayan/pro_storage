<?php
declare(strict_types=1);

namespace App;

/** Schema + seed data. Idempotent: safe to run again. */
final class Installer
{
    /** @return array<int,string> log lines */
    public static function run(): array
    {
        $log = [];
        $sql = (string)file_get_contents(APP_ROOT . '/sql/schema.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        $count = 0;
        foreach (preg_split('/;\s*$/m', $sql) ?: [] as $stmt) {
            if (trim($stmt) !== '') {
                Db::pdo()->exec($stmt);
                $count++;
            }
        }
        $log[] = "סכמה: $count טבלאות נבדקו/נוצרו";

        Db::tx(static function () use (&$log): void {
            if ((int)Db::val('SELECT COUNT(*) FROM segments') === 0) {
                // Inverted U: right wall bottom-up 1,2; corner 3; top wall 4; corner 5; left wall down 6,7.
                $map = [1 => [2, 2], 2 => [2, 1], 3 => [2, 0], 4 => [1, 0], 5 => [0, 0], 6 => [0, 1], 7 => [0, 2]];
                $slots = 0;
                foreach ($map as $id => [$col, $row]) {
                    $corner = in_array($id, [3, 5], true);
                    Db::insert('segments', ['id' => $id, 'is_corner' => (int)$corner, 'map_col' => $col, 'map_row' => $row]);
                    foreach (['BR', 'BL', 'FR', 'FL'] as $pos) {
                        Db::insert('slots', ['id' => "$id-B-$pos", 'segment_id' => $id, 'level' => 'B', 'pos' => $pos]);
                        $slots++;
                    }
                    foreach ($corner ? ['R', 'M', 'L'] : ['R', 'L'] as $pos) {
                        Db::insert('slots', ['id' => "$id-T-$pos", 'segment_id' => $id, 'level' => 'T', 'pos' => $pos]);
                        $slots++;
                    }
                }
                $log[] = "נוצרו 7 מקטעים ו-$slots מקומות משטח";
            }

            if ((int)Db::val('SELECT COUNT(*) FROM tags') === 0) {
                $colors = [
                    ['אדום', '#e53935'], ['כתום', '#fb8c00'], ['צהוב', '#fdd835'], ['ירוק', '#43a047'],
                    ['טורקיז', '#00a99d'], ['כחול', '#1e73e8'], ['סגול', '#8e44ad'], ['ורוד', '#ec6fa9'],
                    ['לבן', '#ffffff'], ['שחור', '#1a1a1a'],
                ];
                $id = 1;
                foreach ($colors as [$name, $hex]) {
                    for ($sub = 1; $sub <= 3; $sub++) {
                        Db::insert('tags', ['id' => $id++, 'color_name' => $name, 'color_hex' => $hex, 'sub_number' => $sub]);
                    }
                }
                $log[] = 'נוצרו 30 תגיות (10 צבעים × 3)';
            }

            if ((int)Db::val('SELECT COUNT(*) FROM brands') === 0) {
                foreach (['Profilament', 'eSun', 'Elegoo'] as $name) {
                    Db::insert('brands', ['name' => $name, 'default_weight_g' => 1000, 'default_diameter_mm' => 1.75]);
                }
                $log[] = 'נוצרו מותגים: Profilament, eSun, Elegoo';
            }

            $defaults = [
                'threshold' => '3',
                'push_days' => '0,1,2,3,4', // Sunday..Thursday (0 = Sunday)
                'push_time' => '08:00',
                'go_live_at' => null,
            ];
            foreach ($defaults as $k => $v) {
                if (Db::one('SELECT `key` FROM settings WHERE `key` = ?', [$k]) === null) {
                    Db::insert('settings', ['key' => $k, 'value' => $v]);
                }
            }
        });
        $log[] = 'ההתקנה הושלמה';
        return $log;
    }
}
