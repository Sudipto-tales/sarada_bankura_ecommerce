<?php
/**
 * Home (design: html/storefront/index.html). Data: Catalog::home().
 * Works without JS: slide 1 shows, collection shows every card. Headings: sans + one .accent italic word.
 * @var array $home @var array $page
 */
$chrome = $home['chrome'];
$cards = $home['cards'];
$slides = $home['slides'];
$spot = $home['spotlight'];
$reviews = $home['reviews'];
$adv = (int) $home['advance_percent'];
$payMethods = \App\Services\Payment\PaymentMethods::offered();
$payCash = isset($payMethods['cash']);
$payList = ucfirst(store_pay_list($payMethods)) ?: 'UPI';
$spaces = $chrome['spaces'];
$featuredSpaces = array_values(array_filter($spaces, fn ($c) => $c['is_featured']));
$spaceCards = $featuredSpaces !== [] ? $featuredSpaces : $spaces;
$origins = $chrome['origins'];
$needs = $chrome['needs'];
$wa = store_wa_link('Hello, I would like to know more about your stone.');
$tel = store_tel();
$address = store_address();
?>
<!-- ============ HERO ============ -->
<?php $titleLines = explode("\n", (string) $slides[0]['title']); ?>
<section class="wrap pt-3 sm:pt-5">
  <div class="relative rounded-[22px] sm:rounded-[28px] overflow-hidden bg-ink min-h-[360px] sm:min-h-[580px] lg:min-h-[640px] 2xl:min-h-[740px] isolate flex">
    <div id="slides" class="absolute inset-0 -z-10">
      <?php foreach ($slides as $i => $s): ?>
        <?= store_img($s['image'], '', 'slide absolute inset-0 w-full h-full object-cover' . ($i === 0 ? ' on' : ''), true, $i > 0, true) ?>
      <?php endforeach; ?>
    </div>
    <div class="absolute inset-0 -z-10 bg-gradient-to-t from-ink/75 via-ink/20 to-transparent"></div>
    <div class="absolute inset-0 -z-10 bg-gradient-to-r from-ink/45 via-transparent to-transparent"></div>
    <div class="relative w-full flex flex-col justify-end gap-8 lg:flex-row lg:items-end lg:justify-between p-5 sm:p-10 lg:p-14">
      <div class="text-white max-w-2xl">
        <span class="inline-flex w-fit items-center gap-2 text-[11.5px] sm:text-[12.5px] text-white/85 glass rounded-full px-2.5 py-1 sm:px-3 sm:py-1.5"><span class="w-1.5 h-1.5 rounded-full bg-white"></span><span id="slideKicker"><?= e($slides[0]['kicker']) ?></span></span>
        <h1 id="slideTitle" class="font-medium text-[30px] sm:text-[58px] lg:text-[72px] leading-[1.02] tracking-[-0.035em] mt-3 sm:mt-5"><?= e($titleLines[0]) ?><?php foreach (array_slice($titleLines, 1) as $tl): ?><br><span class="accent"><?= e($tl) ?></span><?php endforeach; ?></h1>
        <p id="slideCopy" class="mt-2.5 sm:mt-5 max-w-md text-white/80 text-[13.5px] sm:text-[15.5px] leading-snug sm:leading-relaxed line-clamp-2 sm:line-clamp-none"><?= e($slides[0]['copy']) ?></p>
        <div class="mt-4 sm:mt-7 flex flex-wrap items-center gap-2 sm:gap-3">
          <a id="slideCta" href="<?= e($slides[0]['href'][0] === '#' ? $slides[0]['href'] : store_url($slides[0]['href'])) ?>" class="inline-flex items-center gap-2 h-10 sm:h-12 pl-4 sm:pl-6 pr-1.5 sm:pr-2 rounded-full bg-white hover:bg-cream text-ink font-semibold text-[13.5px] sm:text-[15px]"><span id="slideCtaText"><?= e($slides[0]['cta']) ?></span> <span class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-ink text-white grid place-items-center"><?= store_icon('arrow-right', '!w-4 !h-4') ?></span></a>
          <a href="#visit" class="inline-flex items-center gap-2 h-10 sm:h-12 px-4 sm:px-5 rounded-full glass hover:bg-white/25 text-white font-medium text-[13.5px] sm:text-[15px]"><?= store_icon('store') ?> <span class="sm:hidden">Showroom</span><span class="hidden sm:inline">Visit the showroom</span></a>
        </div>
        <?php if (count($slides) > 1): ?>
        <div class="mt-4 sm:mt-8 flex items-center gap-3 text-white/70 text-[12px]">
          <button type="button" id="prev" class="hidden sm:grid w-9 h-9 place-items-center rounded-full glass hover:bg-white/25" aria-label="Previous slide"><?= store_icon('chevron-left') ?></button>
          <button type="button" id="next" class="hidden sm:grid w-9 h-9 place-items-center rounded-full glass hover:bg-white/25" aria-label="Next slide"><?= store_icon('chevron-right') ?></button>
          <div id="dots" class="flex gap-1.5 sm:ml-2">
            <?php foreach ($slides as $i => $s): ?><button type="button" class="h-1.5 rounded-full transition-all <?= $i === 0 ? 'w-8 bg-white' : 'w-3 bg-white/40' ?>" aria-label="Slide <?= $i + 1 ?>"></button><?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <!-- Glass note (design: Dribbble reference, "Natural. Sustainable." card) -->
      <a href="<?= e(store_url('/shop')) ?>" class="glass hidden sm:flex flex-col justify-between shrink-0 w-[210px] h-[190px] rounded-[22px] p-5 text-white hover:bg-white/25 transition">
        <div class="flex items-start justify-between gap-3"><p class="text-[13px] leading-snug text-white/90">Natural.<br>Hand-picked.<br>Delivered.</p><span class="w-9 h-9 rounded-full border border-white/40 grid place-items-center"><?= store_icon('gem', '!w-4 !h-4') ?></span></div>
        <p class="leading-none"><span class="accent text-[52px]"><?= (int) $home['total'] ?></span><span class="block text-[12px] text-white/75 mt-1.5">stones to choose from</span></p>
      </a>
    </div>
  </div>

</section>

<?php
// Shop by space, Amazon-style quad boxes: each space with a 2×2 of its rooms; "By origin" fills a short row.
$boxes = [];
foreach (array_slice($spaceCards, 0, 4) as $c) {
    $tiles = array_map(fn ($s) => ['href' => '/shop/' . $c['slug'] . '/' . $s['slug'], 'name' => $s['name'], 'image' => $s['image']], array_slice($c['children'], 0, 4));
    if ($tiles !== [] && count($tiles) < 4) {
        $tiles[] = ['href' => '/shop/' . $c['slug'], 'name' => 'All ' . mb_strtolower($c['name']), 'image' => $c['image']];
    }
    $boxes[] = ['title' => $c['name'], 'href' => '/shop/' . $c['slug'], 'count' => (int) $c['count'], 'image' => $c['image'], 'tiles' => $tiles];
}
if (count($boxes) < 4 && $origins !== []) {
    $boxes[] = ['title' => 'By origin', 'href' => '/shop/' . $origins[0]['slug'], 'count' => array_sum(array_map(fn ($o) => (int) $o['count'], $origins)), 'image' => $origins[0]['image'],
        'tiles' => array_map(fn ($o) => ['href' => '/shop/' . $o['slug'], 'name' => $o['name'] . ' stone', 'image' => $o['image']], array_slice($origins, 0, 4))];
}
?>
<?php if ($boxes !== []): ?>
<!-- ============ SHOP BY SPACE ============ -->
<section id="spaces" class="wrap mt-14">
  <div class="flex items-end justify-between gap-6 mb-5">
    <div>
      <p class="sec-kicker">Shop by space</p>
      <h2 class="font-display sec-title mt-2">Where will your stone <span class="accent">go?</span></h2>
    </div>
    <a href="<?= e(store_url('/shop')) ?>" class="hidden sm:inline-flex items-center gap-1.5 text-[14px] font-semibold hover:text-teal">All stone <?= store_icon('arrow-up-right') ?></a>
  </div>
  <div class="flex gap-3 overflow-x-auto no-scrollbar snap-x snap-mandatory -mx-4 px-4 sm:mx-0 sm:px-0 sm:grid sm:grid-cols-2 lg:grid-cols-4 sm:overflow-visible">
    <?php foreach ($boxes as $bx): ?>
    <div class="w-[80%] shrink-0 snap-start sm:w-auto bg-white rounded-2xl p-4 flex flex-col border border-ink/5">
      <a href="<?= e(store_url($bx['href'])) ?>" class="flex items-start justify-between gap-2 hover:text-teal">
        <h3 class="text-[17px] font-semibold leading-snug"><?= e($bx['title']) ?></h3><?= store_icon('chevron-right', 'shrink-0 mt-0.5') ?>
      </a>
      <?php if ($bx['tiles'] !== []): ?>
      <div class="mt-3 grid grid-cols-2 gap-x-3 gap-y-3">
        <?php foreach ($bx['tiles'] as $t): ?>
        <a href="<?= e(store_url($t['href'])) ?>" class="group min-w-0">
          <span class="block aspect-square rounded-xl overflow-hidden bg-cream-200"><?= store_img($t['image'], '', 'w-full h-full object-cover group-hover:scale-[1.05] transition duration-500') ?></span>
          <span class="block mt-1.5 text-[12.5px] leading-tight truncate group-hover:text-teal"><?= e($t['name']) ?></span>
        </a>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <a href="<?= e(store_url($bx['href'])) ?>" class="group mt-3 block aspect-square rounded-xl overflow-hidden bg-cream-200"><?= store_img($bx['image'], $bx['title'], 'w-full h-full object-cover group-hover:scale-[1.04] transition duration-500') ?></a>
      <?php endif; ?>
      <a href="<?= e(store_url($bx['href'])) ?>" class="mt-auto pt-3 text-[13px] font-semibold text-teal hover:underline underline-offset-2">See all <?= $bx['count'] ?> stones</a>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- ============ COLLECTION ============ -->
<section id="collection" class="wrap mt-14">
  <div class="flex flex-col md:flex-row md:items-end justify-between gap-5 mb-7">
    <div>
      <p class="sec-kicker">The collection</p>
      <h2 class="font-display sec-title mt-2">Stones people are <span class="accent">choosing</span></h2>
    </div>
    <?php if (count($home['tabs']) > 1): ?>
    <div id="tabs" role="tablist" aria-label="Filter the collection" class="flex gap-2 overflow-x-auto no-scrollbar">
      <?php foreach ($home['tabs'] as $t): ?>
      <button type="button" role="tab" class="tab shrink-0 px-4 h-10 rounded-full border border-ink/15 text-[13.5px] font-semibold hover:border-ink" aria-selected="<?= $t['key'] === 'all' ? 'true' : 'false' ?>" data-tab="<?= e($t['key']) ?>"><?= e($t['label']) ?> <span class="opacity-50 font-normal"><?= (int) $t['count'] ?></span></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php if ($cards !== []): ?>
  <div id="grid" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-2 sm:gap-3">
    <?php foreach ($cards as $c): ?><?= store_card($c) ?><?php endforeach; ?>
  </div>
  <div class="mt-8 text-center">
    <a href="<?= e(store_url('/shop')) ?>" class="inline-flex items-center gap-2 h-12 px-6 rounded-full border border-ink/20 hover:border-ink font-semibold text-[14px]">View all <?= (int) $home['total'] ?> stones <?= store_icon('arrow-right') ?></a>
  </div>
  <?php else: ?>
  <div class="bg-white rounded-[24px] border border-ink/5 p-10 text-center">
    <span class="mx-auto w-12 h-12 rounded-2xl bg-teal-50 text-teal grid place-items-center"><?= store_icon('gem') ?></span>
    <h3 class="font-display text-[26px] mt-4">Our stones are being photographed</h3>
    <p class="text-ink-500 mt-1 max-w-md mx-auto">The online collection opens shortly. Until then, visit the showroom or message us — we'll send photos of the slabs in stock.</p>
    <div class="mt-5 flex flex-wrap gap-3 justify-center">
      <?php if ($wa !== ''): ?><a href="<?= e($wa) ?>" class="btn btn-dark" rel="noopener"><?= store_icon('message-circle') ?> WhatsApp us</a><?php endif; ?>
      <a href="#visit" class="btn btn-line">Visit the showroom</a>
    </div>
  </div>
  <?php endif; ?>
</section>

<?php if ($spot): $dv = null; foreach ($spot['variant_list'] as $v) { if ($v['is_default']) { $dv = $v; } } $dv ??= $spot['variant_list'][0] ?? null;
    $spotPrice = $dv['price'] ?? $spot['price']; $spotCompare = $dv ? $dv['compare'] : $spot['compare']; $mainShot = $spot['shots'][0] ?? $spot['image']; ?>
<!-- ============ SPOTLIGHT ============ -->
<section class="wrap mt-20">
  <div id="spot" class="rounded-[28px] overflow-hidden bg-ink text-cream grid lg:grid-cols-2"
       data-price="<?= e((string) $spotPrice) ?>" data-gst="<?= e((string) $home['gst_rate']) ?>" data-advance="<?= $adv ?>" data-tax-included="<?= business('tax.prices_include_tax') ? '1' : '0' ?>">
    <div class="relative min-h-[380px] lg:min-h-[620px]">
      <?= store_img($mainShot, $spot['name'], 'absolute inset-0 w-full h-full object-cover', true, true, true) ?>
      <?php if (count($spot['shots']) > 1): ?>
      <div class="absolute left-5 bottom-5 right-5 flex gap-2" id="spotThumbs">
        <?php foreach ($spot['shots'] as $i => $s): ?>
        <button type="button" class="w-16 h-16 rounded-xl overflow-hidden ring-2 <?= $i === 0 ? 'ring-cream' : 'ring-transparent' ?> hover:ring-cream/70" data-shot="<?= e(base_url($s['full'])) ?>" aria-label="Photo <?= $i + 1 ?>"><?= store_img($s, '', 'w-full h-full object-cover') ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <span class="absolute top-5 left-5 bg-white/90 backdrop-blur text-ink text-[12.5px] font-semibold px-3.5 py-1.5 rounded-full">Stone of the <span class="accent text-[15px]">month</span></span>
    </div>
    <div class="p-7 sm:p-10 lg:p-12 flex flex-col">
      <p class="text-[12px] uppercase tracking-[.2em] text-cream/60"><?= $spot['brand'] !== '' ? e($spot['brand']) . ' · ' : '' ?><span id="spotSku"><?= e($dv['sku'] ?? $spot['sku']) ?></span></p>
      <h2 class="font-display text-[38px] sm:text-[46px] leading-[1.05] tracking-tight mt-2"><?= e($spot['name']) ?></h2>
      <?php if ($spot['short'] !== ''): ?><p class="text-cream/70 mt-3 max-w-lg"><?= e($spot['short']) ?></p><?php endif; ?>
      <?php if ($spot['reviews'] > 0): ?><div class="mt-5 flex items-center gap-2 text-[13px]"><span class="text-gold tracking-wider"><?= store_stars($spot['rating']) ?></span><span class="text-cream/60"><?= e(number_format($spot['rating'], 1)) ?> · <?= (int) $spot['reviews'] ?> review<?= $spot['reviews'] === 1 ? '' : 's' ?></span></div><?php endif; ?>

      <?php if (count($spot['variant_list']) > 1): ?>
      <fieldset class="mt-6">
        <legend class="text-[11.5px] uppercase tracking-[.14em] text-cream/55 font-semibold mb-2">Options</legend>
        <div class="flex flex-wrap gap-2">
          <?php foreach ($spot['variant_list'] as $v): ?>
          <label class="cursor-pointer">
            <input type="radio" name="spot_variant" class="peer sr-only" value="<?= (int) $v['id'] ?>" data-price="<?= e((string) $v['price']) ?>" data-compare="<?= e((string) ($v['compare'] ?? '')) ?>" data-sku="<?= e($v['sku']) ?>"<?= $dv && $v['id'] === $dv['id'] ? ' checked' : '' ?>>
            <span class="inline-flex items-center px-3.5 h-9 rounded-full border border-cream/25 text-[13px] font-medium hover:border-cream/60 peer-checked:bg-cream peer-checked:text-ink peer-checked:border-cream peer-focus-visible:ring-2 peer-focus-visible:ring-cream"><?= e($v['title']) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php endif; ?>

      <?php if ($spot['spec_rows'] !== [] || $spot['rooms'] !== []): ?>
      <dl class="mt-6 grid grid-cols-2 sm:grid-cols-4 gap-2 text-[13px]">
        <?php foreach (array_slice($spot['spec_rows'], 0, 6) as $r): ?><div class="bg-cream/[.06] rounded-xl px-4 py-3"><dt class="text-cream/50 text-[11.5px]"><?= e($r['label']) ?></dt><dd class="font-semibold mt-0.5"><?= e($r['value']) ?></dd></div><?php endforeach; ?>
        <?php if ($spot['rooms'] !== []): ?><div class="bg-cream/[.06] rounded-xl px-4 py-3 col-span-2"><dt class="text-cream/50 text-[11.5px]">Rooms</dt><dd class="font-semibold mt-0.5"><?= e(implode(', ', $spot['rooms'])) ?></dd></div><?php endif; ?>
      </dl>
      <?php endif; ?>

      <div class="mt-6 bg-cream/[.06] rounded-2xl p-5 border border-cream/10">
        <div class="flex flex-wrap items-end gap-4 justify-between">
          <div>
            <p class="text-[11.5px] uppercase tracking-[.14em] text-cream/55 font-semibold">Price</p>
            <p class="mt-1"><b id="spotPrice" class="font-display text-[34px] font-normal"><?= e(store_inr($spotPrice)) ?></b> <?php if ($spot['unit'] !== ''): ?><span class="text-cream/60">/ <?= e($spot['unit']) ?></span><?php endif; ?> <del id="spotCompare" class="text-cream/40 ml-1"><?= $spotCompare ? e(store_inr($spotCompare)) : '' ?></del></p>
          </div>
          <label class="block">
            <span class="text-[11.5px] uppercase tracking-[.14em] text-cream/55 font-semibold">Your area (<?= e($spot['unit'] ?: 'units') ?>)</span>
            <input id="spotArea" type="number" min="1" step="1" value="450" inputmode="numeric" class="mt-1 block w-36 h-11 px-3 rounded-xl bg-cream text-ink font-semibold outline-none focus:ring-4 focus:ring-teal/40">
          </label>
        </div>
        <div class="mt-4 grid grid-cols-3 gap-3 text-[13px]">
          <div><p class="text-cream/55">With 8% wastage</p><b id="calcArea" class="text-[16px]">—</b></div>
          <div><p class="text-cream/55">Estimated total<?= business('tax.prices_include_tax') ? '' : ' (incl. GST)' ?></p><b id="calcTotal" class="text-[16px]">—</b></div>
          <div<?= $payCash ? '' : ' hidden' ?>><p class="text-cream/55"><?= $adv ?>% to book (cash)</p><b id="calcAdvance" class="text-[16px] text-[#E9B48F]">—</b></div>
        </div>
      </div>

      <div class="mt-6 flex flex-wrap gap-3">
        <a href="<?= e(store_url($spot['url'])) ?>" class="h-12 px-6 rounded-full bg-copper hover:bg-copper-600 text-white font-semibold flex items-center gap-2"><?= store_icon('shopping-bag') ?> Full details &amp; buy</a>
        <?php $spotWa = store_wa_link('Hello, I am interested in ' . $spot['name'] . '.'); if ($spotWa !== ''): ?>
        <a href="<?= e($spotWa) ?>" rel="noopener" class="h-12 px-5 rounded-full border border-cream/25 hover:bg-cream/10 font-medium flex items-center gap-2"><?= store_icon('message-circle') ?> Ask on WhatsApp</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if ($needs !== []): ?>
<!-- ============ SHOP BY NEED ============ -->
<section class="wrap mt-20">
  <div class="mb-7">
    <p class="sec-kicker">Shop by need</p>
    <h2 class="font-display sec-title mt-2">Built for how you’ll <span class="accent">use it</span></h2>
  </div>
  <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3">
    <?php foreach ($needs as $t): ?>
    <a href="<?= e(store_url('/shop?tag[]=' . rawurlencode($t['slug']))) ?>" class="group bg-white rounded-[20px] border border-ink/5 p-5 hover:border-teal/40 hover:shadow-card transition flex flex-col min-h-[160px]">
      <span class="w-11 h-11 rounded-xl bg-teal-50 text-teal grid place-items-center group-hover:bg-teal group-hover:text-white transition"><?= store_icon($t['icon']) ?></span>
      <h3 class="font-semibold mt-4"><?= e($t['name']) ?></h3>
      <p class="text-[12.5px] text-ink-500 mt-0.5"><?= e($t['copy'] !== '' ? $t['copy'] : 'Browse the range') ?></p>
      <span class="mt-auto pt-3 text-[12px] text-ink-400"><?= (int) $t['count'] ?> stones →</span>
    </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- ============ PLAN YOUR SPACE ============ -->
<section id="tools" class="wrap mt-20">
  <div class="mb-7">
    <p class="sec-kicker">Plan your space</p>
    <h2 class="font-display sec-title mt-2">Decide with <span class="accent">confidence</span></h2>
  </div>
  <div class="grid md:grid-cols-4 md:grid-rows-2 gap-4 md:h-[440px]">
    <a href="<?= e(store_url('/calculator')) ?>" class="group relative md:col-span-2 md:row-span-2 rounded-[24px] overflow-hidden min-h-[280px] bg-teal text-white p-7 flex flex-col justify-between">
      <span class="w-12 h-12 rounded-xl bg-white/15 grid place-items-center"><?= store_icon('ruler', '!w-6 !h-6') ?></span>
      <div>
        <h3 class="font-display text-[32px] leading-tight">Area &amp; cost calculator</h3>
        <p class="text-white/75 mt-1.5 text-[14px] max-w-md">Enter your room size. We work out square feet, boxes and wastage, and what it costs with GST.</p>
        <span class="mt-4 inline-flex items-center gap-1.5 font-semibold text-[14px]">Open the calculator <?= store_icon('arrow-right') ?></span>
      </div>
    </a>
    <a href="<?= e(store_url('/brands')) ?>" class="group rounded-[24px] bg-white border border-ink/5 p-6 flex flex-col justify-between min-h-[180px] hover:shadow-card transition">
      <span class="w-11 h-11 rounded-xl bg-cream grid place-items-center"><?= store_icon('gem') ?></span>
      <div><h3 class="font-display text-[23px] leading-tight">Our brands</h3><p class="text-ink-500 text-[13.5px] mt-1">Signature lots and everyday stone.</p></div>
    </a>
    <a href="<?= e(store_url('/track')) ?>" class="group rounded-[24px] bg-white border border-ink/5 p-6 flex flex-col justify-between min-h-[180px] hover:shadow-card transition">
      <span class="w-11 h-11 rounded-xl bg-cream grid place-items-center"><?= store_icon('package-search') ?></span>
      <div><h3 class="font-display text-[23px] leading-tight">Track an order</h3><p class="text-ink-500 text-[13.5px] mt-1">Order number and phone is all you need.</p></div>
    </a>
    <a href="<?= e(store_url('/saved')) ?>" class="group md:col-span-2 rounded-[24px] bg-copper-50 border border-copper/10 p-6 flex flex-col justify-between min-h-[180px]">
      <span class="w-11 h-11 rounded-xl bg-white grid place-items-center text-copper"><?= store_icon('heart') ?></span>
      <div><h3 class="font-display text-[23px] leading-tight">Your shortlist</h3><p class="text-ink-500 text-[13.5px] mt-1">Tap the heart on any stone to compare later.</p></div>
    </a>
  </div>
</section>

<!-- ============ HOW ORDERING WORKS ============ -->
<section class="wrap mt-20">
  <div class="rounded-[28px] bg-cream-200 p-6 sm:p-10">
    <div class="grid lg:grid-cols-12 gap-8">
      <div class="lg:col-span-4">
        <p class="sec-kicker">How ordering works</p>
        <h2 class="font-display sec-title !text-[32px] sm:!text-[38px] mt-2">Simple, and you’re never <span class="accent">in the dark.</span></h2>
        <p class="text-ink-500 mt-3 text-[14.5px]">Some rare stones are <b class="text-ink">enquiry only</b> — send a request and we call you back with a quote.</p>
      </div>
      <ol class="lg:col-span-8 grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <li class="bg-white rounded-2xl p-5"><span class="font-display text-[28px] text-teal">01</span><h3 class="font-semibold mt-2">Choose your stone</h3><p class="text-[13.5px] text-ink-500 mt-1">Online, or see the slab at the showroom.</p></li>
        <li class="bg-white rounded-2xl p-5"><span class="font-display text-[28px] text-teal">02</span><h3 class="font-semibold mt-2">Choose how you pay</h3><p class="text-[13.5px] text-ink-500 mt-1"><?= e($payList) ?>. Paid online? Add your UTR or a screenshot.</p></li>
        <li class="bg-white rounded-2xl p-5"><span class="font-display text-[28px] text-teal">03</span><h3 class="font-semibold mt-2">We confirm</h3><p class="text-[13.5px] text-ink-500 mt-1">We check your payment and confirm your order.</p></li>
        <li class="bg-white rounded-2xl p-5"><span class="font-display text-[28px] text-teal">04</span><h3 class="font-semibold mt-2">Delivered</h3><p class="text-[13.5px] text-ink-500 mt-1">Delivery is included. Your <?= business('gstin') ? 'GST invoice' : 'bill' ?> comes with it.</p></li>
      </ol>
    </div>
  </div>
</section>

<?php if ($home['brands'] !== []): ?>
<!-- ============ BRANDS ============ -->
<section id="brands" class="wrap mt-20">
  <div class="flex items-end justify-between gap-6 mb-7">
    <div>
      <p class="sec-kicker">Our brands</p>
      <h2 class="font-display sec-title mt-2">Sourced from the right <span class="accent">quarries</span></h2>
    </div>
    <a href="<?= e(store_url('/brands')) ?>" class="hidden sm:inline-flex items-center gap-1.5 text-[14px] font-semibold hover:text-teal">All brands <?= store_icon('arrow-up-right') ?></a>
  </div>
  <div class="grid md:grid-cols-3 gap-4">
    <?php foreach ($home['brands'] as $b): ?>
    <a href="<?= e(store_url('/shop?brand[]=' . rawurlencode($b['slug']))) ?>" class="group bg-white rounded-[24px] border border-ink/5 overflow-hidden flex">
      <?= store_img($b['image'], '', 'w-28 sm:w-32 shrink-0 ' . ($b['is_logo'] ? 'object-contain p-3 bg-cream' : 'object-cover')) ?>
      <div class="p-5 flex-1 min-w-0">
        <div class="flex items-center gap-2"><span class="text-[10.5px] font-bold uppercase tracking-[.12em] px-2 py-0.5 rounded-md <?= $b['tier'] === 'signature' ? 'bg-gold/15 text-[#8a6a35]' : 'bg-teal-50 text-teal' ?>"><?= e($b['tier']) ?></span><?php if ($b['country'] !== ''): ?><span class="text-[12px] text-ink-400"><?= e($b['country']) ?></span><?php endif; ?></div>
        <h3 class="font-display text-[22px] mt-2 leading-tight group-hover:text-teal"><?= e($b['name']) ?></h3>
        <?php if ($b['description'] !== ''): ?><p class="text-[13px] text-ink-500 mt-1 line-clamp-2"><?= e($b['description']) ?></p><?php endif; ?>
        <p class="text-[12px] text-ink-400 mt-2"><?= (int) $b['count'] ?> stones →</p>
      </div>
    </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($reviews['count'] > 0): ?>
<!-- ============ REVIEWS ============ -->
<section class="wrap mt-20">
  <div class="grid lg:grid-cols-12 gap-6">
    <div class="lg:col-span-4 bg-white rounded-[24px] p-7 border border-ink/5 flex flex-col">
      <p class="sec-kicker">Customer reviews</p>
      <div class="flex items-end gap-3 mt-3"><span class="font-display text-[64px] leading-none"><?= e(number_format($reviews['avg'], 1)) ?></span><div class="pb-2"><div class="text-gold tracking-wider"><?= store_stars($reviews['avg']) ?></div><p class="text-[13px] text-ink-500"><?= (int) $reviews['count'] ?> published review<?= $reviews['count'] === 1 ? '' : 's' ?></p></div></div>
      <div class="mt-5 space-y-1.5 text-[12.5px]">
        <?php foreach ($reviews['dist'] as $star => $pct): ?>
        <div class="flex items-center gap-2"><span class="w-3 text-ink-500"><?= (int) $star ?></span><span class="flex-1 h-1.5 rounded-full bg-cream-200 overflow-hidden"><i class="block h-full bg-gold rounded-full" style="width:<?= (int) $pct ?>%"></i></span><span class="w-8 text-right text-ink-400"><?= (int) $pct ?>%</span></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="lg:col-span-8 grid md:grid-cols-2 gap-4">
      <?php foreach ($reviews['items'] as $r): ?>
      <article class="bg-white rounded-[24px] p-6 border border-ink/5 flex flex-col">
        <div class="flex items-center justify-between"><span class="text-gold tracking-wider text-[14px]" aria-label="<?= (int) $r['rating'] ?> out of 5"><?= store_stars($r['rating']) ?></span><?php if ($r['verified']): ?><span class="text-[11.5px] text-teal flex items-center gap-1"><?= store_icon('badge-check') ?> Verified buyer</span><?php endif; ?></div>
        <?php if ($r['title'] !== ''): ?><h3 class="font-semibold mt-3"><?= e($r['title']) ?></h3><?php endif; ?>
        <p class="text-[14px] text-ink-500 mt-1.5 leading-relaxed"><?= e($r['body']) ?></p>
        <?php if ($r['response'] !== ''): ?><div class="mt-3 text-[13px] bg-cream rounded-xl px-3.5 py-2.5"><b class="text-[12px]">Maa Sarada replied</b><p class="text-ink-500"><?= e($r['response']) ?></p></div><?php endif; ?>
        <a href="<?= e(store_url($r['product_url'])) ?>" class="mt-auto pt-4 flex items-center gap-3 border-t border-ink/5">
          <?= store_img($r['image'], '', 'w-10 h-10 shrink-0 rounded-lg object-cover') ?>
          <div class="leading-tight text-[12.5px]"><b><?= e($r['name']) ?></b><?= $r['city'] !== '' ? ' · ' . e($r['city']) : '' ?><p class="text-ink-400"><?= e($r['product'] . ($r['application'] !== '' ? ' · ' . $r['application'] : '')) ?></p></div>
        </a>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ============ SHOWROOM ============ -->
<section id="visit" class="wrap mt-20">
  <div class="grid lg:grid-cols-2 rounded-[28px] overflow-hidden bg-white border border-ink/5">
    <div class="relative min-h-[320px] bg-ink">
      <?= store_img($chrome['featured']['image_alt'] ?? \App\Services\Store\DefaultImages::get('showroom-interior'), '', 'absolute inset-0 w-full h-full object-cover opacity-70', true, true, true) ?>
      <div class="absolute inset-0 bg-gradient-to-t from-ink/85 to-ink/10"></div>
      <div class="absolute left-6 right-6 bottom-6 text-cream">
        <h2 class="font-display text-[34px] leading-tight">Visit the <span class="accent">showroom</span></h2>
        <p class="text-cream/80 mt-1"><?= e($address !== '' ? $address : business('address.city', 'Bankura') . ', ' . business('address.state', 'West Bengal')) ?></p>
        <div class="mt-4 flex flex-wrap gap-x-6 gap-y-2 text-[13.5px] text-cream/85">
          <span class="flex items-center gap-1.5"><?= store_icon('clock') ?> <?= e((string) config('store.hours')) ?></span>
          <?php if (business('phone')): ?><span class="flex items-center gap-1.5"><?= store_icon('phone') ?> <?= e((string) business('phone')) ?></span><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="p-7 sm:p-10 flex flex-col">
      <h3 class="font-display text-[28px] leading-tight">Tell us about your project</h3>
      <p class="text-ink-500 text-[14px] mt-1">Send us your room size and the look you want. We'll come back with stone options and a price — usually the same day.</p>
      <ul class="mt-6 space-y-3 text-[14px]">
        <li class="flex gap-3"><span class="w-9 h-9 shrink-0 rounded-xl bg-teal-50 text-teal grid place-items-center"><?= store_icon('images') ?></span><span><b>Photos of the exact lot</b><br><span class="text-ink-500">Ask, and we'll send pictures of the slabs you'll get.</span></span></li>
        <li class="flex gap-3"><span class="w-9 h-9 shrink-0 rounded-xl bg-teal-50 text-teal grid place-items-center"><?= store_icon('ruler') ?></span><span><b>Measured quotes</b><br><span class="text-ink-500">Share your room sizes; we include wastage and cutting.</span></span></li>
        <li class="flex gap-3"><span class="w-9 h-9 shrink-0 rounded-xl bg-teal-50 text-teal grid place-items-center"><?= store_icon('truck') ?></span><span><b>Delivery included</b><br><span class="text-ink-500">Across Bankura, Bishnupur, Durgapur and nearby.</span></span></li>
      </ul>
      <div class="mt-auto pt-7 flex flex-wrap gap-3">
        <?php if ($wa !== ''): ?><a href="<?= e($wa) ?>" rel="noopener" class="btn btn-dark"><?= store_icon('message-circle') ?> WhatsApp us</a><?php endif; ?>
        <?php if ($tel !== ''): ?><a href="<?= e($tel) ?>" class="btn btn-line"><?= store_icon('phone') ?> Call the showroom</a><?php endif; ?>
        <a href="<?= e(store_url('/contact')) ?>" class="btn btn-line"><?= store_icon('send') ?> Send an enquiry</a>
      </div>
    </div>
  </div>
</section>

<script type="application/json" id="home-data"><?= store_json([
    'slides' => array_map(fn ($s) => ['kicker' => $s['kicker'], 'title' => $s['title'], 'copy' => $s['copy'], 'cta' => $s['cta'],
        'href' => $s['href'][0] === '#' ? $s['href'] : store_url($s['href'])], $slides),
]) ?></script>
