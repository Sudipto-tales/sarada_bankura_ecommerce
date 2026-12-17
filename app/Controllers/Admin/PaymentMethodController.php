<?php

namespace App\Controllers\Admin;

use App\Services\AdminAccess\Guard;
use App\Services\Payment\Audit;
use App\Services\Payment\PaymentMethods;
use Vayu\Exceptions\HttpException;
use Vayu\Http\Request;
use Vayu\Http\Response;

/** Payments ▸ Payment methods: what customers can choose under "How you pay" (docs/payments.md). */
class PaymentMethodController
{
    public function index(): Response
    {
        self::actor();
        $all = PaymentMethods::all();
        $problems = [];
        foreach (array_keys($all) as $code) {
            $problems[$code] = PaymentMethods::problem($code, $all);
        }

        return view('admin.payments.methods', [
            'methods' => $all,
            'problems' => $problems,
            'history' => Audit::history('payment_method', 20),
        ]);
    }

    public function save(Request $request): Response
    {
        $by = self::actor();
        $changed = PaymentMethods::save((array) $request->input('methods', []), $by);
        session()->flash($changed ? 'success' : 'info', $changed ? 'Payment methods saved.' : 'Nothing changed.');

        return redirect((string) route('admin.payments.methods'));
    }

    /** The logged-in admin's id; 403 without settings.payment. */
    private static function actor(): ?int
    {
        if (!Guard::can('settings.payment')) {
            throw new HttpException(403, 'You don’t have access to Payment settings.');
        }

        return Guard::id();
    }
}
