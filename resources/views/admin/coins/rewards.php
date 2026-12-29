<?php
/**
 * Admin ▸ Coins ▸ Coin shop (docs/coins.md): rewards customers buy with coins.
 *
 * @var list<array> $rewards @var array|null $edit null = list only, [] = new, row = editing @var array<int,int> $redeemed
 */
use App\Services\Coins\Shop;

$active = 'coins';
$title = 'Coin shop';
$coinTab = 'rewards';
$f = static fn(string $k, mixed $d = '') => (string) old($k, $edit[$k] ?? $d);
$err = static fn(string $k): string => error($k) !== null ? '<div class="err">' . e((string) error($k)) . '</div>' : '';
$date = static fn(?string $d): string => $d ? date('Y-m-d\TH:i', strtotime($d)) : '';
include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs"><a href="<?= route('admin.coins') ?>">Coins</a> <i data-lucide="chevron-right"></i> Coin shop</div><h1>Coin shop<span style="color:#dca71f">.</span></h1>
    <p class="text-sm muted" style="margin:4px 0 0">Rewards customers redeem with coins. A redeemed reward is a voucher they use at checkout: a free gift sent with the order, or ₹ off.</p></div>
  <a class="btn gold" href="<?= route('admin.coins.rewards') ?>?edit=new"><i data-lucide="plus" style="width:16px"></i>New reward</a>
</div>
<?php include __DIR__ . '/_tabs.php'; ?>

<?php if ($edit !== null): $kind = $f('kind', 'gift'); ?>
<section class="card" style="margin-bottom:18px">
  <div class="card-h"><div><div class="eyebrow"><?= $edit ? 'Edit reward' : 'New reward' ?></div><h3><?= e($edit['title'] ?? 'Reward') ?></h3></div></div>
  <form method="post" action="<?= $edit ? route('admin.coins.rewards.update', ['id' => $edit['id']]) : route('admin.coins.rewards.store') ?>" class="stack" style="margin-top:12px">
    <?= csrf_field() ?>
    <div class="grid2">
      <div class="field"><label>Name *</label><input name="title" maxlength="120" value="<?= e($f('title')) ?>" placeholder="e.g. Marble soap dish"><?= $err('title') ?></div>
      <div class="field"><label>Coin price *</label><input name="coins" inputmode="numeric" value="<?= e($f('coins')) ?>"><?= $err('coins') ?></div>
    </div>
    <div class="field"><label>Type *</label><div style="display:flex;gap:18px"><?php foreach (Shop::KINDS as $k => $l): ?><label class="checkline"><input type="radio" name="kind" value="<?= $k ?>"<?= $kind === $k ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div><?= $err('kind') ?></div>
    <div class="grid2">
      <div class="field"><label>Gift: product SKU or link name</label><input name="product" value="<?= e((string) old('product', $edit['product_id'] ?? '')) ?>" placeholder="SKU / slug / id"><div class="hint">Sent free (₹0 line) with the order the voucher is used on.</div><?= $err('product') ?></div>
      <div class="field"><label>Gift: option SKU / name · quantity</label><div style="display:flex;gap:8px"><input name="variant" value="<?= e((string) old('variant', $edit['variant_title'] ?? '')) ?>" placeholder="first option"><input name="gift_qty" inputmode="decimal" style="max-width:90px" value="<?= e($f('gift_qty', '1')) ?>"></div></div>
    </div>
    <div class="grid2">
      <div class="field"><label>Discount: ₹ off</label><input name="discount_value" inputmode="decimal" value="<?= e($f('discount_value')) ?>"><?= $err('discount_value') ?></div>
      <div class="field"><label>Minimum order (₹)</label><input name="min_order" inputmode="decimal" value="<?= e($f('min_order', '0')) ?>"></div>
    </div>
    <div class="field"><label>Short description</label><input name="description" maxlength="255" value="<?= e($f('description')) ?>"></div>
    <div class="grid2">
      <div class="field"><label>Stock (blank = unlimited)</label><input name="stock" inputmode="numeric" value="<?= e($f('stock')) ?>"></div>
      <div class="field"><label>Per customer · voucher valid (days)</label><div style="display:flex;gap:8px"><input name="per_customer" inputmode="numeric" style="max-width:90px" value="<?= e($f('per_customer', '1')) ?>"><input name="valid_days" inputmode="numeric" style="max-width:90px" value="<?= e($f('valid_days', '90')) ?>"></div><div class="hint">An unused voucher gives its coins back when it runs out.</div></div>
    </div>
    <div class="grid2">
      <div class="field"><label>Starts</label><input type="datetime-local" name="starts_at" value="<?= e((string) old('starts_at', $date($edit['starts_at'] ?? null))) ?>"></div>
      <div class="field"><label>Ends</label><input type="datetime-local" name="ends_at" value="<?= e((string) old('ends_at', $date($edit['ends_at'] ?? null))) ?>"></div>
    </div>
    <div class="grid2">
      <label class="checkline"><input type="checkbox" name="is_active" value="1"<?= (int) old('is_active', $edit['is_active'] ?? 1) ? ' checked' : '' ?>> Show in the coin shop</label>
      <div class="field"><label>Position</label><input type="number" name="sort" style="max-width:110px" value="<?= e($f('sort', '0')) ?>"></div>
    </div>
    <div style="display:flex;gap:8px"><button class="btn gold" type="submit">Save reward</button><a class="btn" href="<?= route('admin.coins.rewards') ?>">Cancel</a></div>
  </form>
</section>
<?php endif; ?>

<div class="card" style="padding:0"><div class="tablewrap" style="border:0;border-radius:24px"><table class="data">
  <thead><tr><th>Reward</th><th>Type</th><th class="r">Coins</th><th class="r">Stock</th><th class="r">Redeemed</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($rewards as $r): ?>
  <tr id="r<?= (int) $r['id'] ?>"><td><b><?= e((string) $r['title']) ?></b><small class="block muted text-xs"><?= $r['kind'] === 'gift' ? e(trim(($r['product_name'] ?? '—') . ' ' . ($r['variant_title'] ? '· ' . $r['variant_title'] : '') . ' × ' . rtrim(rtrim((string) $r['gift_qty'], '0'), '.'))) : e(\App\Services\Order\Money::inr($r['discount_value'], 0) . ' off' . ((float) $r['min_order'] > 0 ? ' above ' . \App\Services\Order\Money::inr($r['min_order'], 0) : '')) ?></small></td>
    <td><?= e(Shop::KINDS[$r['kind']] ?? $r['kind']) ?></td><td class="r"><b><?= number_format((int) $r['coins']) ?></b></td>
    <td class="r"><?= $r['stock'] === null ? '∞' : (int) $r['stock'] ?></td><td class="r"><?= (int) ($redeemed[$r['id']] ?? 0) ?></td>
    <td><?= (int) $r['is_active'] ? '<span class="ord-st ord-green">On</span>' : '<span class="ord-st ord-grey">Off</span>' ?></td>
    <td class="r"><a class="btn sm" href="<?= route('admin.coins.rewards') ?>?edit=<?= (int) $r['id'] ?>">Edit</a></td></tr>
  <?php endforeach; ?>
  <?php if (!$rewards): ?><tr><td colspan="7"><div class="cu-empty"><span class="metric-icon"><i data-lucide="gift"></i></span><b>No rewards yet</b><small>Add a free gift (a small product sent with an order) or a ₹-off voucher customers can buy with coins.</small></div></td></tr><?php endif; ?>
  </tbody></table></div></div>
<?php include __DIR__ . '/../partials/footer.php'; ?>
