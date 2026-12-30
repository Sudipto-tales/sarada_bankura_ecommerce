<?php

namespace App\Services\Coins;

/**
 * Paying with coins at checkout (docs/coins.md). Coins are a payment, not a discount: the order,
 * its GST and the invoice stay the same; the coins are a "coins" payment on the order.
 *
 * Limits: the customer needs at least min_redeem coins; coins pay at most max_percent of the
 * order total and never more than what is due now (a cash order's coins go towards its advance).
 */
final class Pay
{
    /**
     * @return array{coins:int, value:float, available:int, on:bool, reason:?string}
     */
    public static function plan(int $customerId, float $total, float $dueNow): array
    {
        $out = ['coins' => 0, 'value' => 0.0, 'available' => 0, 'on' => false, 'reason' => null];
        if (!Settings::on() || $customerId <= 0 || $total <= 0) {
            return $out;
        }
        $b = Wallet::balance($customerId);
        $out['available'] = $b['available'];
        $out['on'] = true;
        if ($b['available'] <= 0) {
            $out['reason'] = 'No coins to use yet.';

            return $out;
        }
        if ($b['available'] < (int) Settings::get('min_redeem')) {
            $out['reason'] = 'You can use coins once you have ' . Wallet::fmt((int) Settings::get('min_redeem')) . '.';

            return $out;
        }
        $cap = floor($total * (int) Settings::get('max_percent')) / 100; // ₹, rounded down to the paisa
        $max = min($cap, $dueNow, $b['value']);
        $coins = min($b['available'], Wallet::coinsWithin($max));
        $out['coins'] = $coins;
        $out['value'] = Wallet::value($coins);

        return $out;
    }

    /** Per payment method: what coins can pay, given each method's amount due now. */
    public static function plans(int $customerId, float $total, array $dueNowByMethod): array
    {
        $out = [];
        foreach ($dueNowByMethod as $code => $due) {
            $out[$code] = $code === 'emi' ? ['coins' => 0, 'value' => 0.0] : array_intersect_key(self::plan($customerId, $total, (float) $due), ['coins' => 1, 'value' => 1]);
        }

        return $out;
    }
}
