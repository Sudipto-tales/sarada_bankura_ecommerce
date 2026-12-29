<?php
/**
 * Product card (design: store.js card()). Used by home, shop, related and saved via store_card($c).
 * $c comes from Catalog::cards(). Works without JS: every action is a link or a form.
 * @var array $c
 */
$tones = [
    'ink' => 'bg-ink text-cream', 'white' => 'bg-white text-ink-500', 'gold' => 'bg-gold text-white',
    'teal' => 'bg-teal text-white', 'copper' => 'bg-copper-50 text-copper',
];
$url = store_url($c['url']);
// Compact, photo-first card: photo (tag + offer on it), 1-line title, price + M.R.P / per-sq-ft line, action on the right.
$line = 'h-8 px-3 rounded-full border border-ink/20 hover:border-ink text-[12.5px] font-semibold inline-flex items-center gap-1 whitespace-nowrap';
$dark = 'h-8 px-3 rounded-full bg-ink hover:bg-ink-700 text-cream text-[12.5px] font-semibold inline-flex items-center gap-1 whitespace-nowrap max-w-full';
$priced = $c['status'] !== 'coming_soon' && $c['show_price'] && $c['price'] > 0;
$offer = $priced && $c['compare'] && (int) $c['off'] > 0 ? (int) $c['off'] . '% off' : null; // on the photo, under the tag
$perArea = $priced && $c['pack_qty'] && $c['pack_unit'] ? store_inr($c['price'] / $c['pack_qty']) . '/' . $c['pack_unit'] : null;
$quick = !in_array($c['cta'], ['notify', 'enquire', 'choose'], true) && store_cart_ready(); // compact "+ Cart" next to the price
?>
<article class="card group bg-white rounded-2xl p-2 hover:shadow-card transition flex flex-col min-w-0"<?= isset($c['tab_keys']) ? ' data-tabs="' . e(implode(' ', $c['tab_keys'])) . '"' : '' ?>>
  <div class="relative">
    <a href="<?= e($url) ?>" class="card-img relative block aspect-square overflow-hidden rounded-xl" tabindex="-1" aria-hidden="true">
      <?= store_img($c['image'], $c['name'] . ' stone', 'absolute inset-0 w-full h-full object-cover group-hover:scale-[1.03] transition duration-500') ?>
      <?php if ($c['image_alt']): ?><?= store_img($c['image_alt'], '', 'alt absolute inset-0 w-full h-full object-cover') ?><?php endif; ?>
    </a>
    <?php if ($c['badges'] !== [] || $offer): ?>
    <span class="badges absolute top-2 left-2 flex flex-col items-start gap-1 pointer-events-none">
      <?php foreach (array_slice($c['badges'], 0, 1) as $b): ?><span class="<?= $tones[$b['tone']] ?? $tones['ink'] ?>"><?= e($b['label']) ?></span><?php endforeach; ?>
      <?php if ($offer): ?><span class="bg-copper text-white"><?= e($offer) ?></span><?php endif; ?>
    </span>
    <?php endif; ?>
    <button type="button" class="absolute top-1.5 right-1.5 w-8 h-8 grid place-items-center rounded-full bg-white/85 backdrop-blur text-ink-400 hover:text-copper" data-save="<?= e($c['slug']) ?>" aria-label="Save <?= e($c['name']) ?>" aria-pressed="false"><?= store_icon('heart', '!w-4 !h-4') ?></button>
  </div>
  <div class="px-1 pt-2 pb-0.5 flex flex-col flex-1 min-w-0 gap-1">
    <h3 class="text-[14px] sm:text-[14.5px] leading-snug truncate" title="<?= e($c['name']) ?>"><a href="<?= e($url) ?>" class="hover:text-teal"><?= e($c['name']) ?></a></h3>
    <?php /* Only title + price below the photo; the action sits on the price row (owner, 2026-12-30). */ ?>
    <div class="mt-auto pt-1.5 flex items-center justify-between gap-2 min-w-0">
      <div class="min-w-0">
      <?php if ($c['status'] === 'coming_soon'): ?>
        <p class="text-[13px] text-ink-500 truncate">Launching soon</p>
      <?php elseif (!$c['show_price'] || $c['price'] <= 0): ?>
        <p class="text-[13.5px] font-semibold truncate">Price on request</p>
      <?php else: ?>
        <p class="flex items-baseline gap-1 min-w-0 whitespace-nowrap"><?php if ($c['from']): ?><span class="text-[11px] text-ink-400">from</span><?php endif; ?><b class="text-[15px] sm:text-[19px] font-semibold tracking-tight"><?= e(store_inr($c['price'])) ?></b><?php if ($c['unit'] !== ''): ?><span class="text-[10.5px] sm:text-[11.5px] text-ink-500 truncate">/ <?= e($c['unit']) ?></span><?php endif; ?></p>
      <?php endif; ?>
      <?php if ($priced && ($c['compare'] || $perArea)): ?>
        <p class="text-[11px] text-ink-400 truncate"><?php if ($c['compare']): ?>M.R.P <del><?= e(store_inr($c['compare'])) ?></del><?php endif; ?><?= $c['compare'] && $perArea ? ' · ' : '' ?><?= $perArea ? e($perArea) : '' ?></p>
      <?php endif; ?>
      </div>
      <?php if ($c['cta'] === 'notify'): ?>
        <a href="<?= e($url) ?>#enquire" class="<?= $line ?> shrink-0"><?= store_icon('bell', '!w-3.5 !h-3.5') ?> Notify</a>
      <?php elseif ($c['cta'] === 'enquire'): ?>
        <a href="<?= e($url) ?>#enquire" class="<?= $line ?> shrink-0"><?= store_icon('message-circle', '!w-3.5 !h-3.5') ?> Enquire</a>
      <?php elseif ($c['cta'] === 'choose'): ?>
        <a href="<?= e($url) ?>" class="<?= $dark ?> shrink-0" aria-label="Choose <?= e($c['option_groups'] !== [] ? implode(' & ', array_slice($c['option_groups'], 0, 2)) : 'options') ?> for <?= e($c['name']) ?>"><?= store_icon('sliders-horizontal', '!w-3.5 !h-3.5') ?> Options</a>
      <?php elseif ($quick): ?>
        <form method="post" action="<?= e((string) route('store.cart.add')) ?>" class="shrink-0">
          <?= csrf_field() ?>
          <input type="hidden" name="product_id" value="<?= (int) $c['id'] ?>">
          <input type="hidden" name="variant_id" value="<?= (int) $c['default_variant_id'] ?>">
          <button class="cart-btn" aria-label="Add <?= e($c['name']) ?> to cart"><?= store_icon('plus', '!w-4 !h-4') ?> Cart</button>
        </form>
      <?php else: ?>
        <a href="<?= e($url) ?>" class="<?= $dark ?> shrink-0">View</a>
      <?php endif; ?>
    </div>
  </div>
</article>
