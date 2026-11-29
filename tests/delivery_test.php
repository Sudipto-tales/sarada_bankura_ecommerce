<?php

use App\Middleware\AdminAuth;
use App\Services\AdminAccess\Guard;
use App\Services\AdminAccess\Roles;
use App\Services\Delivery\DeliveryAccess;
use App\Services\Delivery\DeliveryNotFound;
use App\Services\Delivery\DeliveryService as Delivery;
use App\Services\Order\OrderException;
use App\Services\Order\OrderService as Orders;
use Vayu\Application;
use Vayu\Database\DB;
use Vayu\Exceptions\HttpException;
use Vayu\Http\Request;
use Vayu\Http\Response;

/** Delivery boys (docs/delivery.md) PR 1: tables, Delivery role, delivery-only lock, assign at dispatch, reassign, own-orders scope. */
return function (Assert $assert): void {
    $app = new Application(dirname(__DIR__));
    $app->config()->set('database.default', 'sqlite');
    $app->config()->set('database.connections.sqlite.database', ':memory:');
    $app->config()->set('cache.default', 'array');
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
    $now = date('Y-m-d H:i:s');
    $cols = static fn(string $t): array => array_column(DB::select("PRAGMA table_info($t)"), 'name');
    $assert->that('migration: order_deliveries has lead, date, attempts', !array_diff(['assigned_to', 'assigned_at', 'planned_date', 'attempts'], $cols('order_deliveries')));
    $assert->that('migration: helpers / attempts / photos tables', $cols('delivery_helpers') && $cols('delivery_attempts') && $cols('delivery_photos'));
    $assert->that('migration: payments.collected_by', in_array('collected_by', $cols('payments'), true));

    // ---- role ----
    Roles::sync();
    $role = static fn(string $slug): int => (int) DB::selectOne('SELECT id FROM roles WHERE slug = ?', [$slug])['id'];
    $assert->that('role: Delivery seeded with its 3 permissions', $role('delivery') > 0
        && array_column(DB::select('SELECT permission FROM role_permissions WHERE role_id = ? ORDER BY permission', [$role('delivery')]), 'permission') === ['delivery.collect', 'delivery.view', 'orders.deliver']);

    $mkUser = static function (string $name, string $phone, array $roles) use ($role, $now): int {
        $id = (int) DB::table('admin_users')->insertGetId(['name' => $name, 'phone' => $phone, 'password' => password_hash('pass-' . $phone, PASSWORD_DEFAULT),
            'status' => 'active', 'must_change_password' => 0, 'created_at' => $now, 'updated_at' => $now]);
        foreach ($roles as $r) {
            DB::table('admin_user_roles')->insert(['admin_user_id' => $id, 'role_id' => $role($r)]);
        }

        return $id;
    };
    $owner = $mkUser('Owner', '9830000001', ['owner']);
    $raju = $mkUser('Raju', '9830000002', ['delivery']);
    $bapi = $mkUser('Bapi', '9830000003', ['delivery']);
    $manager = $mkUser('Mita', '9830000004', ['order-manager']);
    $off = $mkUser('Gone', '9830000005', ['delivery']);
    DB::update("UPDATE admin_users SET status = 'disabled' WHERE id = ?", [$off]);
    Roles::flush();

    $assert->that('lock: delivery role is delivery-only', DeliveryAccess::isDeliveryOnly($raju));
    $assert->that('lock: Owner and Order manager are not', !DeliveryAccess::isDeliveryOnly($owner) && !DeliveryAccess::isDeliveryOnly($manager));
    $both = $mkUser('Both', '9830000006', ['delivery', 'stock-keeper']);
    Roles::flush();
    $assert->that('lock: delivery + another role is not locked', !DeliveryAccess::isDeliveryOnly($both));
    $assert->equals('staff: dropdown = active delivery staff', ['Bapi', 'Both', 'Raju'], array_column(Delivery::deliveryStaff(), 'name'));

    // ---- lock through AdminAuth, every admin GET route ----
    $fresh = static function (): void {
        session()->forget('admin');
        unset($_COOKIE[Guard::COOKIE]);
        Guard::forget();
        Roles::flush();
    };
    $_SERVER['REMOTE_ADDR'] = '10.0.9.1';
    $_SERVER['HTTP_USER_AGENT'] = 'TestBrowser/1.0';
    $req = static fn(string $method, string $path, array $headers = []): Request => new Request($method, $path, [], [], $headers, ['REMOTE_ADDR' => '10.0.9.1'], [], null);
    $ok = static fn(Request $r): Response => Response::make('ok');
    $mw = new AdminAuth();
    $status = static function (Request $r) use ($mw, $ok): int {
        try {
            return $mw->handle($r, $ok)->getStatus();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    };
    $fresh();
    Guard::attempt('9830000002', 'pass-9830000002');
    $leaks = [];
    $checked = 0;
    foreach ($router->all() as $route) {
        $p = $route->path;
        if (!in_array(AdminAuth::class, $route->middleware, true) || !in_array('GET', $route->methods, true) || $p === '/admin' || $p === '/admin/') {
            continue;
        }
        $path = preg_replace('/\{[^}]+\}/', '1', $p);
        $code = $status($req('GET', $path));
        $checked++;
        if (DeliveryAccess::allows($path) ? $code !== 200 : $code !== 403) {
            $leaks[] = "$path → $code";
        }
    }
    $assert->that('lock: checked every admin GET page (' . $checked . ')', $checked > 50);
    $assert->equals('lock: every admin page 403 except delivery / account', [], $leaks);
    $res = $mw->handle($req('GET', '/admin'), $ok);
    $assert->equals('lock: /admin → delivery screen', '/admin/delivery', $res->getHeaders()['Location'] ?? null);
    $assert->equals('lock: JSON caller gets 403 JSON', 403, $status($req('GET', '/admin/notifications/feed', ['Accept' => 'application/json'])));
    $assert->equals('lock: POSTs are locked too', 403, $status($req('POST', '/admin/orders/1/status')));
    $assert->equals('lock: logout reachable', 200, $status($req('POST', '/admin/logout')));
    $fresh();
    Guard::attempt('9830000001', 'pass-9830000001');
    $assert->equals('lock: Owner unaffected', 200, $status($req('GET', '/admin/orders')));
    $fresh();

    // ---- an order to dispatch ----
    DB::table('units')->insert(['name' => 'Box', 'symbol' => 'box']);
    DB::table('product_types')->insert(['name' => 'Tile', 'slug' => 'tile']);
    $pid = (int) DB::table('products')->insertGetId(['name' => 'Ivory Cream', 'sku' => 'IVC', 'slug' => 'ivory', 'status' => 'active', 'product_type_id' => 1, 'created_at' => $now]);
    DB::table('product_pricing')->insert(['product_id' => $pid, 'price' => 500, 'unit' => 'box']);
    $mkOrder = static function (string $phone) use ($pid): int {
        $id = Orders::create([
            'new_customer' => ['name' => 'Cust ' . $phone, 'phone' => $phone], 'channel_detail' => 'phone',
            'new_shipping' => ['address_line1' => 'Station Road', 'city' => 'Bankura', 'state' => 'West Bengal', 'pincode' => '722101'], 'billing_same' => '1',
            'items' => [['product_id' => $pid, 'quantity' => '4']],
        ]);
        foreach (['accepted', 'processing', 'packed'] as $s) {
            Orders::transition($id, $s);
        }

        return $id;
    };
    $err = static function (callable $fn): string {
        try { $fn(); return ''; } catch (OrderException $e) { return $e->getMessage(); }
    };
    $today = Delivery::today();
    $tomorrow = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');

    $o1 = $mkOrder('9830011111');
    $assert->that('dispatch: own delivery needs a real delivery boy', str_contains($err(fn() => Orders::transition($o1, 'dispatched', ['delivery_mode' => 'own', 'delivery_lead' => $manager])), 'Choose the delivery boy'));
    $assert->that('dispatch: disabled staff refused', $err(fn() => Orders::transition($o1, 'dispatched', ['delivery_mode' => 'own', 'delivery_lead' => $off])) !== '');
    $assert->that('dispatch: past date refused', str_contains($err(fn() => Orders::transition($o1, 'dispatched', ['delivery_mode' => 'own', 'delivery_lead' => $raju, 'planned_date' => '2020-01-01'])), 'past'));
    $assert->equals('dispatch: refused plan leaves the order packed', 'packed', DB::table('orders')->where('id', $o1)->value('order_status'));
    Orders::transition($o1, 'dispatched', ['delivery_mode' => 'own', 'delivery_lead' => $raju, 'delivery_helpers' => [$bapi, $raju, $off, '']]);
    $d = DB::selectOne('SELECT * FROM order_deliveries WHERE order_id = ?', [$o1]);
    $assert->that('dispatch: lead + today saved', (int) $d['assigned_to'] === $raju && $d['planned_date'] === $today && $d['assigned_at'] !== null);
    $assert->equals('dispatch: helpers = Bapi only (lead / disabled / blank dropped)', ['Bapi'], array_column(Delivery::helpers($o1), 'name'));
    $assert->that('dispatch: history notes the delivery boy', str_contains((string) DB::table('order_status_history')->where('order_id', $o1)->where('new_status', 'dispatched')->value('note'), 'Our delivery: Raju (helpers: Bapi)'));

    $o2 = $mkOrder('9830022222');
    Orders::transition($o2, 'dispatched', ['courier_name' => 'VRL', 'tracking_number' => 'LR9']);
    $assert->that('dispatch: courier path unchanged', DB::selectOne('SELECT assigned_to FROM order_deliveries WHERE order_id = ?', [$o2])['assigned_to'] === null);

    // ---- scope ----
    $assert->that('scope: lead sees it', Delivery::findFor($o1, $raju, true)['is_lead'] === true);
    $assert->that('scope: helper sees it read-only', Delivery::findFor($o1, $bapi)['is_lead'] === false);
    $nf = static function (callable $fn): bool {
        try { $fn(); return false; } catch (DeliveryNotFound $e) { return true; }
    };
    $assert->that('scope: helper can’t act', $nf(fn() => Delivery::findFor($o1, $bapi, true)));
    $assert->that('scope: someone else’s order is not found', $nf(fn() => Delivery::findFor($o2, $raju)) && $nf(fn() => Delivery::findFor($o1, $both)));

    // ---- reassign ----
    Delivery::reassign($o1, ['delivery_lead' => $bapi, 'delivery_helpers' => [], 'planned_date' => $tomorrow], $owner);
    $d = DB::selectOne('SELECT * FROM order_deliveries WHERE order_id = ?', [$o1]);
    $assert->that('reassign: new lead + date, helpers cleared', (int) $d['assigned_to'] === $bapi && $d['planned_date'] === $tomorrow && Delivery::helpers($o1) === []);
    $assert->that('reassign: Raju lost it', $nf(fn() => Delivery::findFor($o1, $raju)));
    $assert->that('reassign: courier order can be handed to our boy', $err(fn() => Delivery::reassign($o2, ['delivery_lead' => $raju])) === '' && (int) DB::selectOne('SELECT assigned_to FROM order_deliveries WHERE order_id = ?', [$o2])['assigned_to'] === $raju);
    $o3 = $mkOrder('9830033333');
    $assert->that('reassign: refused unless dispatched', str_contains($err(fn() => Delivery::reassign($o3, ['delivery_lead' => $raju])), 'dispatched'));

    // ---- order page (office) ----
    $fresh();
    Guard::attempt('9830000001', 'pass-9830000001');
    $html = $router->dispatch($req('GET', '/admin/orders/' . $o1))->getContent();
    $assert->that('page: delivery card shows lead + reassign form', str_contains($html, 'Delivery boy') && str_contains($html, 'Bapi') && str_contains($html, 'Reassign / change date'));
    $html = $router->dispatch($req('GET', '/admin/orders/' . $o3))->getContent();
    $assert->that('page: dispatch dialog offers our delivery boys', str_contains($html, 'Our delivery boy') && str_contains($html, 'name="delivery_lead"') && str_contains($html, '>Raju</option>'));
    $fresh();

    // ================= PR 2: the delivery boy's screen =================
    $dispatch = static function (int $id, array $meta) use ($router): string {
        return (string) Orders::transition($id, 'dispatched', $meta)['otp'];
    };
    $o4 = $mkOrder('9830044444');
    $otp4 = $dispatch($o4, ['delivery_mode' => 'own', 'delivery_lead' => $raju, 'delivery_helpers' => [$bapi]]);
    $o5 = $mkOrder('9830055555');
    $dispatch($o5, ['delivery_mode' => 'own', 'delivery_lead' => $raju, 'planned_date' => $tomorrow]);
    $mine = Delivery::myOrders($raju);
    $ids = array_column($mine, 'id');
    $assert->that('screen: today’s orders listed, tomorrow’s hidden', in_array($o4, $ids, true) && in_array($o2, $ids, true) && !in_array($o5, $ids, true) && !in_array($o1, $ids, true));
    $row = array_column($mine, null, 'id')[$o4];
    $assert->that('screen: card has address, phone, items, due — no prices', $row['address'] && $row['phone'] !== '' && $row['items'][0]['name'] === 'Ivory Cream'
        && $row['due'] > 0 && !array_key_exists('unit_price', $row['items'][0]) && !array_key_exists('line_total', $row['items'][0]));
    $assert->that('screen: helper sees it read-only', array_column(Delivery::myOrders($bapi), 'is_lead', 'id')[$o4] === false);
    $assert->that('screen: earlier undelivered day still shows', (function () use ($o4, $raju): bool {
        DB::update('UPDATE order_deliveries SET planned_date = ? WHERE order_id = ?', ['2020-01-01', $o4]);
        $r = array_column(Delivery::myOrders($raju), null, 'id')[$o4] ?? null;
        DB::update('UPDATE order_deliveries SET planned_date = ? WHERE order_id = ?', [Delivery::today(), $o4]);
        return $r !== null && $r['late'] === true;
    })());
    $load = Delivery::loadList($mine);
    $assert->that('load: same product added up across orders (4 + 4 boxes)', count($load) === 1 && $load[0]['qty'] === 8.0 && count($load[0]['parts']) === 2);
    $assert->that('load: helper orders not on his van', Delivery::loadList(Delivery::myOrders($bapi)) === []);
    $assert->equals('qty: plural units', '8 boxes', Delivery::qty(8, 'box'));

    $assert->that('deliver: helper can’t mark', $nf(fn() => Delivery::markDelivered($o4, $bapi, $otp4)));
    $wrong = $otp4 === '000000' ? '111111' : '000000';
    $assert->that('deliver: wrong code refused with tries left', str_contains($err(fn() => Delivery::markDelivered($o4, $raju, $wrong)), 'tries left'));
    $assert->equals('deliver: wrong code counted', 1, (int) DB::table('order_deliveries')->where('order_id', $o4)->value('otp_attempts'));
    $att = Delivery::markDelivered($o4, $raju, $otp4, 'Unloaded at the back gate');
    $assert->that('deliver: right code → delivered + attempt row', DB::table('orders')->where('id', $o4)->value('order_status') === 'delivered'
        && DB::selectOne('SELECT outcome, admin_user_id FROM delivery_attempts WHERE id = ?', [$att]) == ['outcome' => 'delivered', 'admin_user_id' => $raju]);
    $assert->that('deliver: history says who', str_contains((string) DB::table('order_status_history')->where('order_id', $o4)->where('new_status', 'delivered')->value('note'), 'Delivered by Raju'));
    $assert->that('deliver: order leaves his list', !in_array($o4, array_column(Delivery::myOrders($raju), 'id'), true));

    $assert->that('fail: reason required', str_contains($err(fn() => Delivery::markFailed($o2, $raju, 'bored')), 'Choose'));
    Delivery::markFailed($o2, $raju, 'not_home', 'Back after 6 pm');
    $r2 = array_column(Delivery::myOrders($raju), null, 'id')[$o2] ?? [];
    $assert->that('fail: stays dispatched, try counted, reason on the card', DB::table('orders')->where('id', $o2)->value('order_status') === 'dispatched'
        && ($r2['attempts'] ?? 0) === 1 && str_contains((string) ($r2['last_fail'] ?? ''), 'not at home'));
    $assert->that('fail: office notified', (int) DB::table('notifications')->where('type', 'delivery.failed')->count() === 1);
    $done = Delivery::doneOn($raju);
    $assert->that('done: today’s delivered + failed, no phone / address', count($done) === 2 && !isset($done[0]['phone']) && !isset($done[0]['address']));

    // ---- through the router, as Raju ----
    $fresh();
    Guard::attempt('9830000002', 'pass-9830000002');
    $get = static fn(string $q = '') => $router->dispatch(new Request('GET', '/admin/delivery', $q === '' ? [] : (parse_str($q, $qq) ?: $qq), [], [], ['REMOTE_ADDR' => '10.0.9.1'], [], null));
    $html = $get()->getContent();
    $num2 = (string) DB::table('orders')->where('id', $o2)->value('order_number');
    $assert->that('http: screen renders his orders', str_contains($html, 'Hi, Raju') && str_contains($html, e($num2)) && str_contains($html, 'Can’t deliver'));
    $assert->that('http: load list tab', str_contains($get('tab=load')->getContent(), 'Load for today'));
    $assert->that('http: delivered tab', str_contains($get('tab=done')->getContent(), 'Delivered with customer code'));
    $assert->that('http: deliver sheet opens server-side', str_contains($get('deliver=' . $o2)->getContent(), 'Mark delivered'));
    $assert->that('http: no sheet for someone else’s order', !str_contains($get('deliver=' . $o1)->getContent(), 'Mark delivered'));
    $post = static function (string $path, array $body) use ($router): int {
        try {
            return $router->dispatch(new Request('POST', $path, [], $body, [], ['REMOTE_ADDR' => '10.0.9.1'], [], null))->getStatus();
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    };
    $assert->equals('http: marking an order not on his list → 404', 404, $post('/admin/delivery/' . $o1 . '/failed', ['reason' => 'not_home']));
    $assert->equals('http: can’t-deliver posts and redirects', 302, $post('/admin/delivery/' . $o2 . '/failed', ['reason' => 'no_answer']));
    Delivery::reassign($o2, ['delivery_lead' => $raju, 'delivery_helpers' => [$bapi]]);
    $fresh();
    Guard::attempt('9830000003', 'pass-9830000003');
    $assert->that('http: helper sees the card without buttons', str_contains($h = $get()->getContent(), 'You’re helping on this one') && !str_contains($h, '/delivery/' . $o2 . '/delivered'));
    $assert->equals('http: helper posting delivered → 404', 404, $post('/admin/delivery/' . $o2 . '/delivered', ['otp' => '123456']));
    $fresh();
    Guard::attempt('9830000001', 'pass-9830000001');
    $html = $router->dispatch(new Request('GET', '/admin/orders/' . $o2, [], [], [], ['REMOTE_ADDR' => '10.0.9.1'], [], null))->getContent();
    $assert->that('office: order page lists the failed tries', str_contains($html, 'Couldn’t deliver') && str_contains($html, 'Customer not at home') && str_contains($html, 'Back after 6 pm'));
    $fresh();
};
