<?php

namespace App\Controllers\Admin;

use App\Services\AdminAccess\Guard;
use App\Services\Coins\CoinException;
use App\Services\Coins\Settings;
use App\Services\Coins\Shop;
use App\Services\Coins\Wallet;
use App\Services\Payment\Audit;
use Vayu\Database\DB;
use Vayu\Exceptions\HttpException;
use Vayu\Http\Request;
use Vayu\Http\Response;
use Vayu\Validation\ValidationException;

/**
 * Admin ▸ Coins (docs/coins.md).
 *
 *   GET  /admin/coins                    report + settings + milestone tiers      (settings.payment)
 *   POST /admin/coins/settings | /milestones
 *   GET  /admin/coins/rewards            coin shop: list + form (?edit=ID|new)      (settings.payment)
 *   POST /admin/coins/rewards[/{id}]
 *   GET  /admin/coins/wallets[?q=]       customers with coins                       (payments.view)
 *   GET  /admin/coins/wallets/{id}       one customer's ledger; POST …/adjust (+/− with a reason, settings.payment)
 */
class CoinController
{
    public function index(): Response
    {
        self::need('settings.payment');
        $now = date('Y-m-d H:i:s');
        $report = [
            'outstanding' => (int) (DB::selectOne("SELECT COALESCE(SUM(remaining), 0) AS c FROM coin_lots WHERE status = 'active' AND (expires_at IS NULL OR expires_at > ?)", [$now])['c'] ?? 0),
            'pending' => (int) (DB::selectOne("SELECT COALESCE(SUM(remaining), 0) AS c FROM coin_lots WHERE status = 'active' AND available_at > ?", [$now])['c'] ?? 0),
            'paid_left' => (int) (DB::selectOne("SELECT COALESCE(SUM(remaining), 0) AS c FROM coin_lots WHERE status = 'active' AND kind = 'paid'")['c'] ?? 0),
            'issued' => (int) (DB::selectOne("SELECT COALESCE(SUM(coins), 0) AS c FROM coin_ledger WHERE type IN ('earn', 'buy', 'adjust') AND coins > 0")['c'] ?? 0),
            'used' => (int) (DB::selectOne("SELECT COALESCE(SUM(-coins), 0) AS c FROM coin_ledger WHERE type IN ('spend', 'redeem')")['c'] ?? 0),
            'expired' => (int) (DB::selectOne("SELECT COALESCE(SUM(-coins), 0) AS c FROM coin_ledger WHERE type = 'expire'")['c'] ?? 0),
            'sold' => (float) (DB::selectOne("SELECT COALESCE(SUM(received), 0) AS s FROM coin_orders WHERE status = 'paid'")['s'] ?? 0),
            'referrals' => (int) DB::table('coin_referrals')->where('status', 'rewarded')->count(),
            'wallets' => (int) (DB::selectOne('SELECT COUNT(DISTINCT customer_id) AS n FROM coin_lots WHERE remaining > 0')['n'] ?? 0),
        ];

        return view('admin.coins.index', [
            's' => Settings::all(),
            'milestones' => Settings::milestones(),
            'report' => $report,
            'history' => Audit::history('coin_settings', 15),
            'purchases' => DB::select('SELECT co.*, c.name, c.phone FROM coin_orders co JOIN customers c ON c.id = co.customer_id
                WHERE co.status <> \'open\' ORDER BY CASE co.status WHEN \'submitted\' THEN 0 ELSE 1 END, co.id DESC LIMIT 30'),
            'top' => DB::select("SELECT c.id, c.name, c.phone, SUM(l.remaining) AS coins FROM coin_lots l JOIN customers c ON c.id = l.customer_id
                WHERE l.status = 'active' AND l.remaining > 0 GROUP BY c.id, c.name, c.phone ORDER BY coins DESC LIMIT 10"),
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $by = self::need('settings.payment');
        try {
            $changed = Settings::save((array) $request->input(), $by);
        } catch (ValidationException $e) {
            session()->flash('error', 'Please check the highlighted settings.');
            session()->flash('__errors', $e->errors());
            session()->flashInput((array) $request->input());

            return redirect((string) route('admin.coins'));
        }
        session()->flash($changed ? 'success' : 'info', $changed ? 'Coin settings saved.' : 'Nothing changed.');

        return redirect((string) route('admin.coins'));
    }

    public function saveMilestones(Request $request): Response
    {
        $by = self::need('settings.payment');
        try {
            Settings::saveMilestones(array_values((array) $request->input('milestones', [])), $by);
            session()->flash('success', 'Milestones saved.');
        } catch (ValidationException $e) {
            session()->flash('error', implode(' ', array_unique(array_merge(...array_values($e->errors())))));
        }

        return redirect((string) route('admin.coins') . '#milestones');
    }

    public function rewards(Request $request): Response
    {
        self::need('settings.payment');
        $edit = (string) $request->query('edit', '');

        return view('admin.coins.rewards', [
            'rewards' => Shop::rewards(true),
            'edit' => $edit === 'new' ? [] : ($edit !== '' ? Shop::reward((int) $edit) : null),
            'redeemed' => array_column(DB::select('SELECT reward_id, COUNT(*) AS n FROM coin_vouchers GROUP BY reward_id'), 'n', 'reward_id'),
        ]);
    }

    public function saveReward(Request $request, ?string $id = null): Response
    {
        $by = self::need('settings.payment');
        try {
            $rid = Shop::save($id !== null ? (int) $id : null, (array) $request->input(), $by);
        } catch (ValidationException $e) {
            session()->flash('__errors', $e->errors());
            session()->flashInput((array) $request->input());

            return redirect((string) route('admin.coins.rewards') . '?edit=' . ($id ?? 'new'));
        }
        session()->flash('success', 'Reward saved.');

        return redirect((string) route('admin.coins.rewards') . '#r' . $rid);
    }

    public function wallets(Request $request): Response
    {
        self::need('payments.view');
        $q = trim((string) $request->query('q', ''));
        $where = '';
        $bind = [];
        if ($q !== '') {
            $like = '%' . mb_strtolower(str_replace(['%', '_'], '', $q)) . '%';
            $where = ' WHERE LOWER(c.name) LIKE ? OR c.phone LIKE ?';
            $bind = [$like, '%' . preg_replace('/\D/', '', $q) . '%'];
        }
        $rows = DB::select("SELECT c.id, c.name, c.phone, COALESCE(SUM(CASE WHEN l.status = 'active' THEN l.remaining ELSE 0 END), 0) AS coins,
            COALESCE(SUM(CASE WHEN l.kind = 'paid' AND l.status = 'active' THEN l.remaining ELSE 0 END), 0) AS paid, MAX(l.created_at) AS last_at
            FROM coin_lots l JOIN customers c ON c.id = l.customer_id" . $where . ' GROUP BY c.id, c.name, c.phone ORDER BY last_at DESC LIMIT 200', $bind);

        return view('admin.coins.wallets', ['rows' => $rows, 'q' => $q, 'customer' => null]);
    }

    public function wallet(string $id): Response
    {
        self::need('payments.view');
        $c = DB::selectOne('SELECT id, name, phone FROM customers WHERE id = ?', [(int) $id]);
        if ($c === null) {
            throw new HttpException(404, 'Customer not found.');
        }

        return view('admin.coins.wallets', [
            'customer' => $c, 'balance' => Wallet::balance((int) $c['id']), 'ledger' => Wallet::history((int) $c['id'], 300),
            'vouchers' => Shop::vouchers((int) $c['id']), 'referrals' => \App\Services\Coins\Referrals::list((int) $c['id']),
            'rows' => [], 'q' => '',
        ]);
    }

    public function adjust(Request $request, string $id): Response
    {
        $by = self::need('settings.payment');
        try {
            Wallet::adjust((int) $id, (int) str_replace([',', ' '], '', (string) $request->input('coins', '0')), (string) $request->input('reason', ''), $by,
                $request->input('kind') === 'paid' ? 'paid' : 'promo');
            session()->flash('success', 'Wallet updated.');
        } catch (CoinException $e) {
            session()->flash('error', $e->getMessage());
        }

        return redirect((string) route('admin.coins.wallet', ['id' => $id]));
    }

    /** The admin's id; 403 without the permission. */
    private static function need(string $perm): ?int
    {
        if (!Guard::can($perm)) {
            throw new HttpException(403, 'You don’t have access to Coins.');
        }

        return Guard::id();
    }
}
