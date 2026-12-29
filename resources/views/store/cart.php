<?php
/**
 * Bag (design: html/storefront/cart.html; docs/storefront.md). Server-rendered from
 * Cart::lines() (re-priced from the DB on every view). Every control is a form post; store.js
 * only adds "Save for later" to the local shortlist before the remove form submits.
 *
 * @var list<array> $lines @var array $totals @var int|float $advance_percent @var bool $tax_included
 * @var string|null $checkout @var list<array> $reco @var array $sets Store\ScenarioSet::groups() — set parts sit together under the set name
 * @var array<string, array> $payMethods @var array<string,string> $payMissing PaymentMethods::forBag()
 */
$sets = $sets ?? [];
$payMethods ??= [];
$payMissing ??= [];
$noCommon = $payMethods === [] && $payMissing !== []; // nothing suits every product in the bag
$groupOf = [];
foreach ($sets as $g) {
    foreach ($g['line_ids'] as $lid) {
        $groupOf[$lid] ??= $g['set_id'];
    }
}
if ($groupOf !== []) {
    $rank = array_flip(array_keys($sets));
    usort($lines, static fn($a, $b) => [isset($groupOf[$a['line_id']]) ? $rank[$groupOf[$a['line_id']]] : PHP_INT_MAX, $a['line_id']]
        <=> [isset($groupOf[$b['line_id']]) ? $rank[$groupOf[$b['line_id']]] : PHP_INT_MAX, $b['line_id']]);
}
$shownGroup = [];
$num = static fn($n): string => \App\Services\Store\Purchasable::fmt((float) $n);
$step = ['Bag', 'Details', 'Pay'];
?>
<div class="wrap pt-5 sm:pt-8">
  <div class="flex flex-wrap items-end justify-between gap-4">
    <div><p class="eyebrow">Your bag</p><h1 class="font-display text-[30px] sm:text-[48px] leading-tight tracking-tight mt-1">Review your stones</h1></div>
    <a href="<?= e(store_url('/shop')) ?>" class="inline-flex items-center gap-1.5 text-[14px] font-semibold hover:text-teal"><?= store_icon('arrow-left') ?> Keep shopping</a>
  </div>

  <ol class="mt-4 sm:mt-6 flex items-center gap-2 text-[12.5px] sm:text-[13px] text-ink-500" aria-label="Checkout steps">
    <?php foreach ($step as $i => $s): ?>
      <?php if ($i): ?><li class="w-5 sm:w-8 h-px bg-ink/20" aria-hidden="true"></li><?php endif; ?>
      <li class="flex items-center gap-2<?= $i === 0 ? ' text-ink font-semibold' : '' ?>"<?= $i === 0 ? ' aria-current="step"' : '' ?>><span class="w-6 h-6 rounded-full <?= $i === 0 ? 'bg-ink text-cream' : 'border border-ink/25' ?> grid place-items-center text-[12px]"><?= $i + 1 ?></span><?= e($s) ?></li>
    <?php endforeach; ?>
  </ol>

  <?php if ($lines === []): ?>
  <div class="mt-6 sm:mt-8 bg-white rounded-[24px] sm:rounded-[28px] border border-ink/5 px-5 py-10 sm:p-12 text-center">
    <span class="w-16 h-16 mx-auto rounded-full bg-cream grid place-items-center"><?= store_icon('shopping-bag', '!w-7 !h-7') ?></span>
    <h2 class="font-display text-[30px] mt-5">Your bag is empty</h2>
    <p class="text-ink-500 mt-1">Find a stone for your floor, wall or kitchen.</p>
    <div class="mt-6 flex flex-wrap justify-center gap-2"><a href="<?= e(store_url('/shop')) ?>" class="btn btn-dark">Shop stone</a><a href="<?= e(store_url('/saved')) ?>" class="btn btn-line">View saved</a><a href="<?= e(store_url('/calculator')) ?>" class="btn btn-line">Area calculator</a></div>
  </div>
  <?php else: ?>
  <div class="mt-6 sm:mt-8 grid lg:grid-cols-[minmax(0,1fr),380px] xl:grid-cols-[minmax(0,1fr),420px] gap-6 lg:gap-8 items-start">
    <div class="space-y-3 min-w-0">
      <?php foreach ($lines as $l): $id = (int) $l['line_id']; $gid = $groupOf[$id] ?? 0; ?>
      <?php if ($gid && !isset($shownGroup[$gid])): $shownGroup[$gid] = true; $g = $sets[$gid]; ?>
      <div class="rounded-2xl bg-teal-50 px-4 sm:px-5 py-3 sm:py-3.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13.5px] sm:text-[14px]" data-set-group="<?= (int) $gid ?>">
        <?= store_icon('layout-panel-left', 'text-teal') ?><b><?= e($g['name']) ?></b><span class="text-ink-500">Scenario set · <?= (int) $g['have'] ?> of <?= (int) $g['parts'] ?> parts</span>
        <?php if ($g['complete'] > 0 && $g['discount'] > 0): ?>
          <span class="ml-auto text-teal font-semibold"><?= (int) $g['complete'] ?> full set<?= $g['complete'] === 1 ? '' : 's' ?> · set discount −<?= e(store_inr($g['discount'])) ?></span>
        <?php elseif ($g['complete'] > 0): ?>
          <span class="ml-auto text-teal font-semibold"><?= (int) $g['complete'] ?> full set<?= $g['complete'] === 1 ? '' : 's' ?></span>
        <?php elseif ($g['missing'] !== [] && $g['set_price'] !== null): ?>
          <span class="ml-auto text-ink-500">Add <?= e(implode(', ', $g['missing'])) ?> to get the full-set price</span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <article class="bg-white rounded-[20px] sm:rounded-[24px] border border-ink/5 p-3 sm:p-5 grid grid-cols-[72px,minmax(0,1fr)] sm:grid-cols-[110px,minmax(0,1fr),auto] gap-x-3 gap-y-3 sm:gap-6 items-start sm:items-center<?= $l['line_ok'] ? '' : ' opacity-80' ?>">
        <a href="<?= e(store_url($l['url'])) ?>" class="sm:row-span-1 relative block aspect-square rounded-xl sm:rounded-2xl overflow-hidden bg-cream<?= $l['line_ok'] ? '' : ' grayscale' ?>" tabindex="-1" aria-hidden="true"><?= store_img($l['image'], $l['name'], 'absolute inset-0 w-full h-full object-cover') ?></a>
        <div class="min-w-0">
          <?php if ($l['origin'] !== ''): ?><p class="text-[10.5px] sm:text-[11px] uppercase tracking-[.12em] text-ink-400 truncate"><?= e($l['origin']) ?></p><?php endif; ?>
          <h2 class="font-display text-[16.5px] sm:text-[22px] leading-tight truncate"><a href="<?= e(store_url($l['url'])) ?>" class="hover:text-teal"><?= e($l['name']) ?></a></h2>
          <?php if ($l['variant_title']): ?><p class="mt-1"><span class="text-[12px] bg-cream rounded-md px-2 py-0.5"><?= e($l['variant_title']) ?></span></p><?php endif; ?>
          <?php if ($l['line_ok']): ?>
            <p class="text-[11.5px] sm:text-[12.5px] text-ink-400 mt-1 sm:mt-1.5 line-clamp-2 sm:line-clamp-none break-words">SKU <?= e($l['sku']) ?> · <?= e(store_inr($l['price'])) ?> / <?= e($l['unit']) ?><?php if ($l['compare']): ?> <del class="text-ink-300"><?= e(store_inr($l['compare'])) ?></del><?php endif; ?><?php if ($l['pack_qty'] && $l['pack_unit']): ?> · <?= e($num($l['qty'])) ?> <?= e($l['unit']) ?> = <?php if (!empty($l['pieces_per_box'])): ?><?= e($num($l['qty'] * $l['pieces_per_box'])) ?> pcs · <?php endif; ?><?= e($num($l['qty'] * $l['pack_qty'])) ?> <?= e($l['pack_unit']) ?><?php endif; ?></p>
            <?php if ($l['price_changed'] !== null): ?><p class="text-[12.5px] text-copper mt-1 flex items-center gap-1"><?= store_icon('info') ?> Price <?= $l['price'] > $l['price_changed'] ? 'went up' : 'dropped' ?> from <?= e(store_inr($l['price_changed'])) ?> since you added it</p><?php endif; ?>
            <?php if ($l['stock'] === 'low'): ?><p class="text-[12.5px] text-copper mt-1 flex items-center gap-1"><?= store_icon('flame') ?> Few left in this lot</p>
            <?php elseif ($l['stock'] === 'out'): ?><p class="text-[12.5px] text-ink-500 mt-1 flex items-center gap-1"><?= store_icon('clock') ?> Made to order — we’ll confirm the dispatch date</p><?php endif; ?>
          <?php else: ?>
            <p class="text-[13px] text-copper mt-1.5 flex items-center gap-1" role="alert"><?= store_icon('alert-circle') ?> <?= e((string) $l['line_reason']) ?></p>
          <?php endif; ?>
        </div>
        <div class="col-span-2 sm:col-span-1 sm:col-start-3 min-w-0 flex flex-wrap sm:flex-nowrap sm:flex-col items-center sm:items-end justify-between gap-x-3 gap-y-2 pt-3 sm:pt-0 border-t border-ink/5 sm:border-0">
          <?php if ($l['line_ok'] || $l['ok']): ?>
          <form method="post" action="<?= e((string) route('store.cart.update')) ?>" class="flex items-center gap-2" data-cart-qty>
            <?= csrf_field() ?><input type="hidden" name="line" value="<?= $id ?>">
            <div class="flex items-center h-9 sm:h-10 rounded-full border border-ink/15 bg-cream-50">
              <button type="button" class="w-9 h-9 sm:w-10 sm:h-10 grid place-items-center" data-step="-<?= e($num($l['step'])) ?>" aria-label="Less"><?= store_icon('minus') ?></button>
              <input name="qty" value="<?= e($num($l['qty'])) ?>" type="number" min="<?= e($num($l['min_qty'] ?? $l['step'])) ?>" step="<?= e($num($l['step'])) ?>" inputmode="decimal" class="w-12 sm:w-16 text-center bg-transparent font-semibold outline-none" aria-label="Quantity of <?= e($l['name']) ?> in <?= e($l['unit']) ?>">
              <button type="button" class="w-9 h-9 sm:w-10 sm:h-10 grid place-items-center" data-step="<?= e($num($l['step'])) ?>" aria-label="More"><?= store_icon('plus') ?></button>
            </div>
            <button class="text-[12.5px] font-semibold text-teal" data-js-hide>Update</button>
          </form>
          <span class="text-[11.5px] text-ink-400 -mt-1 hidden sm:block"><?= e($l['unit']) ?><?= $l['min_qty'] ? ' · min ' . e($num($l['min_qty'])) : '' ?></span>
          <?php endif; ?>
          <p class="font-display text-[18px] sm:text-[22px] whitespace-nowrap"><?= $l['line_ok'] ? e(store_inr($l['line_total'])) : '—' ?></p>
          <div class="w-full sm:w-auto flex justify-end gap-4 sm:gap-3 text-[12.5px] font-semibold whitespace-nowrap">
            <form method="post" action="<?= e((string) route('store.cart.remove')) ?>"><?= csrf_field() ?><input type="hidden" name="line" value="<?= $id ?>"><input type="hidden" name="later" value="1"><button class="text-ink-500 hover:text-teal" data-later="<?= e($l['slug']) ?>">Save for later</button></form>
            <form method="post" action="<?= e((string) route('store.cart.remove')) ?>"><?= csrf_field() ?><input type="hidden" name="line" value="<?= $id ?>"><button class="text-ink-500 hover:text-copper">Remove</button></form>
          </div>
        </div>
      </article>
      <?php endforeach; ?>

      <?php if ($totals['coverage'] > 0): ?>
      <div class="bg-teal-50 rounded-2xl px-4 sm:px-5 py-3.5 sm:py-4 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-[13.5px] sm:text-[14px]"><?= store_icon('ruler', 'text-teal') ?><span>Your bag covers about <b><?= e(number_format($totals['coverage'], 0, '.', ',')) ?> sq ft</b>. Not sure it’s enough?</span><a href="<?= e(store_url('/calculator')) ?>" class="font-semibold text-teal ml-auto">Check with the calculator →</a></div>
      <?php endif; ?>
    </div>

    <aside class="lg:sticky lg:top-[92px] min-w-0 bg-white rounded-[24px] sm:rounded-[28px] border border-ink/5 p-5 sm:p-7" aria-label="Order summary">
      <h2 class="font-display text-[22px] sm:text-[26px]">Order summary</h2>
      <dl class="mt-4 sm:mt-5 space-y-3 text-[14px] sm:text-[14.5px]">
        <div class="flex justify-between"><dt class="text-ink-500">Subtotal (<?= (int) $totals['count'] ?> item<?= $totals['count'] === 1 ? '' : 's' ?>)</dt><dd class="font-semibold"><?= e(store_inr($totals['subtotal'])) ?></dd></div>
        <?php if (($totals['set_discount'] ?? 0) > 0): ?><div class="flex justify-between text-teal"><dt>Scenario set discount</dt><dd class="font-semibold">−<?= e(store_inr($totals['set_discount'])) ?></dd></div><?php endif; ?>
        <?php if ($totals['savings'] > 0): ?><div class="flex justify-between text-teal"><dt>You save vs. list price</dt><dd class="font-semibold"><?= e(store_inr($totals['savings'])) ?></dd></div><?php endif; ?>
        <div class="flex justify-between"><dt class="text-ink-500">Delivery</dt><dd class="font-semibold text-teal">Included</dd></div>
        <?php if ($totals['tax_rate'] > 0): ?>
        <div class="flex justify-between gap-3"><dt class="text-ink-500">GST <?= e($num($totals['tax_rate'])) ?>% <span class="text-[12px] text-ink-400">(CGST + SGST in West Bengal)</span></dt><dd class="font-semibold"><?= e(store_inr($totals['tax'])) ?></dd></div>
        <?php elseif ($tax_included): ?>
        <div class="flex justify-between"><dt class="text-ink-500">GST</dt><dd class="text-ink-500">Included in prices</dd></div>
        <?php endif; ?>
        <div class="flex justify-between items-end pt-3 border-t border-ink/10 text-[17px]"><dt class="font-semibold">Total</dt><dd class="font-display text-[26px] leading-none"><?= e(store_inr($totals['total'])) ?></dd></div>
      </dl>
      <?php if ($totals['blocked'] > 0): ?>
      <p class="mt-4 text-[13px] text-copper flex gap-2" role="alert"><?= store_icon('alert-circle', 'shrink-0 mt-0.5') ?> <?= (int) $totals['blocked'] ?> line<?= $totals['blocked'] === 1 ? ' can’t' : 's can’t' ?> be bought right now and <?= $totals['blocked'] === 1 ? 'is' : 'are' ?> left out of the total. Remove <?= $totals['blocked'] === 1 ? 'it' : 'them' ?> to continue.</p>
      <?php endif; ?>
      <?php if ($totals['total'] > 0 && $payMethods !== []): ?>
      <div class="mt-5 rounded-2xl bg-cream p-4 text-[13.5px]">
        <p class="font-semibold">You can pay by</p>
        <ul class="mt-2 space-y-1.5"><?php foreach ($payMethods as $code => $m): ?><li class="flex items-center gap-2"><?= store_icon($m['icon'], 'text-teal') ?> <?= e($m['label']) ?><span class="ml-auto text-ink-500"><?= $code === 'cash' ? e(store_inr($totals['advance'])) . ' now (' . (int) $advance_percent . '%)' : ($code === 'emi' ? 'Monthly' : 'In full') ?></span></li><?php endforeach; ?></ul>
        <?php foreach ($payMissing as $why): ?><p class="mt-2 text-[12.5px] text-ink-500"><?= e($why) ?></p><?php endforeach; ?>
      </div>
      <?php elseif ($totals['total'] > 0 && $noCommon): ?>
      <div class="mt-5 rounded-2xl bg-copper-50 p-4 text-[13.5px]" role="alert">
        <p class="font-semibold">No single payment option covers everything in your bag</p>
        <?php foreach ($payMissing as $why): ?><p class="mt-1.5 text-ink-500"><?= e($why) ?></p><?php endforeach; ?>
        <p class="mt-2">Order them separately, or <a class="font-semibold text-teal" href="<?= e(store_wa_link('Hello! I’d like to order: ' . implode(', ', array_map(fn ($l) => $l['name'] . ' × ' . $num($l['qty']) . ' ' . $l['unit'], array_filter($lines, fn ($l) => $l['line_ok']))))) ?>" target="_blank" rel="noopener">message us on WhatsApp</a>.</p>
      </div>
      <?php endif; ?>
      <?php if ($checkout !== null && $totals['blocked'] === 0 && $totals['count'] > 0 && !$noCommon): ?>
        <a href="<?= e($checkout) ?>" class="btn btn-copper w-full mt-5">Continue to checkout <?= store_icon('arrow-right') ?></a>
      <?php elseif ($checkout === null): ?>
        <a href="<?= e(store_wa_link('Hello! I’d like to order: ' . implode(', ', array_map(fn ($l) => $l['name'] . ($l['variant_title'] ? ' (' . $l['variant_title'] . ')' : '') . ' × ' . $num($l['qty']) . ' ' . $l['unit'], array_filter($lines, fn ($l) => $l['line_ok']))))) ?>" class="btn btn-copper w-full mt-5" target="_blank" rel="noopener"><?= store_icon('message-circle') ?> Order this bag on WhatsApp</a>
        <p class="mt-3 text-[12px] text-ink-400 text-center">Online checkout opens soon — your bag is kept for <?= (int) \App\Services\Store\Cart::COOKIE_DAYS ?> days on this device.</p>
      <?php else: ?>
        <button class="btn btn-copper w-full mt-5" disabled>Continue to checkout</button>
      <?php endif; ?>
      <?php if ($checkout !== null): ?><p class="mt-3 text-[12px] text-ink-400 text-center">You choose how to pay in the next step.</p><?php endif; ?>
      <div class="mt-5 pt-5 border-t border-ink/10 grid grid-cols-3 text-center text-[11.5px] text-ink-500 gap-2"><span><?= store_icon('shield-check', 'mx-auto text-teal') ?>Checked by hand</span><span><?= store_icon('receipt-text', 'mx-auto text-teal') ?>GST invoice</span><span><?= store_icon('package-check', 'mx-auto text-teal') ?>Breakage replaced</span></div>
    </aside>
  </div>
  <?php endif; ?>

  <?php if ($reco !== []): ?>
  <section class="mt-12 sm:mt-20">
    <div class="mb-5 sm:mb-6"><p class="eyebrow">Finish the job</p><h2 class="font-display text-[26px] sm:text-[34px] leading-tight mt-1">Often bought together</h2></div>
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-2 sm:gap-3">
      <?php foreach ($reco as $c): ?><?= store_card($c) ?><?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
