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

    /* ------------------------------------------------------------ the delivery boy's screen */

    /** Can't-deliver reasons (key → label). */
    public const FAIL_REASONS = [
        'not_home' => 'Customer not at home',
        'no_answer' => 'Phone not answered',
        'wrong_address' => 'Wrong or incomplete address',
        'another_day' => 'Customer asked to come another day',
        'refused' => 'Customer refused the goods',
        'damaged' => 'Goods damaged on the way',
        'vehicle' => 'Vehicle problem',
    ];

    public const MAX_PHOTOS = 3;

    /** [start, end) of an IST day as app-timezone datetimes (created_at columns use the app timezone). */
    public static function dayBounds(string $date): array
    {
        $tz = new \DateTimeZone((string) (business('timezone') ?: 'Asia/Kolkata'));
        $app = new \DateTimeZone(date_default_timezone_get());
        $start = (new \DateTimeImmutable($date . ' 00:00:00', $tz))->setTimezone($app);

        return [$start->format('Y-m-d H:i:s'), $start->modify('+1 day')->format('Y-m-d H:i:s')];
    }

    /**
     * Dispatched orders on this delivery boy's list for $today: planned for today, or an earlier day
     * and still not delivered. Lead and helper both see them (is_lead tells which).
     *
     * @return list<array<string,mixed>> id, number, name, phone, address lines, map query, note, due, attempts,
     *         last_fail, is_lead, items[]
     */
    public static function myOrders(int $userId, ?string $today = null): array
    {
        $today ??= self::today();
        $rows = DB::select("SELECT o.id, o.order_number, o.customer_name, o.customer_phone, o.shipping_address, o.notes, o.due_amount,
                d.assigned_to, d.assigned_at, d.planned_date, d.attempts
            FROM orders o JOIN order_deliveries d ON d.order_id = o.id
            WHERE o.order_status = 'dispatched' AND d.planned_date IS NOT NULL AND d.planned_date <= ?
              AND (d.assigned_to = ? OR EXISTS (SELECT 1 FROM delivery_helpers h WHERE h.order_id = o.id AND h.admin_user_id = ?))
            ORDER BY d.planned_date, o.id", [$today, $userId, $userId]);
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        $items = self::itemsFor($ids);
        $fails = [];
        foreach (DB::select("SELECT order_id, reason, created_at FROM delivery_attempts WHERE outcome = 'failed' AND order_id IN ("
            . implode(',', $ids) . ') ORDER BY id') as $f) {
            $fails[(int) $f['order_id']] = $f;   // last one wins
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $a = OrderService::address($r['shipping_address']);
            $lines = OrderService::addressLines($a);
            $phone = (string) (($a['phone'] ?? '') ?: ($r['customer_phone'] ?? ''));
            $f = $fails[$id] ?? null;
            $out[] = [
                'id' => $id,
                'number' => (string) $r['order_number'],
                'name' => (string) (($a['name'] ?? '') ?: $r['customer_name']),
                'phone' => $phone,
                'address' => $lines,
                'map' => implode(', ', $lines),
                'note' => (string) ($r['notes'] ?? ''),
                'due' => round((float) $r['due_amount'], 2),
                'attempts' => (int) $r['attempts'],
                'last_fail' => $f ? (self::FAIL_REASONS[$f['reason']] ?? (string) $f['reason']) . ' · ' . date('j M, g:i a', (int) strtotime((string) $f['created_at'])) : null,
                'late' => (string) $r['planned_date'] < $today,
                'planned' => (string) $r['planned_date'],
                'is_lead' => (int) $r['assigned_to'] === $userId,
                'assigned_at' => (string) ($r['assigned_at'] ?? ''),
                'items' => $items[$id] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Item lines without prices. @param list<int> $orderIds
     * @return array<int, list<array{name:string, opt:string, qty:float, unit:string, pack:string}>>
     */
    private static function itemsFor(array $orderIds): array
    {
        $out = [];
        foreach (DB::select('SELECT order_id, product_name, variant_name, quantity, unit, pack_note FROM order_items WHERE order_id IN ('
            . implode(',', array_map('intval', $orderIds)) . ') ORDER BY order_id, sort, id') as $i) {
            $out[(int) $i['order_id']][] = [
                'name' => (string) $i['product_name'],
                'opt' => (string) ($i['variant_name'] ?? ''),
                'qty' => (float) $i['quantity'],
                'unit' => (string) ($i['unit'] ?? ''),
                'pack' => (string) ($i['pack_note'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Everything to put on the vehicle: the lead's orders on today's list, same product + option + unit added up.
     *
     * @param list<array<string,mixed>> $orders from myOrders()
     * @return list<array{key:string, name:string, opt:string, unit:string, qty:float, parts:list<string>}>
     */
    public static function loadList(array $orders): array
    {
        $sum = [];
        foreach ($orders as $o) {
            if (!$o['is_lead']) {
                continue;
            }
            foreach ($o['items'] as $it) {
                $k = mb_strtolower($it['name'] . '|' . $it['opt'] . '|' . $it['unit']);
                $sum[$k] ??= ['key' => substr(sha1($k), 0, 12), 'name' => $it['name'], 'opt' => $it['opt'], 'unit' => $it['unit'], 'qty' => 0.0, 'parts' => []];
                $sum[$k]['qty'] += $it['qty'];
                $num = explode('/', $o['number']);
                $sum[$k]['parts'][] = end($num) . ' · ' . strtok($o['name'], ' ') . ' · ' . self::qty($it['qty'], $it['unit']) . ($it['pack'] !== '' ? ' (' . $it['pack'] . ')' : '');
            }
        }

        return array_values($sum);
    }

    /** "37 boxes", "1 bag", "120 sq ft". */
    public static function qty(float $q, string $unit): string
    {
        $n = rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.');
        $plural = ['box' => 'boxes', 'bag' => 'bags', 'piece' => 'pieces', 'pc' => 'pcs'];
        $u = $unit === '' ? '' : ' ' . ((float) $n === 1.0 ? $unit : ($plural[$unit] ?? $unit));

        return $n . $u;
    }

    /** @return list<array{id:int, number:string, name:string, at:string, items:int, outcome:string, reason:?string}> this boy's attempts on an IST day (no phone / address) */
    public static function doneOn(int $userId, ?string $date = null): array
    {
        [$from, $to] = self::dayBounds($date ?? self::today());
        $rows = DB::select('SELECT a.order_id, a.outcome, a.reason, a.created_at, o.order_number, o.customer_name,
                (SELECT COUNT(*) FROM order_items i WHERE i.order_id = a.order_id) AS n
            FROM delivery_attempts a JOIN orders o ON o.id = a.order_id
            WHERE a.admin_user_id = ? AND a.created_at >= ? AND a.created_at < ? ORDER BY a.id DESC', [$userId, $from, $to]);

        return array_map(static fn($r) => [
            'id' => (int) $r['order_id'], 'number' => (string) $r['order_number'], 'name' => (string) $r['customer_name'],
            'at' => (string) $r['created_at'], 'items' => (int) $r['n'], 'outcome' => (string) $r['outcome'],
            'reason' => $r['reason'] !== null ? (self::FAIL_REASONS[$r['reason']] ?? (string) $r['reason']) : null,
        ], $rows);
    }

    /**
     * Lead marks the order delivered with the customer's code. The OTP check, tries, status move,
     * history and customer messages are OrderService::transition()'s.
     *
     * @return int delivery_attempts id
     */
    public static function markDelivered(int $orderId, int $userId, string $otp, string $note = ''): int
    {
        self::findFor($orderId, $userId, true);
        OrderService::transition($orderId, 'delivered', ['otp' => $otp, 'by' => $userId, 'delivery_note' => $note,
            'note' => 'Delivered by ' . self::staffName($userId) . '.']);

        return (int) DB::table('delivery_attempts')->insertGetId(['order_id' => $orderId, 'admin_user_id' => $userId, 'outcome' => 'delivered',
            'note' => blank_to_null(mb_substr(trim($note), 0, 1000)), 'created_at' => date('Y-m-d H:i:s')]);
    }

    /** Lead couldn't deliver: the order stays dispatched, attempts + 1, the office is told. @return int attempt id */
    public static function markFailed(int $orderId, int $userId, string $reason, string $note = ''): int
    {
        $o = self::findFor($orderId, $userId, true);
        if (!isset(self::FAIL_REASONS[$reason])) {
            throw new OrderException('Choose what happened.');
        }
        $note = blank_to_null(mb_substr(trim($note), 0, 300));
        $now = date('Y-m-d H:i:s');
        $name = self::staffName($userId);
        $id = DB::transaction(static function () use ($orderId, $userId, $reason, $note, $now, $name): int {
            $id = (int) DB::table('delivery_attempts')->insertGetId(['order_id' => $orderId, 'admin_user_id' => $userId, 'outcome' => 'failed',
                'reason' => $reason, 'note' => $note, 'created_at' => $now]);
            DB::update('UPDATE order_deliveries SET attempts = attempts + 1, updated_at = ? WHERE order_id = ?', [$now, $orderId]);
            OrderService::history($orderId, 'dispatched', 'dispatched', $userId, 'Couldn’t deliver (' . $name . '): ' . self::FAIL_REASONS[$reason] . ($note ? ' — ' . $note : ''));

            return $id;
        });
        \App\Services\NotificationService::notify('delivery.failed', 'Couldn’t deliver ' . $o['order_number'],
            $name . ': ' . self::FAIL_REASONS[$reason] . ($note ? ' — ' . $note : '') . '. Set a new date or reassign.',
            route('admin.orders.show', ['id' => $orderId]), 'warning', ['order_id' => $orderId, 'reason' => $reason]);

        return $id;
    }

    /** Attach an uploaded photo to an attempt (private disk; max 3 per attempt). Never throws: returns an error message or null. */
    public static function addPhoto(int $orderId, int $attemptId, int $userId, ?\Vayu\Http\UploadedFile $file): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ((int) DB::table('delivery_photos')->where('attempt_id', $attemptId)->count() >= self::MAX_PHOTOS) {
            return 'Only ' . self::MAX_PHOTOS . ' photos are kept.';
        }
        try {
            $m = \App\Services\Media\MediaService::storeUpload($file, ['disk' => 'private', 'kinds' => ['image'], 'title' => 'Delivery photo']);
        } catch (\Throwable $e) {
            return 'Photo not saved: ' . $e->getMessage();
        }
        DB::table('delivery_photos')->insert(['order_id' => $orderId, 'attempt_id' => $attemptId, 'media_id' => (int) $m['id'],
            'admin_user_id' => $userId, 'created_at' => date('Y-m-d H:i:s')]);

        return null;
    }

    private static function staffName(int $userId): string
    {
        return (string) (DB::table('admin_users')->where('id', $userId)->value('name') ?? 'Delivery');
    }

    /** Office: every Delivered / Can't-deliver on an order, newest first, with who and photo media ids. */
    public static function attemptsFor(int $orderId): array
    {
        $rows = DB::select('SELECT a.*, u.name AS by_name FROM delivery_attempts a LEFT JOIN admin_users u ON u.id = a.admin_user_id
            WHERE a.order_id = ? ORDER BY a.id DESC', [$orderId]);
        $photos = [];
        foreach (DB::select('SELECT attempt_id, media_id FROM delivery_photos WHERE order_id = ? ORDER BY id', [$orderId]) as $p) {
            $photos[(int) $p['attempt_id']][] = (int) $p['media_id'];
        }

        return array_map(static fn($r) => $r + [
            'reason_label' => $r['reason'] !== null ? (self::FAIL_REASONS[$r['reason']] ?? (string) $r['reason']) : null,
            'photos' => $photos[(int) $r['id']] ?? [],
        ], $rows);
    }

    /**
     * WhatsApp hand-off to the lead after dispatch / reassign (staff aren't on the WhatsApp API; the
     * office taps the wa.me link). Null when the order has no delivery boy or he has no mobile.
     *
     * @return array{name:string, url:string}|null
     */
    public static function assignMessage(int $orderId, string $screenUrl): ?array
    {
        $r = DB::selectOne('SELECT o.order_number, o.customer_name, o.shipping_address, d.planned_date, u.name, u.phone
            FROM orders o JOIN order_deliveries d ON d.order_id = o.id JOIN admin_users u ON u.id = d.assigned_to WHERE o.id = ?', [$orderId]);
        $phone = preg_replace('/\D+/', '', (string) ($r['phone'] ?? '')) ?? '';
        if ($r === null || strlen($phone) < 10) {
            return null;
        }
        $a = OrderService::address($r['shipping_address']);
        $place = (string) (($a['area'] ?? '') ?: ($a['city'] ?? ''));
        $day = $r['planned_date'] === self::today() ? 'today' : date('j M', (int) strtotime((string) $r['planned_date']));
        $text = 'Namaskar ' . strtok((string) $r['name'], ' ') . ', new delivery for ' . $day . ': ' . $r['order_number'] . ' · ' . $r['customer_name']
            . ($place !== '' ? ' · ' . $place : '') . '. Open your list: ' . $screenUrl;

        return ['name' => (string) $r['name'], 'url' => 'https://wa.me/' . (strlen($phone) === 10 ? '91' . $phone : $phone) . '?text=' . rawurlencode($text)];
    }
}
