<?php

namespace App\Services\Coins;

use App\Services\Payment\Audit;
use Vayu\Database\DB;
use Vayu\Database\Schema\Schema;
use Vayu\Validation\ValidationException;

/**
 * Coin settings (Admin ▸ Coins ▸ Settings). One JSON row; anything missing falls back to DEFAULTS,
 * so a new setting needs no migration. Every change is written to audit_logs.
 */
final class Settings
{
    public const DEFAULTS = [
        'enabled' => true,
        'name' => 'Sarada Coins',
        'value_per_100' => 10.0,        // 100 coins = ₹10
        'max_percent' => 50,            // coins can pay at most this % of an order
        'min_redeem' => 100,            // smallest balance that can be used
        'promo_expiry_days' => 365,     // free coins expire; bought coins never do
        'hold_days' => 7,               // rewards become usable this long after delivery (return window)
        'earn_percent' => 1.0,          // coins back on every delivered order, as % of its value
        'welcome_coins' => 100,         // once per account: on sign-up, and to accounts that existed before coins (migration 000028)
        'buy_enabled' => true,
        'buy_packs' => [['amount' => 500, 'bonus' => 0], ['amount' => 1000, 'bonus' => 0], ['amount' => 5000, 'bonus' => 5]],
        'buy_min' => 100,
        'buy_max' => 50000,
        'buy_gst' => false,             // GST on buying coins (ask the CA; off = GST is charged on the order)
        'buy_gst_rate' => 18.0,
        'referral_enabled' => true,
        'referrer_coins' => 500,
        'referred_coins' => 250,
        'referral_min_order' => 1000,
        'streak_enabled' => true,
        'streak_months' => 3,
        'streak_coins' => 300,
    ];

    public const MILESTONES = [['Bronze', 10000, 500], ['Silver', 100000, 3000], ['Gold', 1000000, 25000]];

    private static ?array $cache = null;

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('coin_settings');
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $saved = [];
        if (self::ready()) {
            $row = DB::selectOne('SELECT settings FROM coin_settings ORDER BY id LIMIT 1');
            $saved = $row ? (json_decode((string) $row['settings'], true) ?: []) : [];
        }

        return self::$cache = array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? self::DEFAULTS[$key] ?? null;
    }

    public static function on(): bool
    {
        return self::ready() && (bool) self::get('enabled');
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    /**
     * Validate and store the settings form. Returns false when nothing changed.
     *
     * @param array<string,mixed> $in
     */
    public static function save(array $in, ?int $by = null): bool
    {
        $err = [];
        $num = static function (string $k, float $min, float $max, bool $int = true) use ($in, &$err): float|int {
            $raw = str_replace([',', '₹', ' '], '', trim((string) ($in[$k] ?? '')));
            if ($raw === '' || !is_numeric($raw) || (float) $raw < $min || (float) $raw > $max) {
                $err[$k][] = 'Enter a number from ' . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.') . ' to ' . number_format($max, 0, '.', ',') . '.';

                return $int ? (int) $min : $min;
            }

            return $int ? (int) round((float) $raw) : round((float) $raw, 2);
        };
        $new = [
            'enabled' => !empty($in['enabled']),
            'name' => mb_substr(trim((string) ($in['name'] ?? '')), 0, 40) ?: self::DEFAULTS['name'],
            'value_per_100' => $num('value_per_100', 0.01, 100, false),
            'max_percent' => $num('max_percent', 1, 100),
            'min_redeem' => $num('min_redeem', 0, 1000000),
            'promo_expiry_days' => $num('promo_expiry_days', 0, 3650),
            'hold_days' => $num('hold_days', 0, 90),
            'earn_percent' => $num('earn_percent', 0, 20, false),
            'welcome_coins' => $num('welcome_coins', 0, 100000),
            'buy_enabled' => !empty($in['buy_enabled']),
            'buy_min' => $num('buy_min', 1, 1000000),
            'buy_max' => $num('buy_max', 1, 1000000),
            'buy_gst' => !empty($in['buy_gst']),
            'buy_gst_rate' => $num('buy_gst_rate', 0, 28, false),
            'referral_enabled' => !empty($in['referral_enabled']),
            'referrer_coins' => $num('referrer_coins', 0, 1000000),
            'referred_coins' => $num('referred_coins', 0, 1000000),
            'referral_min_order' => $num('referral_min_order', 0, 10000000),
            'streak_enabled' => !empty($in['streak_enabled']),
            'streak_months' => $num('streak_months', 2, 24),
            'streak_coins' => $num('streak_coins', 0, 1000000),
        ];
        if ($new['buy_max'] < $new['buy_min']) {
            $err['buy_max'][] = 'The largest purchase must be at least the smallest.';
        }
        $packs = [];
        foreach ((array) ($in['packs'] ?? []) as $p) {
            $amt = (int) round((float) str_replace([',', '₹', ' '], '', (string) ($p['amount'] ?? '')));
            if ($amt <= 0) {
                continue;
            }
            $packs[] = ['amount' => $amt, 'bonus' => max(0, min(100, (int) round((float) ($p['bonus'] ?? 0))))];
        }
        usort($packs, fn ($a, $b) => $a['amount'] <=> $b['amount']);
        $new['buy_packs'] = array_slice($packs, 0, 6);
        if ($err) {
            throw new ValidationException($err);
        }

        $old = self::all();
        $changes = [];
        foreach ($new as $k => $v) {
            if (json_encode($old[$k] ?? null) !== json_encode($v)) {
                $changes[$k] = [is_scalar($old[$k] ?? null) ? $old[$k] : json_encode($old[$k] ?? null), is_scalar($v) ? $v : json_encode($v)];
            }
        }
        if ($changes === []) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        $json = json_encode($new, JSON_UNESCAPED_UNICODE);
        if (DB::table('coin_settings')->exists()) {
            DB::update('UPDATE coin_settings SET settings = ?, updated_by = ?, updated_at = ?', [$json, $by, $now]);
        } else {
            DB::table('coin_settings')->insert(['settings' => $json, 'updated_by' => $by, 'created_at' => $now, 'updated_at' => $now]);
        }
        Audit::log('coin_settings', null, 'update', $changes, $by);
        self::forget();

        return true;
    }

    /* ---------------------------------------------------------------- milestones */

    /** @return list<array<string,mixed>> active and inactive, smallest first (defaults created on first read) */
    public static function milestones(bool $activeOnly = false): array
    {
        if (!self::ready()) {
            return [];
        }
        if (!DB::table('coin_milestones')->exists()) {
            $now = date('Y-m-d H:i:s');
            foreach (self::MILESTONES as [$name, $at, $coins]) {
                DB::table('coin_milestones')->insert(['name' => $name, 'threshold' => $at, 'coins' => $coins, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        return DB::select('SELECT * FROM coin_milestones' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY threshold, id');
    }

    /**
     * Replace the tiers from the admin form (rows with a name and amount; blank rows are dropped).
     *
     * @param list<array<string,mixed>> $rows id?, name, threshold, coins, is_active
     */
    public static function saveMilestones(array $rows, ?int $by = null): void
    {
        $err = [];
        $clean = [];
        foreach ($rows as $i => $r) {
            $name = mb_substr(trim((string) ($r['name'] ?? '')), 0, 40);
            $at = (float) str_replace([',', '₹', ' '], '', (string) ($r['threshold'] ?? ''));
            $coins = (int) str_replace([',', ' '], '', (string) ($r['coins'] ?? ''));
            if ($name === '' && $at <= 0) {
                continue;
            }
            if ($name === '' || $at <= 0 || $coins <= 0) {
                $err['milestones.' . $i][] = 'Each tier needs a name, a spend amount and coins.';
                continue;
            }
            $clean[] = ['id' => (int) ($r['id'] ?? 0), 'name' => $name, 'threshold' => round($at, 2), 'coins' => $coins, 'is_active' => !empty($r['is_active']) ? 1 : 0];
        }
        if ($err) {
            throw new ValidationException($err);
        }
        $now = date('Y-m-d H:i:s');
        DB::transaction(static function () use ($clean, $now): void {
            $keep = [];
            foreach ($clean as $m) {
                $row = ['name' => $m['name'], 'threshold' => $m['threshold'], 'coins' => $m['coins'], 'is_active' => $m['is_active'], 'updated_at' => $now];
                if ($m['id'] > 0 && DB::table('coin_milestones')->where('id', $m['id'])->exists()) {
                    DB::table('coin_milestones')->where('id', $m['id'])->update($row);
                    $keep[] = $m['id'];
                } else {
                    $keep[] = (int) DB::table('coin_milestones')->insertGetId($row + ['created_at' => $now]);
                }
            }
            // A removed tier is switched off, not deleted: customers who reached it keep the history.
            $ids = $keep ?: [0];
            DB::update('UPDATE coin_milestones SET is_active = 0, updated_at = ? WHERE id NOT IN (' . implode(',', array_map('intval', $ids)) . ')', [$now]);
        });
        Audit::log('coin_milestones', null, 'update', ['tiers' => ['', implode(', ', array_map(fn ($m) => $m['name'] . ' ₹' . $m['threshold'] . ' → ' . $m['coins'], $clean))]], $by);
    }
}
