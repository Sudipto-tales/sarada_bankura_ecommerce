<?php

namespace App\Services\Coins;

use App\Services\Payment\Ledger;
use Vayu\Database\DB;

/**
 * Coins earned from orders (docs/coins.md), called by OrderService::transition (never throws).
 *
 *   delivered → cashback (earn_percent of what was paid in money), lifetime-spend milestones,
 *               monthly streak, and the referral bonus on a referred customer's first order.
 *               All of them wait out the return window (hold_days) before they can be used.
 *   rejected  → coins paid on the order go straight back to the wallet (a "coins" refund).
 *
 * Every grant carries a ref, so running the same event twice never pays twice.
 */
final class Rewards
{
    public static function orderTransition(int $orderId, string $to): void
    {
        if (!Settings::on()) {
            return;
        }
        try {
            if ($to === 'delivered') {
                self::delivered($orderId);
            } elseif ($to === 'rejected') {
                self::rejected($orderId);
            }
        } catch (\Throwable $e) {
            error_log('Coins reward for order ' . $orderId . ' failed: ' . $e->getMessage());
        }
    }

    /**
     * The one-time welcome bonus (welcome_coins). The ref is per customer, so an account gets it once,
     * whether at sign-up or from the back-fill below. Returns the coins granted (0 = none / already had it).
     */
    public static function welcome(int $customerId): int
    {
        $w = (int) Settings::get('welcome_coins');
        if ($w <= 0 || !Settings::on()) {
            return 0;
        }

        return Wallet::credit($customerId, $w, 'earn', ['source' => 'welcome', 'ref' => 'signup:' . $customerId,
            'note' => 'Welcome to ' . Settings::get('name')]) !== null ? $w : 0;
    }

    /** Gives the welcome bonus to every active online account that hasn't had it. Returns how many got it. */
    public static function welcomeExisting(): int
    {
        if ((int) Settings::get('welcome_coins') <= 0 || !Settings::on()) {
            return 0;
        }
        $n = 0;
        foreach (DB::select("SELECT c.id FROM customers c JOIN users u ON u.id = c.user_id WHERE u.status = 'active' ORDER BY c.id") as $c) {
            $n += self::welcome((int) $c['id']) > 0 ? 1 : 0;
        }

        return $n;
    }

    /** @return list<string> what was granted (for tests / admin note) */
    public static function delivered(int $orderId): array
    {
        $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if ($o === null || $o['order_status'] !== 'delivered') {
            return [];
        }
        $cid = (int) $o['customer_id'];
        $at = date('Y-m-d H:i:s', time() + (int) Settings::get('hold_days') * 86400);
        $done = [];

        // ---- cashback on the money part of the order (coins paid with don't earn coins) ----
        $coinPaid = (float) (DB::selectOne("SELECT COALESCE(SUM(amount), 0) AS s FROM payments WHERE order_id = ? AND method = 'coins' AND status = 'received'", [$orderId])['s'] ?? 0);
        $base = max(0.0, (float) $o['grand_total'] - $coinPaid);
        $pct = (float) Settings::get('earn_percent');
        $earn = $pct > 0 ? Wallet::coinsWithin($base * $pct / 100) : 0;
        if ($earn > 0 && Wallet::credit($cid, $earn, 'earn', ['source' => 'cashback', 'order_id' => $orderId, 'ref' => 'cashback:' . $orderId,
            'available_at' => $at, 'note' => 'Order ' . $o['order_number']]) !== null) {
            $done[] = 'cashback ' . $earn;
        }

        // ---- lifetime spend milestones ----
        $spent = self::lifetime($cid);
        foreach (Settings::milestones(true) as $m) {
            if ($spent >= (float) $m['threshold'] && Wallet::credit($cid, (int) $m['coins'], 'earn', ['source' => 'milestone', 'order_id' => $orderId,
                'ref' => 'milestone:' . $m['id'] . ':' . $cid, 'available_at' => $at, 'note' => $m['name'] . ' milestone · ₹' . number_format((float) $m['threshold']) . ' spent']) !== null) {
                $done[] = 'milestone ' . $m['name'];
            }
        }

        // ---- streak: an order delivered in N months in a row ----
        if (Settings::get('streak_enabled')) {
            $n = (int) Settings::get('streak_months');
            $month = date('Y-m', strtotime((string) ($o['delivered_at'] ?: 'now')));
            $streak = self::streak($cid, $month);
            if ($n > 1 && $streak > 0 && $streak % $n === 0 && Wallet::credit($cid, (int) Settings::get('streak_coins'), 'earn', ['source' => 'streak', 'order_id' => $orderId,
                'ref' => 'streak:' . $cid . ':' . $month, 'available_at' => $at, 'note' => $streak . '-month streak']) !== null) {
                $done[] = 'streak ' . $streak;
            }
        }

        // ---- referral: first delivered order of a referred customer ----
        $done = array_merge($done, Referrals::orderDelivered($o, $at));

        return $done;
    }

    /** Declined order: every coin paid on it goes back to the wallet at once. */
    public static function rejected(int $orderId): void
    {
        $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            return;
        }
        $paid = (float) (DB::selectOne("SELECT COALESCE(SUM(amount), 0) AS s FROM payments WHERE order_id = ? AND method = 'coins' AND status = 'received'", [$orderId])['s'] ?? 0);
        $back = (float) (DB::selectOne("SELECT COALESCE(SUM(amount), 0) AS s FROM payment_refunds WHERE order_id = ? AND method = 'coins' AND status = 'paid'", [$orderId])['s'] ?? 0);
        $left = round($paid - $back, 2);
        if ($left > 0) {
            Ledger::refund($orderId, ['method' => 'coins', 'amount' => $left, 'reason' => 'Order declined: coins back to the wallet']);
        }
        // Vouchers used on it can be used again.
        DB::update("UPDATE coin_vouchers SET status = 'active', order_id = NULL, used_at = NULL, updated_at = ? WHERE order_id = ? AND status = 'used'", [date('Y-m-d H:i:s'), $orderId]);
    }

    /** Lifetime spend that counts for milestones: delivered orders, less goods returned. */
    public static function lifetime(int $customerId): float
    {
        $r = DB::selectOne("SELECT COALESCE(SUM(grand_total), 0) AS s FROM orders WHERE customer_id = ? AND order_status = 'delivered'", [$customerId]);
        $credit = 0;
        foreach (DB::select("SELECT id FROM orders WHERE customer_id = ? AND order_status = 'delivered'", [$customerId]) as $row) {
            $credit += \App\Services\Order\ReturnService::creditCents((int) $row['id']);
        }

        return max(0.0, (float) $r['s'] - $credit / 100);
    }

    /** Months in a row (ending with $month) that have a delivered order. */
    public static function streak(int $customerId, ?string $month = null): int
    {
        $months = [];
        foreach (DB::select("SELECT delivered_at FROM orders WHERE customer_id = ? AND order_status = 'delivered' AND delivered_at IS NOT NULL", [$customerId]) as $r) {
            $months[date('Y-m', strtotime((string) $r['delivered_at']))] = true;
        }
        $m = $month ?? date('Y-m');
        if (!isset($months[$m]) && $month === null) {
            $m = date('Y-m', strtotime(date('Y-m-01') . ' -1 month')); // this month may still come
        }
        $n = 0;
        while (isset($months[$m])) {
            $n++;
            $m = date('Y-m', strtotime($m . '-01 -1 month'));
        }

        return $n;
    }

    /**
     * Where the customer stands for the wallet page.
     *
     * @return array{spent: float, tiers: list<array>, next: ?array, progress: int, streak: int, streak_goal: int, earned: list<int>}
     */
    public static function progress(int $customerId): array
    {
        $spent = $customerId > 0 ? self::lifetime($customerId) : 0.0;
        $tiers = Settings::milestones(true);
        $got = $customerId > 0 ? array_map(fn ($r) => (int) explode(':', (string) $r['ref'])[1], DB::select("SELECT ref FROM coin_ledger WHERE customer_id = ? AND ref LIKE 'milestone:%'", [$customerId])) : [];
        $next = null;
        foreach ($tiers as $t) {
            if ($spent < (float) $t['threshold']) {
                $next = $t;
                break;
            }
        }
        $prev = 0.0;
        foreach ($tiers as $t) {
            if ((float) $t['threshold'] <= $spent) {
                $prev = (float) $t['threshold'];
            }
        }
        $progress = $next ? (int) floor(min(100, max(0, ($spent - $prev) / max(1, (float) $next['threshold'] - $prev) * 100))) : 100;

        return ['spent' => $spent, 'tiers' => $tiers, 'next' => $next, 'progress' => $progress, 'earned' => $got,
            'streak' => $customerId > 0 ? self::streak($customerId) : 0, 'streak_goal' => (int) Settings::get('streak_months')];
    }

    /** "Earn ~184 coins" on product / bag pages (0 when cashback is off). */
    public static function estimate(float $amount): int
    {
        $pct = Settings::on() ? (float) Settings::get('earn_percent') : 0;

        return $pct > 0 ? Wallet::coinsWithin($amount * $pct / 100) : 0;
    }
}
