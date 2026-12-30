<?php
/**
 * Sarada Coins wallet (docs/coins.md). One view, five sections:
 *   home     balance card, quick actions, milestones + streak, refer banner, coin shop rail, recent activity
 *   history  every + and −, coin purchases
 *   refer    QR + link + code, share, how it works, friends
 *   shop     rewards grid + my vouchers
 *   buy      packs + custom amount → payment window
 *
 * @var string $section @var bool $signedIn @var array|null $balance @var array<string,mixed> $s settings
 */
use App\Services\Coins\Wallet;

$section ??= 'home';
$coinName = (string) $s['name'];
$fmt = static fn($n): string => number_format((int) $n);
$per100 = (float) $s['value_per_100'];
$rate = '100 coins = ' . store_inr($per100);
$coin = static fn(string $size = 'w-5 h-5'): string => '<span class="coin ' . $size . '" aria-hidden="true"></span>';
$typeLabel = [
    'buy' => 'Bought', 'earn' => 'Earned', 'spend' => 'Paid with coins', 'refund' => 'Coins back', 'expire' => 'Expired',
    'adjust' => 'Adjustment', 'redeem' => 'Coin shop', 'void' => 'Taken back (returned)',
];
$srcIcon = [
    'buy' => 'wallet', 'cashback' => 'badge-percent', 'milestone' => 'trophy', 'streak' => 'flame', 'referral' => 'users', 'welcome' => 'party-popper',
    'order' => 'shopping-bag', 'refund' => 'undo-2', 'expire' => 'hourglass', 'adjust' => 'sliders-horizontal', 'shop' => 'gift', 'bonus' => 'sparkles', 'voucher' => 'ticket',
];
$tabs = [['/wallet', 'Wallet', 'home'], ['/wallet/shop', 'Coin shop', 'shop'], ['/wallet/refer', 'Refer & earn', 'refer'], ['/wallet/history', 'History', 'history']];
if ($s['buy_enabled']) {
    array_splice($tabs, 1, 0, [['/wallet/buy', 'Buy coins', 'buy']]);
}
if (!$s['referral_enabled']) {
    $tabs = array_values(array_filter($tabs, fn ($t) => $t[2] !== 'refer'));
}
$activity = static function (array $rows) use ($typeLabel, $srcIcon, $fmt): string {
    $h = '';
    foreach ($rows as $r) {
        $plus = (int) $r['coins'] > 0;
        $h .= '<li class="flex items-center gap-3 py-3.5">'
            . '<span class="shrink-0 w-10 h-10 rounded-full grid place-items-center ' . ($plus ? 'bg-teal-50 text-teal' : 'bg-cream text-ink-500') . '">' . store_icon($srcIcon[$r['source'] ?? ''] ?? ($plus ? 'plus' : 'minus')) . '</span>'
            . '<span class="min-w-0 flex-1"><b class="block text-[14px] truncate">' . e((string) ($r['note'] ?: ($typeLabel[$r['type']] ?? $r['type']))) . '</b>'
            . '<span class="block text-[12px] text-ink-400">' . e($typeLabel[$r['type']] ?? $r['type']) . ' · ' . e(date('j M Y', strtotime((string) $r['created_at']))) . ($r['order_number'] ? ' · ' . e((string) $r['order_number']) : '') . '</span></span>'
            . '<b class="shrink-0 tabular-nums text-[15px] ' . ($plus ? 'text-teal' : 'text-ink') . '">' . ($plus ? '+' : '−') . $fmt(abs((int) $r['coins'])) . '</b></li>';
    }

    return $h;
};
$rewardCard = static function (array $r, ?array $balance, bool $signedIn) use ($fmt, $coin): string {
    $can = $balance !== null && $balance['available'] >= (int) $r['coins'];
    $img = $r['image'] ? store_img($r['image'], (string) $r['title'], 'absolute inset-0 w-full h-full object-cover')
        : '<span class="absolute inset-0 grid place-items-center bg-gradient-to-br from-teal to-teal-800 text-cream">' . store_icon($r['kind'] === 'gift' ? 'gift' : 'ticket-percent', '!w-10 !h-10') . '</span>';
    $sub = $r['kind'] === 'discount' ? store_inr($r['discount_value']) . ' off' . ((float) $r['min_order'] > 0 ? ' on ' . store_inr($r['min_order']) . '+' : '') : 'Free with your next order';
    $btn = !$signedIn ? '<a href="' . e(store_signin_url('/wallet/shop')) . '" class="btn btn-line !h-9 !px-3 text-[13px] w-full">Sign in</a>'
        : '<form method="post" action="' . e((string) route('store.wallet.redeem', ['id' => $r['id']])) . '" onsubmit="return confirm(\'Use ' . $fmt($r['coins']) . ' coins for this?\')">' . csrf_field()
        . '<button class="btn ' . ($can ? 'btn-dark' : 'btn-line') . ' !h-9 !px-3 text-[13px] w-full"' . ($can ? '' : ' disabled') . '>' . ($can ? 'Redeem' : 'Need ' . $fmt((int) $r['coins'] - (int) ($balance['available'] ?? 0)) . ' more') . '</button></form>';

    return '<article class="bg-white rounded-[20px] border border-ink/5 overflow-hidden flex flex-col">'
        . '<span class="relative block aspect-[4/3] bg-cream">' . $img
        . ($r['stock'] !== null && (int) $r['stock'] <= 5 ? '<span class="absolute top-2 left-2 text-[11px] font-bold bg-copper text-white rounded-md px-1.5 py-0.5">Only ' . (int) $r['stock'] . ' left</span>' : '') . '</span>'
        . '<div class="p-3 flex-1 flex flex-col gap-2"><div class="min-w-0"><h3 class="font-semibold text-[14px] leading-tight line-clamp-2">' . e((string) $r['title']) . '</h3>'
        . '<p class="text-[12px] text-ink-500 mt-0.5 truncate">' . e($sub) . '</p></div>'
        . '<p class="mt-auto flex items-center gap-1.5 font-bold text-[15px]">' . $coin('w-4 h-4') . $fmt($r['coins']) . '</p>' . $btn . '</div></article>';
};
?>
<div class="wrap pt-6 pb-16">
  <div class="flex flex-wrap items-end justify-between gap-3">
    <div><p class="eyebrow"><?= e($coinName) ?></p><h1 class="font-display text-[34px] sm:text-[42px] leading-tight tracking-tight">Your <span class="accent">wallet</span></h1></div>
    <?php if ($signedIn): ?><p class="text-[13px] text-ink-500"><?= e($rate) ?> · only on this website</p><?php endif; ?>
  </div>

  <?php if ($signedIn): ?>
  <nav class="mt-5 flex gap-2 overflow-x-auto no-scrollbar -mx-1 px-1" aria-label="Wallet">
    <?php foreach ($tabs as [$href, $label, $key]): $on = $key === $section; ?>
    <a href="<?= e(store_url($href)) ?>" class="shrink-0 h-10 px-4 rounded-full text-[13.5px] font-semibold grid place-items-center <?= $on ? 'bg-ink text-cream' : 'bg-white border border-ink/10 hover:border-ink/30' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>

<?php if ($section === 'home'): ?>
  <?php if (!$signedIn): ?>
  <section class="mt-6 rounded-[28px] wallet-card text-cream p-7 sm:p-10 overflow-hidden relative">
    <div class="relative max-w-xl">
      <p class="flex items-center gap-2 text-cream/70 text-[13px] font-semibold uppercase tracking-[.14em]"><?= $coin('w-5 h-5') ?> <?= e($coinName) ?></p>
      <h2 class="font-display text-[32px] sm:text-[40px] leading-tight mt-3">Shop, share and earn coins. Pay with them here.</h2>
      <p class="text-cream/80 mt-3 text-[15px]"><?= e($rate) ?>. Get coins back on every order, bonus coins at spend milestones and for every friend you bring.</p>
      <a href="<?= e(store_signin_url('/wallet', 'up')) ?>" class="btn bg-[#E9C46A] text-ink hover:bg-[#f0cf7a] mt-6">Create account to start earning</a>
      <a href="<?= e(store_signin_url('/wallet')) ?>" class="btn text-cream underline-offset-4 hover:underline mt-6">Sign in</a>
    </div>
  </section>
  <section class="mt-6 grid sm:grid-cols-3 gap-3">
    <?php foreach ([['badge-percent', 'Coins on every order', ((float) $s['earn_percent'] > 0 ? rtrim(rtrim(number_format((float) $s['earn_percent'], 2), '0'), '.') . '% of every delivered order comes back as coins.' : 'Earn coins at spend milestones.')],
                   ['trophy', 'Milestones & streaks', 'Spend ₹10,000, ₹1 lakh, ₹10 lakh — each tier unlocks bonus coins. Order ' . (int) $s['streak_months'] . ' months in a row for more.'],
                   ['users', 'Refer friends', 'Share your link or QR. When a friend’s first order is delivered, you both get coins.']] as [$i, $t, $d]): ?>
    <div class="bg-white rounded-[22px] border border-ink/5 p-5"><span class="w-11 h-11 rounded-2xl bg-teal-50 text-teal grid place-items-center"><?= store_icon($i) ?></span><h3 class="font-semibold mt-3"><?= e($t) ?></h3><p class="text-[13.5px] text-ink-500 mt-1"><?= e($d) ?></p></div>
    <?php endforeach; ?>
  </section>
  <?php else: $b = $balance; $p = $progress; ?>
  <section class="mt-5 grid lg:grid-cols-[1.25fr,1fr] gap-4 items-stretch">
    <div class="rounded-[28px] wallet-card text-cream p-6 sm:p-8 relative overflow-hidden">
      <p class="flex items-center gap-2 text-cream/70 text-[12.5px] font-semibold uppercase tracking-[.14em]"><?= e($coinName) ?> balance</p>
      <p class="mt-3 flex items-center gap-3"><?= $coin('w-10 h-10') ?><span class="font-display text-[52px] leading-none tabular-nums" data-wallet-balance><?= $fmt($b['available']) ?></span></p>
      <p class="mt-2 text-cream/80 text-[15px]">Worth <b class="text-cream"><?= e(store_inr($b['value'])) ?></b> on your next order</p>
      <div class="mt-5 flex flex-wrap gap-2 text-[12.5px]">
        <?php if ($b['pending'] > 0): ?><span class="rounded-full bg-white/10 px-3 py-1.5"><?= store_icon('clock-3', '!w-3.5 !h-3.5 inline -mt-0.5') ?> <?= $fmt($b['pending']) ?> on the way<?= $b['next_pending'] ? ' · usable ' . e(date('j M', strtotime((string) $b['next_pending']))) : '' ?></span><?php endif; ?>
        <?php if ($b['held'] > 0): ?><span class="rounded-full bg-white/10 px-3 py-1.5"><?= $fmt($b['held']) ?> held for a payment</span><?php endif; ?>
        <?php if ($b['expiring']): ?><span class="rounded-full bg-[#E9C46A]/20 text-[#F3D98B] px-3 py-1.5"><?= $fmt($b['expiring']['coins']) ?> expire on <?= e(date('j M', strtotime((string) $b['expiring']['date']))) ?></span><?php endif; ?>
        <span class="rounded-full bg-white/10 px-3 py-1.5">Earned <?= $fmt($totals['earned']) ?> · used <?= $fmt($totals['used']) ?></span>
      </div>
    </div>
    <div class="grid grid-cols-4 lg:grid-cols-2 gap-2.5">
      <?php $acts = [];
      if ($s['buy_enabled']) { $acts[] = ['/wallet/buy', 'plus-circle', 'Buy coins']; }
      if ($s['referral_enabled']) { $acts[] = ['/wallet/refer', 'qr-code', 'Refer & earn']; }
      $acts[] = ['/wallet/shop', 'gift', 'Coin shop'];
      $acts[] = ['/wallet/history', 'receipt-text', 'History'];
      foreach ($acts as [$href, $icon, $label]): ?>
      <a href="<?= e(store_url($href)) ?>" class="bg-white rounded-[22px] border border-ink/5 p-3 sm:p-4 flex flex-col lg:flex-row items-center lg:items-center gap-2 lg:gap-3 text-center lg:text-left hover:border-teal/40 transition">
        <span class="w-12 h-12 rounded-full bg-teal-50 text-teal grid place-items-center shrink-0"><?= store_icon($icon) ?></span>
        <span class="text-[12px] sm:text-[14px] font-semibold leading-tight"><?= e($label) ?></span>
      </a>
      <?php endforeach; ?>
    </div>
  </section>

  <?php if ($vouchers): ?>
  <section class="mt-4 rounded-[22px] bg-[#FBEFD5] border border-[#E9C46A]/40 p-4 flex flex-wrap items-center gap-3">
    <?= store_icon('ticket', 'text-[#8a6a35]') ?><p class="flex-1 min-w-[200px] text-[14px]"><b><?= count($vouchers) ?> voucher<?= count($vouchers) === 1 ? '' : 's' ?> ready</b> — <?= e(implode(', ', array_map(fn ($v) => (string) $v['title'], array_slice($vouchers, 0, 3)))) ?>. Pick them at checkout.</p>
    <a href="<?= e(store_url('/wallet/shop')) ?>#vouchers" class="btn btn-dark !h-10 !px-4 text-[13.5px]">My vouchers</a>
  </section>
  <?php endif; ?>

  <section class="mt-4 grid md:grid-cols-2 gap-4">
    <div class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6">
      <div class="flex items-center justify-between gap-3"><h2 class="font-semibold text-[16px] flex items-center gap-2"><?= store_icon('trophy', 'text-gold') ?> Spend milestones</h2><span class="text-[12.5px] text-ink-500"><?= e(store_inr($p['spent'])) ?> spent</span></div>
      <?php if ($p['next']): ?>
      <p class="text-[13.5px] text-ink-500 mt-2">Spend <b class="text-ink"><?= e(store_inr((float) $p['next']['threshold'] - $p['spent'])) ?></b> more to unlock <b class="text-ink"><?= e((string) $p['next']['name']) ?></b> · +<?= $fmt($p['next']['coins']) ?> coins</p>
      <?php else: ?><p class="text-[13.5px] text-teal font-semibold mt-2">Every milestone unlocked — thank you!</p><?php endif; ?>
      <div class="mt-3 h-2.5 rounded-full bg-cream overflow-hidden"><span class="block h-full rounded-full bg-gradient-to-r from-teal to-gold" style="width: <?= (int) $p['progress'] ?>%"></span></div>
      <ol class="mt-4 grid grid-cols-<?= max(1, min(4, count($p['tiers']))) ?> gap-2">
        <?php foreach (array_slice($p['tiers'], 0, 4) as $t): $got = in_array((int) $t['id'], $p['earned'], true) || $p['spent'] >= (float) $t['threshold']; ?>
        <li class="rounded-2xl p-2.5 text-center <?= $got ? 'bg-teal text-cream' : 'bg-cream-50 border border-ink/5' ?>">
          <span class="block text-[11px] font-bold uppercase tracking-wide <?= $got ? 'text-cream/70' : 'text-ink-400' ?>"><?= e((string) $t['name']) ?></span>
          <b class="block text-[13px] mt-0.5"><?= e(store_inr_short((float) $t['threshold'])) ?></b>
          <span class="block text-[11.5px] <?= $got ? 'text-cream/80' : 'text-ink-500' ?>">+<?= $fmt($t['coins']) ?></span>
        </li>
        <?php endforeach; ?>
      </ol>
    </div>
    <div class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6">
      <?php if ($s['streak_enabled']): $goal = max(2, (int) $p['streak_goal']); $cur = $p['streak'] % $goal; ?>
      <h2 class="font-semibold text-[16px] flex items-center gap-2"><?= store_icon('flame', 'text-copper') ?> Monthly streak</h2>
      <p class="text-[13.5px] text-ink-500 mt-2"><?= $p['streak'] > 0 ? '<b class="text-ink">' . (int) $p['streak'] . ' month' . ($p['streak'] === 1 ? '' : 's') . '</b> in a row. ' : '' ?>Get an order delivered <?= $goal ?> months in a row for +<?= $fmt($s['streak_coins']) ?> coins.</p>
      <div class="mt-4 flex gap-2"><?php for ($i = 1; $i <= $goal; $i++): $lit = $i <= $cur || ($cur === 0 && $p['streak'] > 0); ?>
        <span class="flex-1 h-14 rounded-2xl grid place-items-center <?= $lit ? 'bg-copper text-white' : 'bg-cream-50 border border-dashed border-ink/15 text-ink-400' ?>"><?= store_icon('flame') ?></span>
      <?php endfor; ?></div>
      <?php endif; ?>
      <?php if ($s['referral_enabled']): ?>
      <a href="<?= e(store_url('/wallet/refer')) ?>" class="mt-4 flex items-center gap-3 rounded-2xl bg-teal-50 p-3.5 hover:bg-teal-100 transition">
        <span class="w-10 h-10 rounded-full bg-teal text-cream grid place-items-center shrink-0"><?= store_icon('qr-code') ?></span>
        <span class="flex-1 min-w-0"><b class="block text-[14px]">Refer a friend, earn <?= $fmt($s['referrer_coins']) ?> coins</b><span class="block text-[12.5px] text-ink-500">They get <?= $fmt($s['referred_coins']) ?> coins on their first order</span></span><?= store_icon('chevron-right', 'text-teal') ?></a>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($signedIn && $breakdown): $names = ['buy' => ['Bought', 'wallet'], 'cashback' => ['Coins back on orders', 'badge-percent'], 'milestone' => ['Spend milestones', 'trophy'],
      'streak' => ['Monthly streaks', 'flame'], 'referral' => ['Friends you referred', 'users'], 'welcome' => ['Welcome bonus', 'party-popper'], 'bonus' => ['Pack bonus', 'sparkles'],
      'refund' => ['Coins returned', 'undo-2'], 'adjust' => ['From our team', 'heart-handshake'], 'voucher' => ['Unused vouchers', 'ticket'],
      'order' => ['Paid on orders', 'shopping-bag'], 'shop' => ['Coin shop rewards', 'gift'], 'expire' => ['Expired', 'hourglass'], 'void' => ['Taken back (returns)', 'package-x']]; ?>
  <section class="mt-4 grid md:grid-cols-2 gap-4" aria-label="Coins at a glance">
    <?php foreach ([['earned', 'Coins earned', 'text-teal', '+'], ['spent', 'Coins used', 'text-ink', '−']] as [$k, $label, $tone, $sign]): $rowsB = $breakdown[$k]; ?>
    <div class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6">
      <div class="flex items-center justify-between"><h2 class="font-semibold text-[16px]"><?= e($label) ?></h2><b class="tabular-nums <?= $tone ?>"><?= $sign . $fmt($breakdown[$k . '_total']) ?></b></div>
      <?php if ($rowsB): ?><ul class="mt-2 divide-y divide-ink/5"><?php foreach ($rowsB as $src => $c): [$nm, $ic] = $names[$src] ?? [ucfirst($src), 'circle']; ?>
        <li class="flex items-center gap-3 py-2.5"><span class="w-8 h-8 rounded-full bg-cream grid place-items-center <?= $tone ?>"><?= store_icon($ic, '!w-4 !h-4') ?></span><span class="flex-1 text-[14px]"><?= e($nm) ?></span><span class="text-[12px] text-ink-400"><?= e(store_inr(Wallet::value($c))) ?></span><b class="tabular-nums text-[14px] <?= $tone ?>"><?= $sign . $fmt($c) ?></b></li>
      <?php endforeach; ?></ul>
      <?php else: ?><p class="mt-2 text-[13.5px] text-ink-500"><?= $k === 'earned' ? 'Nothing yet — your first delivered order earns coins.' : 'You haven’t used any coins yet. Use them at checkout or in the coin shop.' ?></p><?php endif; ?>
    </div>
    <?php endforeach; ?>
  </section>
  <?php if ($code !== null): ?>
  <section class="mt-4 bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6 flex flex-wrap items-center gap-4">
    <span class="w-12 h-12 rounded-2xl bg-teal text-cream grid place-items-center shrink-0"><?= store_icon('qr-code') ?></span>
    <div class="flex-1 min-w-[200px]"><h2 class="font-semibold text-[16px]">Your invite code <span class="tracking-wide text-teal"><?= e($code) ?></span></h2>
      <p class="text-[13px] text-ink-500"><?= count($friends) ?> friend<?= count($friends) === 1 ? '' : 's' ?> joined · <?= count(array_filter($friends, fn ($f) => $f['status'] === 'rewarded')) ?> ordered · you earned <?= $fmt(array_sum(array_column($friends, 'coins'))) ?> coins</p></div>
    <a href="<?= e(store_url('/wallet/refer')) ?>" class="btn btn-dark !h-11">Show QR &amp; share</a>
  </section>
  <?php endif; ?>
  <?php endif; ?>

  <?php if ($rewards): ?>
  <section class="mt-8">
    <div class="flex items-end justify-between gap-3"><h2 class="font-display text-[26px]">Coin <span class="accent">shop</span></h2><a href="<?= e(store_url('/wallet/shop')) ?>" class="text-[13.5px] font-semibold text-teal">See all</a></div>
    <div class="mt-3 grid grid-flow-col auto-cols-[46%] sm:auto-cols-[30%] lg:auto-cols-[19%] gap-3 overflow-x-auto no-scrollbar snap-x pb-1">
      <?php foreach ($rewards as $r): ?><div class="snap-start flex"><?= $rewardCard($r, $balance, $signedIn) ?></div><?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($signedIn): ?>
  <section class="mt-8 bg-white rounded-[24px] border border-ink/5 px-5 sm:px-6 py-2">
    <div class="flex items-center justify-between pt-3"><h2 class="font-semibold text-[16px]">Recent activity</h2><a href="<?= e(store_url('/wallet/history')) ?>" class="text-[13px] font-semibold text-teal">All</a></div>
    <?php if ($history): ?><ul class="divide-y divide-ink/5"><?= $activity($history) ?></ul>
    <?php else: ?><p class="py-6 text-[14px] text-ink-500">No coins yet. Your first order earns some — or <?= $s['referral_enabled'] ? '<a class="text-teal font-semibold" href="' . e(store_url('/wallet/refer')) . '">invite a friend</a>' : 'check the coin shop' ?>.</p><?php endif; ?>
  </section>
  <?php endif; ?>
  <p class="mt-6 text-[12px] text-ink-400 max-w-3xl"><?= e($coinName) ?> can be used only on this website, can’t be exchanged for cash or moved to another account, and pay at most <?= (int) $s['max_percent'] ?>% of an order. Reward coins become usable <?= (int) $s['hold_days'] ?> days after delivery<?= (int) $s['promo_expiry_days'] > 0 ? ' and expire after ' . (int) $s['promo_expiry_days'] . ' days' : '' ?>; bought coins never expire.</p>

<?php elseif ($section === 'history'): ?>
  <section class="mt-6 grid lg:grid-cols-[1fr,320px] gap-4 items-start">
    <div class="bg-white rounded-[24px] border border-ink/5 px-5 sm:px-6 py-2">
      <?php if ($history): ?><ul class="divide-y divide-ink/5"><?= $activity($history) ?></ul><?php else: ?><p class="py-8 text-center text-ink-500">No coin activity yet.</p><?php endif; ?>
    </div>
    <aside class="space-y-4">
      <div class="rounded-[24px] wallet-card text-cream p-5"><p class="text-cream/70 text-[12px] uppercase tracking-[.14em] font-semibold">Balance</p><p class="mt-2 flex items-center gap-2"><?= $coin('w-7 h-7') ?><b class="font-display text-[34px] leading-none"><?= $fmt($balance['available']) ?></b></p><p class="text-cream/80 text-[13px] mt-1">= <?= e(store_inr($balance['value'])) ?></p></div>
      <?php if (!empty($purchases)): ?>
      <div class="bg-white rounded-[24px] border border-ink/5 p-5"><h3 class="font-semibold">Coin purchases</h3>
        <ul class="mt-2 divide-y divide-ink/5 text-[13.5px]"><?php foreach ($purchases as $c): ?><li class="py-2.5 flex justify-between gap-2"><span><?= e((string) $c['number']) ?><span class="block text-[12px] text-ink-400"><?= e(date('j M Y', strtotime((string) $c['created_at']))) ?> · <?= e(['submitted' => 'Being checked', 'paid' => 'Added', 'rejected' => 'Not received', 'expired' => 'Not paid'][$c['status']] ?? $c['status']) ?></span></span><b><?= e(store_inr($c['total'])) ?></b></li><?php endforeach; ?></ul>
      </div>
      <?php endif; ?>
    </aside>
  </section>

<?php elseif ($section === 'refer'): ?>
  <section class="mt-6 grid lg:grid-cols-[1fr,1fr] gap-4 items-start">
    <div class="rounded-[28px] wallet-card text-cream p-6 sm:p-8 text-center">
      <p class="text-cream/70 text-[12.5px] uppercase tracking-[.14em] font-semibold">Your invite</p>
      <h2 class="font-display text-[28px] leading-tight mt-2">Give <?= $fmt($s['referred_coins']) ?> coins, get <?= $fmt($s['referrer_coins']) ?></h2>
      <div class="mt-5 mx-auto w-[216px] h-[216px] rounded-[24px] bg-white p-4 grid place-items-center"><div id="referQr" data-url="<?= e($link) ?>" class="w-[184px] h-[184px]" role="img" aria-label="QR code of your invite link"></div></div>
      <p class="mt-4 text-cream/70 text-[12.5px]">Friends scan this, or open your link</p>
      <div class="mt-2 mx-auto max-w-sm flex items-center gap-2 rounded-2xl bg-white/10 p-1.5 pl-4">
        <span class="flex-1 min-w-0 truncate text-[14px] font-semibold tracking-wide" data-refer-code><?= e($code) ?></span>
        <button type="button" class="btn bg-white text-ink !h-10 !px-4 text-[13.5px]" data-copy="<?= e($link) ?>"><?= store_icon('copy') ?> <span>Copy link</span></button>
      </div>
      <div class="mt-4 flex flex-wrap justify-center gap-2">
        <a class="btn bg-[#25D366] text-white !h-11" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode('Get ' . $fmt($s['referred_coins']) . ' ' . $coinName . ' on your first order at ' . business('name') . ': ' . $link) ?>"><?= store_icon('message-circle') ?> WhatsApp</a>
        <button type="button" class="btn btn-line !border-white/30 text-cream !h-11" data-share="<?= e($link) ?>" data-share-text="<?= e('Get ' . $fmt($s['referred_coins']) . ' ' . $coinName . ' on your first order') ?>" hidden><?= store_icon('share-2') ?> Share</button>
      </div>
    </div>
    <div class="space-y-4">
      <div class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6">
        <h2 class="font-semibold text-[16px]">How it works</h2>
        <ol class="mt-3 space-y-3">
          <?php foreach ([['send', 'Share your link or QR', 'On WhatsApp, or let a friend scan it in the showroom.'],
                         ['user-plus', 'Your friend creates an account', 'From your link, within 30 days.'],
                         ['package-check', 'Their first order is delivered', 'Order of ' . store_inr($s['referral_min_order']) . ' or more. Coins are usable after ' . (int) $s['hold_days'] . ' days.']] as $i => [$ic, $t, $d]): ?>
          <li class="flex gap-3"><span class="w-9 h-9 rounded-full bg-teal-50 text-teal grid place-items-center shrink-0"><?= store_icon($ic) ?></span><span><b class="block text-[14px]"><?= $i + 1 ?>. <?= e($t) ?></b><span class="block text-[13px] text-ink-500"><?= e($d) ?></span></span></li>
          <?php endforeach; ?>
        </ol>
      </div>
    </div>
  </section>

  <?php
  // Your friends: who has earned you coins, who is on the way, who will not (Referrals::list states).
  $fGroups = ['earned' => ['paid', 'hold'], 'pending' => ['ordered', 'waiting'], 'none' => ['missed', 'void']];
  $fIn = fn (string $g) => array_values(array_filter($friends, fn ($f) => in_array($f['state'], $fGroups[$g], true)));
  $fTone = ['paid' => 'bg-teal-50 text-teal', 'hold' => 'bg-teal-50 text-teal', 'ordered' => 'bg-[#E6EEF9] text-[#2F5E9E]',
            'waiting' => 'bg-[#FBEFD5] text-[#8a6a35]', 'missed' => 'bg-ink/5 text-ink-500', 'void' => 'bg-[#FBE4DF] text-[#A3412E]'];
  $fIcon = ['paid' => 'circle-check', 'hold' => 'hourglass', 'ordered' => 'truck', 'waiting' => 'user-check', 'missed' => 'circle-minus', 'void' => 'undo-2'];
  ?>
  <section id="friends" class="mt-4 bg-white rounded-[24px] border border-ink/5 p-5 sm:p-6">
    <div class="flex flex-wrap items-end justify-between gap-2">
      <h2 class="font-semibold text-[16px]">Your friends <span class="text-ink-400 font-normal">(<?= count($friends) ?>)</span></h2>
      <p class="text-[12.5px] text-ink-500">You get <?= $fmt($s['referrer_coins']) ?> coins when a friend’s first order of <?= store_inr($s['referral_min_order']) ?>+ is delivered.</p>
    </div>
    <?php if ($friends): ?>
    <div class="mt-4 grid grid-cols-3 gap-2 sm:gap-3">
      <?php foreach ([['earned', 'Reward came', 'bg-teal-50', 'text-teal'], ['pending', 'Not yet', 'bg-[#FBEFD5]/60', 'text-[#8a6a35]'], ['none', 'No reward', 'bg-ink/[.04]', 'text-ink-500']] as [$g, $t, $bg, $fg]):
        $list = $fIn($g); ?>
      <div class="rounded-2xl <?= $bg ?> px-3 py-3 sm:px-4">
        <p class="text-[12px] font-semibold <?= $fg ?>"><?= e($t) ?></p>
        <p class="mt-0.5 font-display text-[26px] leading-none"><?= count($list) ?></p>
        <p class="mt-1 text-[11.5px] text-ink-500"><?= $g === 'earned' ? '+' . $fmt(array_sum(array_column($list, 'coins'))) . ' coins' : ($g === 'pending' ? 'waiting for an order' : 'won’t earn coins') ?></p>
      </div>
      <?php endforeach; ?>
    </div>
    <ul class="mt-4 divide-y divide-ink/5"><?php foreach ($friends as $f): ?>
      <li class="py-3 flex items-center gap-3">
        <span class="w-10 h-10 rounded-full bg-cream grid place-items-center font-semibold text-[14px] shrink-0"><?= e(mb_strtoupper(mb_substr($f['name'], 0, 1))) ?></span>
        <span class="flex-1 min-w-0">
          <b class="block text-[14px] truncate"><?= e($f['name']) ?></b>
          <span class="mt-1 inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-[11.5px] font-semibold <?= $fTone[$f['state']] ?>"><?= store_icon($fIcon[$f['state']], '!w-3.5 !h-3.5') ?><?= e(\App\Services\Coins\Referrals::label($f, (float) $s['referral_min_order'])) ?></span>
          <span class="block mt-1 text-[11.5px] text-ink-400">Joined <?= e(date('j M Y', strtotime($f['joined']))) ?><?= in_array($f['state'], ['paid', 'hold', 'void'], true) ? ' · ordered ' . e(date('j M Y', strtotime($f['date']))) : '' ?></span>
        </span>
        <?php if (in_array($f['state'], ['paid', 'hold'], true)): ?>
        <b class="text-teal text-[15px] shrink-0">+<?= $fmt($f['coins']) ?></b>
        <?php elseif ($f['state'] === 'void'): ?>
        <s class="text-ink-300 text-[14px] shrink-0">+<?= $fmt($s['referrer_coins']) ?></s>
        <?php else: ?>
        <span class="text-ink-300 text-[14px] shrink-0">—</span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?></ul>
    <?php else: ?><p class="mt-2 text-[14px] text-ink-500">No friends yet. Share your link to start earning.</p><?php endif; ?>
  </section>

<?php elseif ($section === 'shop'): ?>
  <?php if ($balance !== null): ?>
  <div class="mt-5 inline-flex items-center gap-2 rounded-full bg-white border border-ink/10 px-4 h-11 text-[14px]"><?= $coin('w-5 h-5') ?><b><?= $fmt($balance['available']) ?></b> coins to spend</div>
  <?php endif; ?>
  <?php if ($rewards): ?>
  <section class="mt-5 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
    <?php foreach ($rewards as $r): ?><?= $rewardCard($r, $balance, $signedIn) ?><?php endforeach; ?>
  </section>
  <?php else: ?>
  <section class="mt-5 bg-white rounded-[24px] border border-ink/5 p-8 text-center"><span class="mx-auto w-14 h-14 rounded-2xl bg-cream grid place-items-center text-teal"><?= store_icon('gift', '!w-6 !h-6') ?></span><h2 class="font-display text-[24px] mt-3">New rewards coming soon</h2><p class="text-ink-500 mt-1">Keep collecting coins — you can also pay with them at checkout.</p></section>
  <?php endif; ?>
  <?php if ($signedIn): ?>
  <section id="vouchers" class="mt-8 scroll-mt-28">
    <h2 class="font-display text-[24px]">My vouchers</h2>
    <?php if ($vouchers): ?>
    <ul class="mt-3 grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
      <?php foreach ($vouchers as $v): $active = $v['status'] === 'active'; ?>
      <li class="relative bg-white rounded-[20px] border border-ink/5 p-4 flex gap-3 <?= $active ? '' : 'opacity-60' ?>">
        <span class="w-12 h-12 rounded-2xl <?= $v['kind'] === 'gift' ? 'bg-copper-50 text-copper' : 'bg-teal-50 text-teal' ?> grid place-items-center shrink-0"><?= store_icon($v['kind'] === 'gift' ? 'gift' : 'ticket-percent') ?></span>
        <span class="min-w-0 flex-1"><b class="block text-[14px] leading-tight"><?= e((string) $v['title']) ?></b>
          <span class="block text-[12px] text-ink-400 mt-0.5"><?= e((string) $v['code']) ?> · <?= $active ? 'use by ' . e(date('j M Y', strtotime((string) $v['expires_at']))) : e(['used' => 'Used', 'expired' => 'Expired — coins returned', 'refunded' => 'Returned'][$v['status']] ?? $v['status']) ?></span>
          <?php if ($active): ?><form method="post" action="<?= e((string) route('store.wallet.voucher', ['id' => $v['id']])) ?>" class="mt-2"><?= csrf_field() ?><input type="hidden" name="on" value="1"><input type="hidden" name="back" value="/checkout"><button class="text-[13px] font-semibold text-teal">Use at checkout →</button></form><?php endif; ?>
        </span>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?><p class="mt-2 text-[14px] text-ink-500">Rewards you redeem show up here, ready for checkout.</p><?php endif; ?>
  </section>
  <?php endif; ?>

<?php elseif ($section === 'buy'): $pick = $packs[1]['amount'] ?? ($packs[0]['amount'] ?? $s['buy_min']); ?>
  <section class="mt-6 grid lg:grid-cols-[1fr,360px] gap-4 items-start">
    <form id="buyForm" class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-7" data-buy data-per100="<?= e((string) $per100) ?>" data-gst="<?= $s['buy_gst'] ? e((string) $s['buy_gst_rate']) : '0' ?>" data-packs="<?= e(json_encode(array_map(fn ($p) => ['amount' => $p['amount'], 'bonus' => $p['bonus']], $packs))) ?>" onsubmit="return false">
      <h2 class="font-semibold text-[16px]">Choose an amount</h2>
      <div class="mt-3 grid grid-cols-2 sm:grid-cols-3 gap-2.5" role="radiogroup">
        <?php foreach ($packs as $p): ?>
        <label class="plan cursor-pointer rounded-2xl border border-ink/15 bg-cream-50 p-3.5 transition relative">
          <input type="radio" name="pack" value="<?= (int) $p['amount'] ?>" class="sr-only"<?= (int) $p['amount'] === (int) $pick ? ' checked' : '' ?>>
          <b class="block font-display text-[24px] leading-none"><?= e(store_inr($p['amount'])) ?></b>
          <span class="flex items-center gap-1 mt-1.5 text-[13px] font-semibold"><?= $coin('w-4 h-4') ?><?= $fmt($p['coins'] + $p['bonus']) ?> coins</span>
          <?php if ($p['bonus'] > 0): ?><span class="absolute -top-2 right-2 text-[11px] font-bold bg-copper text-white rounded-md px-1.5 py-0.5">+<?= (int) $p['bonus'] ?>% bonus</span><?php endif; ?>
        </label>
        <?php endforeach; ?>
      </div>
      <label class="block mt-4"><span class="lbl">Or another amount (₹<?= $fmt($s['buy_min']) ?> – ₹<?= $fmt($s['buy_max']) ?>)</span>
        <input name="amount" id="buyAmount" inputmode="decimal" class="field max-w-[240px]" value="<?= (int) $pick ?>" maxlength="9"></label>
      <div class="mt-5 rounded-2xl bg-cream p-4 text-[14px] space-y-1.5">
        <div class="flex justify-between"><span>You get</span><b class="flex items-center gap-1.5"><?= $coin('w-4 h-4') ?><span data-buy-coins>—</span> coins</b></div>
        <?php if ($s['buy_gst']): ?><div class="flex justify-between text-ink-500"><span>GST (<?= e((string) $s['buy_gst_rate']) ?>%)</span><span data-buy-gst>—</span></div><?php endif; ?>
        <div class="flex justify-between font-semibold text-[16px] pt-1.5 border-t border-ink/10"><span>You pay</span><span data-buy-total>—</span></div>
      </div>
      <?php if ($rails): ?>
      <button type="button" class="btn btn-copper w-full mt-5 !h-14 text-[16px]" data-pay><?= store_icon('lock-keyhole') ?> Pay <span data-buy-total>—</span> by UPI</button>
      <p class="mt-3 text-[12.5px] text-ink-400 text-center">A payment window opens for 6 minutes. Coins are added once our team confirms the payment (usually within a few hours).</p>
      <?php else: ?><p class="mt-5 rounded-xl bg-cream px-4 py-3 text-[14px]">Online payment isn’t set up yet. Please contact us to buy coins.</p><?php endif; ?>
    </form>
    <aside class="space-y-4">
      <div class="rounded-[24px] wallet-card text-cream p-5"><p class="text-cream/70 text-[12px] uppercase tracking-[.14em] font-semibold">Balance</p><p class="mt-2 flex items-center gap-2"><?= $coin('w-7 h-7') ?><b class="font-display text-[34px] leading-none"><?= $fmt($balance['available']) ?></b></p><p class="text-cream/80 text-[13px] mt-1"><?= e($rate) ?></p></div>
      <div class="bg-white rounded-[24px] border border-ink/5 p-5 text-[13.5px] text-ink-500 space-y-2">
        <p class="flex gap-2"><?= store_icon('infinity', 'text-teal shrink-0') ?> Bought coins never expire.</p>
        <p class="flex gap-2"><?= store_icon('store', 'text-teal shrink-0') ?> Use them only on this website. They can’t be cashed out or sent to someone else.</p>
        <p class="flex gap-2"><?= store_icon('receipt-text', 'text-teal shrink-0') ?> <?= $s['buy_gst'] ? 'GST is charged on the purchase.' : 'GST is charged on the stones you buy with them, as usual.' ?></p>
      </div>
      <?php if ($purchases): ?>
      <div class="bg-white rounded-[24px] border border-ink/5 p-5"><h3 class="font-semibold">Recent purchases</h3>
        <ul class="mt-2 divide-y divide-ink/5 text-[13.5px]"><?php foreach ($purchases as $c): ?><li class="py-2.5 flex justify-between gap-2"><span><?= $fmt((int) $c['coins'] + (int) $c['bonus_coins']) ?> coins<span class="block text-[12px] text-ink-400"><?= e(date('j M', strtotime((string) $c['created_at']))) ?> · <?= e(['submitted' => 'Being checked', 'paid' => 'Added', 'rejected' => 'Not received', 'expired' => 'Not paid'][$c['status']] ?? $c['status']) ?></span></span><b><?= e(store_inr($c['total'])) ?></b></li><?php endforeach; ?></ul>
      </div>
      <?php endif; ?>
    </aside>
  </section>
  <?php if ($rails): ?><?= store_partial('pay-window', ['start' => (string) route('store.wallet.buy.start'), 'context' => 'coins', 'amount' => store_inr($pick), 'form' => '#buyForm']) ?><?php endif; ?>
<?php endif; ?>
</div>
