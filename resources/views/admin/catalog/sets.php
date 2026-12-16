<?php
use App\Services\Catalog\SetService;

$active = 'sets';
$title = 'Scenario sets';
$rows = $rows ?? [];
$count = $count ?? ['all' => 0, 'active' => 0, 'draft' => 0, 'archived' => 0, 'blocked' => 0];
$success = $success ?? null;
$error = $error ?? null;
$money = static fn($v): string => '₹' . number_format((float) $v, 0);

include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs">Catalog <i data-lucide="chevron-right"></i> Scenario sets</div><h1>Scenario sets<span style="color:#dca71f">.</span></h1></div>
  <div class="flex gap-2">
    <a class="btn gold" href="<?= route('admin.sets.create') ?>"><i data-lucide="plus" style="width:16px"></i>New set</a>
  </div>
</div>
<?php include __DIR__ . '/../partials/catalog-tabs.php'; ?>

<div class="statstrip">
  <div class="stat glass"><span class="metric-icon"><i data-lucide="layout-panel-left"></i></span><div><small>Sets</small><b><?= $count['all'] ?></b><em><?= $count['active'] ?> active</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#fff0bf;color:#9b6c0a"><i data-lucide="pencil-ruler"></i></span><div><small>Drafts</small><b><?= $count['draft'] ?></b><em>Not on the shop yet</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:<?= $count['blocked'] ? '#fbe1dc;color:#b3483a' : '#e4f4e9;color:#267a55' ?>"><i data-lucide="<?= $count['blocked'] ? 'circle-alert' : 'circle-check' ?>"></i></span><div><small>Full set blocked</small><b><?= $count['blocked'] ?></b><em><?= $count['blocked'] ? 'A part is out of stock' : 'Every active set can be bought' ?></em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#e3eef8;color:#3d6a92"><i data-lucide="archive"></i></span><div><small>Archived</small><b><?= $count['archived'] ?></b><em>Hidden from the shop</em></div></div>
</div>

<div class="card toolbar-card glass">
  <select class="btn" id="fStatus"><option value="">All statuses</option><?php foreach (SetService::STATUSES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
  <label class="checkline"><input type="checkbox" id="fArchived"> Archived sets</label>
  <label class="search-in"><i data-lucide="search"></i><input id="fSearch" placeholder="Search sets or parts…"></label>
</div>

<div class="card" style="padding:0">
  <div class="card-h" style="padding:20px 20px 0;align-items:flex-start">
    <div><div class="eyebrow">Tiles that make one picture</div><h3>Set library</h3><p class="text-xs muted mt-1">Each part is its own product with its own price and stock. A set groups them and can give a price for the full scene.</p></div>
    <span class="text-xs muted" id="setCount"></span>
  </div>
  <div class="tablewrap" style="border:0;border-radius:0 0 24px 24px;margin-top:12px">
    <table class="data" id="setTable">
      <thead><tr><th>Set</th><th>Parts</th><th>Parts total</th><th>Set price</th><th>Stock</th><th>Status</th><th data-noexport></th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r):
            $n = count($r['parts']);
            $saving = $r['set_price'] !== null ? $r['total'] - (float) $r['set_price'] : 0;
            $st = $r['status'] === 'archived' ? 'archived' : $r['status'];
        ?>
        <tr data-status="<?= e($st) ?>" data-search="<?= e(strtolower($r['name'] . ' ' . $r['slug'] . ' ' . implode(' ', array_map(static fn($p) => $p['name'] . ' ' . $p['sku'], $r['parts'])))) ?>">
          <td><span class="flex items-center gap-2">
            <?php if ($r['cover']): ?><img src="<?= e(base_url((string) $r['cover'])) ?>" alt="" style="width:44px;height:44px;border-radius:10px;object-fit:cover"><?php else: ?><span class="tagicon"><i data-lucide="layout-panel-left"></i></span><?php endif; ?>
            <span><a href="<?= route('admin.sets.edit', ['id' => $r['id']]) ?>"><b><?= e((string) $r['name']) ?></b></a><small class="block muted text-xs"><?= e((string) $r['slug']) ?></small></span>
          </span></td>
          <td><?= $n ?> part<?= $n === 1 ? '' : 's' ?><small class="block muted text-xs" style="max-width:240px"><?= e(implode(' · ', array_map(static fn($p) => (string) $p['sku'], $r['parts']))) ?></small><?php foreach ($r['parts'] as $i => $p): if ((int) $p['product_id'] === $r['shown']): ?><small class="block text-xs">Shown in shop: Part <?= $i + 1 ?><?= $p['part_label'] ? ' — ' . e((string) $p['part_label']) : '' ?></small><?php endif; endforeach; ?></td>
          <td><?= $money($r['total']) ?></td>
          <td><?php if ($r['set_price'] !== null): ?><b><?= $money($r['set_price']) ?></b><small class="block muted text-xs">saves <?= $money($saving) ?></small><?php else: ?><span class="muted">No set price</span><?php endif; ?></td>
          <td><?php if ($r['out']): ?><span class="status-dot warn"><?= e(implode(', ', $r['out'])) ?></span><?php else: ?><span class="status-dot ok">All parts in stock</span><?php endif; ?></td>
          <td><span class="status-dot <?= ['active' => 'ok', 'draft' => 'warn', 'archived' => 'off'][$st] ?? 'off' ?>"><?= e(SetService::STATUSES[$st] ?? $st) ?></span></td>
          <td data-noexport><span class="row-actions">
            <a class="iconbtn" title="Edit" href="<?= route('admin.sets.edit', ['id' => $r['id']]) ?>"><i data-lucide="pencil"></i></a>
            <button type="button" class="iconbtn danger" title="Delete" data-del="<?= e(route('admin.sets.delete', ['id' => $r['id']])) ?>" data-del-name="<?= e((string) $r['name']) ?>"><i data-lucide="trash-2"></i></button>
          </span></td>
        </tr>
        <?php endforeach; ?>
        <tr class="empty-row hidden"><td colspan="7" style="text-align:center;padding:36px" class="muted"><b>No sets found</b><br>Make one with “New set”, or change your filters.</td></tr>
      </tbody>
    </table>
  </div>
</div>

<?php
$scripts = <<<'JS'
<script>
(function(){
  msBindDelete();
  msFilterTable('setTable',{status:'fStatus'},'fSearch','fArchived','setCount','set');
})();
</script>
JS;
include __DIR__ . '/../partials/footer.php';
?>
