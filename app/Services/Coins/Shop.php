<?php

namespace App\Services\Coins;

use App\Services\Payment\Audit;
use App\Services\Store\Catalog;
use Vayu\Database\DB;
use Vayu\Validation\ValidationException;

/**
 * Coin shop (docs/coins.md): the admin lists rewards, customers redeem coins for them.
 * A redeemed reward becomes a voucher in the wallet, used at checkout:
 *
 *   gift      a product sent free with the next order (an order line at ₹0)
 *   discount  ₹ off an order above min_order (an order discount: it lowers the GST base)
 *
 * The voucher keeps its coins, so a voucher that runs out unused goes back as coins.
 */
final class Shop
{
    public const KINDS = ['gift' => 'Free gift', 'discount' => 'Discount voucher'];
    public const SESSION = 'coin_vouchers';

    /* ============================================================ rewards (admin) */

    /** @return list<array<string,mixed>> live rewards (dates, stock), with the product photo */
    public static function rewards(bool $all = false): array
    {
        if (!Settings::ready()) {
            return [];
        }
        $now = date('Y-m-d H:i:s');
        $rows = DB::select('SELECT r.*, p.name AS product_name, p.slug AS product_slug, v.title AS variant_title FROM coin_rewards r
            LEFT JOIN products p ON p.id = r.product_id LEFT JOIN product_variants v ON v.id = r.variant_id'
            . ($all ? '' : " WHERE r.is_active = 1 AND (r.starts_at IS NULL OR r.starts_at <= ?) AND (r.ends_at IS NULL OR r.ends_at > ?) AND (r.stock IS NULL OR r.stock > 0)
                AND (r.kind <> 'gift' OR p.status = 'active')")
            . ' ORDER BY r.sort, r.coins, r.id', $all ? [] : [$now, $now]);
        $imgs = [];
        $pids = array_values(array_unique(array_filter(array_map(fn ($r) => (int) $r['product_id'], $rows))));
        if ($pids) {
            foreach (Catalog::cards($pids) as $c) {
                $imgs[(int) $c['id']] = $c['image'] ?? null;
            }
        }
        foreach ($rows as &$r) {
            $r['image'] = $imgs[(int) $r['product_id']] ?? null;
        }

        return $rows;
    }

    public static function reward(int $id): ?array
    {
        return DB::selectOne('SELECT r.*, p.name AS product_name, v.title AS variant_title FROM coin_rewards r LEFT JOIN products p ON p.id = r.product_id
            LEFT JOIN product_variants v ON v.id = r.variant_id WHERE r.id = ?', [$id]);
    }

    /**
     * Create / update a reward from the admin form.
     *
     * @param array<string,mixed> $in
     */
    public static function save(?int $id, array $in, ?int $by = null): int
    {
        $err = [];
        $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 120);
        $kind = (string) ($in['kind'] ?? '');
        $coins = (int) str_replace([',', ' '], '', (string) ($in['coins'] ?? ''));
        if ($title === '') {
            $err['title'][] = 'Give the reward a name.';
        }
        if (!isset(self::KINDS[$kind])) {
            $err['kind'][] = 'Choose a gift or a discount.';
        }
        if ($coins <= 0) {
            $err['coins'][] = 'Enter the coin price.';
        }
        $row = ['title' => $title, 'kind' => $kind, 'coins' => $coins, 'description' => blank_to_null(mb_substr(trim((string) ($in['description'] ?? '')), 0, 255)),
            'product_id' => null, 'variant_id' => null, 'gift_qty' => 1, 'discount_value' => 0,
            'min_order' => round(max(0, (float) str_replace([',', '₹', ' '], '', (string) ($in['min_order'] ?? '0'))), 2),
            'stock' => trim((string) ($in['stock'] ?? '')) === '' ? null : max(0, (int) $in['stock']),
            'per_customer' => max(1, (int) ($in['per_customer'] ?? 1)), 'valid_days' => max(1, min(3650, (int) ($in['valid_days'] ?? 90))),
            'starts_at' => blank_to_null(str_replace('T', ' ', trim((string) ($in['starts_at'] ?? '')))), 'ends_at' => blank_to_null(str_replace('T', ' ', trim((string) ($in['ends_at'] ?? '')))),
            'is_active' => !empty($in['is_active']) ? 1 : 0, 'sort' => (int) ($in['sort'] ?? 0)];
        if ($kind === 'gift') {
            $sku = trim((string) ($in['product'] ?? ''));
            $p = $sku === '' ? null : DB::selectOne("SELECT id, name FROM products WHERE (LOWER(sku) = ? OR LOWER(slug) = ? OR id = ?) AND status <> 'archived'", [mb_strtolower($sku), mb_strtolower($sku), ctype_digit($sku) ? (int) $sku : 0]);
            if ($p === null) {
                $err['product'][] = 'Enter the SKU (or link name) of the product to give.';
            } else {
                $row['product_id'] = (int) $p['id'];
                $variants = DB::select("SELECT id, sku, title FROM product_variants WHERE product_id = ? AND status = 'active' ORDER BY sort, id", [(int) $p['id']]);
                if ($variants) {
                    $vsku = mb_strtolower(trim((string) ($in['variant'] ?? '')));
                    $v = null;
                    foreach ($variants as $x) {
                        if ($vsku !== '' && (mb_strtolower((string) $x['sku']) === $vsku || mb_strtolower((string) $x['title']) === $vsku)) {
                            $v = $x;
                        }
                    }
                    $v ??= $variants[0];
                    $row['variant_id'] = (int) $v['id'];
                }
            }
            $row['gift_qty'] = max(0.001, round((float) ($in['gift_qty'] ?? 1), 3));
        } elseif ($kind === 'discount') {
            $row['discount_value'] = round((float) str_replace([',', '₹', ' '], '', (string) ($in['discount_value'] ?? '')), 2);
            if ($row['discount_value'] <= 0) {
                $err['discount_value'][] = 'Enter the ₹ off.';
            } elseif ($row['min_order'] > 0 && $row['discount_value'] > $row['min_order']) {
                $err['discount_value'][] = 'The discount can’t be more than the minimum order.';
            }
        }
        if ($err) {
            throw new ValidationException($err);
        }
        $now = date('Y-m-d H:i:s');
        if ($id) {
            DB::table('coin_rewards')->where('id', $id)->update($row + ['updated_at' => $now]);
        } else {
            $id = (int) DB::table('coin_rewards')->insertGetId($row + ['created_at' => $now, 'updated_at' => $now]);
        }
        Audit::log('coin_reward', $id, 'save', ['title' => ['', $title], 'coins' => ['', $coins], 'active' => ['', $row['is_active']]], $by);

        return $id;
    }

    /* ============================================================ redeem */

    /** Spend coins on a reward → a voucher in the wallet. */
    public static function redeem(int $customerId, int $rewardId): array
    {
        $r = null;
        foreach (self::rewards() as $x) {
            if ((int) $x['id'] === $rewardId) {
                $r = $x;
            }
        }
        if ($r === null) {
            throw new CoinException('This reward isn’t available any more.');
        }
        $mine = (int) DB::table('coin_vouchers')->where('customer_id', $customerId)->where('reward_id', $rewardId)->whereIn('status', ['active', 'used'])->count();
        if ($mine >= (int) $r['per_customer']) {
            throw new CoinException('You already have this reward' . ((int) $r['per_customer'] > 1 ? ' ' . (int) $r['per_customer'] . ' times' : '') . '.');
        }
        $coins = (int) $r['coins'];
        if (Wallet::balance($customerId)['available'] < $coins) {
            throw new CoinException('You need ' . Wallet::fmt($coins) . ' coins for this.');
        }

        return DB::transaction(static function () use ($customerId, $r, $coins): array {
            if ($r['stock'] !== null && DB::update('UPDATE coin_rewards SET stock = stock - 1 WHERE id = ? AND stock > 0', [(int) $r['id']]) !== 1) {
                throw new CoinException('This reward just ran out.');
            }
            $now = date('Y-m-d H:i:s');
            $code = 'CV' . strtoupper(bin2hex(random_bytes(4)));
            $vid = (int) DB::table('coin_vouchers')->insertGetId(['customer_id' => $customerId, 'reward_id' => (int) $r['id'], 'code' => $code, 'status' => 'active',
                'coins' => $coins, 'expires_at' => date('Y-m-d H:i:s', time() + (int) $r['valid_days'] * 86400), 'created_at' => $now, 'updated_at' => $now]);
            Wallet::spend($customerId, $coins, 'redeem', ['source' => 'shop', 'ref' => 'voucher:' . $vid, 'note' => $r['title']]);

            return ['voucher_id' => $vid, 'code' => $code, 'title' => (string) $r['title']];
        });
    }

    /** @return list<array<string,mixed>> the customer's vouchers (active first) */
    public static function vouchers(int $customerId, bool $activeOnly = false): array
    {
        self::expireFor($customerId);

        return DB::select('SELECT v.*, r.title, r.kind, r.discount_value, r.min_order, r.product_id, r.variant_id, r.gift_qty, r.description FROM coin_vouchers v
            JOIN coin_rewards r ON r.id = v.reward_id WHERE v.customer_id = ?' . ($activeOnly ? " AND v.status = 'active'" : '') . "
            ORDER BY CASE v.status WHEN 'active' THEN 0 ELSE 1 END, v.id DESC LIMIT 50", [$customerId]);
    }

    /** Vouchers that ran out unused: their coins go back (promo). */
    public static function expireFor(int $customerId): void
    {
        foreach (DB::select("SELECT * FROM coin_vouchers WHERE customer_id = ? AND status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?", [$customerId, date('Y-m-d H:i:s')]) as $v) {
            DB::transaction(static function () use ($v): void {
                if (DB::update("UPDATE coin_vouchers SET status = 'expired', updated_at = ? WHERE id = ? AND status = 'active'", [date('Y-m-d H:i:s'), (int) $v['id']]) === 1) {
                    Wallet::credit((int) $v['customer_id'], (int) $v['coins'], 'refund', ['source' => 'voucher', 'ref' => 'voucher-back:' . $v['id'], 'note' => 'Unused voucher ' . $v['code'] . ' · coins back']);
                }
            });
        }
    }

    /* ============================================================ checkout */

    /** Voucher ids the customer picked for this bag (session), still active and theirs. */
    public static function applied(int $customerId): array
    {
        $ids = array_map('intval', (array) session()->get(self::SESSION, []));
        if ($ids === [] || $customerId <= 0) {
            return [];
        }
        $out = [];
        foreach (self::vouchers($customerId, true) as $v) {
            if (in_array((int) $v['id'], $ids, true)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    public static function toggle(int $customerId, int $voucherId, bool $on): void
    {
        $ids = array_values(array_diff(array_map('intval', (array) session()->get(self::SESSION, [])), [$voucherId]));
        if ($on) {
            $mine = DB::selectOne("SELECT v.id, r.kind FROM coin_vouchers v JOIN coin_rewards r ON r.id = v.reward_id WHERE v.id = ? AND v.customer_id = ? AND v.status = 'active'", [$voucherId, $customerId]);
            if ($mine === null) {
                throw new CoinException('This voucher can’t be used.');
            }
            // One discount voucher per order; gifts can be combined.
            if ($mine['kind'] === 'discount') {
                foreach (self::applied($customerId) as $v) {
                    if ($v['kind'] === 'discount') {
                        $ids = array_values(array_diff($ids, [(int) $v['id']]));
                    }
                }
            }
            $ids[] = $voucherId;
        }
        session()->put(self::SESSION, $ids);
    }

    public static function clear(): void
    {
        session()->forget(self::SESSION);
    }

    /**
     * What the applied vouchers do to a bag whose taxable value is $taxable.
     *
     * @return array{discount: float, gifts: list<array>, ids: list<int>, skipped: list<string>}
     */
    public static function effect(int $customerId, float $taxable): array
    {
        $out = ['discount' => 0.0, 'gifts' => [], 'ids' => [], 'skipped' => []];
        foreach (self::applied($customerId) as $v) {
            if ((float) $v['min_order'] > 0 && $taxable < (float) $v['min_order']) {
                $out['skipped'][] = $v['title'] . ' needs an order of ' . store_inr($v['min_order']) . ' or more.';
                continue;
            }
            if ($v['kind'] === 'discount') {
                $out['discount'] = round(min($taxable, (float) $v['discount_value']), 2);
            } else {
                $out['gifts'][] = ['product_id' => (int) $v['product_id'], 'variant_id' => (int) $v['variant_id'], 'qty' => (float) $v['gift_qty'], 'title' => (string) $v['title']];
            }
            $out['ids'][] = (int) $v['id'];
        }

        return $out;
    }
}
