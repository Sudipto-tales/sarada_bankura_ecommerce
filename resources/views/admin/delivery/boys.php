<?php
/** Delivery boys list (docs/delivery.md → Office side). $rows (DoorPayments::dailySummary), $date, $today. */
$active = 'orders.delivery';
$title = 'Delivery boys';
$inr = static fn(float $n): string => '₹' . \App\Services\Order\Money::format($n);
$tot = ['delivered' => 0, 'failed' => 0, 'to_go' => 0, 'cash' => 0.0, 'upi' => 0.0];
foreach ($rows as $r) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $r[$k];
    }
}
$isToday = $date === $today;
include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs">Orders <i data-lucide="chevron-right"></i> Delivery boys</div><h1>Delivery boys<span style="color:#dca71f">.</span></h1></div>
  <form method="get" action="<?= route('admin.delivery.boys') ?>" style="display:flex;gap:8px;align-items:center">
    <input class="btn" type="date" name="date" value="<?= e($date) ?>" max="<?= e($today) ?>" onchange="this.form.submit()" aria-label="Day">
    <?php if (!$isToday): ?><a class="btn" href="<?= route('admin.delivery.boys') ?>">Today</a><?php endif; ?>
  </form>
</div>

<div class="statstrip">
  <div class="stat glass"><span class="metric-icon" style="background:#e4f4e9;color:#267a55"><i data-lucide="package-check"></i></span><div><small>Delivered</small><b><?= $tot['delivered'] ?></b><em><?= $isToday ? 'Today' : e(date('j M Y', (int) strtotime($date))) ?></em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#fff0bf;color:#91670a"><i data-lucide="truck"></i></span><div><small>To go</small><b><?= $tot['to_go'] ?></b><em>Still out for delivery</em></div></div>
  <div class="stat glass"><span class="metric-icon" style="background:#fbe4dc;color:#a3401f"><i data-lucide="circle-x"></i></span><div><small>Couldn’t deliver</small><b><?= $tot['failed'] ?></b><em>Tries that day</em></div></div>
  <div class="stat glass"><span class="metric-icon"><i data-lucide="wallet"></i></span><div><small>Received at the door</small><b><?= e($inr($tot['cash'] + $tot['upi'])) ?></b><em>Cash <?= e($inr($tot['cash'])) ?> · UPI <?= e($inr($tot['upi'])) ?></em></div></div>
</div>

<div class="card glass" style="padding:0">
  <div class="tablewrap" style="border:0">
    <table class="data">
      <thead><tr><th>Delivery boy</th><th>Delivered</th><th>To go</th><th>Couldn’t deliver</th><th>Cash</th><th>UPI</th><th>Total received</th></tr></thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="muted">No delivery boys yet. Add staff with the <b>Delivery</b> role under Staff.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><b><?= e($r['name']) ?></b></td>
          <td><?= $r['delivered'] ?></td>
          <td><?= $r['to_go'] ?></td>
          <td><?= $r['failed'] ? '<span class="ord-due">' . $r['failed'] . '</span>' : '0' ?></td>
          <td><?= e($inr($r['cash'])) ?></td>
          <td><?= e($inr($r['upi'])) ?></td>
          <td><b><?= e($inr($r['total'])) ?></b></td>
        </tr>
        <?php if ($r['payments']): ?>
        <tr><td colspan="7" style="padding-top:0">
          <ul class="text-sm" style="margin:0;padding-left:18px">
            <?php foreach ($r['payments'] as $p): ?>
            <li><a class="linkbtn" href="<?= route('admin.orders.show', ['id' => (int) $p['order_id']]) ?>"><?= e((string) $p['order_number']) ?></a> · <?= e((string) $p['customer_name']) ?> ·
              <b><?= e($inr((float) $p['amount'])) ?></b> <?= $p['method'] === 'upi' ? 'UPI ' . e((string) $p['reference']) : 'cash' ?> · <?= e((string) $p['payment_number']) ?> · <?= e(date('g:i a', (int) strtotime((string) $p['created_at']))) ?></li>
            <?php endforeach; ?>
          </ul></td></tr>
        <?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="text-xs muted" style="margin-top:12px">Money taken at the door marks the order paid straight away. To fix a mistake, open the order and void the payment with a reason.</p>
<?php include __DIR__ . '/../partials/footer.php'; ?>
