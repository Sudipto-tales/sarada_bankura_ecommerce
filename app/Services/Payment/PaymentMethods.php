<?php

namespace App\Services\Payment;

use App\Services\Customer\Phone;
use App\Services\Order\Money;
use App\Services\Order\PaymentService;
use Vayu\Database\DB;
use Vayu\Validation\ValidationException;

/**
 * "How you pay" (docs/payments.md "Payment methods"): which methods the shop offers, which a
 * product allows, and what a bag may use. The only writer of payment_methods and
 * product_payment_blocks.
 *
 *   cash        20 % now through UPI / netbanking (with proof), the rest in cash at delivery
 *   upi         full amount now, UPI account
 *   netbanking  full amount now, bank account
 *   emi         nothing now: a request; staff arrange it with the finance company
 */
final class PaymentMethods
{
    public const LABELS = ['cash' => 'Cash', 'upi' => 'UPI', 'netbanking' => 'Netbanking', 'emi' => 'EMI'];
    public const ICONS = ['cash' => 'banknote', 'upi' => 'smartphone', 'netbanking' => 'landmark', 'emi' => 'calendar-days'];
    public const RAILS = ['upi' => 'UPI', 'netbanking' => 'Netbanking'];
    public const CASH_LIMIT = 200000;
    public const EMI_MONTHS = [3, 6, 9, 12, 18, 24];

    private const DEFAULTS = [
        'cash' => ['is_active' => 1, 'sort' => 1, 'settings' => ['limit' => self::CASH_LIMIT]],
        'upi' => ['is_active' => 1, 'sort' => 2, 'settings' => []],
        'netbanking' => ['is_active' => 1, 'sort' => 3, 'settings' => []],
        'emi' => ['is_active' => 0, 'sort' => 4, 'settings' => ['company' => '', 'phone' => '', 'months' => [3, 6, 9, 12], 'min' => 0]],
    ];

    /* ============================================================ shop */

    /**
     * Every method in display order.
     *
     * @return array<string, array{code:string, label:string, icon:string, is_active:bool, sort:int, note:?string, settings:array<string,mixed>}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (DB::select('SELECT * FROM payment_methods') as $r) {
            $rows[(string) $r['code']] = $r;
        }
        $out = [];
        foreach (self::DEFAULTS as $code => $d) {
            $r = $rows[$code] ?? null;
            $out[$code] = [
                'code' => $code, 'label' => self::LABELS[$code], 'icon' => self::ICONS[$code],
                'is_active' => (bool) (int) ($r['is_active'] ?? $d['is_active']),
                'sort' => (int) ($r['sort'] ?? $d['sort']),
                'note' => $r['note'] ?? null,
                'settings' => array_merge($d['settings'], (array) json_decode((string) ($r['settings'] ?? ''), true)),
            ];
        }
        uasort($out, static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return $out;
    }

    /** Why a switched-on method still can't be offered (null = ready). */
    public static function problem(string $code, ?array $all = null): ?string
    {
        $all ??= self::all();

        return match ($code) {
            'upi' => Accounts::defaultUpi() === null ? 'Add an active UPI account under Receiving accounts.' : null,
            'netbanking' => Accounts::bankForWindow() === null ? 'Add an active bank account under Receiving accounts.' : null,
            'cash' => self::rails($all) === [] ? 'Needs UPI or netbanking switched on and ready, to take the ' . PaymentService::ADVANCE_PERCENT . '% advance.' : null,
            'emi' => trim((string) $all['emi']['settings']['company']) === '' ? 'Add the finance company first.' : null,
            default => 'Unknown payment method.',
        };
    }

    /** Switched on and ready, in display order. @return array<string, array<string,mixed>> */
    public static function offered(): array
    {
        $all = self::all();

        return array_filter($all, static fn(array $m): bool => $m['is_active'] && self::problem($m['code'], $all) === null);
    }

    /**
     * Ways money can reach the shop online now: switched-on methods with a receiving account.
     *
     * @return array<string, array<string,mixed>> upi / netbanking => payment_accounts row
     */
    public static function rails(?array $all = null): array
    {
        $all ??= self::all();

        return array_filter([
            'upi' => $all['upi']['is_active'] ? Accounts::defaultUpi() : null,
            'netbanking' => $all['netbanking']['is_active'] ? Accounts::bankForWindow() : null,
        ]);
    }

    public static function label(?string $code): string
    {
        return self::LABELS[(string) $code] ?? '';
    }

    /* ============================================================ products */

    /** Methods switched off per product. @param list<int> $ids @return array<int, list<string>> */
    public static function blocked(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::select('SELECT product_id, method FROM product_payment_blocks WHERE product_id IN (' . implode(',', $ids) . ')') as $r) {
            $out[(int) $r['product_id']][] = (string) $r['method'];
        }

        return $out;
    }

    /** Offered methods this product allows. @return array<string, array<string,mixed>> */
    public static function forProduct(int $id): array
    {
        return array_diff_key(self::offered(), array_flip(self::blocked([$id])[$id] ?? []));
    }

    /** @param list<string> $allowed ticked methods */
    public static function saveProduct(int $id, array $allowed): void
    {
        $allowed = self::cleanAllowed($allowed);
        DB::transaction(static function () use ($id, $allowed): void {
            DB::table('product_payment_blocks')->where('product_id', $id)->delete();
            foreach (array_diff(array_keys(self::LABELS), $allowed) as $code) {
                DB::table('product_payment_blocks')->insert(['product_id' => $id, 'method' => $code]);
            }
        });
    }

    /** @param list<mixed> $allowed @return list<string> at least one, or ValidationException */
    public static function cleanAllowed(array $allowed): array
    {
        $allowed = array_values(array_intersect(array_keys(self::LABELS), array_filter($allowed, 'is_string')));
        if ($allowed === []) {
            throw new ValidationException(['payment_methods' => ['Keep at least one payment option ticked.']]);
        }

        return $allowed;
    }

    /* ============================================================ bag */

    /**
     * What a bag can be paid with: offered by the shop, allowed by every product, within the
     * cash limit / EMI minimum (both on the full order total).
     *
     * @param list<array<string,mixed>> $lines Cart::lines()
     * @return array{methods: array<string, array<string,mixed>>, missing: array<string,string>}
     */
    public static function forBag(array $lines, float $total): array
    {
        $names = [];
        foreach ($lines as $l) {
            $names[(int) $l['product_id']] = (string) $l['name'];
        }
        $blockedBy = [];
        foreach (self::blocked(array_keys($names)) as $pid => $codes) {
            foreach ($codes as $c) {
                $blockedBy[$c][] = $names[$pid];
            }
        }
        $methods = [];
        $missing = [];
        foreach (self::offered() as $code => $m) {
            $limit = (float) ($m['settings']['limit'] ?? 0);
            $min = (float) ($m['settings']['min'] ?? 0);
            if (isset($blockedBy[$code])) {
                $n = $blockedBy[$code];
                $missing[$code] = $m['label'] . ' isn’t available for ' . implode(', ', array_slice($n, 0, 3)) . (count($n) > 3 ? ' and ' . (count($n) - 3) . ' more' : '') . '.';
            } elseif ($code === 'cash' && PaymentService::cents($total) >= PaymentService::cents($limit)) {
                $missing[$code] = 'Cash is only for orders below ' . self::rupees($limit) . '.';
            } elseif ($code === 'emi' && PaymentService::cents($total) < PaymentService::cents($min)) {
                $missing[$code] = 'EMI starts from ' . self::rupees($min) . '.';
            } else {
                $methods[$code] = $m;
            }
        }

        return ['methods' => $methods, 'missing' => $missing];
    }

    /* ============================================================ admin */

    /**
     * Save the whole Payment methods page. Every changed value goes to the audit log.
     *
     * @param array<string,mixed> $in methods[code][is_active|sort|note|…]
     */
    public static function save(array $in, ?int $by = null): bool
    {
        $old = self::all();
        $err = [];
        $new = [];
        $money = static fn(mixed $v): ?float => num_or_null(str_replace([',', '₹', ' '], '', is_scalar($v) ? (string) $v : ''));
        foreach (array_keys(self::LABELS) as $code) {
            $p = (array) ($in[$code] ?? []);
            $note = trim(preg_replace('/\s+/', ' ', is_scalar($p['note'] ?? null) ? (string) $p['note'] : '') ?? '');
            $sort = (int) (is_scalar($p['sort'] ?? null) ? $p['sort'] : 0);
            $new[$code] = ['is_active' => !empty($p['is_active']), 'sort' => max(1, min(99, $sort ?: $old[$code]['sort'])),
                'note' => blank_to_null(mb_substr($note, 0, 160)), 'settings' => []];
        }
        $limit = $money($in['cash']['limit'] ?? null);
        if ($limit === null || $limit <= 0 || $limit > 9999999999) {
            $err['cash.limit'][] = 'Enter the cash limit, for example 200000.';
        }
        $new['cash']['settings'] = ['limit' => round((float) $limit, 2)];

        $e = (array) ($in['emi'] ?? []);
        $company = mb_substr(trim(preg_replace('/\s+/', ' ', is_scalar($e['company'] ?? null) ? (string) $e['company'] : '') ?? ''), 0, 120);
        $rawPhone = trim(is_scalar($e['phone'] ?? null) ? (string) $e['phone'] : '');
        $phone = $rawPhone === '' ? '' : Phone::normalize($rawPhone);
        $months = array_values(array_intersect(self::EMI_MONTHS, array_map('intval', (array) ($e['months'] ?? []))));
        $rawMin = trim(is_scalar($e['min'] ?? null) ? (string) $e['min'] : '');
        $min = $rawMin === '' ? 0.0 : $money($rawMin);
        if ($phone === null) {
            $err['emi.phone'][] = 'Enter a 10-digit mobile number, or leave it empty.';
        }
        if ($min === null || $min < 0 || $min > 9999999999) {
            $err['emi.min'][] = 'Enter an amount, or leave it empty for no minimum.';
        }
        if ($new['emi']['is_active'] && $company === '') {
            $err['emi.company'][] = 'Enter the finance company before switching EMI on.';
        }
        if ($new['emi']['is_active'] && $months === []) {
            $err['emi.months'][] = 'Tick at least one number of months.';
        }
        if ($err) {
            throw new ValidationException($err);
        }
        $new['emi']['settings'] = ['company' => $company, 'phone' => (string) $phone, 'months' => $months, 'min' => round((float) $min, 2)];

        $now = date('Y-m-d H:i:s');

        return DB::transaction(static function () use ($old, $new, $by, $now): bool {
            $changed = false;
            foreach ($new as $code => $n) {
                $diff = self::diff($code, $old[$code], $n);
                if ($diff === []) {
                    continue;
                }
                $changed = true;
                $row = ['is_active' => $n['is_active'] ? 1 : 0, 'sort' => $n['sort'], 'note' => $n['note'],
                    'settings' => json_encode($n['settings'], JSON_UNESCAPED_UNICODE), 'updated_at' => $now];
                $id = DB::table('payment_methods')->where('code', $code)->value('id');
                if ($id === null) {
                    $id = DB::table('payment_methods')->insertGetId($row + ['code' => $code, 'created_at' => $now]);
                } else {
                    DB::table('payment_methods')->where('id', (int) $id)->update($row);
                }
                Audit::log('payment_method', (int) $id, 'update', $diff, $by);
            }

            return $changed;
        });
    }

    /** @return array<string, array{0:string,1:string}> label => [old, new] */
    private static function diff(string $code, array $old, array $new): array
    {
        $flat = static function (array $m): array {
            $s = $m['settings'];
            $out = ['Shown' => $m['is_active'] ? 'On' : 'Off', 'Order' => (string) $m['sort'], 'Note' => (string) $m['note']];
            if (isset($s['limit'])) {
                $out['Cash limit'] = self::rupees((float) $s['limit']);
            }
            if (array_key_exists('company', $s)) {
                $out += ['Finance company' => (string) $s['company'], 'Company phone' => (string) $s['phone'],
                    'Months' => implode(', ', $s['months']), 'Minimum order' => self::rupees((float) $s['min'])];
            }

            return $out;
        };
        $o = $flat($old);
        $out = [];
        foreach ($flat($new) as $k => $v) {
            if (($o[$k] ?? '') !== $v) {
                $out[self::LABELS[$code] . ' · ' . $k] = [$o[$k] ?? '', $v];
            }
        }

        return $out;
    }

    public static function rupees(float $v): string
    {
        return Money::inr($v, abs($v - round($v)) < 0.005 ? 0 : 2);
    }
}
