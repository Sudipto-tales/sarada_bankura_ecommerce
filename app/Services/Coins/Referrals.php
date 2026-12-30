<?php

namespace App\Services\Coins;

use Vayu\Database\DB;

/**
 * Refer & earn (docs/coins.md): each customer has a code and a link /r/{code} (also shown as a QR).
 * Opening the link keeps the code in a 30-day cookie; creating an account links the new customer
 * to the referrer. Both get coins when the friend's FIRST order of at least referral_min_order is
 * delivered — usable after the return window, like every reward.
 */
final class Referrals
{
    public const COOKIE = 'ms_ref';
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L

    public static function code(int $customerId): string
    {
        $c = DB::table('coin_referral_codes')->where('customer_id', $customerId)->value('code');
        if ($c !== null) {
            return (string) $c;
        }
        for ($i = 0; $i < 8; $i++) {
            $code = 'MS' . self::random(6);
            try {
                DB::table('coin_referral_codes')->insert(['customer_id' => $customerId, 'code' => $code, 'clicks' => 0, 'created_at' => date('Y-m-d H:i:s')]);

                return $code;
            } catch (\Throwable) {
                $c = DB::table('coin_referral_codes')->where('customer_id', $customerId)->value('code');
                if ($c !== null) {
                    return (string) $c; // created by a parallel request
                }
            }
        }
        throw new CoinException('Could not create a referral code. Please try again.');
    }

    public static function link(int $customerId): string
    {
        return rtrim((string) store_url('/'), '/') . '/r/' . self::code($customerId);
    }

    /** Owner of a code (case-insensitive), or null. */
    public static function owner(string $code): ?int
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if ($code === '' || strlen($code) > 16) {
            return null;
        }
        $id = DB::table('coin_referral_codes')->where('code', $code)->value('customer_id');

        return $id === null ? null : (int) $id;
    }

    public static function click(string $code): ?string
    {
        $owner = self::owner($code);
        if ($owner === null) {
            return null;
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        DB::update('UPDATE coin_referral_codes SET clicks = clicks + 1 WHERE code = ?', [$code]);

        return $code;
    }

    /**
     * A new account was created with a referral code (from the cookie). Ignored for self-referral,
     * a customer already referred, or one who already has orders (not a new customer).
     */
    public static function attach(int $newCustomerId, ?string $code): bool
    {
        if (!Settings::on() || !Settings::get('referral_enabled') || $newCustomerId <= 0 || $code === null || $code === '') {
            return false;
        }
        $referrer = self::owner($code);
        if ($referrer === null || $referrer === $newCustomerId) {
            return false;
        }
        if (DB::table('orders')->where('customer_id', $newCustomerId)->count() > 0 || DB::table('coin_referrals')->where('referred_id', $newCustomerId)->exists()) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        try {
            DB::table('coin_referrals')->insert(['referrer_id' => $referrer, 'referred_id' => $newCustomerId, 'status' => 'joined', 'created_at' => $now, 'updated_at' => $now]);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Called by Rewards::delivered for every delivered order.
     *
     * @param array<string,mixed> $o orders row
     * @return list<string>
     */
    public static function orderDelivered(array $o, string $availableAt): array
    {
        if (!Settings::get('referral_enabled')) {
            return [];
        }
        $r = DB::selectOne("SELECT * FROM coin_referrals WHERE referred_id = ? AND status = 'joined'", [(int) $o['customer_id']]);
        if ($r === null || (float) $o['grand_total'] < (float) Settings::get('referral_min_order')) {
            return [];
        }
        $first = DB::selectOne("SELECT MIN(id) AS id FROM orders WHERE customer_id = ? AND order_status = 'delivered'", [(int) $o['customer_id']]);
        if ((int) ($first['id'] ?? 0) !== (int) $o['id']) {
            return [];
        }
        $done = [];
        $name = (string) $o['customer_name'];
        DB::transaction(static function () use ($r, $o, $availableAt, $name, &$done): void {
            if (DB::update("UPDATE coin_referrals SET status = 'rewarded', order_id = ?, rewarded_at = ?, updated_at = ? WHERE id = ? AND status = 'joined'",
                [(int) $o['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int) $r['id']]) !== 1) {
                return;
            }
            $a = (int) Settings::get('referrer_coins');
            $b = (int) Settings::get('referred_coins');
            if ($a > 0 && Wallet::credit((int) $r['referrer_id'], $a, 'earn', ['source' => 'referral', 'order_id' => (int) $o['id'], 'ref' => 'referral:' . $r['id'] . ':referrer',
                'available_at' => $availableAt, 'note' => 'Referral · ' . self::mask($name) . ' ordered']) !== null) {
                $done[] = 'referrer ' . $a;
            }
            if ($b > 0 && Wallet::credit((int) $r['referred_id'], $b, 'earn', ['source' => 'welcome', 'order_id' => (int) $o['id'], 'ref' => 'referral:' . $r['id'] . ':referred',
                'available_at' => $availableAt, 'note' => 'Welcome bonus · first order']) !== null) {
                $done[] = 'referred ' . $b;
            }
            DB::table('coin_referrals')->where('id', (int) $r['id'])->update(['referrer_coins' => $a, 'referred_coins' => $b]);
        });

        return $done;
    }

    /** @return list<array{name:string, status:string, coins:int, date:string}> */
    public static function list(int $customerId): array
    {
        return array_map(static fn(array $r): array => [
            'name' => self::mask((string) $r['name']),
            'status' => $r['status'],
            'coins' => (int) $r['referrer_coins'],
            'date' => (string) ($r['rewarded_at'] ?: $r['created_at']),
        ], DB::select('SELECT r.*, c.name FROM coin_referrals r LEFT JOIN customers c ON c.id = r.referred_id WHERE r.referrer_id = ? ORDER BY r.id DESC LIMIT 50', [$customerId]));
    }

    /** "Ritika Sen" → "Ritika S." */
    public static function mask(string $name): string
    {
        $p = preg_split('/\s+/', trim($name)) ?: [];
        if ($p === [] || $p[0] === '') {
            return 'A friend';
        }

        return $p[0] . (isset($p[1]) ? ' ' . mb_strtoupper(mb_substr($p[count($p) - 1], 0, 1)) . '.' : '');
    }

    private static function random(int $n): string
    {
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $s;
    }
}
