<?php

namespace App\Services\Catalog;

use App\Controllers\Admin\CatalogController;
use App\Services\Media\MediaService;
use App\Services\Store\Catalog as StoreCatalog;
use App\Services\Store\Listing;
use Vayu\Database\DB;

/**
 * Scenario sets (docs/scenario-sets.md). The only writer of product_sets and product_set_items.
 * A set groups 2–6 part products; each part keeps its own SKU, price and stock.
 */
class SetService
{
    public const STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived'];
    public const POSITIONS = ['left' => 'Left', 'middle' => 'Middle', 'right' => 'Right', 'top' => 'Top', 'bottom' => 'Bottom'];
    public const MIN_PARTS = 2;
    public const MAX_PARTS = 6;

    /**
     * Create (id = null) or update a set with its parts.
     *
     * @param array{name?:string,slug?:string,status?:string,description?:?string,set_price?:mixed,shown_product_id?:mixed,meta_title?:?string,meta_description?:?string} $data
     * @param list<array{product_id:int|string,part_label?:?string,position?:?string}> $parts in display order
     * @return int set id
     */
    public static function save(?int $id, array $data, array $parts): int
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new SetException('Give the set a name.');
        }
        $slug = CatalogController::slugify(trim((string) ($data['slug'] ?? '')) ?: $name);
        $clash = DB::table('product_sets')->where('slug', $slug);
        if ($id !== null) {
            $clash->where('id', '!=', $id);
        }
        if ($clash->exists()) {
            throw new SetException('Another set already uses the link "' . $slug . '".');
        }
        if ($id !== null && !DB::table('product_sets')->where('id', $id)->exists()) {
            throw new SetException('That set no longer exists.');
        }

        $clean = [];
        foreach ($parts as $p) {
            $pid = (int) ($p['product_id'] ?? 0);
            if ($pid <= 0 || isset($clean[$pid])) {
                continue;
            }
            $pos = (string) ($p['position'] ?? '');
            $clean[$pid] = [
                'product_id' => $pid,
                'part_label' => mb_substr(trim((string) ($p['part_label'] ?? '')), 0, 80) ?: null,
                'position' => isset(self::POSITIONS[$pos]) ? $pos : null,
            ];
        }
        if (count($clean) < self::MIN_PARTS || count($clean) > self::MAX_PARTS) {
            throw new SetException('A set needs ' . self::MIN_PARTS . ' to ' . self::MAX_PARTS . ' parts.');
        }
        $ids = array_keys($clean);
        $in = implode(',', $ids);
        $found = DB::select("SELECT id, name FROM products WHERE id IN ($in) AND status <> 'archived'");
        if (count($found) !== count($ids)) {
            throw new SetException('One of the parts is missing or archived.');
        }
        $taken = DB::select("SELECT i.product_id, p.name AS product, s.name AS set_name FROM product_set_items i
            JOIN products p ON p.id = i.product_id JOIN product_sets s ON s.id = i.set_id
            WHERE i.product_id IN ($in)" . ($id !== null ? ' AND i.set_id <> ' . $id : ''));
        if ($taken) {
            throw new SetException('"' . $taken[0]['product'] . '" is already a part of "' . $taken[0]['set_name'] . '".');
        }

        $price = $data['set_price'] ?? null;
        $price = ($price === null || trim((string) $price) === '') ? null : round((float) $price, 2);
        if ($price !== null) {
            $total = self::partsTotal($ids);
            if ($price <= 0) {
                throw new SetException('The set price must be above zero, or left empty.');
            }
            if ($price > $total) {
                throw new SetException('The set price (₹' . number_format($price, 2) . ') is above the parts\' total (₹' . number_format($total, 2) . ').');
            }
        }

        // The part shown in the shop. Not sent = keep the current choice; not a part (any more) = first part.
        $shown = (int) (array_key_exists('shown_product_id', $data)
            ? $data['shown_product_id']
            : ($id !== null ? self::find($id)['shown_product_id'] ?? 0 : 0));

        $status = (string) ($data['status'] ?? 'draft');
        $row = [
            'name' => mb_substr($name, 0, 150),
            'slug' => $slug,
            'status' => isset(self::STATUSES[$status]) ? $status : 'draft',
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'set_price' => $price,
            'shown_product_id' => isset($clean[$shown]) ? $shown : null,
            'meta_title' => mb_substr(trim((string) ($data['meta_title'] ?? '')), 0, 160) ?: null,
            'meta_description' => mb_substr(trim((string) ($data['meta_description'] ?? '')), 0, 300) ?: null,
        ];
        $now = date('Y-m-d H:i:s');

        $saved = DB::transaction(static function () use ($id, $row, $clean, $now): int {
            if ($id === null) {
                $id = (int) DB::table('product_sets')->insertGetId($row + ['created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('product_sets')->where('id', $id)->update($row + ['updated_at' => $now]);
                DB::table('product_set_items')->where('set_id', $id)->delete();
            }
            $sort = 0;
            foreach ($clean as $p) {
                DB::table('product_set_items')->insert($p + ['set_id' => $id, 'sort' => $sort++, 'created_at' => $now, 'updated_at' => $now]);
            }

            return $id;
        });
        self::forgetStoreCaches();

        return $saved;
    }

    public static function delete(int $id): void
    {
        DB::transaction(static function () use ($id): void {
            DB::table('product_set_items')->where('set_id', $id)->delete();
            DB::table('product_sets')->where('id', $id)->delete();
        });
        MediaService::detachAll('set', $id);
        self::forgetStoreCaches();
    }

    /** Which part the shop lists: the chosen one, else the first. @param list<int> $partIds in display order */
    public static function shownPart(mixed $chosen, array $partIds): int
    {
        return in_array((int) $chosen, $partIds, true) ? (int) $chosen : (int) ($partIds[0] ?? 0);
    }

    private static function forgetStoreCaches(): void
    {
        StoreCatalog::forgetChrome();
        Listing::forget();
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return DB::selectOne('SELECT * FROM product_sets WHERE id = ?', [$id]) ?: null;
    }

    /**
     * Parts of a set in order, with live price and stock.
     *
     * @return list<array<string,mixed>>
     */
    public static function parts(int $setId): array
    {
        return array_map(static fn($r) => $r + [
            'buyable' => $r['product_status'] === 'active' && ($r['stock_qty'] === null || (float) $r['stock_qty'] > 0),
        ], DB::select("SELECT i.product_id, i.part_label, i.position, i.sort, p.name, p.sku, p.status AS product_status,
                pr.price, pr.unit, s.quantity AS stock_qty, s.unit AS stock_unit, " . MediaService::coverSql('product', 'p.id') . " AS cover
            FROM product_set_items i JOIN products p ON p.id = i.product_id
            LEFT JOIN product_pricing pr ON pr.product_id = p.id LEFT JOIN inventory_stock s ON s.product_id = p.id
            WHERE i.set_id = ? ORDER BY i.sort, i.id", [$setId]));
    }

    /** The set a product belongs to, with its place: {set_id, set_name, slug, status, set_price, part_no, part_count, is_shown}. */
    public static function forProduct(int $productId): ?array
    {
        $r = DB::selectOne('SELECT s.id AS set_id, s.name AS set_name, s.slug, s.status, s.set_price, s.shown_product_id, i.sort, i.id AS item_id
            FROM product_set_items i JOIN product_sets s ON s.id = i.set_id WHERE i.product_id = ?', [$productId]);
        if (!$r) {
            return null;
        }
        $ids = array_map(static fn($x) => (int) $x['product_id'], DB::select('SELECT product_id FROM product_set_items WHERE set_id = ? ORDER BY sort, id', [(int) $r['set_id']]));
        $r['part_no'] = (int) array_search($productId, $ids, true) + 1;
        $r['part_count'] = count($ids);
        $r['is_shown'] = self::shownPart($r['shown_product_id'], $ids) === $productId;

        return $r;
    }

    /** Sum of the parts' current box prices. @param list<int> $productIds */
    public static function partsTotal(array $productIds): float
    {
        if (!$productIds) {
            return 0.0;
        }
        $in = implode(',', array_map('intval', $productIds));

        return round((float) (DB::selectOne("SELECT COALESCE(SUM(price), 0) AS t FROM product_pricing WHERE product_id IN ($in)")['t'] ?? 0), 2);
    }
}
