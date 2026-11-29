<?php

namespace App\Controllers\Admin;

use App\Services\AdminAccess\Guard;
use App\Services\Delivery\DeliveryNotFound;
use App\Services\Delivery\DeliveryService as Delivery;
use App\Services\Order\OrderException;
use Vayu\Exceptions\HttpException;
use Vayu\Http\Request;
use Vayu\Http\Response;

/**
 * The delivery boy's phone screen (docs/delivery.md): To deliver · Load list · Delivered.
 * Sheets open server-side (?deliver=ID / ?fail=ID) so they work without JS; JS only adds the
 * code boxes, load ticks and photo shrinking. Every order goes through DeliveryService::findFor().
 */
class DeliveryController
{
    public function index(Request $request): Response
    {
        $uid = $this->uid();
        $tab = in_array($request->query('tab'), ['todo', 'load', 'done'], true) ? (string) $request->query('tab') : 'todo';
        $orders = Delivery::myOrders($uid);
        $done = Delivery::doneOn($uid);
        $byId = array_column($orders, null, 'id');
        $sheet = null;
        foreach (['deliver', 'fail'] as $k) {
            $id = (int) $request->query($k, 0);
            if ($id && isset($byId[$id]) && $byId[$id]['is_lead']) {
                $sheet = ['kind' => $k, 'order' => $byId[$id]];
            }
        }

        return view('admin.delivery.index', [
            'me' => Guard::user(),
            'tab' => $tab,
            'orders' => $orders,
            'load' => Delivery::loadList($orders),
            'done' => $done,
            'sheet' => $sheet,
            'reasons' => Delivery::FAIL_REASONS,
            'today' => Delivery::today(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function delivered(Request $request, string $id): Response
    {
        $uid = $this->uid();
        $oid = (int) $id;
        $this->guardLead($oid, $uid);
        try {
            $attempt = Delivery::markDelivered($oid, $uid, (string) $request->input('otp', ''), (string) $request->input('note', ''));
        } catch (OrderException $e) {
            session()->flash('error', $e->getMessage());

            return redirect(route('admin.delivery') . '?deliver=' . $oid);
        }
        $warn = $this->photos($request, $oid, $attempt, $uid);
        session()->flash('success', 'Delivered ✓');
        if ($warn) {
            session()->flash('warning', implode(' ', $warn));
        }

        return redirect(route('admin.delivery'));
    }

    public function failed(Request $request, string $id): Response
    {
        $uid = $this->uid();
        $oid = (int) $id;
        $this->guardLead($oid, $uid);
        try {
            $attempt = Delivery::markFailed($oid, $uid, (string) $request->input('reason', ''), (string) $request->input('note', ''));
        } catch (OrderException $e) {
            session()->flash('error', $e->getMessage());

            return redirect(route('admin.delivery') . '?fail=' . $oid);
        }
        $warn = $this->photos($request, $oid, $attempt, $uid);
        session()->flash('success', 'The office has been told.');
        if ($warn) {
            session()->flash('warning', implode(' ', $warn));
        }

        return redirect(route('admin.delivery'));
    }

    /** photo1..photo3 (the framework parses one file per input name). @return list<string> warnings */
    private function photos(Request $request, int $orderId, int $attemptId, int $uid): array
    {
        $warn = [];
        for ($i = 1; $i <= Delivery::MAX_PHOTOS; $i++) {
            $m = Delivery::addPhoto($orderId, $attemptId, $uid, $request->file('photo' . $i));
            if ($m !== null) {
                $warn[] = $m;
            }
        }

        return $warn;
    }

    private function guardLead(int $orderId, int $uid): void
    {
        try {
            Delivery::findFor($orderId, $uid, true);
        } catch (DeliveryNotFound $e) {
            throw new HttpException(404, $e->getMessage());
        }
    }

    private function uid(): int
    {
        $id = Guard::id();
        if ($id === null || !Guard::can('delivery.view')) {
            throw new HttpException(403, 'You don’t have access to the delivery screen.');
        }

        return $id;
    }
}
