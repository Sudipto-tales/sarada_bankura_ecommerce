<?php

use App\Controllers\Admin\SetController;
use App\Services\Catalog\SetException;
use App\Services\Catalog\SetService as Sets;
use App\Services\Inventory\InventoryService as Inv;
use Vayu\Application;
use Vayu\Database\DB;

/** Scenario sets PR 1: migration 000021, SetService rules, admin list + form render. */
return function (Assert $assert): void {
    $app = new Application(dirname(__DIR__));
    $app->config()->set('database.default', 'sqlite');
    $app->config()->set('database.connections.sqlite.database', ':memory:');
    $app->config()->set('cache.default', 'array');
    $router = $app->router();
    require dirname(__DIR__) . '/routes/web.php';
    $files = glob(dirname(__DIR__) . '/database/migrations/2026_*.php');
    sort($files);
    foreach ($files as $f) {
        ob_start();
        (require $f)->up();
        ob_end_clean();
    }
    $now = date('Y-m-d H:i:s');
    DB::table('units')->insert(['name' => 'Box', 'symbol' => 'box']);
    DB::table('product_types')->insert(['name' => 'Tile', 'slug' => 'tile']);
    $part = static function (int $n, string $label) use ($now): int {
        $id = (int) DB::table('products')->insertGetId(['name' => 'Sea Scenario · Part ' . $n . ' — ' . $label, 'sku' => 'MS-SC-SEA-' . $n,
            'slug' => 'sea-scenario-part-' . $n, 'status' => 'active', 'product_type_id' => 1, 'created_at' => $now]);
        DB::table('product_pricing')->insert(['product_id' => $id, 'price' => 1450, 'unit' => 'box']);
        Inv::startTracking($id, 'box', 10);

        return $id;
    };
    [$p1, $p2, $p3] = [$part(1, 'Sea'), $part(2, 'Fishes'), $part(3, 'Sea shore')];
    $other = $part(4, 'Spare');
    $err = static function (callable $fn): string {
        try { $fn(); return ''; } catch (SetException $e) { return $e->getMessage(); }
    };
    $three = [['product_id' => $p1, 'part_label' => 'Sea', 'position' => 'left'], ['product_id' => $p2, 'part_label' => 'Fishes', 'position' => 'middle'],
        ['product_id' => $p3, 'part_label' => 'Sea shore', 'position' => 'right']];

    $sid = Sets::save(null, ['name' => 'Sea Scenario', 'status' => 'active', 'set_price' => '3999'], $three);
    $set = Sets::find($sid);
    $assert->that('save: set created with slug and price', $set['slug'] === 'sea-scenario' && (float) $set['set_price'] === 3999.0);
    $parts = Sets::parts($sid);
    $assert->that('parts: in order, with labels and positions', array_column($parts, 'product_id') == [$p1, $p2, $p3]
        && $parts[1]['part_label'] === 'Fishes' && $parts[2]['position'] === 'right' && $parts[0]['buyable']);
    $f = Sets::forProduct($p2);
    $assert->that('forProduct: Part 2 of 3', $f['set_id'] == $sid && $f['part_no'] === 2 && $f['part_count'] === 3);
    $assert->that('forProduct: not in a set → null', Sets::forProduct($other) === null);
    $assert->that('partsTotal: live sum', Sets::partsTotal([$p1, $p2, $p3]) === 4350.0);

    $assert->that('rejects a set price above the total', str_contains($err(fn() => Sets::save($sid, ['name' => 'Sea Scenario', 'set_price' => 5000], $three)), 'above the parts'));
    $assert->that('rejects fewer than 2 parts', str_contains($err(fn() => Sets::save(null, ['name' => 'Solo'], [['product_id' => $other]])), '2 to 6'));
    $assert->that('rejects a product already in another set', str_contains($err(fn() => Sets::save(null, ['name' => 'Copy'], [['product_id' => $p1], ['product_id' => $other]])), 'already a part of "Sea Scenario"'));
    $assert->that('rejects a duplicate slug', str_contains($err(fn() => Sets::save(null, ['name' => 'Sea scenario'], [['product_id' => $other], ['product_id' => $other + 99]])), 'already uses'));
    $assert->that('rejects a missing product', str_contains($err(fn() => Sets::save(null, ['name' => 'Ghost'], [['product_id' => $other], ['product_id' => 9999]])), 'missing'));
    $assert->that('rejects no name', $err(fn() => Sets::save(null, ['name' => ' '], $three)) !== '');

    // Update: reorder, drop the price; the same products stay allowed in their own set.
    Sets::save($sid, ['name' => 'Sea Scenario', 'status' => 'active', 'set_price' => ''], array_reverse($three));
    $assert->that('update: reorders parts and clears the price', array_column(Sets::parts($sid), 'product_id') == [$p3, $p2, $p1]
        && Sets::find($sid)['set_price'] === null && Sets::forProduct($p3)['part_no'] === 1);

    Inv::adjustTo($p2, 0, 'count');
    $assert->that('parts: out-of-stock part is not buyable', !Sets::parts($sid)[1]['buyable']);

    // Admin pages render.
    $html = (string) (new SetController())->index()->getContent();
    $assert->that('admin list shows the set and the missing part', str_contains($html, 'Sea Scenario') && str_contains($html, 'Part 2 out'));
    $html = (string) (new SetController())->edit((string) $sid)->getContent();
    $assert->that('admin form lists parts and image slots', str_contains($html, 'MS-SC-SEA-2') && str_contains($html, 'img_banner') && str_contains($html, 'Small square'));
    $assert->that('cart_items and order_items have set_id', DB::table('cart_items')->count() === 0
        && count(DB::select("SELECT set_id, set_name FROM order_items WHERE 1 = 0")) === 0);

    // Product form: swatch slot + read-only "Scenario set" box (PR 2).
    $img = imagecreatetruecolor(40, 40);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    $m = \App\Services\Media\MediaService::storeBytes($png, 'swatch.png', ['kinds' => ['image']]);
    \App\Services\Media\MediaService::replaceRole('product', $p2, (int) $m['id'], 'swatch');
    $req = new \Vayu\Http\Request('GET', '/admin/products/' . $p2 . '/edit', [], [], [], ['REMOTE_ADDR' => '10.0.6.1'], [], null);
    $html = (string) (new \App\Controllers\Admin\ProductController())->edit($req, (string) $p2)->getContent();
    $assert->that('product form: swatch slot and set box', str_contains($html, 'name="swatch"') && str_contains($html, 'Part 2 of 3 · Sea Scenario')
        && str_contains($html, (string) route('admin.sets.edit', ['id' => $sid])));
    $assert->that('product form: swatch is not treated as gallery or cover', \App\Services\Media\MediaService::linksFor('product', $p2, ['cover', 'gallery']) === []);
    $html = (string) (new \App\Controllers\Admin\ProductController())->edit($req, (string) $other)->getContent();
    $assert->that('product form: no set box for a product outside a set', str_contains($html, 'name="swatch"') && !str_contains($html, 'Open set'));
    \App\Services\Media\MediaService::detachAll('product', $p2);

    // Storefront product page (PR 3).
    Sets::save($sid, ['name' => 'Sea Scenario', 'status' => 'active', 'set_price' => '3999', 'description' => 'Three boxes, one sea.'], $three);
    Inv::adjustTo($p2, 10, 'count');
    $page = static function (string $slug, array $q = []): string {
        $req = new \Vayu\Http\Request('GET', '/product/' . $slug, $q, [], [], ['REMOTE_ADDR' => '10.0.6.1'], [], null);

        return (string) (new \App\Controllers\Store\ProductController())->show($req, $slug)->getContent();
    };
    $d = \App\Services\Store\ProductPage::load('sea-scenario-part-2');
    $assert->that('pdp: part loads its set', $d['set']['part_no'] === 2 && $d['set']['part_count'] === 3 && !$d['set']['mode']
        && $d['set']['sum'] === 4350.0 && $d['set']['save'] === 351.0 && $d['set']['buyable']);
    $assert->that('pdp: ?set=1 switches mode', \App\Services\Store\ProductPage::load('sea-scenario-part-2', null, true)['set']['mode'] === true);
    $assert->that('pdp: product outside a set has no set', \App\Services\Store\ProductPage::load('sea-scenario-part-4')['set'] === null);
    $html = $page('sea-scenario-part-2');
    $assert->that('pdp html: header, 4 squares, upsell, how card', str_contains($html, 'Scenario set · 3 parts') && str_contains($html, 'part 2 of 3')
        && substr_count($html, 'rounded-2xl overflow-hidden bg-teal-100') === 4 && str_contains($html, 'Want the whole scene?')
        && str_contains($html, 'How this scenario set works') && str_contains($html, 'Add Part 2'));
    $assert->that('pdp html: no quantity box, Buy now only in the buy box (not the mobile bar), buy box keeps its Add button, price before the picker', !str_contains($html, 'Line total')
        && !str_contains($html, 'data-calc-use') && substr_count($html, 'name="next" value="checkout"') === 1 && str_contains($html, 'data-add data-no-stepper')
        && strpos($html, 'data-price>') < strpos($html, 'How this scenario set works'));
    $html = $page('sea-scenario-part-2', ['set' => '1']);
    $assert->that('pdp html: full set mode', str_contains($html, 'What you get in one set') && str_contains($html, '/ set of 3 boxes')
        && str_contains($html, 'Save ₹351') && !str_contains($html, 'Want the whole scene?'));
    Inv::adjustTo($p2, 0, 'count');
    $html = $page('sea-scenario-part-1');
    $assert->that('pdp html: Part 2 out → set unavailable, Part 1 still buyable', str_contains($html, 'Unavailable') && str_contains($html, 'Fishes is out of stock')
        && str_contains($html, 'Add Part 1'));
    $html = $page('sea-scenario-part-2');
    $assert->that('pdp html: out part shows notify, no add', str_contains($html, 'Part 2 is out of stock right now') && !str_contains($html, 'Add Part 2'));
    Sets::save($sid, ['name' => 'Sea Scenario', 'status' => 'draft'], $three);
    $assert->that('pdp: draft set is hidden', \App\Services\Store\ProductPage::load('sea-scenario-part-2')['set'] === null);

    // Bag: Cart::addSet + set groups (PR 4).
    Sets::save($sid, ['name' => 'Sea Scenario', 'status' => 'active', 'set_price' => '3999'], $three);
    Inv::adjustTo($p2, 10, 'count');
    $_COOKIE = [];
    \App\Services\Store\Cart::reset();
    $Cart = \App\Services\Store\Cart::class;
    $G = static fn(): array => \App\Services\Store\ScenarioSet::groups($Cart::lines())[$sid] ?? [];
    $r = $Cart::addSet($sid, 2);
    $lines = $Cart::lines();
    $assert->that('addSet: one line per part, tagged with the set', $r['ok'] && count($lines) === 3 && array_unique(array_column($lines, 'set_id')) === [$sid]
        && array_sum(array_column($lines, 'qty')) === 6.0);
    $assert->that('groups: 2 of each → 2 complete sets, ₹702 off', $G()['complete'] === 2 && $G()['discount'] === 702.0 && $G()['have'] === 3);
    $l3 = array_values(array_filter($lines, fn($l) => $l['product_id'] === $p3))[0];
    $Cart::update($l3['line_id'], 1);
    $assert->that('groups: 2 + 2 + 1 → one set, ₹351 off', $G()['complete'] === 1 && $G()['discount'] === 351.0);
    $Cart::remove($l3['line_id']);
    $assert->that('groups: a part removed → no discount, says what is missing', $G()['complete'] === 0 && $G()['discount'] === 0.0 && $G()['missing'] === ['Sea shore']);
    $r = $Cart::add($p3, 0, 2);
    $assert->that('add one by one counts the same; line tagged with its set', $r['ok'] && $G()['complete'] === 2 && $G()['discount'] === 702.0
        && array_values(array_filter($Cart::lines(), fn($l) => $l['product_id'] === $p3))[0]['set_id'] === $sid);
    Inv::adjustTo($p2, 0, 'count');
    $before = array_sum(array_column($Cart::lines(), 'qty'));
    $r = $Cart::addSet($sid, 1);
    $assert->that('addSet: a part out of stock → nothing added', !$r['ok'] && str_contains($r['error'], 'out of stock') && array_sum(array_column($Cart::lines(), 'qty')) === $before);
    $assert->that('addSet: whole sets only, active sets only', !$Cart::addSet($sid, 1.5)['ok'] && !$Cart::addSet(999, 1)['ok']);
    Inv::adjustTo($p2, 10, 'count');
    $html = (string) (new \App\Controllers\Store\CartController())->show()->getContent();
    $assert->that('bag html: set header with the discount', str_contains($html, 'data-set-group="' . $sid . '"') && str_contains($html, '2 full sets') && str_contains($html, '−₹702'));
    $html = $page('sea-scenario-part-2', ['set' => '1']);
    $assert->that('pdp: full set form posts to add-set', str_contains($html, (string) route('store.cart.add-set')) && str_contains($html, 'name="set_id" value="' . $sid . '"')
        && str_contains($html, 'Add full set'));

    // Checkout discount + order lines (PR 5). Bag now: 2 of each part (₹702 off).
    $t = $Cart::totals($Cart::lines());
    $assert->that('totals: set discount off before the total', $t['set_discount'] === 702.0 && $t['subtotal'] === 8700.0 && $t['total'] === round(8700 - 702 + $t['tax'], 2));
    $form = ['name' => 'Ritika Sen', 'phone' => '98300 12345', 'pincode' => '722101', 'state' => 'west bengal', 'city' => 'Bankura',
        'line1' => '12 Machantala Road', 'billing_same' => '1', 'terms' => '1', 'discount_amount' => 5000];
    $in = \App\Services\Store\Checkout::buildOrderInput($form, $Cart::lines());
    $assert->that('checkout: discount from the sets only, never the form', !isset($in['discount_amount']) && str_contains($in['internal_note'], 'Sea Scenario × 2')
        && array_sum(array_map('floatval', array_column($in['items'], 'discount'))) === 702.0);
    $assert->that('checkout: each part carries its share (₹117 a box at ₹1,450 of ₹4,350)', array_column($in['items'], 'discount') === ['234.00', '234.00', '234.00']);
    $assert->that('checkout: every part line carries the set', count($in['items']) === 3 && array_unique(array_column($in['items'], 'set_id')) === [$sid]
        && $in['items'][0]['set_name'] === 'Sea Scenario');
    $stock0 = (float) Inv::stockFor($p1)['quantity'];
    $oid = \App\Services\Order\OrderService::create($in);
    $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [$oid]);
    $its = DB::select('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort', [$oid]);
    $assert->that('order: set discount on the part lines, set on each line', (float) $o['subtotal'] === 7998.0 && (float) $o['discount_amount'] === 0.0
        && array_sum(array_map('floatval', array_column($its, 'discount_amount'))) === 702.0
        && array_unique(array_map('intval', array_column($its, 'set_id'))) === [$sid] && $its[2]['set_name'] === 'Sea Scenario');
    foreach (['accepted', 'processing', 'packed', 'dispatched'] as $st) {
        \App\Services\Order\OrderService::transition($oid, $st);
    }
    $assert->that('order: each part\'s stock goes down at dispatch', (float) Inv::stockFor($p1)['quantity'] === $stock0 - 2);
    $doc = \App\Services\Order\DocumentService::invoiceFor($oid);
    $inv = (string) view('documents.invoice', \App\Services\Order\DocumentService::viewData(DB::selectOne('SELECT * FROM orders WHERE id = ?', [$oid]), $doc) + ['public' => false, 'qrUrl' => 'x'])->getContent();
    $assert->that('invoice: set name above its lines', str_contains($inv, 'Scenario set · Sea Scenario'));
    // Returns (PR 6): one box from the set refunds its share of the set price, ₹1,450 − ₹117 = ₹1,333 (+ GST if any).
    $o = DB::selectOne('SELECT * FROM orders WHERE id = ?', [$oid]);
    $gstFactor = (float) $o['grand_total'] / (float) $o['subtotal'];
    $assert->that('return: one set box refunds its share of the set price', \App\Services\Order\ReturnService::valueCents($its[1], $o, 1) === (int) round(133300 * $gstFactor));
    $l1 = array_values(array_filter($Cart::lines(), fn($l) => $l['product_id'] === $p1))[0];
    $Cart::remove($l1['line_id']);
    $assert->that('totals: part removed → no discount', $Cart::totals($Cart::lines())['set_discount'] === 0.0
        && !isset(\App\Services\Store\Checkout::buildOrderInput($form, $Cart::lines())['discount_amount']));

    // Import columns set_slug / set_part (PR 6).
    $imp = new \App\Services\Import\ProductImporter();
    $row = static fn(string $sku, string $slug, string $part, int $line): array => ['__line' => $line, 'sku' => $sku, 'name' => 'Lake ' . $sku,
        'status' => 'active', 'price' => '900', 'unit' => 'box', 'set_slug' => $slug, 'set_part' => $part];
    $plan = $imp->analyse([$row('LK-1', 'Lake Scene', 'Shore', 2), $row('LK-2', 'lake-scene', 'Water', 3), $row('LK-SOLO', 'solo-set', '', 4)], [], null, 'upsert');
    $res = $imp->commit($plan, null);
    $lake = DB::selectOne("SELECT * FROM product_sets WHERE slug = 'lake-scene'");
    $lp = $lake ? Sets::parts((int) $lake['id']) : [];
    $assert->that('import: rows sharing set_slug → one draft set, in sheet order', $lake && $lake['status'] === 'draft' && $lake['name'] === 'Lake Scene'
        && array_column($lp, 'sku') === ['LK-1', 'LK-2'] && $lp[1]['part_label'] === 'Water');
    $assert->that('import: a one-part set is a warning, not an error', $res['created'] === 3 && str_contains(implode(' ', $res['warnings']), 'solo-set')
        && !DB::table('product_sets')->where('slug', 'solo-set')->exists());
    $res = (new \App\Services\Import\ProductImporter())->commit((new \App\Services\Import\ProductImporter())->analyse([$row('LK-3', 'lake-scene', 'Sky', 2), $row('LK-1', 'lake-scene', '', 3)], [], null, 'upsert'), null);
    $assert->that('import: re-upload adds parts to the existing set and keeps labels', array_column(Sets::parts((int) $lake['id']), 'part_label') === ['Shore', 'Water', 'Sky']
        && $res['sets'][0]['action'] === 'updated');

    // One part in the shop: the first by default, or the chosen one.
    $L = \App\Services\Store\Listing::class;
    $C = \App\Services\Store\Catalog::class;
    $base = ['name' => 'Sea Scenario', 'status' => 'active', 'set_price' => '3999'];
    $seaParts = [$p1, $p2, $p3];
    $ids = static fn(array $q = []): array => $L::run($L::fromQuery($q))['ids'];
    $inShop = static fn(): array => array_values(array_intersect($seaParts, $ids()));
    Sets::save($sid, ['status' => 'draft'] + $base, $three);
    $all = $C::listedCount();
    $assert->that('shown part: a draft set hides nothing', $inShop() === $seaParts);
    Sets::save($sid, $base, $three);
    $assert->that('shown part: default is the first, the others leave shop and counts', $inShop() === [$p1] && $C::listedCount() === $all - 2);
    $assert->that('shown part: searching a hidden part or its SKU finds the shown one', $ids(['q' => 'fishes']) === [$p1] && $ids(['q' => 'MS-SC-SEA-3']) === [$p1]);
    $homeIds = array_column($C::home()['cards'], 'id');
    $assert->that('shown part: home lists only the shown part', array_values(array_intersect($seaParts, $homeIds)) === [$p1]);
    Sets::save($sid, ['shown_product_id' => (string) $p2] + $base, $three);
    $assert->that('shown part: the admin choice wins', $inShop() === [$p2] && Sets::forProduct($p2)['is_shown'] && !Sets::forProduct($p1)['is_shown']);
    $card = $C::cards([$p2])[0];
    $assert->that('shown part: card data (the card itself shows only title + price, owner 2026-12-30)', $card['set'] === ['no' => 2, 'count' => 3, 'price' => 3999.0]
        && !str_contains((string) store_card($card), 'Part 2 of 3') && $C::cards([$other])[0]['set'] === null);
    $html = $page('sea-scenario-part-1');
    $assert->that('shown part: a hidden part page opens with the picker', str_contains($html, 'Scenario set · 3 parts') && str_contains($html, 'Add Part 1'));
    Sets::save($sid, $base, array_reverse($three));
    $assert->that('shown part: kept when a save does not mention it (import)', $inShop() === [$p2]);
    DB::table('products')->where('id', $p3)->update(['status' => 'draft']);
    $L::forget();
    $assert->that('shown part: an unlisted part breaks the set, so nothing is hidden', $inShop() === [$p1, $p2]);
    DB::table('products')->where('id', $p3)->update(['status' => 'active']);
    Sets::save($sid, ['shown_product_id' => $p2, 'set_price' => ''] + $base, [$three[0], $three[2]]);
    $assert->that('shown part: removed from the set → back to the first', Sets::find($sid)['shown_product_id'] === null && $inShop() === [$p1, $p2]);
    Sets::save($sid, ['shown_product_id' => $p3] + $base, $three);
    $html = (string) (new SetController())->edit((string) $sid)->getContent();
    $assert->that('shown part: admin form and list', str_contains($html, 'name="shown_product_id" id="shownPart" value="' . $p3 . '"')
        && str_contains((string) (new SetController())->index()->getContent(), 'Shown in shop: Part 3'));
    $html = (string) (new \App\Controllers\Admin\ProductController())->edit($req, (string) $p1)->getContent();
    $assert->that('shown part: product form says hidden', str_contains($html, 'Hidden in shop lists'));

    Sets::delete($sid);
    $assert->that('delete: set and items gone, products stay', Sets::find($sid) === null && Sets::forProduct($p1) === null
        && DB::table('products')->where('id', $p1)->exists());
};
