<?php

namespace App\Services\Delivery;

use App\Services\Order\OrderException;
use App\Services\Order\OrderService;
use Vayu\Database\DB;

/**
 * Our own delivery boys (docs/delivery.md). Only writer of order_deliveries.assigned_to /
 * assigned_at / planned_date / attempts, delivery_helpers, delivery_attempts and delivery_photos.
 * Each order has one lead (marks it, takes the money) and optional helpers (see it read-only).
 * "Today" is the shop's date (business timezone, IST).
 */
final class DeliveryService
{
    /** IST date, Y-m-d. */
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone((string) (business('timezone') ?: 'Asia/Kolkata'))))->format('Y-m-d');
    }

    /** @return list<array{id:int,name:string,phone:?string}> staff who can be given deliveries (role with delivery.view), not disabled */
    public static function deliveryStaff(): array
    {
        $rows = DB::select("SELECT DISTINCT u.id, u.name, u.phone FROM admin_users u
            JOIN admin_user_roles ur ON ur.admin_user_id = u.id
            JOIN role_permissions rp ON rp.role_id = ur.role_id
            WHERE rp.permission = 'delivery.view' AND u.status <> 'disabled' ORDER BY u.name");

        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'phone' => $r['phone'] !== null ? (string) $r['phone'] : null], $rows);
    }

    /**
     * Read the dispatch / reassign form. Returns null when a courier delivers
     * (delivery_mode ≠ 'own'), else the checked plan.
     *
     * @param array<string,mixed> $in delivery_mode, delivery_lead, delivery_helpers[], planned_date
     * @return array{lead:int, helpers:list<int>, date:string, names:array<int,string>}|null
     */
    public static function plan(array $in, bool $required = false): ?array
    {
        if (!$required && (string) ($in['delivery_mode'] ?? '') !== 'own') {
            return null;
        }
        $staff = array_column(self::deliveryStaff(), 'name', 'id');
        $lead = (int) ($in['delivery_lead'] ?? 0);
        if (!isset($staff[$lead])) {
            throw new OrderException($staff ? 'Choose the delivery boy who leads this delivery.' : 'No delivery boys yet — add one under Staff with the Delivery role.');
        }
        $helpers = [];
        foreach ((array) ($in['delivery_helpers'] ?? []) as $h) {
            $h = (int) $h;
            if ($h !== $lead && isset($staff[$h]) && !in_array($h, $helpers, true)) {
                $helpers[] = $h;
            }
        }
        $date = trim((string) ($in['planned_date'] ?? ''));
        if ($date === '') {
            $date = self::today();
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new OrderException('Pick a valid delivery date.');
        }
        if ($date < self::today()) {
            throw new OrderException('The delivery date can’t be in the past.');
        }

        return ['lead' => $lead, 'helpers' => $helpers, 'date' => $date, 'names' => $staff];
    }

    /** Short history note: "Our delivery: Raju (helpers: Bapi) · 30 Nov". */
    public static function planNote(array $plan): string
    {
        $h = array_map(static fn($id) => $plan['names'][$id], $plan['helpers']);

        return 'Our delivery: ' . $plan['names'][$plan['lead']] . ($h ? ' (helpers: ' . implode(', ', $h) . ')' : '')
            . ' · ' . date('j M', (int) strtotime($plan['date']));
    }

    /** Write the plan onto the order's delivery row (call inside the dispatch / reassign transaction). */
    public static function write(int $orderId, array $plan): void
    {
        $now = date('Y-m-d H:i:s');
        DB::table('order_deliveries')->where('order_id', $orderId)->update([
            'assigned_to' => $plan['lead'], 'assigned_at' => $now, 'planned_date' => $plan['date'], 'updated_at' => $now,
        ]);
        DB::table('delivery_helpers')->where('order_id', $orderId)->delete();
        foreach ($plan['helpers'] as $h) {
            DB::table('delivery_helpers')->insert(['order_id' => $orderId, 'admin_user_id' => $h, 'created_at' => $now]);
        }
    }

    /** Office: move a dispatched order to another lead / helpers / date. */
    public static function reassign(int $orderId, array $in, ?int $by = null): void
    {
        $o = DB::selectOne('SELECT id, order_number, order_status FROM orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            throw new OrderException('Order not found.');
        }
        if ($o['order_status'] !== 'dispatched') {
            throw new OrderException('Only a dispatched order that isn’t delivered yet can be reassigned.');
        }
        $plan = self::plan($in, true);
        DB::transaction(static function () use ($orderId, $plan, $by): void {
            self::write($orderId, $plan);
            OrderService::history($orderId, 'dispatched', 'dispatched', $by, 'Reassigned. ' . self::planNote($plan));
        });
    }

    /** @return list<array{id:int,name:string}> helpers on an order */
    public static function helpers(int $orderId): array
    {
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            DB::select('SELECT u.id, u.name FROM delivery_helpers h JOIN admin_users u ON u.id = h.admin_user_id WHERE h.order_id = ? ORDER BY u.name', [$orderId]));
    }

    /**
     * A dispatched order this delivery boy may see (lead or helper), or may act on ($lead = true).
     * Anyone else's order, or one that isn't out for delivery, is "not found".
     *
     * @return array<string,mixed> orders row + d_* delivery fields + is_lead
     */
    public static function findFor(int $orderId, int $userId, bool $lead = false): array
    {
        $o = DB::selectOne("SELECT o.*, d.assigned_to AS d_assigned_to, d.planned_date AS d_planned_date, d.attempts AS d_attempts
            FROM orders o JOIN order_deliveries d ON d.order_id = o.id
            WHERE o.id = ? AND o.order_status = 'dispatched'
              AND (d.assigned_to = ? OR EXISTS (SELECT 1 FROM delivery_helpers h WHERE h.order_id = o.id AND h.admin_user_id = ?))",
            [$orderId, $userId, $userId]);
        if ($o === null) {
            throw new DeliveryNotFound('This delivery isn’t on your list.');
        }
        $o['is_lead'] = (int) $o['d_assigned_to'] === $userId;
        if ($lead && !$o['is_lead']) {
            throw new DeliveryNotFound('Only the lead delivery boy can mark this order.');
        }

        return $o;
    }
}
