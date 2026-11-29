<?php
/**
 * Scenario set picker on a part's page (docs/scenario-sets.md): small square of the full scene,
 * then one square per part (links to that part's page) plus a Full set square (?set=1). No JS needed.
 *
 * @var array $set from Store\ScenarioSet::forProduct()
 */
$here = $set['here'];
$mode = $set['mode'];
$tile = static function (string $href, ?array $img, string $label, string $name, string $sub, bool $on, bool $off): string {
    return '<a href="' . e($href) . '" class="group flex flex-col items-center gap-1 text-center rounded-2xl py-2' . ($off ? ' opacity-60' : '') . '"' . ($on ? ' aria-current="page"' : '') . '>'
        . '<span class="relative block w-full max-w-[96px] aspect-square rounded-2xl overflow-hidden bg-teal-100 shadow-card ' . ($on ? 'ring-[3px] ring-teal ring-offset-2' : 'ring-1 ring-ink/10 group-hover:ring-ink/40') . '">'
        . store_img($img, $name, 'w-full h-full object-cover transition duration-300 group-hover:scale-105' . ($off ? ' grayscale' : ''))
        . ($on ? '<span class="absolute top-1.5 right-1.5 w-5 h-5 rounded-full bg-teal text-white grid place-items-center">' . store_icon('check', '!w-3 !h-3') . '</span>' : '') . '</span>'
        . '<b class="text-[13px] mt-1' . ($on ? ' text-teal' : '') . '">' . e($label) . '</b><span class="text-[11.5px] text-ink-500 leading-tight">' . e($name) . '</span>'
        . '<span class="text-[11.5px] font-semibold leading-tight ' . ($off ? 'text-copper' : 'text-ink') . '">' . e($sub) . '</span></a>';
};
$fullUrl = store_url($here['url']) . '?set=1';
?>
<?php if ($set['scenario']): ?>
<a href="#setHow" class="mt-5 w-full flex items-center gap-4 text-left bg-teal-50 hover:bg-teal-100 rounded-2xl p-3 pr-4 transition">
  <?= store_img($set['scenario'], 'The full ' . $set['name'], 'w-[76px] h-[76px] sm:w-[84px] sm:h-[84px] rounded-xl object-cover ring-[3px] ring-white shadow-card shrink-0') ?>
  <span class="min-w-0"><b class="block text-[14.5px]"><?= $mode ? 'You are buying the whole picture' : 'This is Part ' . (int) $here['no'] . ' of ' . (int) $set['part_count'] . ($here['position'] !== '' ? ' — the ' . e($here['position']) . ' section' : '') ?></b>
    <span class="block text-[13px] text-ink-500 leading-snug mt-0.5"><?= $mode ? 'One box of each part. Lay them in order: ' . e(implode(', ', array_column($set['parts'], 'label'))) . '.' : 'Lay all ' . (int) $set['part_count'] . ' parts side by side to complete the ' . e($set['name']) . '.' ?></span>
    <span class="block text-[13px] font-semibold text-teal mt-1 underline underline-offset-2"><?= $mode ? 'See the full scene' : 'See where Part ' . (int) $here['no'] . ' sits' ?></span></span>
</a>
<?php endif; ?>
<div class="mt-6 scroll-mt-28" id="setPick">
  <p class="text-[11.5px] uppercase tracking-[.14em] font-semibold mb-1 text-ink-500">Choose a part <span class="normal-case tracking-normal font-normal text-ink">· <?= e($mode ? 'Full set' : $here['label']) ?></span></p>
  <div class="grid gap-2" style="grid-template-columns:repeat(<?= count($set['parts']) + 1 ?>,minmax(0,1fr))">
    <?php foreach ($set['parts'] as $pt): ?>
      <?= $tile(store_url($pt['url']), $pt['swatch'], 'Part ' . $pt['no'], $pt['label'], $pt['buyable'] ? store_inr($pt['price']) : 'Out of stock', !$mode && $pt['here'], !$pt['buyable']) ?>
    <?php endforeach; ?>
    <?= $tile($fullUrl, $set['scenario'], 'Full set', 'All ' . $set['part_count'] . ' parts', $set['buyable'] ? store_inr($set['price']) : 'Unavailable', $mode, !$set['buyable']) ?>
  </div>
  <p class="mt-1 text-[12.5px] text-ink-500 flex items-start gap-1.5"><?= store_icon('info', 'text-teal mt-0.5 shrink-0') ?> Each part is a separate box with its own design. Buy one part, or the full set to get the whole picture.</p>
</div>
