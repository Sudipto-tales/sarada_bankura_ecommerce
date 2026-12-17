<?php

use App\Services\Order\OrderException;
use App\Services\Order\OrderService;
use App\Services\Payment\Ledger;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentMethods as PM;
use App\Services\Payment\PayWindow;
use App\Services\Store\Cart;
use App\Services\Store\Checkout;
use App\Services\Store\View;
use Vayu\Application;
use Vayu\Database\DB;
use Vayu\Http\Request;
use Vayu\Validation\ValidationException;

/** "How you pay": shop switches, product options, cash limit, EMI requests (docs/payments.md). */
return function (Assert $assert): void {
    $app = new Application(dirname(__DIR__));
    $app->config()->set('database.default', 'sqlite');
    $app->config()->set('database.connections.sqlite.database', ':memory:');
    $app->config()->set('cache.default', 'array');
    $app->config()->set('store.cache_ttl', 0);
    $app->config()->set('store.enabled', true);
    $app->config()->set('business.gstin', '');
    $router = $app->router();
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
    $_COOKIE = [];
    Cart::reset();
    session()->start();

    $now = date('Y-m-d H:i:s');
    $product = static function (string $name, float $price) use ($now): int {
        $id = (int) DB::table('products')->insertGetId(['product_type_id' => 1, 'status' => 'active', 'sku' => 'PM-' . strtoupper(substr(md5($name), 0, 6)),
            'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'is_enquiry_only' => 0, 'show_price' => 1,
            'is_featured' => 0, 'is_bestseller' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_pricing')->insert(['product_id' => $id, 'price' => $price, 'compare_at_price' => null, 'currency' => 'INR', 'unit' => 'box']);

        return $id;
    };
    $tile = $product('Plain Tile', 1000);
    $marble = $product('Italian Marble', 1000);
    $errs = static function (callable $fn): array {
        try { $fn(); return []; } catch (ValidationException $e) { return $e->errors(); }
    };
    $refused = static function (callable $fn): string {
        try { $fn(); return ''; } catch (PaymentException | OrderException $e) { return $e->getMessage(); }
    };
    $keys = static fn(): array => array_keys(PM::offered());
    $form = ['name' => 'Ritika Sen', 'phone' => '9830012345', 'email' => '', 'pincode' => '722101', 'state' => 'West Bengal', 'city' => 'Bankura',
        'line1' => '12 Machantala Road', 'billing_same' => '1', 'terms' => '1'];
    $settings = static fn(array $over = []): array => array_replace_recursive([
        'cash' => ['is_active' => '1', 'limit' => '200000'], 'upi' => ['is_active' => '1'], 'netbanking' => ['is_active' => '1'], 'emi' => [],
    ], $over);
    $bag = static function (int $pid, float $qty): array {
        Cart::reset();
        Cart::add($pid, 0, $qty);

        return Cart::lines();
    };

    // ---------------------------------------------------------------- shop switches
    $assert->equals('no receiving account: nothing offered', [], $keys());
    DB::table('payment_accounts')->insert(['type' => 'upi', 'name' => 'UPI', 'upi_id' => 'shop@sbi', 'payee_name' => 'Shop', 'is_active' => 1, 'is_default_upi' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $assert->equals('UPI account: cash + UPI', ['cash', 'upi'], $keys());
    $bank = (int) DB::table('payment_accounts')->insertGetId(['type' => 'bank', 'name' => 'Bank', 'bank_name' => 'SBI', 'account_holder' => 'Shop', 'account_number' => '123456789012', 'ifsc' => 'SBIN0001234', 'is_active' => 1, 'is_default_upi' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $assert->equals('+ bank account: netbanking too, EMI off by default', ['cash', 'upi', 'netbanking'], $keys());
    PM::save($settings(['upi' => ['is_active' => ''], 'netbanking' => ['is_active' => '']]));
    $assert->equals('UPI + netbanking off: cash has no way to take the advance', [], $keys());
    PM::save($settings(['upi' => ['is_active' => '']]));
    $assert->equals('UPI off: cash through netbanking', ['cash', 'netbanking'], $keys());
    $e = $errs(fn() => PM::save($settings(['cash' => ['limit' => 'abc'], 'emi' => ['is_active' => '1', 'phone' => '12']])));
    $assert->that('save: bad limit / EMI without company, months, phone refused', isset($e['cash.limit'], $e['emi.company'], $e['emi.months'], $e['emi.phone']));
    $emi = ['is_active' => '1', 'company' => 'Test Finance', 'phone' => '98300 00001', 'months' => ['3', '6', '99'], 'min' => '5,000', 'sort' => '1'];
    PM::save($settings(['cash' => ['sort' => '2'], 'emi' => $emi]));
    $assert->equals('EMI on with a company; display order followed', 'emi', $keys()[0]);
    $assert->equals('EMI settings cleaned', ['Test Finance', '9830000001', [3, 6], 5000.0], [PM::all()['emi']['settings']['company'], PM::all()['emi']['settings']['phone'], PM::all()['emi']['settings']['months'], (float) PM::all()['emi']['settings']['min']]);
    $assert->that('changes are in the audit log; saving the same again is not', DB::table('audit_logs')->where('entity_type', 'payment_method')->count() > 0
        && PM::save($settings(['cash' => ['sort' => '2'], 'emi' => $emi])) === false);

    // ---------------------------------------------------------------- products + bag
    $assert->equals('product: everything by default', count($keys()), count(PM::forProduct($marble)));
    $assert->that('product: at least one option', isset($errs(fn() => PM::saveProduct($marble, []))['payment_methods']));
    PM::saveProduct($marble, ['upi', 'netbanking', 'emi', 'bitcoin']);
    $assert->equals('product: cash switched off, only that stored', ['cash'], PM::blocked([$marble])[$marble]);
    $b = PM::forBag([...$bag($marble, 1), ...$bag($tile, 9)], 10000);
    $assert->that('bag: one product blocks cash for all, and is named', !isset($b['methods']['cash']) && isset($b['methods']['upi']) && str_contains($b['missing']['cash'], 'Italian Marble') && !str_contains($b['missing']['cash'], 'Plain'));
    $lines = $bag($tile, 1);
    $assert->that('cash limit: below yes, at the limit no', isset(PM::forBag($lines, 199999.99)['methods']['cash']) && !isset(PM::forBag($lines, 200000)['methods']['cash']));
    $assert->that('EMI minimum', !isset(PM::forBag($lines, 4999)['methods']['emi']) && isset(PM::forBag($lines, 5000)['methods']['emi']));

    // ---------------------------------------------------------------- checkout amounts and windows
    $bag($tile, 10); // ₹10,000
    $assert->that('checkout: a method is required', isset($errs(fn() => Checkout::start($form))['pay_method']));
    $cash = Checkout::start($form + ['pay_method' => 'cash', 'cash_via' => 'upi']);
    $assert->equals('cash: 20 % now, by UPI', [2000.0, 'cash', 'upi'], [(float) $cash['amount'], $cash['payment_method'], PayWindow::present($cash)['upi'] ? 'upi' : 'bank']);
    $cashBank = Checkout::start($form + ['pay_method' => 'cash', 'cash_via' => 'netbanking']);
    $assert->equals('cash: 20 % now, by bank', [2000.0, $bank], [(float) $cashBank['amount'], (int) $cashBank['payment_account_id']]);
    $upi = Checkout::start($form + ['pay_method' => 'upi', 'pay_choice' => 'advance']);
    $assert->that('UPI: full amount, 6 minutes', (float) $upi['amount'] === 10000.0 && abs(strtotime($upi['expires_at']) - time() - 360) < 5);
    $net = Checkout::start($form + ['pay_method' => 'netbanking']);
    $p = PayWindow::present($net);
    $assert->that('netbanking: full amount, 30 minutes, bank details only', (float) $net['amount'] === 10000.0 && abs(strtotime($net['expires_at']) - time() - 1800) < 5 && $p['bank_only'] && $p['upi'] === null && $p['bank']['ifsc'] === 'SBIN0001234');
    $assert->that('netbanking: proof required', isset($errs(fn() => PayWindow::submit($net['public_token'], ['payer_name' => 'Ritika']))['payer_reference']));
    PM::save($settings(['netbanking' => ['is_active' => ''], 'emi' => $emi]));
    $assert->that('switched off while the page was open: refused', isset($errs(fn() => Checkout::start($form + ['pay_method' => 'netbanking']))['pay_method']));
    $assert->that('UPI window hides a switched-off bank account', PayWindow::present($upi)['bank'] === null);
    $r = PayWindow::submit($net['public_token'] === '' ? '' : Checkout::start($form + ['pay_method' => 'cash'])['public_token'], ['payer_name' => 'Ritika', 'payer_reference' => '111122223333']);
    $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [(int) $r['order_id']]);
    $assert->equals('order keeps the method; balance due in cash', ['cash', 2000.0], [$o['payment_method'], (float) $o['pending_verification_amount']]);
    Checkout::finish($r['public_token']);

    // ---------------------------------------------------------------- EMI
    $bag($tile, 10);
    $assert->that('EMI: months must be offered', isset($errs(fn() => Checkout::requestEmi($form + ['emi_months' => '9']))['emi_months']));
    $assert->that('EMI: never opens a payment window', $refused(fn() => Checkout::start($form + ['pay_method' => 'emi', 'emi_months' => '6'])) !== '');
    $req = Checkout::requestEmi($form + ['emi_months' => '6']);
    $o = DB::selectOne('SELECT * FROM orders WHERE order_number = ?', [$req['order_number']]);
    $oid = (int) $o['id'];
    $assert->equals('EMI: pending order, nothing paid', ['emi', 6, 'Test Finance', 'pending', 0.0, 10000.0], [$o['payment_method'], (int) $o['emi_months'], $o['emi_provider'], $o['order_status'], (float) $o['paid_amount'], (float) $o['due_amount']]);
    $assert->that('EMI: bag converted, no second order from it', Cart::current() === null && isset($errs(fn() => Checkout::requestEmi($form + ['emi_months' => '6']))['cart']));
    $html = $router->dispatch(new Request('GET', '/order/' . $o['public_token'], [], [], [], ['REMOTE_ADDR' => '10.0.0.2'], [], null))->getContent();
    $assert->that('EMI: order page says requested, no pay button', str_contains($html, 'EMI requested') && !str_contains($html, 'data-pay '));
    $assert->that('EMI: can’t be accepted before the money', str_contains($refused(fn() => OrderService::transition($oid, 'accepted')), 'EMI request'));
    $assert->that('EMI: loan reference needed', isset($errs(fn() => Ledger::record($oid, ['method' => 'emi', 'amount' => '10000', 'payment_account_id' => $bank]))['reference']));
    Ledger::record($oid, ['method' => 'emi', 'amount' => '10000', 'payment_account_id' => $bank, 'reference' => 'LOAN-77']);
    OrderService::transition($oid, 'accepted');
    $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [$oid]);
    $assert->equals('EMI: paid by the finance company, then accepted', ['paid', 'accepted'], [$o['payment_status'], $o['order_status']]);

    // ---------------------------------------------------------------- admin pages
    $http = static fn(string $m, array $body = []): Request => new Request($m, '/admin', [], $body, [], ['REMOTE_ADDR' => '10.0.0.3'], [], null);
    $forbidden = false;
    try { (new \App\Controllers\Admin\PaymentMethodController())->index(); } catch (\Vayu\Exceptions\HttpException $ex) { $forbidden = true; }
    $assert->that('methods page: refused without the permission', $forbidden);
    \App\Services\AdminAccess\Roles::sync();
    $admin = (int) DB::table('admin_users')->insertGetId(['name' => 'Owner', 'email' => 'owner@shop.test', 'password' => \App\Services\AdminAccess\Passwords::hash('TempPass22'), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('admin_user_roles')->insert(['admin_user_id' => $admin, 'role_id' => (int) DB::table('roles')->where('slug', 'owner')->value('id')]);
    \App\Services\AdminAccess\Guard::forget();
    \App\Services\AdminAccess\Guard::attempt('owner@shop.test', 'TempPass22');
    $html = (string) (new \App\Controllers\Admin\PaymentMethodController())->index()->getContent();
    $assert->that('methods page: four methods, limit, company, history', substr_count($html, 'data-method="') === 4 && str_contains($html, 'value="200000"') && str_contains($html, 'Test Finance') && str_contains($html, 'Change history'));
    (new \App\Controllers\Admin\PaymentMethodController())->save($http('POST', ['methods' => $settings(['cash' => ['limit' => '1,50,000'], 'emi' => $emi])]));
    $assert->equals('methods page: cash limit changed', 150000.0, (float) PM::all()['cash']['settings']['limit']);
    $html = (string) (new \App\Controllers\Admin\ProductController())->edit($http('GET'), (string) $marble)->getContent();
    $assert->that('product form: cash unticked, UPI ticked', (bool) preg_match('/value="cash"> Cash/', $html) && (bool) preg_match('/value="upi" checked> UPI/', $html));
    $save = ['payment_methods_shown' => '1', 'payment_methods' => ['cash', 'upi'], 'name' => 'Italian Marble', 'sku' => 'PM-M', 'status' => 'active', 'product_type_id' => '1', 'price' => '1000', 'selling_unit' => 'box', 'show_price' => '1'];
    (new \App\Controllers\Admin\ProductController())->update($http('POST', $save), (string) $marble);
    $assert->equals('product form: saved', ['netbanking', 'emi'], PM::blocked([$marble])[$marble]);
    unset($save['payment_methods_shown'], $save['payment_methods']);
    (new \App\Controllers\Admin\ProductController())->update($http('POST', $save), (string) $marble);
    $assert->equals('product form without the box: options kept', ['netbanking', 'emi'], PM::blocked([$marble])[$marble]);
    $html = (string) (new \App\Controllers\Admin\OrderController())->index(new Request('GET', '/admin/orders', ['method' => 'emi'], [], [], [], [], null))->getContent();
    $assert->that('orders: filtered by method', str_contains($html, e($req['order_number'])) && substr_count($html, 'class="ord-no"') === 1);
    PM::saveProduct($marble, ['upi', 'netbanking', 'emi']);

    // ---------------------------------------------------------------- no common method
    PM::saveProduct($tile, ['cash']);
    Cart::reset();
    Cart::add($tile, 0, 1);
    Cart::add($marble, 0, 1);
    $lines = Cart::lines();
    $assert->that('no common method: checkout refuses', PM::forBag($lines, 2000)['methods'] === [] && str_contains($refused(fn() => Checkout::start($form + ['pay_method' => 'cash'])), 'No single payment option'));
    $html = $router->dispatch(new Request('GET', '/cart', [], [], [], ['REMOTE_ADDR' => '10.0.0.2'], [], null))->getContent();
    $assert->that('no common method: bag explains and blocks checkout', str_contains($html, 'No single payment option covers') && str_contains($html, 'Italian Marble') && !str_contains($html, 'Continue to checkout <'));
};
