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
