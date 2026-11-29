<?php

namespace App\Services\Delivery;

use App\Services\Order\Money;
use App\Services\Order\OrderException;
use App\Services\Payment\Accounts;
use App\Services\Payment\Ledger;
use Vayu\Database\DB;

/**
 * Money taken at the door by the lead delivery boy (docs/delivery.md → Money rules).
 * Written through Payment\Ledger::record() (the only writer of payments), so the order shows
 * Paid / part-paid at once. No office approval step; mistakes are voided by the office.
 */
final class DoorPayments
{
    public const METHODS = ['cash' => 'Cash', 'upi' => 'UPI'];

    /**
     * Check what the delivery boy entered, before anything is marked delivered.
     *
     * @param array<string,mixed> $in collect (cash|upi|none), amount, utr
     * @return array{method:string, amount:float, utr:?string, account_id:?int}|null null = nothing collected
     */
    public static function check(array $order, array $in): ?array
    {
        $method = (string) ($in['collect'] ?? 'none');
        if ($method === 'none' || $method === '') {
            return null;
        }
        if (!isset(self::METHODS[$method])) {
            throw new OrderException('Choose Cash, UPI or Not collected.');
        }
        $due = round((float) $order['due_amount'], 2);
        $raw = str_replace([',', '₹', ' '], '', trim((string) ($in['amount'] ?? '')));
        $amount = round((float) $raw, 2);
        if ($raw === '' || !is_numeric($raw) || $amount <= 0) {
            throw new OrderException('Enter the amount you received.');
        }
        if ($due <= 0) {
            throw new OrderException('This order is fully paid — don’t take any money.');
        }
        if ($amount > $due + 0.004) {
            throw new OrderException('Due is only ₹' . Money::format($due) . '.');
        }
        $utr = null;
        $account = null;
        if ($method === 'upi') {
            $utr = preg_replace('/\D+/', '', (string) ($in['utr'] ?? '')) ?? '';
            if (strlen($utr) !== 12) {
                throw new OrderException('Type the 12-digit UPI reference (UTR) from the customer’s payment screen.');
            }
            if (Ledger::duplicateReference($utr)) {
                throw new OrderException('That UTR is already used on another payment. Check the customer’s screen again.');
            }
            $acc = Accounts::defaultUpi();
            if ($acc === null) {
                throw new OrderException('The shop has no UPI account set up — take cash, or ask the office.');
            }
            $account = (int) $acc['id'];
        }

        return ['method' => $method, 'amount' => $amount, 'utr' => $utr, 'account_id' => $account];
    }

    /** Record a checked collection. @return array{payment_id:int, payment_number:string} */
    public static function record(int $orderId, int $userId, array $c): array
    {
        return Ledger::record($orderId, [
            'method' => $c['method'],
            'amount' => (string) $c['amount'],
            'reference' => $c['utr'],
            'payment_account_id' => $c['account_id'],
            'notes' => 'Collected at the door',
            'collected_via' => 'door',
            'collected_by' => $userId,
        ], $userId);
    }

    /**
     * Door money a delivery boy took on an IST day.
     *
     * @return list<array<string,mixed>> payments rows + order_number
     */
    public static function takenBy(int $userId, string $date): array
    {
        [$from, $to] = DeliveryService::dayBounds($date);

        return DB::select("SELECT p.id, p.order_id, p.payment_number, p.method, p.amount, p.reference, p.created_at, o.order_number, o.customer_name
            FROM payments p JOIN orders o ON o.id = p.order_id
            WHERE p.collected_via = 'door' AND p.collected_by = ? AND p.status = 'received' AND p.created_at >= ? AND p.created_at < ?
            ORDER BY p.id DESC", [$userId, $from, $to]);
    }

    /**
     * Delivery boys list (office): one row per delivery boy for an IST day.
     *
     * @return list<array{id:int, name:string, delivered:int, failed:int, to_go:int, cash:float, upi:float, total:float, payments:list<array<string,mixed>>}>
     */
    public static function dailySummary(string $date): array
    {
        [$from, $to] = DeliveryService::dayBounds($date);
        $out = [];
        foreach (DeliveryService::deliveryStaff() as $s) {
            $id = $s['id'];
            $att = DB::selectOne("SELECT SUM(CASE WHEN outcome = 'delivered' THEN 1 ELSE 0 END) AS d, SUM(CASE WHEN outcome = 'failed' THEN 1 ELSE 0 END) AS f
                FROM delivery_attempts WHERE admin_user_id = ? AND created_at >= ? AND created_at < ?", [$id, $from, $to]);
            $toGo = DB::selectOne("SELECT COUNT(*) AS n FROM orders o JOIN order_deliveries d ON d.order_id = o.id
                WHERE o.order_status = 'dispatched' AND d.assigned_to = ? AND d.planned_date <= ?", [$id, $date]);
            $pays = self::takenBy($id, $date);
            $cash = $upi = 0.0;
            foreach ($pays as $p) {
                $p['method'] === 'cash' ? $cash += (float) $p['amount'] : $upi += (float) $p['amount'];
            }
            $out[] = ['id' => $id, 'name' => $s['name'], 'delivered' => (int) ($att['d'] ?? 0), 'failed' => (int) ($att['f'] ?? 0),
                'to_go' => (int) ($toGo['n'] ?? 0), 'cash' => round($cash, 2), 'upi' => round($upi, 2), 'total' => round($cash + $upi, 2), 'payments' => $pays];
        }

        return $out;
    }
}
