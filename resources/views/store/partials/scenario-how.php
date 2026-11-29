<?php
/**
 * "How this scenario set works" card — replaces the variant table on a part's page.
 *
 * @var array $set from Store\ScenarioSet::forProduct()
 */
$mode = $set['mode'];
$n = (int) $set['part_count'];
$stockText = static fn(array $pt): string => !$pt['buyable'] ? '<span class="text-copper font-semibold">Out of stock</span>'
    : ($pt['stock'] === 'low' ? '<span class="text-copper">Few left</span>' : '<span class="text-ink-500">In stock</span>');
$step = static fn(int $no, string $title, string $body): string => '<li class="flex gap-3"><span class="w-9 h-9 rounded-full bg-teal-50 text-teal font-bold grid place-items-center shrink-0">' . $no . '</span><p class="text-[14px] text-ink-500 leading-relaxed"><b class="text-ink">' . e($title) . '</b> — ' . e($body) . '</p></li>';
?>
<div id="setHow" class="scroll-mt-28">
  <p class="eyebrow">How this scenario set works</p>
  <h2 class="font-display text-[28px] leading-tight mt-1">One picture, <?= $n ?> boxes</h2>
  <?php if ($set['description'] !== ''): ?><p class="text-ink-500 mt-2 text-[14.5px]"><?= e($set['description']) ?></p><?php endif; ?>
  <?php if ($set['banner']): ?>
  <figure class="mt-5"><?= store_img($set['banner'], 'The full ' . $set['name'] . ' split into its ' . $n . ' parts', 'w-full rounded-2xl', true) ?>
    <figcaption class="mt-2 grid text-center text-[12.5px] text-ink-500" style="grid-template-columns:repeat(<?= $n ?>,minmax(0,1fr))">
      <?php foreach ($set['parts'] as $pt): ?><span class="<?= !$mode && $pt['here'] ? 'font-bold text-teal' : '' ?>"><?= e($pt['label']) ?><?php if ($pt['position'] !== ''): ?><br><span class="text-ink-400"><?= e($pt['position']) ?></span><?php endif; ?></span><?php endforeach; ?>
    </figcaption></figure>
  <?php endif; ?>
  <ol class="mt-6 space-y-3.5">
    <?= $step(1, 'Pick one part', 'tap its square. The photos, price and stock switch to that box, and you get only that part’s design.') ?>
    <?= $step(2, 'Or take the full set', 'one box of each part' . ($set['save'] > 0 ? ', ' . store_inr($set['save']) . ' cheaper than buying them one by one' : '') . '. The bag shows the ' . $n . ' boxes as separate lines.') ?>
    <?= $step(3, 'Lay them in order', 'Part 1 first, then each part in turn — the picture joins up across the joints.') ?>
  </ol>
  <div class="mt-6 overflow-x-auto"><table class="w-full text-[14px] min-w-[480px]">
    <thead><tr class="text-left text-[12px] uppercase tracking-[.1em] text-ink-400"><th class="py-2 pr-4 font-semibold">Part</th><th class="py-2 pr-4 font-semibold">SKU</th><th class="py-2 pr-4 font-semibold text-right">Price</th><th class="py-2 font-semibold text-right">Stock</th></tr></thead>
    <tbody>
    <?php foreach ($set['parts'] as $pt): $on = !$mode && $pt['here']; ?>
      <tr class="border-t border-ink/5 <?= $on ? 'bg-teal-50/60' : 'hover:bg-cream-50' ?>">
        <td class="py-3 pr-4"><a href="<?= e(store_url($pt['url'])) ?>" class="flex items-center gap-3 font-semibold"><?= store_img($pt['swatch'], '', 'w-10 h-10 rounded-lg object-cover') ?><?= e($pt['label']) ?></a></td>
        <td class="py-3 pr-4 text-ink-400 text-[12.5px] font-mono"><?= e($pt['sku']) ?></td>
        <td class="py-3 pr-4 text-right whitespace-nowrap font-semibold"><?= e(store_inr($pt['price'])) ?><span class="text-ink-400 text-[12px] font-normal">/<?= e($pt['unit'] ?: 'box') ?></span></td>
        <td class="py-3 text-right text-[12px] <?= $on ? 'font-bold text-teal' : '' ?>"><?= $on ? 'Viewing' : $stockText($pt) ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="border-t border-ink/5 <?= $mode ? 'bg-teal-50/60' : 'hover:bg-cream-50' ?>">
        <td class="py-3 pr-4"><a href="<?= e(store_url($set['here']['url']) . '?set=1') ?>" class="flex items-center gap-3 font-semibold"><?= store_img($set['scenario'], '', 'w-10 h-10 rounded-lg object-cover') ?>Full set · all <?= $n ?></a></td>
        <td class="py-3 pr-4 text-ink-400 text-[12.5px] font-mono"><?= $n ?> SKUs</td>
        <td class="py-3 pr-4 text-right whitespace-nowrap font-semibold"><?= e(store_inr($set['price'])) ?></td>
        <td class="py-3 text-right text-[12px] <?= $mode ? 'font-bold text-teal' : '' ?>"><?= $mode ? 'Viewing' : ($set['buyable'] ? ($set['save'] > 0 ? '<span class="text-teal">Save ' . e(store_inr($set['save'])) . '</span>' : '<span class="text-ink-500">Available</span>') : '<span class="text-copper font-semibold">Unavailable</span>') ?></td>
      </tr>
    </tbody></table></div>
  <ul class="mt-6 space-y-2 text-[13.5px] text-ink-500">
    <li class="flex gap-2"><?= store_icon('check', 'mt-0.5 text-teal shrink-0') ?>Buying one part gives only that part’s design — the picture stays incomplete until you add the others.</li>
    <li class="flex gap-2"><?= store_icon('check', 'mt-0.5 text-teal shrink-0') ?>Order all parts together so the tiles come from the same batch and the colours match.</li>
    <li class="flex gap-2"><?= store_icon('check', 'mt-0.5 text-teal shrink-0') ?>Need a bigger wall? 2 full sets repeat the picture twice.</li>
  </ul>
</div>
