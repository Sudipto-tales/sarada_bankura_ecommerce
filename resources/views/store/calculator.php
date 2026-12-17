<?php
/**
 * Area & cost calculator (design: html/storefront/calculator.html; docs/storefront.md).
 * The page lists buyable stones (Calculator::stones()); store.js does the room maths and fills the
 * hidden product_id / variant_id / qty of the "Add to bag" form, which /cart/add validates again.
 *
 * @var list<array> $stones @var float $tax_rate @var int|float $advance_percent
 */
$first = $stones[0] ?? null;
$num = static fn($n): string => \App\Services\Store\Purchasable::fmt((float) $n);
?>
<div class="wrap pt-8">
  <p class="eyebrow">Plan your space</p>
  <h1 class="font-display text-[40px] sm:text-[48px] leading-tight tracking-tight mt-1">Area &amp; cost calculator</h1>
  <p class="text-ink-500 mt-2 max-w-2xl">Add your floors and walls, pick a tile and we’ll work out how many boxes to order — including pieces, cutting waste<?= $tax_rate > 0 ? ' and GST' : '' ?>.</p>
  <noscript><p class="mt-4 rounded-2xl bg-copper-50 text-copper px-4 py-3 text-[14px]">The calculator needs JavaScript. You can still pick a stone on the <a class="underline font-semibold" href="<?= e(store_url('/shop')) ?>">shop page</a> and enter your quantity there.</p></noscript>

  <?php if ($first === null): ?>
  <div class="mt-8 bg-white rounded-[28px] border border-ink/5 p-12 text-center">
    <h2 class="font-display text-[28px]">No stones with online prices yet</h2>
    <p class="text-ink-500 mt-1">Send us your room sizes and we’ll quote.</p>
    <a href="<?= e(store_url('/contact')) ?>" class="btn btn-dark mt-6">Ask for a quote</a>
  </div>
  <?php else: ?>
  <div class="mt-8 grid lg:grid-cols-[minmax(0,1fr),420px] gap-6 items-start" id="calc">
    <div class="space-y-6 min-w-0">
      <section class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-8">
        <div class="flex items-center justify-between gap-3"><h2 class="font-display text-[24px]">1 · Where are you tiling?</h2><button type="button" id="addRoom" class="btn btn-line !h-10 !px-4 text-[13.5px]"><?= store_icon('plus') ?> Add area</button></div>
        <div id="rooms" class="mt-5 space-y-3">
          <?php foreach ([['Living room', 'floor', 18, 14, 0], ['Bathroom walls', 'wall', 26, 7, 21]] as [$n, $type, $l, $w, $m]): ?>
          <div class="grid grid-cols-2 sm:grid-cols-[1fr,96px,90px,90px,110px,auto] gap-2 items-end" data-room>
            <label class="col-span-2 sm:col-span-1"><span class="text-[12px] text-ink-500">Name</span><input class="field !h-10" value="<?= e($n) ?>" data-k="name" maxlength="40"></label>
            <label><span class="text-[12px] text-ink-500">Type</span><select class="field !h-10" data-k="type"><?php foreach (['floor' => 'Floor', 'wall' => 'Wall', 'sqft' => 'Sq ft'] as $tk => $tl): ?><option value="<?= $tk ?>"<?= $tk === $type ? ' selected' : '' ?>><?= $tl ?></option><?php endforeach; ?></select></label>
            <label><span class="text-[12px] text-ink-500" data-lbl="l">Length ft</span><input type="number" min="0" step="0.1" inputmode="decimal" class="field !h-10" value="<?= $l ?>" data-k="l"></label>
            <label data-wrap="w"><span class="text-[12px] text-ink-500" data-lbl="w">Width ft</span><input type="number" min="0" step="0.1" inputmode="decimal" class="field !h-10" value="<?= $w ?>" data-k="w"></label>
            <label data-wrap="minus"><span class="text-[12px] text-ink-500" data-lbl="minus">Minus sq ft</span><input type="number" min="0" step="0.1" inputmode="decimal" class="field !h-10" value="<?= $m ?>" data-k="minus"></label>
            <button type="button" class="w-10 h-10 rounded-full hover:bg-cream grid place-items-center text-ink-400" data-del aria-label="Remove area"><?= store_icon('trash-2') ?></button>
          </div>
          <?php endforeach; ?>
        </div>
        <fieldset class="mt-5"><legend class="text-[14px]">Extra for cutting &amp; breakage, by laying pattern</legend>
          <div class="mt-2 flex flex-wrap gap-2" id="waste">
            <?php foreach ([[5, 'Straight · 5%'], [8, 'Straight · 8%'], [12, 'Diagonal · 12%'], [15, 'Herringbone · 15%']] as [$wv, $wl]): ?>
            <label class="cursor-pointer"><input type="radio" name="waste" value="<?= $wv ?>" class="peer sr-only"<?= $wv === 8 ? ' checked' : '' ?>><span class="inline-flex items-center h-9 px-4 rounded-full border border-ink/15 text-[13px] font-semibold peer-checked:bg-ink peer-checked:text-cream peer-checked:border-ink peer-focus-visible:ring-2 peer-focus-visible:ring-teal"><?= $wl ?></span></label>
            <?php endforeach; ?>
          </div>
        </fieldset>
      </section>

      <section class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-8">
        <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="font-display text-[24px]">2 · Choose a tile</h2>
          <div class="flex flex-wrap gap-2" id="kinds"><?php foreach (['' => 'All', 'floor' => 'Floor', 'wall' => 'Wall', 'stone' => 'Marble & granite'] as $kk => $kl): ?><button type="button" data-kind="<?= $kk ?>" aria-pressed="<?= $kk === '' ? 'true' : 'false' ?>" class="h-8 px-3.5 rounded-full border border-ink/15 text-[12.5px] font-semibold aria-pressed:bg-ink aria-pressed:text-cream aria-pressed:border-ink"><?= $kl ?></button><?php endforeach; ?></div></div>
        <fieldset class="mt-5 grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3" id="stones">
          <legend class="sr-only">Stone</legend>
          <?php foreach ($stones as $i => $s): ?>
          <label class="cursor-pointer" data-kind="<?= e($s['kind']) ?>">
            <input type="radio" name="stone" value="<?= (int) $s['id'] ?>" class="peer sr-only"<?= $i === 0 ? ' checked' : '' ?>>
            <span class="block text-left rounded-2xl border border-ink/10 p-2 hover:border-ink/40 peer-checked:border-ink peer-checked:ring-1 peer-checked:ring-ink peer-checked:bg-cream-50 peer-focus-visible:ring-2 peer-focus-visible:ring-teal">
              <span class="relative block w-full aspect-[4/3] rounded-xl overflow-hidden bg-cream"><?= store_img($s['image'], $s['name'], 'absolute inset-0 w-full h-full object-cover') ?></span>
              <span class="block text-[13.5px] font-semibold mt-2 leading-tight"><?= e($s['name']) ?></span>
              <?php $o0 = $s['options'][0]; if ($s['size'] || $o0['pieces_per_box']): ?><span class="block text-[11.5px] text-ink-500"><?= e(implode(' · ', array_filter([$s['size'], $o0['pieces_per_box'] ? $o0['pieces_per_box'] . ' pcs · ' . number_format((float) $o0['pack_qty'], 2) . ' sq ft / box' : null]))) ?></span><?php endif; ?>
              <span class="block text-[12px] text-ink-400"><?= count($s['options']) > 1 ? 'from ' : '' ?><?= e(store_inr($s['from'])) ?>/<?= e($s['options'][0]['unit']) ?></span>
            </span>
          </label>
          <?php endforeach; ?>
        </fieldset>
        <div id="opts" class="mt-5" hidden>
          <label for="opt" class="lbl">Size / finish</label>
          <select id="opt" class="field"></select>
        </div>
      </section>

      <section class="bg-white rounded-[24px] border border-ink/5 p-5 sm:p-8" id="boxSec">
        <h2 class="font-display text-[24px]">3 · What’s in a box</h2>
        <div class="mt-4 flex flex-wrap items-center gap-5">
          <div class="grid gap-1 p-2 rounded-xl bg-cream border border-ink/10" data-box-pic aria-hidden="true" style="grid-template-columns:repeat(2,28px)"></div>
          <p class="text-[15px] font-semibold" data-out="boxline">—</p>
        </div>
        <div class="mt-5" data-conv>
          <p class="text-[13px] text-ink-500">Quick converter</p>
          <div class="mt-2 grid grid-cols-3 gap-2 max-w-md">
            <label><span class="text-[12px] text-ink-500">Boxes</span><input type="number" min="0" step="1" inputmode="numeric" class="field !h-10" data-conv="box" value="1"></label>
            <label><span class="text-[12px] text-ink-500">Pieces</span><input type="number" min="0" step="1" inputmode="numeric" class="field !h-10" data-conv="pcs"></label>
            <label><span class="text-[12px] text-ink-500">Sq ft</span><input type="number" min="0" step="0.01" inputmode="decimal" class="field !h-10" data-conv="sqft"></label>
          </div>
          <p class="text-[12px] text-ink-400 mt-2">Full boxes only — pieces and sq ft round up to whole boxes.</p>
        </div>
      </section>
    </div>

    <aside class="lg:sticky lg:top-[92px] rounded-[28px] bg-ink text-cream p-6 sm:p-7" aria-live="polite">
      <p class="text-[12px] uppercase tracking-[.16em] text-cream/60">Your estimate</p>
      <h2 class="font-display text-[26px] leading-tight mt-1" data-out="name"><?= e($first['name']) ?></h2>
      <p class="text-cream/60 text-[13px]" data-out="rate"></p>
      <dl class="mt-5 space-y-2.5 text-[14px]">
        <div class="flex justify-between items-end"><dt class="font-semibold">Boxes to order</dt><dd class="font-display text-[30px] leading-none" data-out="order">—</dd></div>
        <div class="flex justify-between" data-pcs-row><dt class="text-cream/70">Pieces in total</dt><dd data-out="pcs">—</dd></div>
        <div class="flex justify-between pt-3 border-t border-cream/10"><dt class="text-cream/70">Area</dt><dd data-out="area">—</dd></div>
        <div class="flex justify-between"><dt class="text-cream/70">+ <span data-out="waste">8</span>% extra</dt><dd data-out="need">—</dd></div>
        <div class="flex justify-between" data-pcs-row><dt class="text-cream/70">Pieces needed</dt><dd data-out="pneed">—</dd></div>
        <div class="flex justify-between" data-pcs-row><dt class="text-cream/70">Spare pieces</dt><dd data-out="spare">—</dd></div>
        <div class="text-[12.5px] text-cream/60 space-y-1 pt-1" data-out-list="areas"></div>
        <div class="flex justify-between pt-3 border-t border-cream/10"><dt class="text-cream/70">Stone</dt><dd data-out="sub">—</dd></div>
        <?php if ($tax_rate > 0): ?><div class="flex justify-between"><dt class="text-cream/70">GST <?= e($num($tax_rate)) ?>%</dt><dd data-out="gst">—</dd></div><?php endif; ?>
        <div class="flex justify-between"><dt class="text-cream/70">Delivery</dt><dd class="text-[#9FD3D6]">Included</dd></div>
        <div class="flex justify-between items-end pt-3 border-t border-cream/10"><dt class="font-semibold">Total</dt><dd class="font-display text-[34px] leading-none" data-out="total">—</dd></div>
        <?php if (isset(\App\Services\Payment\PaymentMethods::offered()['cash'])): ?><div class="flex justify-between text-[#E9B48F]"><dt><?= (int) $advance_percent ?>% to book (cash orders)</dt><dd class="font-semibold" data-out="advance">—</dd></div><?php endif; ?>
      </dl>
      <form method="post" action="<?= e((string) route('store.cart.add')) ?>" id="calcForm" class="mt-6">
        <?= csrf_field() ?>
        <input type="hidden" name="product_id" value="<?= (int) $first['id'] ?>">
        <input type="hidden" name="variant_id" value="<?= (int) $first['options'][0]['id'] ?>">
        <input type="hidden" name="qty" value="">
        <button class="btn btn-copper w-full" disabled><?= store_icon('shopping-bag') ?> <span data-out="add">Add to bag</span></button>
      </form>
      <a href="<?= e(store_url($first['url'])) ?>" class="btn w-full mt-2 border border-cream/25 hover:bg-cream/10" data-out="view">View stone</a>
      <p class="text-[12px] text-cream/50 mt-4">Estimates only. For stairs, skirting and countertops, send us your drawing on <a class="underline" href="<?= e(store_wa_link('Hello! I’d like a quote for stairs / skirting / countertops.')) ?>" target="_blank" rel="noopener">WhatsApp</a>.</p>
    </aside>
  </div>
  <div class="lg:hidden fixed inset-x-0 bottom-0 z-30 bg-ink text-cream px-4 py-3 flex items-center gap-3 shadow-2xl" id="calcBar" style="padding-bottom:calc(12px + env(safe-area-inset-bottom))">
    <p class="text-[13px] leading-tight flex-1"><b data-out="barqty">—</b><br><span class="text-cream/60" data-out="total">—</span></p>
    <a href="#calcForm" class="btn btn-copper !h-10 !px-4 text-[13.5px]">Review</a>
  </div>
  <div class="h-20 lg:hidden"></div>
  <script type="application/json" id="calc-data"><?= store_json(['stones' => $stones, 'tax_rate' => $tax_rate, 'advance_percent' => $advance_percent, 'base' => rtrim(store_url('/'), '/')]) ?></script>
  <?php endif; ?>
</div>
