<?php

namespace App\Services\Coins;

use Vayu\Database\DB;

/**
 * The coin wallet (docs/coins.md) — the ONLY writer of coin_lots, coin_ledger and coin_holds.
 *
 * Coins live in lots: every credit is a lot (paid = bought, never expires; promo = free, expires).
 * A spend eats lots in this order: promo coins expiring soonest, then paid coins oldest first,
 * and records how many of each it took, so a refund puts them back the same way.
 * Rewards are credited at delivery but become usable only after the return window (available_at).
 * Balance = usable lots − coins held by an open checkout window.
 *
 * Coins are a store credit for this shop only: no cash-out, no transfers.
 */
final class Wallet
{
    /* ============================================================ value */

    /** ₹ worth of $coins at today's rate, in paise (rounded down). */
    public static function paise(int $coins): int
    {
        $per100 = (int) round((float) Settings::get('value_per_100') * 100); // paise for 100 coins

        return intdiv(max(0, $coins) * $per100, 100);
    }

    public static function value(int $coins): float
    {
        return self::paise($coins) / 100;
    }

    /** Fewest coins worth at least ₹$rupees. */
    public static function coinsFor(float $rupees): int
    {
        $per100 = (int) round((float) Settings::get('value_per_100') * 100);
        if ($per100 <= 0) {
            return 0;
        }

        return (int) ceil(round($rupees * 100) * 100 / $per100 - 1e-9);
    }

    /** Most coins whose value does not pass ₹$rupees. */
    public static function coinsWithin(float $rupees): int
    {
        $per100 = (int) round((float) Settings::get('value_per_100') * 100);

        return $per100 > 0 ? intdiv((int) round($rupees * 100) * 100, $per100) : 0;
    }

    public static function fmt(int $coins): string
    {
        return number_format($coins);
    }

    /* ============================================================ read */

    /**
     * @return array{available:int, pending:int, held:int, paid:int, promo:int, value:float,
     *               expiring: ?array{coins:int, date:string}, next_pending: ?string}
     */
    public static function balance(int $customerId): array
    {
        $out = ['available' => 0, 'pending' => 0, 'held' => 0, 'paid' => 0, 'promo' => 0, 'value' => 0.0, 'expiring' => null, 'next_pending' => null];
        if ($customerId <= 0 || !Settings::ready()) {
            return $out;
        }
        self::expireFor($customerId);
        $now = date('Y-m-d H:i:s');
        foreach (DB::select("SELECT kind, remaining, available_at, expires_at FROM coin_lots WHERE customer_id = ? AND remaining > 0 AND status = 'active'", [$customerId]) as $l) {
            if ($l['available_at'] !== null && $l['available_at'] > $now) {
                $out['pending'] += (int) $l['remaining'];
                $out['next_pending'] = $out['next_pending'] === null || $l['available_at'] < $out['next_pending'] ? (string) $l['available_at'] : $out['next_pending'];
                continue;
            }
            $out[$l['kind'] === 'paid' ? 'paid' : 'promo'] += (int) $l['remaining'];
        }
        $out['held'] = self::held($customerId);
        $out['available'] = max(0, $out['paid'] + $out['promo'] - $out['held']);
        $out['value'] = self::value($out['available']);
        $soon = DB::selectOne("SELECT SUM(remaining) AS c, MIN(expires_at) AS d FROM coin_lots WHERE customer_id = ? AND remaining > 0 AND status = 'active'
            AND expires_at IS NOT NULL AND expires_at <= ? AND (available_at IS NULL OR available_at <= ?)",
            [$customerId, date('Y-m-d H:i:s', strtotime('+30 days')), $now]);
        if ($soon && (int) $soon['c'] > 0) {
            $out['expiring'] = ['coins' => (int) $soon['c'], 'date' => (string) $soon['d']];
        }

        return $out;
    }

    /** Usable coins for the header chip / tab badge (read once per request). */
    public static function chip(int $customerId): int
    {
        static $memo = [];

        return $memo[$customerId] ??= self::balance($customerId)['available'];
    }

    /** Coins locked by open checkout windows. */
    public static function held(int $customerId): int
    {
        return (int) (DB::selectOne("SELECT COALESCE(SUM(coins), 0) AS c FROM coin_holds WHERE customer_id = ? AND status = 'open' AND expires_at > ?",
            [$customerId, date('Y-m-d H:i:s')])['c'] ?? 0);
    }

    /** @return list<array<string,mixed>> newest first */
    public static function history(int $customerId, int $limit = 50): array
    {
        return DB::select('SELECT l.*, o.order_number FROM coin_ledger l LEFT JOIN orders o ON o.id = l.order_id WHERE l.customer_id = ? ORDER BY l.id DESC LIMIT ' . max(1, $limit), [$customerId]);
    }

    /** Lifetime coins earned and used (for the wallet header). */
    public static function totals(int $customerId): array
    {
        $r = DB::selectOne("SELECT COALESCE(SUM(CASE WHEN coins > 0 AND type IN ('earn','buy') THEN coins ELSE 0 END), 0) AS earned,
            COALESCE(SUM(CASE WHEN type IN ('spend','redeem') THEN -coins ELSE 0 END), 0) AS used FROM coin_ledger WHERE customer_id = ?", [$customerId]);

        return ['earned' => (int) ($r['earned'] ?? 0), 'used' => (int) ($r['used'] ?? 0)];
    }

    /**
     * Where the coins came from and where they went (wallet "at a glance").
     *
     * @return array{earned: array<string,int>, spent: array<string,int>, earned_total:int, spent_total:int}
     */
    public static function breakdown(int $customerId): array
    {
        $earned = [];
        $spent = [];
        foreach (DB::select('SELECT type, source, SUM(coins) AS c FROM coin_ledger WHERE customer_id = ? GROUP BY type, source', [$customerId]) as $r) {
            $c = (int) $r['c'];
            if ($c > 0) {
                $k = $r['type'] === 'buy' ? 'buy' : ($r['type'] === 'refund' ? 'refund' : (string) ($r['source'] ?: $r['type']));
                $earned[$k] = ($earned[$k] ?? 0) + $c;
            } elseif ($c < 0) {
                $k = match ($r['type']) { 'spend' => 'order', 'redeem' => 'shop', 'expire' => 'expire', 'void' => 'void', default => 'adjust' };
                $spent[$k] = ($spent[$k] ?? 0) - $c;
            }
        }
        arsort($earned);
        arsort($spent);

        return ['earned' => $earned, 'spent' => $spent, 'earned_total' => array_sum($earned), 'spent_total' => array_sum($spent)];
    }

    /* ============================================================ write */

    /**
     * Add coins. $o: kind (paid|promo, default promo), source, order_id, coin_order_id, ref (idempotency key),
     * note, by, available_at, expires_at (default: promo expiry from settings; paid never).
     * Returns the ledger id, or null when this ref was already credited.
     *
     * @param array<string,mixed> $o
     */
    public static function credit(int $customerId, int $coins, string $type, array $o = []): ?int
    {
        if ($coins <= 0 || $customerId <= 0) {
            return null;
        }
        $kind = ($o['kind'] ?? 'promo') === 'paid' ? 'paid' : 'promo';
        $ref = isset($o['ref']) ? mb_substr((string) $o['ref'], 0, 80) : null;
        $now = date('Y-m-d H:i:s');
        $from = isset($o['available_at']) ? (string) $o['available_at'] : $now;
        $expires = array_key_exists('expires_at', $o) ? $o['expires_at'] : self::promoExpiry($kind, $from);

        return DB::transaction(static function () use ($customerId, $coins, $type, $o, $kind, $ref, $now, $expires): ?int {
            if ($ref !== null && DB::table('coin_ledger')->where('ref', $ref)->exists()) {
                return null;
            }
            $lot = (int) DB::table('coin_lots')->insertGetId([
                'customer_id' => $customerId, 'kind' => $kind, 'source' => mb_substr((string) ($o['source'] ?? $type), 0, 20),
                'coins' => $coins, 'remaining' => $coins,
                'available_at' => isset($o['available_at']) && $o['available_at'] > $now ? $o['available_at'] : null,
                'expires_at' => $expires, 'order_id' => $o['order_id'] ?? null, 'status' => 'active', 'created_at' => $now,
            ]);

            return (int) DB::table('coin_ledger')->insertGetId([
                'customer_id' => $customerId, 'type' => $type, 'source' => mb_substr((string) ($o['source'] ?? $type), 0, 20), 'coins' => $coins,
                'paid_coins' => $kind === 'paid' ? $coins : 0, 'promo_coins' => $kind === 'promo' ? $coins : 0,
                'value' => self::value($coins), 'lot_id' => $lot, 'order_id' => $o['order_id'] ?? null, 'payment_id' => $o['payment_id'] ?? null,
                'coin_order_id' => $o['coin_order_id'] ?? null, 'ref' => $ref, 'note' => isset($o['note']) ? mb_substr((string) $o['note'], 0, 255) : null,
                'created_by' => $o['by'] ?? null, 'created_at' => $now,
            ]);
        });
    }

    /**
     * Take coins out (checkout payment, coin shop). Throws CoinException when the balance is short.
     * $o: order_id, payment_id, ref, note, by, value (₹ fixed at checkout), source.
     *
     * @param array<string,mixed> $o
     * @return array{ledger_id:int, paid:int, promo:int}
     */
    public static function spend(int $customerId, int $coins, string $type = 'spend', array $o = []): array
    {
        if ($coins <= 0) {
            throw new CoinException('Nothing to use.');
        }

        return DB::transaction(static function () use ($customerId, $coins, $type, $o): array {
            self::lock($customerId);
            $now = date('Y-m-d H:i:s');
            $lots = DB::select("SELECT id, kind, remaining FROM coin_lots WHERE customer_id = ? AND remaining > 0 AND status = 'active'
                AND (available_at IS NULL OR available_at <= ?) AND (expires_at IS NULL OR expires_at > ?)
                ORDER BY CASE kind WHEN 'promo' THEN 0 ELSE 1 END, CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END, expires_at, id", [$customerId, $now, $now]);
            $have = array_sum(array_map(fn ($l) => (int) $l['remaining'], $lots)) - self::held($customerId);
            if ($have < $coins) {
                throw new CoinException('You don’t have enough coins for this (' . self::fmt(max(0, $have)) . ' available).');
            }
            $left = $coins;
            $paid = 0;
            $promo = 0;
            foreach ($lots as $l) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, (int) $l['remaining']);
                DB::update('UPDATE coin_lots SET remaining = remaining - ? WHERE id = ? AND remaining >= ?', [$take, (int) $l['id'], $take]);
                $left -= $take;
                $l['kind'] === 'paid' ? $paid += $take : $promo += $take;
            }
            $id = (int) DB::table('coin_ledger')->insertGetId([
                'customer_id' => $customerId, 'type' => $type, 'source' => $o['source'] ?? $type, 'coins' => -$coins, 'paid_coins' => -$paid, 'promo_coins' => -$promo,
                'value' => isset($o['value']) ? (float) $o['value'] : self::value($coins), 'order_id' => $o['order_id'] ?? null, 'payment_id' => $o['payment_id'] ?? null,
                'ref' => isset($o['ref']) ? mb_substr((string) $o['ref'], 0, 80) : null, 'note' => isset($o['note']) ? mb_substr((string) $o['note'], 0, 255) : null,
                'created_by' => $o['by'] ?? null, 'created_at' => $now,
            ]);

            return ['ledger_id' => $id, 'paid' => $paid, 'promo' => $promo];
        });
    }

    /**
     * Put coins back after a declined order or a coin refund: paid coins as paid (never expire),
     * promo coins as promo with a fresh expiry. Split comes from the spends being reversed.
     *
     * @param array<string,mixed> $o order_id, payment_id, ref, note, by
     */
    public static function refund(int $customerId, int $paid, int $promo, array $o = []): void
    {
        if ($paid > 0) {
            self::credit($customerId, $paid, 'refund', ['kind' => 'paid', 'source' => 'refund', 'ref' => isset($o['ref']) ? $o['ref'] . ':paid' : null] + $o);
        }
        if ($promo > 0) {
            self::credit($customerId, $promo, 'refund', ['kind' => 'promo', 'source' => 'refund', 'ref' => isset($o['ref']) ? $o['ref'] . ':promo' : null] + $o);
        }
    }

    /**
     * How a refund of $coins on an order splits into paid / promo: promo first back to promo
     * (what the order's spends took, minus what earlier refunds returned).
     *
     * @return array{paid:int, promo:int}
     */
    public static function refundSplit(int $orderId, int $coins): array
    {
        $r = DB::selectOne("SELECT COALESCE(SUM(CASE WHEN type = 'spend' THEN -paid_coins ELSE 0 END), 0) AS sp, COALESCE(SUM(CASE WHEN type = 'spend' THEN -promo_coins ELSE 0 END), 0) AS spr,
            COALESCE(SUM(CASE WHEN type = 'refund' THEN paid_coins ELSE 0 END), 0) AS rp, COALESCE(SUM(CASE WHEN type = 'refund' THEN promo_coins ELSE 0 END), 0) AS rpr
            FROM coin_ledger WHERE order_id = ?", [$orderId]);
        $paidLeft = max(0, (int) $r['sp'] - (int) $r['rp']);
        $promoLeft = max(0, (int) $r['spr'] - (int) $r['rpr']);
        $paid = min($coins, $paidLeft);   // bought coins go back first: they never expire, so the customer is never short-changed
        $promo = min($coins - $paid, $promoLeft);
        $paid += $coins - $paid - $promo; // more than was spent (admin goodwill) → paid

        return ['paid' => $paid, 'promo' => $promo];
    }

    /** Coins for a ₹ refund on an order: at the rate its coins were spent at (today's rate if none). */
    public static function coinsForRefund(int $orderId, float $amount): int
    {
        $r = DB::selectOne("SELECT COALESCE(SUM(-coins), 0) AS c, COALESCE(SUM(value), 0) AS v FROM coin_ledger WHERE order_id = ? AND type = 'spend'", [$orderId]);
        if ((int) $r['c'] > 0 && (float) $r['v'] > 0) {
            return (int) round($amount * (int) $r['c'] / (float) $r['v']);
        }

        return self::coinsFor($amount);
    }

    /** Admin correction (+ or −) with a reason; audit is the ledger row itself (created_by). */
    public static function adjust(int $customerId, int $coins, string $reason, ?int $by, string $kind = 'promo'): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new CoinException('Write the reason for this change (the customer sees it).');
        }
        if ($coins === 0 || abs($coins) > 10000000) {
            throw new CoinException('Enter the number of coins to add (e.g. 500) or take away (e.g. -500).');
        }
        if ($coins > 0) {
            self::credit($customerId, $coins, 'adjust', ['kind' => $kind, 'source' => 'adjust', 'note' => $reason, 'by' => $by]);
        } else {
            self::spend($customerId, -$coins, 'adjust', ['source' => 'adjust', 'note' => $reason, 'by' => $by]);
        }
    }

    /* ============================================================ holds (checkout) */

    /** Lock coins while the payment window is open; returns the hold id. */
    public static function hold(int $customerId, int $coins, float $value, ?int $attemptId, string $expiresAt, array $voucherIds = []): int
    {
        return DB::transaction(static function () use ($customerId, $coins, $value, $attemptId, $expiresAt, $voucherIds): int {
            self::lock($customerId);
            if ($coins > 0 && self::balance($customerId)['available'] < $coins) {
                throw new CoinException('Your coin balance changed. Please check the amount again.');
            }

            return (int) DB::table('coin_holds')->insertGetId([
                'customer_id' => $customerId, 'payment_attempt_id' => $attemptId, 'coins' => $coins, 'value' => $value,
                'voucher_ids' => $voucherIds ? json_encode(array_values($voucherIds)) : null,
                'status' => 'open', 'expires_at' => $expiresAt, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        });
    }

    public static function holdFor(int $attemptId): ?array
    {
        return DB::selectOne("SELECT * FROM coin_holds WHERE payment_attempt_id = ? ORDER BY id DESC LIMIT 1", [$attemptId]);
    }

    public static function release(int $holdId): void
    {
        DB::update("UPDATE coin_holds SET status = 'released' WHERE id = ? AND status = 'open'", [$holdId]);
    }

    /** Release the holds of windows that closed without a submit. */
    public static function releaseStale(): int
    {
        return DB::update("UPDATE coin_holds SET status = 'released' WHERE status = 'open' AND (expires_at <= ? OR payment_attempt_id IN
            (SELECT id FROM payment_attempts WHERE status IN ('expired', 'rejected')))", [date('Y-m-d H:i:s')]);
    }

    /**
     * The order exists: spend the held coins and record them as a "coins" payment on it.
     * The hold is marked captured first, so it no longer locks the coins it is about to spend.
     * Never throws for a short balance (rare: the hold ran out mid-submit) — the order keeps that much due.
     *
     * @return int coins spent
     */
    public static function capture(int $holdId, int $orderId): int
    {
        $h = DB::selectOne('SELECT * FROM coin_holds WHERE id = ?', [$holdId]);
        if ($h === null || !in_array($h['status'], ['open', 'released'], true)) {
            return 0;
        }
        $o = DB::selectOne('SELECT id, customer_id, order_number FROM orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            return 0;
        }
        $coins = (int) $h['coins'];

        return (int) DB::transaction(static function () use ($h, $o, $coins): int {
            if (DB::update("UPDATE coin_holds SET status = 'captured' WHERE id = ? AND status IN ('open', 'released')", [(int) $h['id']]) !== 1) {
                return 0; // a second submit: already done
            }
            foreach ((array) json_decode((string) $h['voucher_ids'], true) as $vid) {
                DB::update("UPDATE coin_vouchers SET status = 'used', order_id = ?, used_at = ?, updated_at = ? WHERE id = ? AND status IN ('active', 'held')",
                    [(int) $o['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int) $vid]);
            }
            if ($coins <= 0) {
                return 0;
            }
            try {
                $s = self::spend((int) $h['customer_id'], $coins, 'spend', ['order_id' => (int) $o['id'], 'value' => (float) $h['value'],
                    'note' => 'Order ' . $o['order_number'], 'source' => 'order']);
            } catch (CoinException) {
                return 0; // the coins went elsewhere meanwhile: the order keeps that much due
            }
            $pid = self::payment($o, (float) $h['value'], $coins);
            DB::table('coin_ledger')->where('id', $s['ledger_id'])->update(['payment_id' => $pid]);
            \App\Services\Order\PaymentService::syncOrder((int) $o['id']);

            return $coins;
        });
    }

    /** A received "coins" payment row on the order (Ledger and syncOrder count it like any other). */
    private static function payment(array $o, float $value, int $coins): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) DB::table('payments')->insertGetId([
            'payment_number' => \App\Services\Order\DocumentNumber::next('payment'),
            'order_id' => (int) $o['id'], 'customer_id' => (int) $o['customer_id'], 'payment_attempt_id' => null,
            'method' => 'coins', 'collected_via' => 'coins', 'payment_account_id' => null, 'amount' => $value,
            'reference' => self::fmt($coins) . ' coins', 'received_at' => $now, 'notes' => null, 'status' => 'received',
            'created_by' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /* ============================================================ expiry / void */

    /** Expire this customer's promo lots past their date (lazy, on every balance read). */
    public static function expireFor(int $customerId): int
    {
        $now = date('Y-m-d H:i:s');
        $lots = DB::select("SELECT id, remaining FROM coin_lots WHERE customer_id = ? AND remaining > 0 AND status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?", [$customerId, $now]);
        $n = 0;
        foreach ($lots as $l) {
            DB::transaction(static function () use ($l, $customerId, $now, &$n): void {
                if (DB::update('UPDATE coin_lots SET remaining = 0 WHERE id = ? AND remaining = ?', [(int) $l['id'], (int) $l['remaining']]) !== 1) {
                    return;
                }
                DB::table('coin_ledger')->insert(['customer_id' => $customerId, 'type' => 'expire', 'source' => 'expire', 'coins' => -(int) $l['remaining'],
                    'promo_coins' => -(int) $l['remaining'], 'paid_coins' => 0, 'value' => self::value((int) $l['remaining']), 'lot_id' => (int) $l['id'],
                    'ref' => 'expire:' . $l['id'], 'note' => 'Expired', 'created_at' => $now]);
                $n += (int) $l['remaining'];
            });
        }

        return $n;
    }

    /** Every customer (cron: coins:expire). */
    public static function expireAll(): int
    {
        $n = 0;
        foreach (DB::select("SELECT DISTINCT customer_id FROM coin_lots WHERE remaining > 0 AND status = 'active' AND expires_at IS NOT NULL AND expires_at <= ?", [date('Y-m-d H:i:s')]) as $r) {
            $n += self::expireFor((int) $r['customer_id']);
        }
        self::releaseStale();

        return $n;
    }

    /**
     * Take back rewards an order earned that are not usable yet (order returned inside the window).
     *
     * @return int coins taken back
     */
    public static function voidOrderRewards(int $orderId, string $why): int
    {
        $now = date('Y-m-d H:i:s');
        $n = 0;
        foreach (DB::select("SELECT * FROM coin_lots WHERE order_id = ? AND status = 'active' AND remaining > 0 AND available_at IS NOT NULL AND available_at > ? AND source <> 'refund'", [$orderId, $now]) as $l) {
            DB::transaction(static function () use ($l, $why, $now, &$n): void {
                if (DB::update("UPDATE coin_lots SET status = 'void', remaining = 0 WHERE id = ? AND status = 'active'", [(int) $l['id']]) !== 1) {
                    return;
                }
                DB::table('coin_ledger')->insert(['customer_id' => (int) $l['customer_id'], 'type' => 'void', 'source' => $l['source'], 'coins' => -(int) $l['remaining'],
                    'promo_coins' => -(int) $l['remaining'], 'paid_coins' => 0, 'value' => self::value((int) $l['remaining']), 'lot_id' => (int) $l['id'],
                    'order_id' => $l['order_id'], 'ref' => 'void:' . $l['id'], 'note' => mb_substr($why, 0, 255), 'created_at' => $now]);
                $n += (int) $l['remaining'];
            });
        }

        return $n;
    }

    /* ============================================================ internals */

    private static function promoExpiry(string $kind, string $from): ?string
    {
        $days = (int) Settings::get('promo_expiry_days');

        return $kind === 'paid' || $days <= 0 ? null : date('Y-m-d H:i:s', strtotime($from) + $days * 86400);
    }

    /** Serialise wallet writes per customer (MySQL row lock; SQLite has one writer anyway). */
    private static function lock(int $customerId): void
    {
        if (DB::connection()->driver() === 'mysql') {
            DB::selectOne('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$customerId]);
        }
    }
}
