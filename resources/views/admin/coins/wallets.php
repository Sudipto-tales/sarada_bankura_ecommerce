<?php
/**
 * Admin ▸ Coins ▸ Customer wallets (docs/coins.md): list, or one customer's ledger + adjust.
 *
 * @var list<array> $rows @var string $q @var array|null $customer @var array $balance @var list<array> $ledger @var list<array> $vouchers @var list<array> $referrals
 */
use App\Services\Customer\Phone;

$active = 'coins';
$title = $customer ? 'Wallet · ' . $customer['name'] : 'Customer wallets';
$coinTab = 'wallets';
$n = static fn($x): string => number_format((int) $x);
include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs"><a href="<?= route('admin.coins') ?>">Coins</a> <i data-lucide="chevron-right"></i> <?= $customer ? '<a href="' . route('admin.coins.wallets') . '">Customer wallets</a> <i data-lucide="chevron-right"></i> ' . e((string) $customer['name']) : 'Customer wallets' ?></div>
    <h1><?= e($customer ? (string) $customer['name'] : 'Customer wallets') ?><span style="color:#dca71f">.</span></h1>
    <?php if ($customer): ?><p class="text-sm muted" style="margin:4px 0 0"><?= e(Phone::format((string) $customer['phone'])) ?> · <a class="linkbtn" href="<?= route('admin.customers.show', ['id' => $customer['id']]) ?>">Customer page</a></p><?php endif; ?></div>
</div>
<?php include __DIR__ . '/_tabs.php'; ?>

<?php if (!$customer): ?>
<form method="get" style="margin-bottom:14px;display:flex;gap:8px"><input name="q" value="<?= e($q) ?>" placeholder="Name or mobile" style="max-width:280px"><button class="btn sm">Search</button></form>
<div class="card" style="padding:0"><div class="tablewrap" style="border:0;border-radius:24px"><table class="data">
  <thead><tr><th>Customer</th><th class="r">Coins</th><th class="r">Of which bought</th><th>Last change</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><b><?= e((string) $r['name']) ?></b><small class="block muted text-xs"><?= e(Phone::format((string) $r['phone'])) ?></small></td><td class="r"><b><?= $n($r['coins']) ?></b></td><td class="r"><?= $n($r['paid']) ?></td>
    <td><?= $r['last_at'] ? e(date('j M Y', strtotime((string) $r['last_at']))) : '' ?></td><td class="r"><a class="btn sm" href="<?= route('admin.coins.wallet', ['id' => $r['id']]) ?>">Open</a></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5"><div class="cu-empty"><span class="metric-icon"><i data-lucide="wallet"></i></span><b>No wallets yet</b><small>Customers get coins on delivered orders, referrals, milestones or by buying them.</small></div></td></tr><?php endif; ?>
  </tbody></table></div></div>
<?php else: ?>
<div class="statstrip">
  <div class="stat glass"><span class="metric-icon" style="background:#fff0d6;color:#a2632a"><i data-lucide="coins"></i></span><div><small>Usable</small><b><?= $n($balance['available']) ?></b><em>= <?= \App\Services\Order\Money::inr($balance['value']) ?></em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#e4f4e9;color:#267a55"><i data-lucide="clock-3"></i></span><div><small>Waiting</small><b><?= $n($balance['pending']) ?></b><em><?= $n($balance['held']) ?> held by an open payment</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#e3eefc;color:#2f5f9e"><i data-lucide="wallet"></i></span><div><small>Bought · free</small><b><?= $n($balance['paid']) ?></b><em><?= $n($balance['promo']) ?> free coins</em></div></div>
</div>
<?php if (\App\Services\AdminAccess\Guard::can('settings.payment')): ?>
<section class="card" style="margin-top:16px">
  <div class="card-h"><div><div class="eyebrow">Correction</div><h3>Add or take away coins</h3></div></div>
  <form method="post" action="<?= route('admin.coins.adjust', ['id' => $customer['id']]) ?>" class="grid2" style="margin-top:10px;align-items:end">
    <?= csrf_field() ?>
    <div class="field"><label>Coins (e.g. 500 or -500)</label><input name="coins" inputmode="numeric" required></div>
    <div class="field"><label>Reason (the customer sees it)</label><input name="reason" maxlength="255" required placeholder="e.g. Sorry for the late delivery"></div>
    <label class="checkline"><input type="checkbox" name="kind" value="paid"> Added coins never expire (like bought coins)</label>
    <div><button class="btn gold" type="submit">Save</button></div>
  </form>
</section>
<?php endif; ?>
<div class="card" style="padding:0;margin-top:16px"><div class="tablewrap" style="border:0;border-radius:24px"><table class="data">
  <thead><tr><th>When</th><th>What</th><th>Order</th><th class="r">Coins</th><th class="r">₹</th></tr></thead><tbody>
  <?php foreach ($ledger as $l): ?><tr><td class="whitespace-nowrap"><?= e(date('j M Y, g:i a', strtotime((string) $l['created_at']))) ?></td><td><b><?= e(ucfirst((string) $l['type'])) ?></b> <span class="muted text-xs"><?= e((string) $l['source']) ?></span><small class="block muted text-xs"><?= e((string) $l['note']) ?></small></td>
    <td><?= $l['order_id'] ? '<a class="ord-no" href="' . route('admin.orders.show', ['id' => $l['order_id']]) . '">' . e((string) $l['order_number']) . '</a>' : '' ?></td>
    <td class="r"><b style="color:<?= (int) $l['coins'] > 0 ? '#267a55' : 'inherit' ?>"><?= (int) $l['coins'] > 0 ? '+' : '' ?><?= $n($l['coins']) ?></b></td><td class="r"><?= \App\Services\Order\Money::inr($l['value']) ?></td></tr><?php endforeach; ?>
  <?php if (!$ledger): ?><tr><td colspan="5" class="muted">No coin activity.</td></tr><?php endif; ?>
  </tbody></table></div></div>
<?php if ($vouchers || $referrals): ?>
<div class="grid2" style="margin-top:16px">
  <section class="card"><div class="card-h"><h3>Vouchers</h3></div><ul class="text-sm" style="margin:8px 0 0;padding:0;list-style:none"><?php foreach ($vouchers as $v): ?><li style="padding:6px 0"><b><?= e((string) $v['title']) ?></b> · <?= e((string) $v['code']) ?> · <?= e((string) $v['status']) ?></li><?php endforeach; ?></ul></section>
  <section class="card"><div class="card-h"><h3>Friends referred</h3></div><ul class="text-sm" style="margin:8px 0 0;padding:0;list-style:none"><?php foreach ($referrals as $r): ?><li style="padding:6px 0"><b><?= e($r['name']) ?></b> · <?= e(\App\Services\Coins\Referrals::label($r)) ?><?= $r['coins'] && in_array($r['state'], ['paid', 'hold'], true) ? ' · +' . $n($r['coins']) : '' ?></li><?php endforeach; ?></ul></section>
</div>
<?php endif; ?>
<?php endif; ?>
<?php include __DIR__ . '/../partials/footer.php'; ?>
