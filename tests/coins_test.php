<?php

use App\Services\Coins\CoinException;
use App\Services\Coins\Purchases;
use App\Services\Coins\Referrals;
use App\Services\Coins\Rewards;
use App\Services\Coins\Settings;
use App\Services\Coins\Shop;
use App\Services\Coins\Wallet;
use App\Services\Order\OrderService;
use App\Services\Payment\Ledger;
use App\Services\Payment\PayWindow;
use App\Services\Store\Cart;
use App\Services\Store\Checkout;
use App\Services\Store\Context;
use App\Services\Store\CustomerAuth;
use App\Services\Store\View;
use Vayu\Application;
use Vayu\Database\DB;
use Vayu\Http\Request;
use Vayu\Validation\ValidationException;

/** Sarada Coins (docs/coins.md): wallet lots, checkout payment, rewards, referrals, buying coins, coin shop, pages. */
return function (Assert $assert): void {
    $app = new Application(dirname(__DIR__));
    $app->config()->set('database.default', 'sqlite');
    $app->config()->set('database.connections.sqlite.database', ':memory:');
    $app->config()->set('cache.default', 'array');
    $app->config()->set('store.cache_ttl', 0);
    $app->config()->set('store.enabled', true);
    $app->config()->set('business.gstin', '');
    $router = $app->router();
    $router->aliasMiddleware('throttle', \Vayu\Middleware\ThrottleRequests::class);
    require dirname(__DIR__) . '/routes/web.php';
    $files = glob(dirname(__DIR__) . '/database/migrations/2026_*.php');
    sort($files);
    foreach ($files as $f) {
        ob_start();
        (require $f)->up();
        ob_end_clean();
    }
    View::loadHelpers();
    Cart::$sendCookie = false;
    CustomerAuth::$sendCookie = false;
    $_COOKIE = [];
    Cart::reset();
    session()->start();
    Settings::forget();

    $now = date('Y-m-d H:i:s');
    $product = static function (string $name, float $price) use ($now): int {
        $id = (int) DB::table('products')->insertGetId(['product_type_id' => 1, 'status' => 'active', 'sku' => 'CO-' . strtoupper(substr(md5($name), 0, 6)),
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'is_enquiry_only' => 0, 'show_price' => 1,
            'is_featured' => 0, 'is_bestseller' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_pricing')->insert(['product_id' => $id, 'price' => $price, 'compare_at_price' => null, 'currency' => 'INR', 'unit' => 'box']);

        return $id;
    };
    $tile = $product('Coin Tile', 1000);
    $gift = $product('Soap Dish', 450);
    DB::table('payment_accounts')->insert(['type' => 'upi', 'name' => 'UPI', 'upi_id' => 'shop@sbi', 'payee_name' => 'Shop', 'is_active' => 1, 'is_default_upi' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $refused = static function (callable $fn): string {
        try { $fn(); return ''; } catch (CoinException | \App\Services\Payment\PaymentException | \App\Services\Order\OrderException $e) { return $e->getMessage(); }
    };
    $errs = static function (callable $fn): array {
        try { $fn(); return []; } catch (ValidationException $e) { return $e->errors(); }
    };
    $signIn = static function (string $name, string $phone): int {
        session()->forget(CustomerAuth::SESSION);
        Context::setCustomer(null);
        Cart::reset();
        CustomerAuth::register(['name' => $name, 'phone' => $phone, 'password' => 'GoodPass99']);
        Context::setCustomer(CustomerAuth::resolve());

        return (int) Context::customer()['customer_id'];
    };
    $add = static function (int $pid, float $qty): void { // a cart write resets Context; a real request re-reads the session
        Cart::add($pid, 0, $qty);
        Context::setCustomer(CustomerAuth::resolve());
    };
    $bal = static fn(int $cid): int => Wallet::balance($cid)['available'];
    $form = ['pincode' => '722101', 'state' => 'West Bengal', 'city' => 'Bankura', 'line1' => '12 Machantala Road', 'billing_same' => '1', 'terms' => '1', 'name' => 'Ritika Sen'];
    $order = static fn(int $id): array => DB::selectOne('SELECT * FROM orders WHERE id = ?', [$id]);
    $deliver = static function (int $id): void {
        foreach (['accepted', 'processing', 'packed', 'dispatched'] as $st) {
            OrderService::transition($id, $st);
        }
        OrderService::transition($id, 'delivered', ['manual' => 1, 'manual_reason' => 'Handed to the customer in person']);
    };
    $age = static function (int $cid, int $days): void { // make rewards usable / coins old
        DB::update('UPDATE coin_lots SET available_at = NULL WHERE customer_id = ?', [$cid]);
    };

    // ---------------------------------------------------------------- settings + value
    $assert->equals('defaults: 100 coins = ₹10, 50 % cap', [10.0, 50], [(float) Settings::get('value_per_100'), (int) Settings::get('max_percent')]);
    $assert->equals('value: 1,234 coins = ₹123.40, ₹10 needs 100 coins', [123.4, 100, 99], [Wallet::value(1234), Wallet::coinsFor(10), Wallet::coinsWithin(9.99)]);
    $e = $errs(fn() => Settings::save(['value_per_100' => 'x', 'max_percent' => '150'] + Settings::DEFAULTS));
    $assert->that('settings: bad value / cap refused', isset($e['value_per_100'], $e['max_percent']));
    $saveAll = static fn(array $over): bool => Settings::save(array_merge(array_map(fn ($v) => is_bool($v) ? ($v ? '1' : '') : (is_array($v) ? $v : (string) $v), Settings::DEFAULTS), $over));
    $assert->that('settings: saved + audited; same again = no change', $saveAll(['welcome_coins' => '0', 'earn_percent' => '2', 'packs' => [['amount' => '1000', 'bonus' => '10']]])
        && (float) Settings::get('earn_percent') === 2.0 && DB::table('audit_logs')->where('entity_type', 'coin_settings')->count() === 1
        && !$saveAll(['welcome_coins' => '0', 'earn_percent' => '2', 'packs' => [['amount' => '1000', 'bonus' => '10']]]));
    $assert->equals('milestones: three default tiers', ['Bronze', 'Silver', 'Gold'], array_column(Settings::milestones(), 'name'));

    // ---------------------------------------------------------------- lots: promo first, expiry, pending
    $ritika = $signIn('Ritika Sen', '9830012345');
    Wallet::credit($ritika, 500, 'buy', ['kind' => 'paid', 'source' => 'buy']);
    Wallet::credit($ritika, 300, 'earn', ['source' => 'cashback', 'expires_at' => date('Y-m-d H:i:s', time() + 86400)]);
    Wallet::credit($ritika, 200, 'earn', ['source' => 'milestone', 'available_at' => date('Y-m-d H:i:s', time() + 7 * 86400)]);
    $b = Wallet::balance($ritika);
    $assert->equals('balance: 800 usable, 200 waiting, split paid / promo', [800, 200, 500, 300], [$b['available'], $b['pending'], $b['paid'], $b['promo']]);
    $assert->that('balance: coins expiring soon are flagged', $b['expiring']['coins'] === 300);
    $s = Wallet::spend($ritika, 400, 'spend', ['note' => 'test']);
    $assert->equals('spend: promo (expiring) coins go first', [100, 300], [$s['paid'], $s['promo']]);
    $assert->that('spend: more than usable refused', str_contains($refused(fn() => Wallet::spend($ritika, 401)), 'enough coins'));
    $assert->that('credit: same ref pays once', Wallet::credit($ritika, 50, 'earn', ['ref' => 'once:1']) !== null && Wallet::credit($ritika, 50, 'earn', ['ref' => 'once:1']) === null);
    DB::update("UPDATE coin_lots SET expires_at = ? WHERE customer_id = ? AND source = 'earn'", [date('Y-m-d H:i:s', time() - 60), $ritika]);
    $assert->equals('expiry: expired free coins leave the balance, with a ledger row', 400, $bal($ritika));
    $assert->that('expiry: logged once', (int) DB::table('coin_ledger')->where('customer_id', $ritika)->where('type', 'expire')->count() === 1);
    $assert->that('adjust: needs a reason', str_contains($refused(fn() => Wallet::adjust($ritika, 100, '', 1)), 'reason'));
    Wallet::adjust($ritika, 600, 'Goodwill for the delay', 1);
    $assert->equals('adjust: +600', 1000, $bal($ritika));

    // ---------------------------------------------------------------- checkout: part coins, UPI window
    $add($tile, 3); // ₹3,000
    // cap 50 % = ₹1,500; she has 1,000 coins = ₹100
    $a = Checkout::start($form + ['pay_method' => 'upi', 'use_coins' => '1']);
    $assert->equals('window: ₹3,000 − ₹100 in coins', 2900.0, (float) $a['amount']);
    $assert->equals('hold: 1,000 coins locked while the window is open', [0, 1000], [$bal($ritika), Wallet::held($ritika)]);
    $a2 = Checkout::start($form + ['pay_method' => 'upi', 'use_coins' => '1']);
    $assert->that('a new window releases the old hold first', (float) $a2['amount'] === 2900.0 && Wallet::held($ritika) === 1000);
    $r = PayWindow::submit($a2['public_token'], ['payer_name' => 'Ritika Sen', 'payer_reference' => '123412341234']);
    $o = $order((int) $r['order_id']);
    $assert->equals('order: total unchanged, ₹100 paid in coins, ₹2,900 waiting', [3000.0, 100.0, 2900.0], [(float) $o['grand_total'], (float) $o['paid_amount'], (float) $o['pending_verification_amount']]);
    $assert->that('order: a "coins" payment row', DB::table('payments')->where('order_id', (int) $o['id'])->where('method', 'coins')->value('amount') == 100);
    $assert->equals('coins spent, hold gone', [0, 0], [$bal($ritika), Wallet::held($ritika)]);
    Checkout::finish($r['public_token']);
    $oid1 = (int) $o['id'];

    // ---------------------------------------------------------------- full cover by coins → no window
    Wallet::credit($ritika, 20000, 'buy', ['kind' => 'paid']);
    $add($tile, 2); // ₹2,000; 50 % cap = ₹1,000 → UPI still needs money
    $a = Checkout::start($form + ['pay_method' => 'upi', 'use_coins' => '1']);
    $assert->equals('cap: coins pay at most half', 1000.0, (float) $a['amount']);
    PayWindow::close($a['public_token']);
    Wallet::releaseStale();
    $assert->equals('closed window → coins free again', 20000, $bal($ritika));
    $r = Checkout::start($form + ['pay_method' => 'cash', 'cash_via' => 'upi', 'use_coins' => '1']); // advance ₹400 ≤ coins
    $o = DB::selectOne('SELECT * FROM orders WHERE order_number = ?', [$r['order_number'] ?? '']);
    $assert->that('cash advance fully in coins: order made at once', isset($r['redirect']) && $o !== null && (float) $o['paid_amount'] === 400.0 && (float) $o['due_amount'] === 1600.0);
    $assert->that('… bag converted', Cart::current() === null);
    $assert->equals('… 4,000 coins spent', 16000, $bal($ritika));
    $oid2 = (int) $o['id'];

    // ---------------------------------------------------------------- declined order → coins back
    OrderService::transition($oid2, 'rejected', ['customer_note' => 'Out of stock, sorry']);
    $assert->equals('declined: coins back in the wallet', 20000, $bal($ritika));
    $assert->that('declined: a "coins" refund on the order, nothing more due back', DB::table('payment_refunds')->where('order_id', $oid2)->where('method', 'coins')->count() === 1
        && (float) $order($oid2)['refund_due'] === 0.0);
    $assert->that('declined: paid coins come back as paid (never expire)', (int) DB::selectOne("SELECT SUM(remaining) AS s FROM coin_lots WHERE customer_id = ? AND kind = 'paid' AND source = 'refund'", [$ritika])['s'] === 4000);
    $assert->that('staff can’t record a coins payment by hand', isset($errs(fn() => Ledger::record($oid1, ['method' => 'coins', 'amount' => '10']))['method']));

    // ---------------------------------------------------------------- delivered → cashback, milestone, streak
    $att = DB::selectOne("SELECT id FROM payment_attempts WHERE order_id = ? AND status = 'submitted'", [$oid1]);
    Ledger::verify((int) $att['id'], ['amount' => '2900', 'payment_account_id' => (int) DB::table('payment_accounts')->value('id')]);
    $deliver($oid1);
    $assert->that('delivered: 2 % back on the ₹2,900 paid in money (580 coins), waiting for the return window',
        (int) DB::table('coin_ledger')->where('ref', 'cashback:' . $oid1)->value('coins') === 580 && Wallet::balance($ritika)['pending'] >= 580);
    $assert->that('delivered: no milestone below ₹10,000', (int) DB::selectOne("SELECT COUNT(*) AS n FROM coin_ledger WHERE ref LIKE 'milestone:%'")['n'] === 0);
    Rewards::delivered($oid1);
    $assert->equals('rewards run twice pay once', 1, (int) DB::table('coin_ledger')->where('ref', 'cashback:' . $oid1)->count());
    // a big order crosses Bronze (₹10,000)
    $big = OrderService::create(['customer_id' => $ritika, 'delivery' => 'pickup', 'items' => [['product_id' => $tile, 'quantity' => 9, 'unit_price' => '1000']]]);
    Ledger::record($big, ['method' => 'cash', 'amount' => '9000']);
    $deliver($big);
    $assert->that('milestone: Bronze paid once lifetime spend passes ₹10,000', DB::table('coin_ledger')->where('ref', 'milestone:1:' . $ritika)->value('coins') == 500);
    $assert->equals('streak: two months? not yet (one month so far)', 1, Rewards::streak($ritika));
    foreach ([2, 1] as $back) {
        $old = OrderService::create(['customer_id' => $ritika, 'delivery' => 'pickup', 'items' => [['product_id' => $tile, 'quantity' => 1, 'unit_price' => '1000']]]);
        DB::update("UPDATE orders SET order_status = 'delivered', delivered_at = ? WHERE id = ?", [date('Y-m-15 12:00:00', strtotime(date('Y-m-01') . " -$back month")), $old]);
    }
    $assert->equals('streak: three months in a row', 3, Rewards::streak($ritika));
    DB::table('coin_ledger')->where('ref', 'cashback:' . $big)->delete(); // let the event run again for the streak
    Rewards::delivered($big);
    $assert->that('streak: +300 at 3 months', DB::table('coin_ledger')->where('ref', 'streak:' . $ritika . ':' . date('Y-m'))->value('coins') == 300);
    $p = Rewards::progress($ritika);
    $assert->that('progress: next tier is Silver', $p['next']['name'] === 'Silver' && $p['progress'] > 0 && $p['progress'] < 100);

    // ---------------------------------------------------------------- return inside the window takes rewards back
    $pending = Wallet::balance($ritika)['pending'];
    $taken = Wallet::voidOrderRewards($big, 'Return test');
    $assert->that('return: the order’s waiting rewards are taken back', $taken > 0 && Wallet::balance($ritika)['pending'] === $pending - $taken);

    // ---------------------------------------------------------------- referral link → account → first order
    $code = Referrals::code($ritika);
    $assert->that('referral: one stable code per customer', preg_match('/^MS[A-Z2-9]{6}$/', $code) === 1 && Referrals::code($ritika) === $code);
    session()->forget(CustomerAuth::SESSION);
    Context::setCustomer(null);
    $res = $router->dispatch(new Request('GET', '/r/' . strtolower($code), [], [], [], ['REMOTE_ADDR' => '10.0.0.9'], [], null));
    $assert->that('referral: link remembers the code, sends to sign-up', $res->getStatus() === 302 && ($_COOKIE[Referrals::COOKIE] ?? '') === $code
        && (int) DB::table('coin_referral_codes')->where('code', $code)->value('clicks') === 1);
    $friend = $signIn('Arjun Das', '9830099999');
    $_COOKIE = [];
    $assert->that('referral: the new account is linked', DB::table('coin_referrals')->where('referred_id', $friend)->where('referrer_id', $ritika)->exists());
    $assert->that('referral: self-referral and second referral ignored', !Referrals::attach($ritika, $code) && !Referrals::attach($friend, $code));
    $assert->that('referral list: signed up, no order yet', Referrals::list($ritika)[0]['state'] === 'waiting' && Referrals::label(Referrals::list($ritika)[0]) === 'Signed up · no order yet');
    $fo = OrderService::create(['customer_id' => $friend, 'delivery' => 'pickup', 'items' => [['product_id' => $tile, 'quantity' => 2, 'unit_price' => '1000']]]);
    $assert->that('referral list: order on the way', Referrals::list($ritika)[0]['state'] === 'ordered');
    Ledger::record($fo, ['method' => 'cash', 'amount' => '2000']);
    $deliver($fo);
    $fl = Referrals::list($ritika)[0];
    $assert->that('referral list: reward received, usable after the return window', $fl['state'] === 'hold' && $fl['coins'] === 500 && $fl['until'] !== null
        && str_starts_with(Referrals::label($fl), 'Reward received · usable from '));
    $assert->that('referral: both paid on the first delivered order', DB::table('coin_ledger')->where('ref', 'referral:1:referrer')->value('coins') == 500
        && DB::table('coin_ledger')->where('ref', 'referral:1:referred')->value('coins') == 250 && Referrals::list($ritika)[0]['name'] === 'Arjun D.');

    // ---------------------------------------------------------------- buy coins
    $assert->equals('quote: ₹1,000 pack = 10,000 coins + 10 % bonus', [10000, 1000, 0.0], array_values(array_intersect_key(Purchases::quote(1000), ['coins' => 1, 'bonus' => 1, 'gst' => 1])));
    $assert->that('buy: outside the limits refused', str_contains($refused(fn() => Purchases::start($friend, '5')), 'Choose an amount'));
    $buy = Purchases::start($friend, '1000');
    $assert->that('buy: window for ₹1,000, context coins', (float) $buy['amount'] === 1000.0 && $buy['context'] === 'coins' && $buy['order_id'] === null);
    PayWindow::submit($buy['public_token'], ['payer_name' => 'Arjun Das', 'payer_reference' => '999988887777']);
    $before = $bal($friend);
    Ledger::verify((int) $buy['id'], ['amount' => '1000', 'payment_account_id' => (int) DB::table('payment_accounts')->value('id')]);
    $assert->equals('buy verified: 10,000 paid coins + 1,000 bonus', $before + 11000, $bal($friend));
    $assert->that('buy verified: coin order paid, bought coins never expire', DB::table('coin_orders')->where('payment_attempt_id', (int) $buy['id'])->value('status') === 'paid'
        && DB::selectOne("SELECT expires_at FROM coin_lots WHERE customer_id = ? AND source = 'buy'", [$friend])['expires_at'] === null);
    $buy2 = Purchases::start($friend, '500');
    PayWindow::submit($buy2['public_token'], ['payer_name' => 'Arjun Das', 'payer_reference' => '111100002222']);
    Ledger::reject((int) $buy2['id'], 'Not in the bank');
    $assert->that('buy rejected: no coins, marked rejected', DB::table('coin_orders')->where('payment_attempt_id', (int) $buy2['id'])->value('status') === 'rejected');

    // ---------------------------------------------------------------- coin shop → vouchers at checkout
    $e = $errs(fn() => Shop::save(null, ['title' => '', 'kind' => 'x', 'coins' => '0']));
    $assert->that('reward: name, kind, coins needed', isset($e['title'], $e['kind'], $e['coins']));
    $rd = Shop::save(null, ['title' => '₹200 off', 'kind' => 'discount', 'coins' => '1500', 'discount_value' => '200', 'min_order' => '1000', 'is_active' => '1', 'stock' => '2', 'per_customer' => '2']);
    $rg = Shop::save(null, ['title' => 'Free soap dish', 'kind' => 'gift', 'coins' => '3000', 'product' => 'soap-dish', 'is_active' => '1']);
    $assert->equals('shop: two live rewards', 2, count(Shop::rewards()));
    $before = $bal($friend);
    $v1 = Shop::redeem($friend, $rd);
    $v2 = Shop::redeem($friend, $rg);
    $assert->equals('redeem: coins spent, vouchers in the wallet', [$before - 4500, 2], [$bal($friend), count(Shop::vouchers($friend, true))]);
    $assert->that('redeem: per-customer limit', str_contains($refused(fn() => Shop::redeem($friend, $rg)), 'already'));
    $add($tile, 2);
    Shop::toggle($friend, $v1['voucher_id'], true);
    Shop::toggle($friend, $v2['voucher_id'], true);
    $sum = Checkout::summary();
    $assert->equals('voucher: ₹200 off the bag, gift listed', [200.0, 1800.0, 'Free soap dish'], [$sum['totals']['voucher_discount'], (float) $sum['totals']['total'], $sum['totals']['gifts'][0]['title']]);
    $a = Checkout::start($form + ['pay_method' => 'upi']);
    $r = PayWindow::submit($a['public_token'], ['payer_name' => 'Arjun Das', 'payer_reference' => '555566667777']);
    $o = $order((int) $r['order_id']);
    $assert->equals('order: discount on the order, gift line at ₹0', [200.0, 1800.0, 2], [(float) $o['discount_amount'], (float) $o['grand_total'], (int) DB::table('order_items')->where('order_id', (int) $o['id'])->count()]);
    $assert->that('order: vouchers used', (int) DB::table('coin_vouchers')->where('customer_id', $friend)->where('status', 'used')->count() === 2);
    Checkout::finish($r['public_token']);
    $v3 = Shop::redeem($friend, $rd); // stock 2 → second one
    DB::update('UPDATE coin_vouchers SET expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 5), $v3['voucher_id']]);
    $before = $bal($friend);
    Shop::vouchers($friend);
    $assert->equals('unused voucher runs out → coins back', $before + 1500, $bal($friend));
    $assert->that('stock: reward gone when sold out', count(Shop::rewards()) === 1);

    // ---------------------------------------------------------------- pages
    $get = static fn(string $u) => $router->dispatch(new Request('GET', $u, [], [], [], ['REMOTE_ADDR' => '10.0.0.2'], [], null));
    $html = $get('/wallet')->getContent();
    $assert->that('wallet: balance card, quick actions, milestones, coin shop rail', str_contains($html, 'data-wallet-balance') && str_contains($html, 'Refer &amp; earn')
        && str_contains($html, 'Spend milestones') && str_contains($html, 'Free soap dish') && str_contains($html, 'Coin <span class="accent">shop'));
    $assert->that('tab bar: Wallet tab with the balance badge', str_contains($html, 'href="' . store_url('/wallet') . '" class="tab-i" aria-current="page"') && str_contains($html, 'data-coin-badge'));
    $assert->that('wallet: earned / used breakdown + invite code on the main page', str_contains($html, 'Coins earned') && str_contains($html, 'Coin shop rewards') && str_contains($html, 'Pack bonus') && str_contains($html, 'Your invite code'));
    $acct = $get('/account')->getContent();
    $assert->that('account menu: Wallet (with balance), Rewards, Refer & earn', str_contains($acct, store_url('/wallet/shop') . '"') && str_contains($acct, '>Rewards<') && str_contains($acct, 'Refer &amp; earn'));
    $html = $get('/wallet/refer')->getContent();
    $assert->that('refer: QR, link, WhatsApp share', str_contains($html, 'id="referQr"') && str_contains($html, '/r/' . Referrals::code($friend)) && str_contains($html, 'wa.me/?text=') && str_contains($html, 'qrcode.min.js'));
    $sess = session()->get(CustomerAuth::SESSION);
    $ru = DB::selectOne('SELECT u.id, u.session_version FROM customers c JOIN users u ON u.id = c.user_id WHERE c.id = ?', [$ritika]);
    session()->put(CustomerAuth::SESSION, ['id' => (int) $ru['id'], 'ver' => (int) $ru['session_version']] + (is_array($sess) ? $sess : []));
    $html = $get('/wallet/refer')->getContent();
    session()->put(CustomerAuth::SESSION, $sess);
    $assert->that('refer: friends list shows whose reward came (summary + status)', str_contains($html, 'id="friends"') && str_contains($html, 'Reward came')
        && str_contains($html, 'Arjun D.') && str_contains($html, 'Reward received · usable from'));
    $html = $get('/wallet/buy')->getContent();
    $assert->that('buy: packs + payment window with the amount form', str_contains($html, 'name="pack"') && str_contains($html, 'data-form="#buyForm"') && str_contains($html, '+10% bonus'));
    $assert->that('history + shop render', str_contains($get('/wallet/history')->getContent(), 'Coin purchases') && str_contains($get('/wallet/shop')->getContent(), 'My vouchers'));
    $add($tile, 2);
    $html = $get('/checkout')->getContent();
    $assert->that('checkout: coin box with the amount per method', str_contains($html, 'id="useCoins"') && str_contains($html, 'id="co-coins"') && str_contains($html, 'Paid with coins'));
    session()->forget(CustomerAuth::SESSION);
    Context::setCustomer(null);
    $html = $get('/wallet')->getContent();
    $assert->that('wallet signed out: explains coins, sign-up button', str_contains($html, 'Create account to start earning') && !str_contains($html, 'data-wallet-balance'));
    $assert->that('wallet off: tab bar shows Saved again', (function () use ($get, $saveAll): bool {
        $saveAll(['enabled' => '', 'welcome_coins' => '0', 'earn_percent' => '2']);
        $h = $get('/')->getContent();
        $saveAll(['enabled' => '1', 'welcome_coins' => '0', 'earn_percent' => '2']);

        return str_contains($h, '/saved" class="tab-i"') && !str_contains($h, '/wallet" class="tab-i"');
    })());

    // ---------------------------------------------------------------- admin pages
    \App\Services\AdminAccess\Roles::sync();
    $admin = (int) DB::table('admin_users')->insertGetId(['name' => 'Owner', 'email' => 'owner@coins.test', 'password' => \App\Services\AdminAccess\Passwords::hash('TempPass22'), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('admin_user_roles')->insert(['admin_user_id' => $admin, 'role_id' => (int) DB::table('roles')->where('slug', 'owner')->value('id')]);
    \App\Services\AdminAccess\Guard::forget();
    \App\Services\AdminAccess\Guard::attempt('owner@coins.test', 'TempPass22');
    $c = new \App\Controllers\Admin\CoinController();
    $html = (string) $c->index()->getContent();
    $assert->that('admin: report, settings, milestones', str_contains($html, 'Usable in wallets') && str_contains($html, 'name="value_per_100"') && str_contains($html, 'Lifetime spend tiers'));
    $html = (string) $c->rewards(new Request('GET', '/admin/coins/rewards', ['edit' => 'new'], [], [], [], [], null))->getContent();
    $assert->that('admin: coin shop list + form', str_contains($html, '₹200 off') && str_contains($html, 'name="discount_value"'));
    $html = (string) $c->wallet((string) $friend)->getContent();
    $assert->that('admin: one wallet with ledger and adjust form', str_contains($html, 'Add or take away coins') && str_contains($html, 'Pack bonus') && str_contains($html, 'Vouchers'));
    $assert->that('admin: coin purchases + top wallets on the Coins page', str_contains($html = (string) $c->index()->getContent(), 'Coin purchases') && str_contains($html, 'Customers holding the most coins') && str_contains($html, 'Arjun Das'));
    $html = (string) (new \App\Controllers\Admin\CustomerController())->show(new Request('GET', '/admin/customers', [], [], [], [], [], null), (string) $friend)->getContent();
    $assert->that('admin: customer profile shows the coins card', str_contains($html, 'id="coins"') && str_contains($html, 'Bought ') && str_contains($html, 'Full history'));
    $assert->that('admin: wallets list', str_contains((string) $c->wallets(new Request('GET', '/admin/coins/wallets', [], [], [], [], [], null))->getContent(), 'Arjun Das'));
    // ---------------------------------------------------------------- welcome bonus: new and existing accounts
    $saveAll(['welcome_coins' => '100', 'earn_percent' => '2']);
    $oldCid = $ritika;
    $before = $bal($oldCid);
    $assert->equals('welcome: existing accounts get 100 once, a second run pays nobody', [true, 0],
        [Rewards::welcomeExisting() >= 1 && $bal($oldCid) === $before + 100, Rewards::welcomeExisting()]);
    $walkIn = (int) DB::table('customers')->insertGetId(['name' => 'Shop Walk-in', 'phone' => '9830077777', 'source' => 'offline', 'created_at' => $now, 'updated_at' => $now]);
    Rewards::welcomeExisting();
    $assert->equals('welcome: a customer without an online account gets nothing', 0, $bal($walkIn));
    $assert->equals('welcome: that customer signs up and gets 100, once', [100, 0], [$bal($signIn('Shop Walk-in', '9830077777')), Rewards::welcome($walkIn)]);
    $fresh = $signIn('Mitali Roy', '9830088888');
    $assert->equals('welcome: a new sign-up gets 100 coins, usable now', [100, 'welcome'], [$bal($fresh), DB::table('coin_ledger')->where('customer_id', $fresh)->value('source')]);
};
