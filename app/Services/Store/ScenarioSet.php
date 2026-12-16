<?php

namespace App\Services\Store;

use App\Services\Catalog\SetService;
use Vayu\Database\DB;

/**
 * Read side of scenario sets for the storefront (docs/scenario-sets.md). Only active sets show;
 * a set is buyable when every part can be bought and none is out of stock.
 */
final class ScenarioSet
{
    /** The set a part product belongs to, ready for the product page; null when none or not active. */
    public static function forProduct(int $productId, bool $setMode = false): ?array
    {
        $info = SetService::forProduct($productId);
        if ($info === null || $info['status'] !== 'active') {
            return null;
        }
        $setId = (int) $info['set_id'];
        $items = DB::select('SELECT product_id, part_label, position FROM product_set_items WHERE set_id = ? ORDER BY sort, id', [$setId]);
        $cards = [];
        foreach (Catalog::cards(array_map(static fn($i) => (int) $i['product_id'], $items)) as $c) {
            $cards[$c['id']] = $c;
        }
        $swatches = self::images('product', array_keys($cards), ['swatch']);
        $parts = [];
        foreach ($items as $n => $i) {
            $c = $cards[(int) $i['product_id']] ?? null;
            if ($c === null) {
                return null; // a part is hidden (draft/archived): the set can't be shown
            }
            $parts[] = [
                'id' => $c['id'], 'no' => $n + 1, 'name' => $c['name'], 'sku' => $c['sku'], 'url' => $c['url'],
                'label' => (string) ($i['part_label'] ?: 'Part ' . ($n + 1)), 'position' => (string) ($i['position'] ?? ''),
                'price' => (float) $c['price'], 'unit' => (string) $c['unit'], 'pack_qty' => $c['pack_qty'], 'pack_unit' => $c['pack_unit'],
                'stock' => $c['stock'], 'buyable' => $c['buyable'] && $c['stock'] !== 'out' && $c['cta'] === 'add',
                'swatch' => $swatches[$c['id']]['swatch'][0] ?? $c['image'],
                'here' => $c['id'] === $productId,
            ];
        }
        $sum = round(array_sum(array_column($parts, 'price')), 2);
        $price = $info['set_price'] !== null ? (float) $info['set_price'] : $sum;
        $setImgs = self::images('set', [$setId], ['cover', 'gallery', 'scenario', 'banner'])[$setId] ?? [];
        $set = DB::selectOne('SELECT description FROM product_sets WHERE id = ?', [$setId]);
        $missing = array_values(array_map(static fn($p) => $p['label'], array_filter($parts, static fn($p) => !$p['buyable'])));

        return [
            'id' => $setId, 'name' => (string) $info['set_name'], 'description' => (string) ($set['description'] ?? ''),
            'mode' => $setMode, 'part_no' => (int) $info['part_no'], 'part_count' => count($parts), 'parts' => $parts,
            'here' => $parts[(int) $info['part_no'] - 1],
            'sum' => $sum, 'price' => $price, 'save' => max(0.0, round($sum - $price, 2)),
            'buyable' => $missing === [], 'missing' => $missing,
            'cover' => $setImgs['cover'][0] ?? null, 'wall' => $setImgs['gallery'][0] ?? null,
            'scenario' => $setImgs['scenario'][0] ?? ($setImgs['cover'][0] ?? null), 'banner' => $setImgs['banner'][0] ?? null,
        ];
    }

    /**
     * Active sets whose parts are all listed (the same rule as forProduct: otherwise the part picker
     * is not shown, so no part may be hidden).
     *
     * @return list<array{name:string, set_price:?float, shown:int, parts:list<int>, labels:list<string>}>
     */
    private static function live(): array
    {
        $sets = [];
        foreach (DB::select("SELECT s.id, s.name, s.set_price, s.shown_product_id, i.product_id, i.part_label,
                                    CASE WHEN p.status IN " . Catalog::LISTED . " THEN 1 ELSE 0 END AS listed
                             FROM product_sets s JOIN product_set_items i ON i.set_id = s.id LEFT JOIN products p ON p.id = i.product_id
                             WHERE s.status = 'active' ORDER BY s.id, i.sort, i.id") as $r) {
            $sets[(int) $r['id']][] = $r;
        }
        $out = [];
        foreach ($sets as $rows) {
            if (in_array(0, array_map(static fn($r) => (int) $r['listed'], $rows), true)) {
                continue;
            }
            $ids = array_map(static fn($r) => (int) $r['product_id'], $rows);
            $out[] = [
                'name' => (string) $rows[0]['name'],
                'set_price' => $rows[0]['set_price'] !== null ? (float) $rows[0]['set_price'] : null,
                'shown' => SetService::shownPart($rows[0]['shown_product_id'], $ids),
                'parts' => $ids,
                'labels' => array_map(static fn($r) => (string) ($r['part_label'] ?? ''), $rows),
            ];
        }

        return $out;
    }

    /**
     * Parts kept out of shop lists, search and counts: one part per set is shown, the others are
     * picked on its page. Their own pages still open.
     *
     * @return array<int,int> hidden product id => the shown part's product id
     */
    public static function hiddenParts(): array
    {
        $out = [];
        foreach (self::live() as $s) {
            foreach ($s['parts'] as $pid) {
                if ($pid !== $s['shown']) {
                    $out[$pid] = $s['shown'];
                }
            }
        }

        return $out;
    }

    /** SQL that drops hidden parts, e.g. " AND p.id NOT IN (2,3)"; empty when there are none. */
    public static function notHiddenSql(string $column): string
    {
        $ids = array_keys(self::hiddenParts());

        return $ids === [] ? '' : ' AND ' . $column . ' NOT IN (' . implode(',', $ids) . ')';
    }

    /** Set name and part labels, so a search for any part finds the shown one. @return array<int,string> shown product id => text */
    public static function searchText(): array
    {
        $out = [];
        foreach (self::live() as $s) {
            $out[$s['shown']] = $s['name'] . ' ' . implode(' ', $s['labels']);
        }

        return $out;
    }

    /** Card line "Part 1 of 3 · Full set ₹3,999". @return array<int,array{no:int,count:int,price:?float}> by product id */
    public static function cardLines(): array
    {
        $out = [];
        foreach (self::live() as $s) {
            foreach ($s['parts'] as $i => $pid) {
                $out[$pid] = ['no' => $i + 1, 'count' => count($s['parts']), 'price' => $s['set_price']];
            }
        }

        return $out;
    }

    /**
     * Gallery for a part page or full-set mode.
     * Part → its own shots, then the full scene. Full set → full scene, each part's design, the scene on a wall.
     *
     * @param list<array> $partGallery @return list<array>
     */
    public static function gallery(array $set, array $partGallery): array
    {
        if (!$set['mode']) {
            return array_values(array_filter(array_merge($partGallery, [$set['cover'] ? $set['cover'] + ['label' => 'The full scene — all ' . $set['part_count'] . ' parts'] : null])));
        }
        $shots = [$set['cover'] ? $set['cover'] + ['label' => 'The full scene — all ' . $set['part_count'] . ' parts'] : null];
        foreach ($set['parts'] as $p) {
            $shots[] = $p['swatch'] ? $p['swatch'] + ['label' => $p['label']] : null;
        }
        $shots[] = $set['wall'] ? $set['wall'] + ['label' => 'The full scene on a wall'] : null;

        return array_values(array_filter($shots));
    }

    /** Active set id of a part product, 0 when none. */
    public static function activeSetOf(int $productId): int
    {
        return (int) (DB::selectOne("SELECT s.id FROM product_set_items i JOIN product_sets s ON s.id = i.set_id WHERE i.product_id = ? AND s.status = 'active'", [$productId])['id'] ?? 0);
    }

    /**
     * Bag groups for scenario sets (owner rule 2026-11-29): the set price applies only to COMPLETE sets.
     * complete = min(qty of each part in the bag, however it was added); discount = complete × (parts' total − set price).
     * Lines are matched by product, so parts added one by one count the same as "Full set".
     *
     * @param list<array<string,mixed>> $lines Cart::lines()
     * @return array<int,array{set_id:int,name:string,parts:int,have:int,complete:int,sum:float,set_price:?float,discount:float,missing:list<string>,line_ids:list<int>}>
     */
    public static function groups(array $lines): array
    {
        $byProduct = [];
        foreach ($lines as $l) {
            $byProduct[(int) $l['product_id']][] = $l;
        }
        if ($byProduct === []) {
            return [];
        }
        $in = implode(',', array_keys($byProduct));
        $sets = DB::select("SELECT DISTINCT s.id, s.name, s.set_price FROM product_set_items i JOIN product_sets s ON s.id = i.set_id
            WHERE i.product_id IN ($in) AND s.status = 'active' ORDER BY s.id");
        $out = [];
        foreach ($sets as $s) {
            $sid = (int) $s['id'];
            $parts = DB::select('SELECT product_id, part_label FROM product_set_items WHERE set_id = ? ORDER BY sort, id', [$sid]);
            $complete = PHP_INT_MAX;
            $have = 0;
            $sum = 0.0;
            $missing = [];
            $lineIds = [];
            foreach ($parts as $n => $pt) {
                $ls = $byProduct[(int) $pt['product_id']] ?? [];
                $okLines = array_filter($ls, static fn($l) => $l['line_ok']);
                $qty = array_sum(array_column($okLines, 'qty'));
                foreach ($ls as $l) {
                    $lineIds[] = (int) $l['line_id'];
                }
                $have += $ls !== [] ? 1 : 0;
                if ($qty <= 0) {
                    $missing[] = (string) ($pt['part_label'] ?: 'Part ' . ($n + 1));
                }
                $complete = min($complete, (int) floor($qty));
                $sum += $okLines !== [] ? (float) array_values($okLines)[0]['price'] : (float) (DB::selectOne('SELECT price FROM product_pricing WHERE product_id = ?', [(int) $pt['product_id']])['price'] ?? 0);
            }
            $complete = $complete === PHP_INT_MAX ? 0 : $complete;
            $price = $s['set_price'] !== null ? (float) $s['set_price'] : null;
            $each = $price !== null ? max(0.0, round($sum - $price, 2)) : 0.0;
            $out[$sid] = [
                'set_id' => $sid, 'name' => (string) $s['name'], 'parts' => count($parts), 'have' => $have, 'complete' => $complete,
                'sum' => round($sum, 2), 'set_price' => $price, 'discount' => round($complete * $each, 2), 'missing' => $missing, 'line_ids' => $lineIds,
            ];
        }

        return $out;
    }

    /**
     * Split each complete set's discount over its part lines, in proportion to the part prices, so every
     * box carries its share of the set price (returns then refund that share — ReturnService::valueCents).
     * Per part: complete × price × (parts' total − set price) / parts' total; rounding goes to the last part.
     *
     * @param list<array<string,mixed>> $lines Cart::lines()
     * @return array<int,float> line_id => discount
     */
    public static function lineDiscounts(array $lines): array
    {
        $out = [];
        foreach (self::groups($lines) as $g) {
            if ($g['discount'] <= 0 || $g['sum'] <= 0) {
                continue;
            }
            $first = [];
            foreach ($lines as $l) {
                if ($l['line_ok'] && in_array((int) $l['line_id'], $g['line_ids'], true)) {
                    $first[(int) $l['product_id']] ??= $l;
                }
            }
            $left = $g['discount'];
            $i = 0;
            foreach ($first as $l) {
                $d = ++$i === count($first) ? round($left, 2) : round($g['complete'] * (float) $l['price'] * ($g['sum'] - (float) $g['set_price']) / $g['sum'], 2);
                $out[(int) $l['line_id']] = min($d, (float) $l['line_total']);
                $left = round($left - $d, 2);
            }
        }

        return $out;
    }

    /** @param list<int> $ids @param list<string> $roles @return array<int,array<string,list<array{src:string,full:string,alt:string,role:string}>>> */
    private static function images(string $type, array $ids, array $roles): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $rl = implode(',', array_map(static fn($r) => "'" . $r . "'", $roles));
        $out = [];
        foreach (DB::select("SELECT l.owner_id, l.role, m.path, m.thumb_path, m.alt_text FROM media_links l JOIN media m ON m.id = l.media_id
                WHERE l.owner_type = ? AND l.owner_id IN ($in) AND l.role IN ($rl) AND m.kind = 'image' AND m.disk = 'public'
                ORDER BY l.sort, l.id", [$type]) as $r) {
            $out[(int) $r['owner_id']][$r['role']][] = [
                'src' => (string) ($r['thumb_path'] ?: $r['path']), 'full' => (string) $r['path'],
                'alt' => (string) ($r['alt_text'] ?? ''), 'role' => (string) $r['role'],
            ];
        }

        return $out;
    }
}
