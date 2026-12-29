<?php

namespace App\Services\Coins;

use App\Services\NotificationService;
use App\Services\Order\DocumentNumber;
use App\Services\Order\Money;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PayWindow;
use Vayu\Database\DB;

/**
 * Buying coins with money (docs/coins.md): a coin_orders row + a payment window (context "coins").
 * Staff verify the money under Payments ▸ To verify like any other payment; Ledger::verify hands
 * coin attempts to verify() here, which credits the coins (kind paid: they never expire).
 *
 * GST: off by default (buy_gst). A voucher is taxed when the goods are supplied (CBIC circular
 * 243/37/2024), so GST is charged on the order the coins pay for — not twice. The owner's CA decides.
 */
final class Purchases
{
    /**
     * What ₹$amount buys: coins at today's rate + the pack bonus.
     *
     * @return array{amount: float, coins: int, bonus: int, gst: float, total: float}
     */
    public static function quote(float $amount): array
    {
        $amount = round($amount, 2);
        $coins = Wallet::coinsWithin($amount);
        $bonusPct = 0;
        foreach ((array) Settings::get('buy_packs') as $p) {
            if ((int) $p['amount'] === (int) round($amount) && abs($amount - round($amount)) < 0.001) {
                $bonusPct = (int) $p['bonus'];
            }
        }
        $gst = Settings::get('buy_gst') ? round($amount * (float) Settings::get('buy_gst_rate') / 100, 2) : 0.0;

        return ['amount' => $amount, 'coins' => $coins, 'bonus' => intdiv($coins * $bonusPct, 100), 'gst' => $gst, 'total' => round($amount + $gst, 2)];
    }

    /**
     * Open the payment window for a coin purchase.
     *
     * @return array<string,mixed> payment_attempts row
     */
    public static function start(int $customerId, mixed $rawAmount, ?string $ip = null, ?string $ua = null): array
    {
        if (!Settings::on() || !Settings::get('buy_enabled')) {
            throw new CoinException('Buying coins is switched off right now.');
        }
        $amount = round((float) str_replace([',', '₹', ' '], '', (string) $rawAmount), 2);
        $min = (float) Settings::get('buy_min');
        $max = (float) Settings::get('buy_max');
        if ($amount < $min || $amount > $max) {
            throw new CoinException('Choose an amount from ' . Money::inr($min) . ' to ' . Money::inr($max) . '.');
        }
        $q = self::quote($amount);
        if ($q['coins'] <= 0) {
            throw new CoinException('That amount is too small to buy coins.');
        }
        $c = DB::selectOne('SELECT id, name, phone FROM customers WHERE id = ?', [$customerId]);
        if ($c === null) {
            throw new CoinException('Sign in to buy coins.');
        }
        PayWindow::expireStale();
        self::expireStale();

        return DB::transaction(static function () use ($c, $q, $ip, $ua): array {
            $now = date('Y-m-d H:i:s');
            $coId = (int) DB::table('coin_orders')->insertGetId([
                'number' => DocumentNumber::next('coin'), 'customer_id' => (int) $c['id'], 'amount' => $q['amount'], 'gst_amount' => $q['gst'],
                'total' => $q['total'], 'coins' => $q['coins'], 'bonus_coins' => $q['bonus'], 'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $a = PayWindow::forCoins($coId, (int) $c['id'], (string) $c['name'], $c['phone'], $q['total'], $ip, $ua);
            DB::table('coin_orders')->where('id', $coId)->update(['payment_attempt_id' => (int) $a['id']]);

            return $a;
        });
    }

    public static function forAttempt(int $attemptId): ?array
    {
        return DB::selectOne('SELECT * FROM coin_orders WHERE payment_attempt_id = ?', [$attemptId]);
    }

    /** The customer pressed "I have paid" (PayWindow::submit). */
    public static function submitted(array $attempt): void
    {
        $co = self::forAttempt((int) $attempt['id']);
        if ($co === null) {
            return;
        }
        DB::update("UPDATE coin_orders SET status = 'submitted', updated_at = ? WHERE id = ? AND status = 'open'", [date('Y-m-d H:i:s'), (int) $co['id']]);
        NotificationService::notify('payment.submitted', 'Verify ' . Money::inr($attempt['amount']) . ' · coins ' . $co['number'],
            trim((string) $attempt['payer_name'] . ' bought ' . Wallet::fmt((int) $co['coins'] + (int) $co['bonus_coins']) . ' coins' . ($attempt['payer_reference'] ? ' · UTR ' . $attempt['payer_reference'] : ' · screenshot')),
            route('admin.payments') . '?tab=verify', 'info', ['attempt_id' => (int) $attempt['id']], 'payment:submitted:' . $attempt['id']);
    }

    /**
     * Staff confirmed the money (Ledger::verify → here). Less than the price → coins in proportion.
     *
     * @return array{payment_id:int, payment_number:string, difference: float}
     */
    public static function verify(array $attempt, float $received, ?int $by = null): array
    {
        $co = self::forAttempt((int) $attempt['id']);
        if ($co === null) {
            throw new PaymentException('This coin purchase no longer exists.');
        }
        $now = date('Y-m-d H:i:s');
        DB::transaction(static function () use ($attempt, $co, $received, $by, $now): void {
            $n = DB::update("UPDATE payment_attempts SET status = 'verified', reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ? AND status = 'submitted'",
                [$by, $now, $now, (int) $attempt['id']]);
            if ($n !== 1) {
                throw new PaymentException('Payment ' . $attempt['attempt_number'] . ' was just reviewed by someone else — reload the page.');
            }
            $share = (float) $co['total'] > 0 ? min(1.0, $received / (float) $co['total']) : 0.0;
            $coins = (int) floor((int) $co['coins'] * $share);
            $bonus = $share >= 1.0 ? (int) $co['bonus_coins'] : 0;
            DB::table('coin_orders')->where('id', (int) $co['id'])->update(['status' => 'paid', 'received' => $received, 'paid_at' => $now, 'updated_at' => $now]);
            Wallet::credit((int) $co['customer_id'], $coins, 'buy', ['kind' => 'paid', 'source' => 'buy', 'coin_order_id' => (int) $co['id'],
                'ref' => 'buy:' . $co['id'], 'note' => 'Bought · ' . $co['number'], 'by' => $by]);
            if ($bonus > 0) {
                Wallet::credit((int) $co['customer_id'], $bonus, 'earn', ['source' => 'bonus', 'coin_order_id' => (int) $co['id'],
                    'ref' => 'buy-bonus:' . $co['id'], 'note' => 'Pack bonus · ' . $co['number'], 'by' => $by]);
            }
        });
        NotificationService::markReadByKey('payment:submitted:' . $attempt['id']);

        return ['payment_id' => 0, 'payment_number' => (string) $co['number'], 'difference' => round($received - (float) $co['total'], 2)];
    }

    public static function rejected(int $attemptId): void
    {
        DB::update("UPDATE coin_orders SET status = 'rejected', updated_at = ? WHERE payment_attempt_id = ? AND status IN ('open', 'submitted')", [date('Y-m-d H:i:s'), $attemptId]);
    }

    public static function expireStale(): void
    {
        DB::update("UPDATE coin_orders SET status = 'expired', updated_at = ? WHERE status = 'open' AND payment_attempt_id IN (SELECT id FROM payment_attempts WHERE status = 'expired')", [date('Y-m-d H:i:s')]);
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $customerId, int $limit = 10): array
    {
        self::expireStale();

        return DB::select("SELECT * FROM coin_orders WHERE customer_id = ? AND status <> 'open' ORDER BY id DESC LIMIT " . max(1, $limit), [$customerId]);
    }
}
