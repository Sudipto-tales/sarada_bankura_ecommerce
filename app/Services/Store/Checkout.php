<?php

namespace App\Services\Store;

use App\Services\Coins\CoinException;
use App\Services\Coins\Pay as CoinPay;
use App\Services\Coins\Settings as CoinSettings;
use App\Services\Coins\Shop as CoinShop;
use App\Services\Coins\Wallet;
use App\Services\Customer\Phone;
use App\Services\Customer\PincodeLookup;
use App\Services\NotificationService;
use App\Services\Order\DocumentService as Docs;
use App\Services\Order\Money;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentException;
use App\Services\Payment\PaymentMethods;
use App\Services\Payment\PayWindow;
use Vayu\Database\DB;
use Vayu\Validation\ValidationException;

/**
 * Storefront checkout (docs/storefront.md): bag → server-built order input → PayWindow.
 *
 *   start()   validate the form, build the OrderService::create input from the re-priced bag
 *             (prices from the DB, never the request), check the chosen payment method
 *             (PaymentMethods), open a checkout attempt (6 min UPI, 30 min bank) and
 *             remember its token in the session. No order exists yet.
 *   (customer pays and submits in the window → PayWindow::submit creates the order)
 *   requestEmi()  EMI: no money now, so the order is created at once as an EMI request.
 *   finish()  token must be this session's attempt and submitted → Cart::convert → order page.
 *
 * The form's field names are the keys of the errors thrown here, so the page can show them inline.
 */
final class Checkout
{
    public const SESSION = 'checkout_attempt';
    public const NOTE_MAX = 1000;

    /** States + union territories (the place of supply decides CGST + SGST vs IGST). */
    public const STATES = [
        'Andaman and Nicobar Islands', 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chandigarh', 'Chhattisgarh',
        'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jammu and Kashmir',
        'Jharkhand', 'Karnataka', 'Kerala', 'Ladakh', 'Lakshadweep', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya',
        'Mizoram', 'Nagaland', 'Odisha', 'Puducherry', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura',
        'Uttar Pradesh', 'Uttarakhand', 'West Bengal',
    ];

    /* ================================================================ read */

    /**
     * Bag lines + totals + tax rows for one state (default: the shop's state).
     *
     * @return array{lines: list<array>, totals: array, tax_rows: list<array{label:string, amount:float}>, ready: bool}
     */
    public static function summary(?string $state = null): array
    {
        $lines = Cart::lines();
        $totals = self::withVouchers(Cart::totals($lines));
        $rows = Docs::taxRows(self::taxMode($state, $totals['tax_rate']), $totals['tax_rate'] ?: null, $totals['tax']);

        return ['lines' => $lines, 'totals' => $totals, 'tax_rows' => $rows, 'ready' => $totals['count'] > 0 && $totals['blocked'] === 0];
    }

    /**
     * Bag totals after the coin-shop vouchers the customer applied (docs/coins.md): a discount
     * voucher lowers the taxable value (GST is worked out again), a gift adds a free line.
     *
     * @param array<string,mixed> $totals Cart::totals()
     * @return array<string,mixed> + voucher_discount, gifts, voucher_ids, voucher_skipped
     */
    public static function withVouchers(array $totals): array
    {
        $totals += ['voucher_discount' => 0.0, 'gifts' => [], 'voucher_ids' => [], 'voucher_skipped' => []];
        $cid = (int) (Context::customer()['customer_id'] ?? 0);
        if ($cid <= 0 || !CoinSettings::on()) {
            return $totals;
        }
        $taxable = round($totals['subtotal'] - $totals['set_discount'], 2);
        $fx = CoinShop::effect($cid, $taxable);
        $totals['gifts'] = $fx['gifts'];
        $totals['voucher_ids'] = $fx['ids'];
        $totals['voucher_skipped'] = $fx['skipped'];
        if ($fx['discount'] > 0) {
            $taxable = round($taxable - $fx['discount'], 2);
            $rate = (float) $totals['tax_rate'];
            $totals['voucher_discount'] = $fx['discount'];
            $totals['tax'] = $rate > 0 ? round($taxable * $rate / 100, 2) : 0.0;
            $totals['total'] = round($taxable + $totals['tax'], 2);
            $totals['advance'] = $totals['total'] > 0 ? \App\Services\Order\PaymentService::advance($totals['total']) : 0.0;
        }

        return $totals;
    }

    /** cgst_sgst inside the shop's state, igst outside, none without GST (= DocumentService::taxMode). */
    public static function taxMode(?string $state, float $rate): string
    {
        if ($rate <= 0) {
            return 'none';
        }

        return Docs::taxMode(['gst_rate' => $rate, 'place_of_supply' => $state ?: (string) business('address.state')]);
    }

    /** Matches a state name case-insensitively ("west bengal" → "West Bengal"); null if unknown. */
    public static function canonicalState(string $s): ?string
    {
        $s = mb_strtolower(trim(preg_replace('/\s+/', ' ', str_replace('&', 'and', $s)) ?? ''));
        foreach (self::STATES as $name) {
            if (mb_strtolower($name) === $s) {
                return $name;
            }
        }
        $aliases = ['orissa' => 'Odisha', 'pondicherry' => 'Puducherry', 'nct of delhi' => 'Delhi', 'new delhi' => 'Delhi', 'uttaranchal' => 'Uttarakhand'];

        return $aliases[$s] ?? null;
    }

    /* ================================================================ build */

    /**
     * Validate the checkout form and build the OrderService::create input from the bag lines.
     * Throws ValidationException keyed by form field.
     *
     * @param array<string,mixed> $in raw POST
     * @param list<array<string,mixed>> $lines Cart::lines()
     * @return array<string,mixed>
     */
    public static function buildOrderInput(array $in, array $lines): array
    {
        // ---- signed in (S5): the account's phone, and optionally one of its saved addresses ----
        $customer = Context::customer();
        $cid = (int) ($customer['customer_id'] ?? 0);
        $savedAddress = null;
        if ($cid > 0) {
            $in['phone'] = (string) DB::table('customers')->where('id', $cid)->value('phone'); // the phone is the account; not editable here
            $aid = (int) (is_scalar($in['address_id'] ?? null) ? $in['address_id'] : 0);
            $savedAddress = $aid > 0 ? DB::selectOne('SELECT * FROM customer_addresses WHERE id = ? AND customer_id = ?', [$aid, $cid]) : null;
            if ($savedAddress !== null) {
                // Use the saved address as stored (the order links to it; no duplicate is created).
                $in = array_merge($in, [
                    'pincode' => (string) $savedAddress['pincode'], 'state' => (string) $savedAddress['state'],
                    'city' => (string) ($savedAddress['city'] ?: $savedAddress['district']), 'area' => (string) ($savedAddress['area'] ?: $savedAddress['post_office']),
                    'line1' => (string) $savedAddress['address_line1'], 'line2' => (string) $savedAddress['address_line2'], 'landmark' => '',
                ]);
            }
        }

        $t = static fn(string $k, int $max): string => mb_substr(trim(preg_replace('/\s+/', ' ', is_scalar($in[$k] ?? null) ? (string) $in[$k] : '') ?? ''), 0, $max);
        $err = [];

        // ---- bag ----
        $ok = array_values(array_filter($lines, fn ($l) => $l['line_ok']));
        if ($lines === []) {
            $err['cart'][] = 'Your bag is empty.';
        } elseif (count($ok) !== count($lines)) {
            $err['cart'][] = 'Some stones in your bag can’t be bought right now. Remove them from your bag to continue.';
        }

        // ---- contact ----
        $name = $t('name', 120);
        if (mb_strlen($name) < 2) {
            $err['name'][] = 'Enter your name.';
        }
        $phone = Phone::normalize($t('phone', 20));
        if ($phone === null) {
            $err['phone'][] = 'Enter your 10-digit mobile number.';
        }
        $email = mb_strtolower($t('email', 160));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err['email'][] = 'Enter a valid email address, or leave it empty.';
        }

        // ---- delivery address ----
        $ship = self::address($in, '', $err);
        $ship['name'] = $name;
        $ship['phone'] = $phone;

        // ---- billing ----
        $billingSame = !isset($in['billing_same']) || !empty($in['billing_same']);
        $bill = null;
        if (!$billingSame) {
            $bill = self::address($in, 'bill_', $err);
            $bill['name'] = $t('bill_name', 120) ?: $name;
            $bill['phone'] = $phone;
        }

        $note = trim(is_scalar($in['buyer_note'] ?? null) ? (string) $in['buyer_note'] : '');
        if (mb_strlen($note) > self::NOTE_MAX) {
            $err['buyer_note'][] = 'Keep the note under ' . self::NOTE_MAX . ' characters.';
        }
        if (empty($in['terms'])) {
            $err['terms'][] = 'Please accept the terms and returns policy to continue.';
        }

        if ($err) {
            throw new ValidationException($err);
        }

        $rate = Cart::taxRate();
        // Scenario sets: the discount for complete sets goes on the order; every part line keeps its set.
        $groups = ScenarioSet::groups($lines);
        $setOf = [];
        foreach ($groups as $g) {
            foreach ($g['line_ids'] as $lid) {
                $setOf[$lid] ??= $g;
            }
        }
        $rank = array_flip(array_keys($groups));
        usort($ok, fn ($a, $b) => [isset($setOf[$a['line_id']]) ? $rank[$setOf[$a['line_id']]['set_id']] : PHP_INT_MAX, $a['line_id']]
            <=> [isset($setOf[$b['line_id']]) ? $rank[$setOf[$b['line_id']]['set_id']] : PHP_INT_MAX, $b['line_id']]); // a set's boxes sit together on the order
        $lineDisc = ScenarioSet::lineDiscounts($lines);
        $setDiscount = round(array_sum($lineDisc), 2);
        $setNote = implode('; ', array_map(fn ($g) => 'Scenario set ' . $g['name'] . ' × ' . $g['complete'] . ' = −₹' . number_format($g['discount'], 2),
            array_filter($groups, fn ($g) => $g['discount'] > 0)));
        $input = [
            'delivery' => 'ship',
            'shipping_address_id' => 'new',
            'new_shipping' => $ship,
            'billing_same' => $billingSame ? 1 : 0,
            'items' => array_map(fn ($l) => [
                'product_id' => (int) $l['product_id'],
                'variant_id' => (int) $l['variant_id'],
                'quantity' => (float) $l['qty'],
                'unit_price' => number_format((float) $l['price'], 2, '.', ''), // server price, frozen for the 6 minutes
            ] + (isset($setOf[$l['line_id']]) ? ['set_id' => $setOf[$l['line_id']]['set_id'], 'set_name' => $setOf[$l['line_id']]['name']] : [])
              + (($lineDisc[$l['line_id']] ?? 0) > 0 ? ['discount' => number_format($lineDisc[$l['line_id']], 2, '.', '')] : []), $ok),
            'gst_enabled' => $rate > 0 ? 1 : 0,
            'gst_rate' => $rate > 0 ? $rate : null,
            'buyer_note' => $note !== '' ? $note : null,
            'channel_detail' => 'website',
        ];
        if ($setDiscount > 0) { // complete scenario sets, as line discounts on the parts
            $input['internal_note'] = $setNote;
        }
        // Coin-shop vouchers (docs/coins.md): ₹ off as the order discount, gifts as free lines.
        $fx = self::withVouchers(Cart::totals($lines));
        if ($fx['voucher_discount'] > 0) {
            $input['discount_amount'] = number_format($fx['voucher_discount'], 2, '.', '');
        }
        foreach ($fx['gifts'] as $g) {
            $input['items'][] = ['product_id' => $g['product_id'], 'variant_id' => $g['variant_id'], 'quantity' => $g['qty'], 'unit_price' => '0.00'];
        }
        if ($fx['voucher_ids']) {
            $input['_vouchers'] = $fx['voucher_ids']; // ignored by OrderService; marked used once the order exists
            $note = 'Coin vouchers: ' . implode(', ', array_merge($fx['voucher_discount'] > 0 ? ['−₹' . number_format($fx['voucher_discount'], 2)] : [], array_map(fn ($g) => 'gift ' . $g['title'], $fx['gifts'])));
            $input['internal_note'] = trim(($input['internal_note'] ?? '') . ($setDiscount > 0 ? '; ' : '') . $note);
        }
        if ($savedAddress !== null) {
            $input['shipping_address_id'] = (string) $savedAddress['id'];
            unset($input['new_shipping']);
        }
        if (!$billingSame) {
            $input['billing_address_id'] = 'new';
            $input['new_billing'] = $bill;
        }
        if ($cid > 0) {
            $input['customer_id'] = $cid;
        } else {
            $input['new_customer'] = ['name' => $name, 'phone' => $phone, 'email' => $email];
        }

        return $input;
    }

    /**
     * One address block (prefix '' = delivery, 'bill_' = billing).
     *
     * @param array<string,mixed> $in
     * @param array<string, list<string>> $err
     * @return array<string,mixed> CustomerService::cleanAddresses shape
     */
    private static function address(array $in, string $p, array &$err): array
    {
        $t = static fn(string $k, int $max): string => mb_substr(trim(preg_replace('/\s+/', ' ', is_scalar($in[$p . $k] ?? null) ? (string) $in[$p . $k] : '') ?? ''), 0, $max);
        $pin = preg_replace('/\D+/', '', $t('pincode', 12)) ?? '';
        if (!PincodeLookup::valid($pin)) {
            $err[$p . 'pincode'][] = 'Enter the 6-digit pincode.';
        }
        $state = self::canonicalState($t('state', 80));
        if ($state === null) {
            $err[$p . 'state'][] = 'Pick your state.';
        }
        $city = $t('city', 120);
        if ($city === '') {
            $err[$p . 'city'][] = 'Enter your district or city.';
        }
        $line1 = $t('line1', 255);
        if (mb_strlen($line1) < 3) {
            $err[$p . 'line1'][] = $p === '' ? 'Enter your house / building and street.' : 'Enter the billing street address.';
        }
        $line2 = $t('line2', 200);
        $landmark = $t('landmark', 80);
        if ($landmark !== '') {
            $line2 = trim($line2 . ($line2 !== '' ? ' · ' : '') . 'Landmark: ' . $landmark);
        }

        return [
            'type' => $p === '' ? 'shipping' : 'billing',
            'address_line1' => $line1,
            'address_line2' => $line2 !== '' ? mb_substr($line2, 0, 255) : null,
            'area' => $t('area', 120) ?: null,
            'city' => $city,
            'district' => $city,
            'state' => $state,
            'pincode' => $pin,
            'country' => 'India',
        ];
    }

    /* ================================================================ start / finish */

    /**
     * The payment method from the form, checked against what this bag may use right now.
     *
     * @param array<string,mixed> $in pay_method, cash_via (cash: upi | netbanking), emi_months
     * @param list<array<string,mixed>> $lines
     * @return array{method: string, rail: ?string, months: ?int, config: array<string,mixed>}
     */
    private static function payment(array $in, array $lines): array
    {
        $bag = PaymentMethods::forBag($lines, (float) Cart::totals($lines)['total']);
        $code = is_string($in['pay_method'] ?? null) ? $in['pay_method'] : '';
        if ($bag['methods'] === []) {
            throw new PaymentException($bag['missing'] === [] ? 'Online payment isn’t set up yet. Please contact us to pay.'
                : 'No single payment option covers everything in your bag. Order the stones separately, or message us on WhatsApp.');
        }
        if (!isset($bag['methods'][$code])) {
            throw new ValidationException(['pay_method' => [$bag['missing'][$code] ?? ($code === '' ? 'Choose how you want to pay.' : 'This payment option isn’t available any more. Choose another one.')]]);
        }
        $config = $bag['methods'][$code];
        $rail = isset(PaymentMethods::RAILS[$code]) ? $code : null;
        $months = null;
        if ($code === 'cash') {
            $rails = PaymentMethods::rails();
            $rail = is_string($in['cash_via'] ?? null) && $in['cash_via'] !== '' ? $in['cash_via'] : (string) array_key_first($rails);
            if (!isset($rails[$rail])) {
                throw new ValidationException(['pay_method' => ['Choose how to pay the advance.']]);
            }
        }
        if ($code === 'emi') {
            $months = (int) (is_scalar($in['emi_months'] ?? null) ? $in['emi_months'] : 0);
            if (!in_array($months, $config['settings']['months'], true)) {
                throw new ValidationException(['emi_months' => ['Choose the number of months.']]);
            }
        }

        return ['method' => $code, 'rail' => $rail, 'months' => $months, 'config' => $config];
    }

    /**
     * EMI: create the order now with nothing paid ("EMI requested"); staff arrange it with the
     * finance company. Only one order per bag, even on a double click.
     *
     * @param array<string,mixed> $in
     * @return array{order_token: string, order_number: string}
     */
    public static function requestEmi(array $in, ?string $ip = null): array
    {
        $cart = Cart::current();
        $lines = $cart === null ? [] : Cart::lines();
        $input = self::buildOrderInput($in, $lines);
        $pay = self::payment(['pay_method' => 'emi'] + $in, $lines);
        $s = $pay['config']['settings'];
        $input = ['payment_method' => 'emi', 'emi_months' => $pay['months'], 'emi_provider' => (string) $s['company']] + $input;
        PayWindow::throttle('emi:' . (Context::customer()['customer_id'] ?? $ip));
        $cartId = (int) $cart['id'];
        try {
            $orderId = DB::transaction(static function () use ($cartId, $input): int {
                $id = OrderService::create($input, null, ['online' => true]);
                $n = DB::update("UPDATE carts SET status = 'converted', converted_order_id = ?, updated_at = ? WHERE id = ? AND status = 'active'", [$id, date('Y-m-d H:i:s'), $cartId]);
                if ($n !== 1) {
                    throw new PaymentException('This bag was already ordered. Check your orders.');
                }

                return $id;
            });
        } catch (ValidationException $e) {
            throw new ValidationException(['cart' => array_values(array_unique(array_merge(...array_values($e->errors()))))]);
        }
        $prev = self::session();
        if ($prev !== null) {
            PayWindow::close($prev['token']);
            session()->forget(self::SESSION);
        }
        self::useVouchers($input, $orderId);
        Context::reset();
        $o = DB::selectOne('SELECT order_number, public_token, grand_total, customer_name, customer_phone FROM orders WHERE id = ?', [$orderId]);
        NotificationService::notify('order.new', 'EMI request ' . $o['order_number'],
            Money::inr($o['grand_total']) . ' over ' . $pay['months'] . ' months (' . $s['company'] . '). Call ' . $o['customer_name'] . ' · ' . Phone::format((string) $o['customer_phone']),
            route('admin.orders.show', ['id' => $orderId]), 'info', ['order_id' => $orderId]);
        \App\Services\Push\OrderPush::emiRequested($orderId); // app push, never throws

        return ['order_token' => (string) $o['public_token'], 'order_number' => (string) $o['order_number']];
    }

    /**
     * Validate, build, open the payment window (cash advance, UPI or netbanking). Throws ValidationException (form errors) or
     * PaymentException (no UPI account, too many windows, total 0).
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed> payment_attempts row
     */
    public static function start(array $in, ?string $ip = null, ?string $ua = null): array
    {
        $cart = Cart::current();
        $lines = $cart === null ? [] : Cart::lines();
        $input = self::buildOrderInput($in, $lines);
        $pay = self::payment($in, $lines);
        if ($pay['rail'] === null) {
            throw new PaymentException('EMI orders don’t use the payment window.');
        }
        $input['payment_method'] = $pay['method'];
        $input['_cart_id'] = (int) $cart['id']; // ignored by OrderService; lets staff trace the bag
        $choice = $pay['method'] === 'cash' ? 'advance' : 'full';

        // A new window replaces this visitor's previous unsubmitted one (double click, "Try again").
        $prev = self::session();
        if ($prev !== null) {
            PayWindow::close($prev['token']);
            if (($h = Wallet::holdFor((int) $prev['id'])) !== null) {
                Wallet::release((int) $h['id']);
            }
        }

        // Coins (docs/coins.md): they pay part of what is due now; all of it → no window at all.
        $cid = (int) (Context::customer()['customer_id'] ?? 0);
        $coins = ['coins' => 0, 'value' => 0.0];
        if (!empty($in['use_coins']) && $cid > 0) {
            try {
                $q = OrderService::quote($input);
            } catch (ValidationException $e) {
                throw new ValidationException(['cart' => array_values(array_unique(array_merge(...array_values($e->errors()))))]);
            }
            $now = $choice === 'full' ? $q['grand_total'] : \App\Services\Order\PaymentService::advance($q['grand_total']);
            $coins = CoinPay::plan($cid, $q['grand_total'], $now);
            if ($coins['coins'] > 0 && \App\Services\Order\PaymentService::cents($coins['value']) >= \App\Services\Order\PaymentService::cents($now)) {
                return self::payWithCoins($input, $cart, $cid, $coins);
            }
        }
        try {
            $a = PayWindow::forCheckout($input, $choice, $ip, $ua, $pay['method'], $pay['rail'], $coins['value']);
        } catch (ValidationException $e) {
            throw new ValidationException(['cart' => array_values(array_unique(array_merge(...array_values($e->errors()))))]);
        }
        if ($coins['coins'] > 0 || !empty($input['_vouchers'])) {
            try {
                Wallet::hold($cid, $coins['coins'], $coins['value'], (int) $a['id'], date('Y-m-d H:i:s', strtotime((string) $a['expires_at']) + PayWindow::GRACE + 120), $input['_vouchers'] ?? []);
            } catch (CoinException $e) {
                PayWindow::close((string) $a['public_token']);
                throw new PaymentException($e->getMessage());
            }
        }
        session()->put(self::SESSION, ['token' => (string) $a['public_token'], 'cart_id' => (int) $cart['id'], 'id' => (int) $a['id']]);

        return $a;
    }

    /**
     * Coins cover everything due now: create the order at once, paid (or its advance paid) in coins.
     *
     * @param array<string,mixed> $input @param array<string,mixed> $cart @param array{coins:int, value:float} $coins
     * @return array{redirect: string, order_number: string, order_token: string}
     */
    private static function payWithCoins(array $input, array $cart, int $cid, array $coins): array
    {
        PayWindow::throttle('coins:' . $cid);
        try {
            $hold = Wallet::hold($cid, $coins['coins'], $coins['value'], null, date('Y-m-d H:i:s', time() + 300), $input['_vouchers'] ?? []);
        } catch (CoinException $e) {
            throw new PaymentException($e->getMessage());
        }
        $cartId = (int) $cart['id'];
        try {
            $orderId = DB::transaction(static function () use ($cartId, $input, $hold): int {
                $id = OrderService::create($input, null, ['online' => true]);
                if (DB::update("UPDATE carts SET status = 'converted', converted_order_id = ?, updated_at = ? WHERE id = ? AND status = 'active'", [$id, date('Y-m-d H:i:s'), $cartId]) !== 1) {
                    throw new PaymentException('This bag was already ordered. Check your orders.');
                }
                if (Wallet::capture($hold, $id) <= 0) {
                    throw new PaymentException('Your coin balance changed. Please check the amount again.');
                }

                return $id;
            });
        } catch (ValidationException $e) {
            Wallet::release($hold);
            throw new ValidationException(['cart' => array_values(array_unique(array_merge(...array_values($e->errors()))))]);
        } catch (\Throwable $e) {
            Wallet::release($hold);
            throw $e;
        }
        CoinShop::clear();
        Context::reset();
        $o = DB::selectOne('SELECT order_number, public_token, grand_total, paid_amount, customer_name, customer_phone FROM orders WHERE id = ?', [$orderId]);
        NotificationService::notify('order.new', 'New website order ' . $o['order_number'],
            Money::inr($coins['value']) . ' paid with ' . Wallet::fmt($coins['coins']) . ' coins (no money to verify). ' . $o['customer_name'] . ' · ' . Phone::format((string) $o['customer_phone']),
            route('admin.orders.show', ['id' => $orderId]), 'info', ['order_id' => $orderId]);
        \App\Services\Push\OrderPush::placed($orderId, $coins['value']); // app push, never throws

        return ['redirect' => (string) route('order.public', ['token' => $o['public_token']]), 'order_number' => (string) $o['order_number'], 'order_token' => (string) $o['public_token']];
    }

    /** Orders created without a window (EMI): mark the applied vouchers used. */
    private static function useVouchers(array $input, int $orderId): void
    {
        $cid = (int) (Context::customer()['customer_id'] ?? 0);
        if (empty($input['_vouchers']) || $cid <= 0) {
            return;
        }
        try {
            Wallet::capture(Wallet::hold($cid, 0, 0.0, null, date('Y-m-d H:i:s', time() + 300), $input['_vouchers']), $orderId);
        } catch (\Throwable) {
            // vouchers stay active; the order keeps its discount
        }
        CoinShop::clear();
    }

    /**
     * After the customer submitted their payment: the bag becomes the order's.
     *
     * @return array{ok: bool, order_token?: string, order_number?: string, message?: string}
     */
    public static function finish(string $token): array
    {
        $s = self::session();
        if ($s === null || !hash_equals($s['token'], $token)) {
            return ['ok' => false, 'message' => 'We couldn’t match this payment to your checkout. If you paid, check your WhatsApp or contact us with your payment ID.'];
        }
        $a = PayWindow::find($token);
        if ($a === null || !in_array($a['status'], ['submitted', 'verified'], true)) {
            return ['ok' => false, 'message' => 'Your payment details weren’t submitted yet. Place the order again to open a new payment window.'];
        }
        session()->forget(self::SESSION);
        if (!$a['order_id']) {
            // PayWindow kept the payment but couldn't create the order (bag changed while paying).
            return ['ok' => false, 'message' => 'We received your payment details, but a stone in your order changed while you paid. Our team will call you to confirm — please don’t pay again.'];
        }
        Cart::convert((int) $s['cart_id'], (int) $a['order_id']);
        CoinShop::clear();
        $o = DB::selectOne('SELECT order_number, public_token FROM orders WHERE id = ?', [(int) $a['order_id']]);

        return ['ok' => true, 'order_token' => (string) $o['public_token'], 'order_number' => (string) $o['order_number']];
    }

    /**
     * The window was submitted but the page never reached /checkout/done (closed tab, lost
     * connection). Called on /cart and /checkout: finishes it so the paid bag doesn't linger.
     *
     * @return array{ok: bool, order_token?: string, order_number?: string, message?: string}|null  finish() result
     */
    public static function reconcile(): ?array
    {
        $s = self::session();
        if ($s === null) {
            return null;
        }
        $a = PayWindow::find($s['token']);
        if ($a === null || in_array($a['status'], ['expired', 'rejected'], true)) {
            session()->forget(self::SESSION);
            if ($a !== null && ($h = Wallet::holdFor((int) $a['id'])) !== null) {
                Wallet::release((int) $h['id']);
            }

            return null;
        }
        if ($a['status'] === 'open') {
            return null;
        }
        return self::finish($s['token']);
    }

    /** @return array{token: string, cart_id: int, id: int}|null */
    private static function session(): ?array
    {
        $s = session()->get(self::SESSION);

        return is_array($s) && isset($s['token'], $s['cart_id']) && is_string($s['token']) ? ['token' => $s['token'], 'cart_id' => (int) $s['cart_id'], 'id' => (int) ($s['id'] ?? 0)] : null;
    }
}
