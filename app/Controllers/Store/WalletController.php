<?php

namespace App\Controllers\Store;

use App\Controllers\PayController;
use App\Services\Coins\CoinException;
use App\Services\Coins\Purchases;
use App\Services\Coins\Referrals;
use App\Services\Coins\Rewards;
use App\Services\Coins\Settings;
use App\Services\Coins\Shop;
use App\Services\Coins\Wallet;
use App\Services\Payment\PaymentException;
use App\Services\Store\Context;
use App\Services\Store\View;
use Vayu\Http\Request;
use Vayu\Http\Response;

/**
 * Sarada Coins wallet (docs/coins.md), the "Wallet" tab.
 *
 *   GET  /wallet                hub: balance, quick actions, milestones, coin shop rail, activity (signed out: what coins are)
 *   GET  /wallet/history        every + and −
 *   GET  /wallet/refer          link + QR + share, friends list
 *   GET  /wallet/shop           rewards + my vouchers;  POST /wallet/shop/{id} redeem
 *   POST /wallet/vouchers/{id}  use / stop using a voucher on this bag (on=1|0, back=/cart|/checkout)
 *   GET  /wallet/buy            packs + custom amount;  POST /wallet/buy → payment window JSON
 *   GET  /r/{code}              referral link: remember the code 30 days → create account
 */
class WalletController
{
    public function show(): Response
    {
        View::loadHelpers();
        if (!Settings::on()) {
            return redirect(store_url('/account'));
        }
        $cid = self::cid();

        return View::page('store.wallet', [
            'section' => 'home',
            'signedIn' => Context::customer() !== null,
            'balance' => $cid ? Wallet::balance($cid) : null,
            'totals' => $cid ? Wallet::totals($cid) : null,
            'progress' => Rewards::progress($cid),
            'history' => $cid ? Wallet::history($cid, 25) : [],
            'breakdown' => $cid ? Wallet::breakdown($cid) : null,
            'friends' => $cid && Settings::get('referral_enabled') ? Referrals::list($cid) : [],
            'code' => $cid && Settings::get('referral_enabled') ? Referrals::code($cid) : null,
            'rewards' => array_slice(Shop::rewards(), 0, 8),
            'vouchers' => $cid ? Shop::vouchers($cid, true) : [],
            's' => Settings::all(),
        ], self::page('Wallet'));
    }

    public function history(): Response
    {
        View::loadHelpers();
        $cid = self::cid();

        return View::page('store.wallet', [
            'section' => 'history', 'signedIn' => true, 'balance' => Wallet::balance($cid), 'history' => Wallet::history($cid, 200),
            'purchases' => Purchases::list($cid, 20), 's' => Settings::all(),
        ], self::page('Coin history'));
    }

    public function refer(): Response
    {
        View::loadHelpers();
        $cid = self::cid();
        if (!Settings::get('referral_enabled')) {
            return redirect(store_url('/wallet'));
        }

        return View::page('store.wallet', [
            'section' => 'refer', 'signedIn' => true, 'balance' => Wallet::balance($cid), 'code' => Referrals::code($cid), 'link' => Referrals::link($cid),
            'friends' => Referrals::list($cid), 's' => Settings::all(),
        ], self::page('Refer & earn') + ['scripts' => '<script src="' . e(store_asset('vendor/qrcode.min.js')) . '" defer></script>']);
    }

    public function shop(): Response
    {
        View::loadHelpers();
        if (!Settings::on()) {
            return redirect(store_url('/'));
        }
        $cid = self::cid();

        return View::page('store.wallet', [
            'section' => 'shop', 'signedIn' => Context::customer() !== null, 'balance' => $cid ? Wallet::balance($cid) : null,
            'rewards' => Shop::rewards(), 'vouchers' => $cid ? Shop::vouchers($cid) : [], 's' => Settings::all(),
        ], self::page('Coin shop'));
    }

    public function redeem(string $id): Response
    {
        View::loadHelpers();
        try {
            $v = Shop::redeem(self::cid(), (int) $id);
            session()->flash('success', '“' . $v['title'] . '” is in your wallet. Use it at checkout.');
        } catch (CoinException $e) {
            session()->flash('error', $e->getMessage());
        }

        return redirect(store_url('/wallet/shop') . '#vouchers');
    }

    public function applyVoucher(Request $request, string $id): Response
    {
        View::loadHelpers();
        $on = (string) $request->input('on', '1') === '1';
        try {
            Shop::toggle(self::cid(), (int) $id, $on);
            session()->flash('success', $on ? 'Voucher added to your order.' : 'Voucher removed from your order.');
        } catch (CoinException $e) {
            session()->flash('error', $e->getMessage());
        }
        $back = (string) $request->input('back', '/cart');

        return redirect(store_url(in_array($back, ['/cart', '/checkout', '/wallet/shop'], true) ? $back : '/cart'));
    }

    public function buy(): Response
    {
        View::loadHelpers();
        if (!Settings::get('buy_enabled')) {
            session()->flash('error', 'Buying coins is switched off right now.');

            return redirect(store_url('/wallet'));
        }
        $cid = self::cid();
        $packs = array_map(static fn(array $p): array => $p + Purchases::quote((float) $p['amount']), (array) Settings::get('buy_packs'));

        return View::page('store.wallet', [
            'section' => 'buy', 'signedIn' => true, 'balance' => Wallet::balance($cid), 'packs' => $packs, 'purchases' => Purchases::list($cid, 5),
            'rails' => \App\Services\Payment\PaymentMethods::rails(), 's' => Settings::all(),
        ], self::page('Buy coins'));
    }

    public function buyStart(Request $request): Response
    {
        try {
            $a = Purchases::start(self::cid(), $request->input('amount', ''), $request->ip(), (string) $request->header('User-Agent'));
        } catch (CoinException | PaymentException $e) {
            return json(['ok' => false, 'message' => $e->getMessage()], 409);
        }

        return json(['ok' => true] + PayController::payload($a));
    }

    public function referral(string $code): Response
    {
        View::loadHelpers();
        $code = Settings::on() && Settings::get('referral_enabled') ? Referrals::click($code) : null;
        $to = Context::customer() !== null ? store_url('/') : store_signin_url('/wallet', 'up');
        $res = redirect($to);
        if ($code !== null && Context::customer() === null) {
            $_COOKIE[Referrals::COOKIE] = $code;
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                setcookie(Referrals::COOKIE, $code, ['expires' => time() + 30 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
            }
            session()->flash('success', 'Create your account to get ' . Wallet::fmt((int) Settings::get('referred_coins')) . ' bonus coins after your first order.');
        }

        return $res;
    }

    /* ---------------------------------------------------------------- */

    private static function cid(): int
    {
        return (int) (Context::customer()['customer_id'] ?? 0);
    }

    private static function page(string $title): array
    {
        return ['title' => $title, 'active' => 'wallet', 'head' => '<meta name="robots" content="noindex">'];
    }
}
