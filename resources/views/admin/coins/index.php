<?php
/**
 * Admin ▸ Coins ▸ Settings & report (docs/coins.md).
 *
 * @var array<string,mixed> $s @var list<array> $milestones @var array<string,int|float> $report @var list<array> $history
 * @var list<array> $purchases coin buy requests (to verify first) @var list<array> $top customers holding the most coins
 */
$active = 'coins';
$title = 'Coins';
$coinTab = 'settings';
$v = static fn(string $k): string => (string) old($k, is_bool($s[$k]) ? ($s[$k] ? '1' : '') : $s[$k]);
$on = static fn(string $k): bool => old('value_per_100') !== null ? (bool) old($k) : (bool) $s[$k];
$err = static fn(string $k): string => error($k) !== null ? '<div class="err">' . e((string) error($k)) . '</div>' : '';
$n = static fn($x): string => number_format((float) $x);
$worth = static fn(int $c): string => \App\Services\Order\Money::inr(\App\Services\Coins\Wallet::value($c), 0);
$field = static function (string $k, string $label, string $hint = '', string $suffix = '') use ($v, $err): string {
    return '<div class="field"><label for="c_' . $k . '">' . e($label) . '</label><div style="display:flex;align-items:center;gap:8px"><input id="c_' . $k . '" name="' . $k . '" inputmode="decimal" maxlength="12" style="max-width:160px" value="' . e($v($k)) . '">'
        . ($suffix !== '' ? '<span class="muted text-sm">' . e($suffix) . '</span>' : '') . '</div>' . ($hint !== '' ? '<div class="hint">' . e($hint) . '</div>' : '') . $err($k) . '</div>';
};
include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><h1>Coins<span style="color:#dca71f">.</span></h1>
    <p class="text-sm muted" style="margin:4px 0 0">Store credit customers earn, buy and spend on this website only. Coins are a payment at checkout: the order, GST and invoice don’t change.</p></div>
</div>
<?php include __DIR__ . '/_tabs.php'; ?>

<div class="statstrip">
  <div class="stat glass"><span class="metric-icon" style="background:#fff0d6;color:#a2632a"><i data-lucide="coins"></i></span><div><small>Usable in wallets</small><b><?= $n($report['outstanding'] - $report['pending']) ?></b><em>= <?= $worth($report['outstanding'] - $report['pending']) ?> you owe in coins · <?= $n($report['wallets']) ?> customers</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#e4f4e9;color:#267a55"><i data-lucide="clock-3"></i></span><div><small>Waiting (return window)</small><b><?= $n($report['pending']) ?></b><em>usable after <?= (int) $s['hold_days'] ?> days</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#e3eefc;color:#2f5f9e"><i data-lucide="wallet"></i></span><div><small>Coins sold</small><b><?= \App\Services\Order\Money::inr($report['sold'], 0) ?></b><em><?= $n($report['paid_left']) ?> bought coins still unspent</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#efe7f6;color:#6f4a92"><i data-lucide="arrow-left-right"></i></span><div><small>Issued · used · expired</small><b><?= $n($report['issued']) ?></b><em><?= $n($report['used']) ?> used · <?= $n($report['expired']) ?> expired · <?= $n($report['referrals']) ?> referrals paid</em></div></div>
</div>

<div class="grid2" style="margin-top:18px;align-items:start">
  <section class="card" id="purchases">
    <div class="card-h"><div><div class="eyebrow">Buy requests</div><h3>Coin purchases</h3></div><a class="linkbtn" href="<?= route('admin.payments') ?>?tab=verify">Verify in Payments <i data-lucide="arrow-right"></i></a></div>
    <div class="tablewrap" style="border:0;margin-top:8px"><table class="data"><thead><tr><th>Customer</th><th class="r">Coins</th><th class="r">Pays</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($purchases as $p): ?><tr><td><a class="ord-no" href="<?= route('admin.coins.wallet', ['id' => $p['customer_id']]) ?>"><b><?= e((string) $p['name']) ?></b></a><small class="block muted text-xs"><?= e((string) $p['number']) ?> · <?= e(date('j M, g:i a', strtotime((string) $p['created_at']))) ?></small></td>
        <td class="r"><?= $n((int) $p['coins'] + (int) $p['bonus_coins']) ?></td><td class="r"><?= \App\Services\Order\Money::inr($p['total'], 0) ?></td>
        <td><?= ['submitted' => '<span class="ord-st ord-amber">To verify</span>', 'paid' => '<span class="ord-st ord-green">Added</span>', 'rejected' => '<span class="ord-st ord-red">Rejected</span>', 'expired' => '<span class="ord-st ord-grey">Not paid</span>'][$p['status']] ?? e((string) $p['status']) ?></td></tr><?php endforeach; ?>
      <?php if (!$purchases): ?><tr><td colspan="4" class="muted">No coin purchases yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <section class="card">
    <div class="card-h"><div><div class="eyebrow">Top wallets</div><h3>Customers holding the most coins</h3></div><a class="linkbtn" href="<?= route('admin.coins.wallets') ?>">All wallets <i data-lucide="arrow-right"></i></a></div>
    <div class="tablewrap" style="border:0;margin-top:8px"><table class="data"><thead><tr><th>Customer</th><th class="r">Coins</th><th class="r">Worth</th></tr></thead><tbody>
      <?php foreach ($top as $t): ?><tr><td><a class="ord-no" href="<?= route('admin.coins.wallet', ['id' => $t['id']]) ?>"><b><?= e((string) $t['name']) ?></b></a><small class="block muted text-xs"><?= e(\App\Services\Customer\Phone::format((string) $t['phone'])) ?></small></td><td class="r"><b><?= $n($t['coins']) ?></b></td><td class="r"><?= $worth((int) $t['coins']) ?></td></tr><?php endforeach; ?>
      <?php if (!$top): ?><tr><td colspan="3" class="muted">No coins in wallets yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
</div>

<form method="post" action="<?= route('admin.coins.settings') ?>" class="stack" style="gap:16px;margin-top:18px">
  <?= csrf_field() ?>
  <section class="card">
    <div class="card-h"><div><div class="eyebrow">Basics</div><h3>Value and limits</h3></div><?= $s['enabled'] ? '<span class="ord-st ord-green">On</span>' : '<span class="ord-st ord-grey">Off</span>' ?></div>
    <div class="stack" style="margin-top:12px">
      <label class="checkline"><input type="checkbox" name="enabled" value="1"<?= $on('enabled') ? ' checked' : '' ?>> Coins are on (Wallet tab, checkout, rewards)</label>
      <div class="grid2">
        <div class="field"><label for="c_name">Name customers see</label><input id="c_name" name="name" maxlength="40" value="<?= e($v('name')) ?>"></div>
        <div class="field"><label for="c_value_per_100">Value of 100 coins (₹) *</label><input id="c_value_per_100" name="value_per_100" inputmode="decimal" maxlength="8" style="max-width:160px" value="<?= e($v('value_per_100')) ?>"><div class="hint">10 → 100 coins = ₹10. A new value applies to new checkouts only; past orders keep theirs.</div><?= $err('value_per_100') ?></div>
      </div>
      <div class="grid2">
        <?= $field('max_percent', 'Coins can pay at most', 'Share of the order total.', '% of an order') ?>
        <?= $field('min_redeem', 'Smallest balance that can be used', '', 'coins') ?>
      </div>
      <div class="grid2">
        <?= $field('promo_expiry_days', 'Free coins expire after', '0 = never. Bought coins never expire.', 'days') ?>
        <?= $field('hold_days', 'Rewards become usable', 'After delivery, so a return can take them back.', 'days after delivery') ?>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="card-h"><div><div class="eyebrow">Earning</div><h3>Coins back, welcome, streak</h3></div></div>
    <div class="stack" style="margin-top:12px">
      <div class="grid2">
        <?= $field('earn_percent', 'Coins back on every delivered order', 'Worked out on the part paid in money. 0 = off.', '% of the order') ?>
        <?= $field('welcome_coins', 'Welcome coins on sign-up', '0 = none.', 'coins') ?>
      </div>
      <label class="checkline"><input type="checkbox" name="streak_enabled" value="1"<?= $on('streak_enabled') ? ' checked' : '' ?>> Monthly streak bonus</label>
      <div class="grid2">
        <?= $field('streak_months', 'An order delivered every month for', '', 'months in a row') ?>
        <?= $field('streak_coins', 'Bonus', 'Paid again every time the streak reaches another full run.', 'coins') ?>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="card-h"><div><div class="eyebrow">Share & earn</div><h3>Referrals</h3></div></div>
    <div class="stack" style="margin-top:12px">
      <label class="checkline"><input type="checkbox" name="referral_enabled" value="1"<?= $on('referral_enabled') ? ' checked' : '' ?>> Customers can invite friends (link + QR)</label>
      <div class="grid2">
        <?= $field('referrer_coins', 'The customer who shared gets', '', 'coins') ?>
        <?= $field('referred_coins', 'The new friend gets', '', 'coins') ?>
      </div>
      <?= $field('referral_min_order', 'Friend’s first order must be at least', 'Paid when that order is delivered.', '₹') ?>
    </div>
  </section>

  <section class="card">
    <div class="card-h"><div><div class="eyebrow">Buy coins</div><h3>Customers paying for coins</h3></div></div>
    <div class="stack" style="margin-top:12px">
      <label class="checkline"><input type="checkbox" name="buy_enabled" value="1"<?= $on('buy_enabled') ? ' checked' : '' ?>> Customers can buy coins (UPI, verified under Payments ▸ To verify)</label>
      <div class="grid2">
        <?= $field('buy_min', 'Smallest purchase', '', '₹') ?>
        <?= $field('buy_max', 'Largest purchase', '', '₹') ?>
      </div>
      <div class="field"><label>Packs (amount ₹ · bonus %)</label>
        <div style="display:flex;flex-wrap:wrap;gap:10px">
          <?php $packs = (array) $s['buy_packs']; for ($i = 0; $i < 4; $i++): $p = $packs[$i] ?? ['amount' => '', 'bonus' => '']; ?>
          <span style="display:flex;gap:6px;align-items:center"><input name="packs[<?= $i ?>][amount]" inputmode="numeric" placeholder="₹" style="width:100px" value="<?= e((string) $p['amount']) ?>"><input name="packs[<?= $i ?>][bonus]" inputmode="numeric" placeholder="%" style="width:64px" value="<?= e((string) $p['bonus']) ?>"></span>
          <?php endfor; ?>
        </div><div class="hint">Bonus coins on a pack are free coins (they expire like rewards).</div></div>
      <label class="checkline"><input type="checkbox" name="buy_gst" value="1"<?= $on('buy_gst') ? ' checked' : '' ?>> Charge GST on buying coins</label>
      <?= $field('buy_gst_rate', 'GST rate', 'Ask your CA first. Under CBIC circular 243/37/2024 vouchers are taxed when the goods are supplied — GST on the purchase too would tax the customer twice. Off is the recommended default.', '%') ?>
    </div>
  </section>
  <div><button class="btn gold" type="submit"><i data-lucide="check" style="width:16px"></i>Save coin settings</button></div>
</form>

<section class="card" id="milestones" style="margin-top:18px">
  <div class="card-h"><div><div class="eyebrow">Spend milestones</div><h3>Lifetime spend tiers</h3><span class="text-xs muted">Delivered orders, less returns. Each tier is paid once per customer.</span></div></div>
  <form method="post" action="<?= route('admin.coins.milestones') ?>" class="stack" style="margin-top:12px">
    <?= csrf_field() ?>
    <div class="tablewrap" style="border:0"><table class="data"><thead><tr><th>Name</th><th>Total spend (₹)</th><th>Coins</th><th>On</th></tr></thead><tbody>
    <?php $rows = $milestones; for ($i = 0; $i < 2; $i++) { $rows[] = ['id' => 0, 'name' => '', 'threshold' => '', 'coins' => '', 'is_active' => 1]; } ?>
    <?php foreach ($rows as $i => $m): ?>
      <tr><td><input type="hidden" name="milestones[<?= $i ?>][id]" value="<?= (int) $m['id'] ?>"><input name="milestones[<?= $i ?>][name]" maxlength="40" value="<?= e((string) $m['name']) ?>" placeholder="e.g. Platinum"></td>
        <td><input name="milestones[<?= $i ?>][threshold]" inputmode="decimal" value="<?= $m['threshold'] !== '' ? e(rtrim(rtrim(number_format((float) $m['threshold'], 2, '.', ''), '0'), '.')) : '' ?>"></td>
        <td><input name="milestones[<?= $i ?>][coins]" inputmode="numeric" value="<?= e((string) $m['coins']) ?>"></td>
        <td><input type="checkbox" name="milestones[<?= $i ?>][is_active]" value="1"<?= (int) $m['is_active'] ? ' checked' : '' ?>></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div><button class="btn gold" type="submit">Save milestones</button></div>
  </form>
</section>

<?php if ($history): ?>
<section class="card" style="margin-top:18px">
  <div class="card-h"><div><div class="eyebrow">Audit log</div><h3>Change history</h3></div></div>
  <div class="tablewrap" style="border:0;margin-top:8px"><table class="data"><thead><tr><th>When</th><th>Changes</th></tr></thead><tbody>
    <?php foreach ($history as $h): ?><tr><td class="whitespace-nowrap"><?= e(date('j M Y, g:i a', (int) strtotime((string) $h['created_at']))) ?></td><td class="text-xs"><?php foreach ($h['changes'] as $k => $c): ?><span class="sc-line"><b><?= e((string) $k) ?></b> <?= e((string) ($c[0] ?? '') !== '' ? (string) $c[0] : '—') ?> → <?= e((string) ($c[1] ?? '') !== '' ? (string) $c[1] : '—') ?></span><?php endforeach; ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
<?php include __DIR__ . '/../partials/footer.php'; ?>
