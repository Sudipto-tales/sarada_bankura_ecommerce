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
};
