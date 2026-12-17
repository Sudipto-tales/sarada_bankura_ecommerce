<?php
/**
 * Payment methods (docs/payments.md): switch, order, note, cash limit and the EMI company.
 *
 * @var array<string, array> $methods @var array<string, ?string> $problems @var list<array> $history
 */
use App\Services\Payment\PaymentMethods;

$active = 'payments.methods';
$title = 'Payment methods';
$posted = is_array(old('methods', null)) ? old('methods') : null;
$val = static fn(string $code, string $k, mixed $saved): string => (string) ($posted !== null ? (is_scalar($posted[$code][$k] ?? null) ? $posted[$code][$k] : '') : $saved);
$plain = static fn($n): string => (float) $n > 0 ? rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.') : '';
$err = static fn(string $k): string => error($k) !== null ? '<div class="err">' . e((string) error($k)) . '</div>' : '';
$about = [
    'cash' => 'Customer pays ' . \App\Services\Order\PaymentService::ADVANCE_PERCENT . '% online with proof, and the rest in cash at delivery.',
    'upi' => 'Customer pays the full amount by UPI and sends the UTR or a screenshot.',
    'netbanking' => 'Customer transfers the full amount to your bank account and sends the UTR or a screenshot.',
    'emi' => 'Customer sends a request and pays nothing. You arrange it with the finance company.',
];
include __DIR__ . '/../partials/header.php';
?>
<div class="pagehead">
  <div><div class="crumbs"><a href="<?= route('admin.payments') ?>">Payments</a> <i data-lucide="chevron-right"></i> Payment methods</div><h1>Payment methods<span style="color:#dca71f">.</span></h1>
    <p class="text-sm muted" style="margin:4px 0 0">What customers see under “How you pay” at checkout. You can also switch options off for one product, in the last step of its form.</p></div>
</div>

<form method="post" action="<?= route('admin.payments.methods.save') ?>" class="stack" style="gap:16px">
  <?= csrf_field() ?>
  <?php foreach ($methods as $code => $m): $s = $m['settings']; $on = $posted !== null ? !empty($posted[$code]['is_active']) : $m['is_active']; $why = $problems[$code]; ?>
  <section class="card" data-method="<?= e($code) ?>">
    <div class="card-h">
      <div style="display:flex;gap:12px;align-items:center"><span class="metric-icon"><i data-lucide="<?= e($m['icon']) ?>"></i></span><div><h3 style="margin:0"><?= e($m['label']) ?></h3><span class="text-xs muted"><?= e($about[$code]) ?></span></div></div>
      <?php if (!$m['is_active']): ?><span class="ord-st ord-grey">Off</span><?php elseif ($why !== null): ?><span class="ord-st ord-amber">Hidden</span><?php else: ?><span class="ord-st ord-green">On</span><?php endif; ?>
    </div>
    <div class="stack" style="margin-top:14px">
      <?php if ($m['is_active'] && $why !== null): ?><p class="text-sm" style="margin:0;color:#8a5a00"><i data-lucide="info" style="width:14px;vertical-align:-2px"></i> Customers can’t see this yet. <?= e($why) ?><?php if (in_array($code, ['upi', 'netbanking'], true)): ?> <a class="linkbtn" href="<?= route('admin.payments.accounts') ?>">Open Receiving accounts</a><?php endif; ?></p><?php endif; ?>
      <label class="checkline"><input type="checkbox" name="methods[<?= $code ?>][is_active]" value="1"<?= $on ? ' checked' : '' ?>> Let customers choose <?= e($m['label']) ?></label>
      <?php if ($code === 'cash'): ?>
      <div class="field"><label for="cashLimit">Cash limit (₹) *</label><input id="cashLimit" name="methods[cash][limit]" inputmode="decimal" maxlength="14" style="max-width:220px" value="<?= e($val('cash', 'limit', $plain($s['limit']))) ?>"><div class="hint">Cash shows only when the order total is below this amount. Indian tax law restricts cash of ₹2 lakh or more, so ask your accountant before raising it.</div><?= $err('cash.limit') ?></div>
      <?php elseif ($code === 'emi'): $months = $posted !== null ? array_map('intval', (array) ($posted['emi']['months'] ?? [])) : $s['months']; ?>
      <div class="grid2">
        <div class="field"><label for="emiCompany">Finance company</label><input id="emiCompany" name="methods[emi][company]" maxlength="120" value="<?= e($val('emi', 'company', $s['company'])) ?>" placeholder="e.g. Bajaj Finserv"><div class="hint">Customers see this name. EMI can’t be switched on without it.</div><?= $err('emi.company') ?></div>
        <div class="field"><label for="emiPhone">Company phone</label><input id="emiPhone" name="methods[emi][phone]" inputmode="tel" maxlength="20" value="<?= e($val('emi', 'phone', $s['phone'])) ?>"><div class="hint">Staff only, shown on EMI orders.</div><?= $err('emi.phone') ?></div>
      </div>
      <div class="grid2">
        <div class="field"><label>Months offered</label><div style="display:flex;flex-wrap:wrap;gap:10px 18px;margin-top:4px"><?php foreach (PaymentMethods::EMI_MONTHS as $mo): ?><label class="checkline"><input type="checkbox" name="methods[emi][months][]" value="<?= $mo ?>"<?= in_array($mo, $months, true) ? ' checked' : '' ?>> <?= $mo ?></label><?php endforeach; ?></div><?= $err('emi.months') ?></div>
        <div class="field"><label for="emiMin">Minimum order (₹)</label><input id="emiMin" name="methods[emi][min]" inputmode="decimal" maxlength="14" value="<?= e($val('emi', 'min', $plain($s['min']))) ?>" placeholder="No minimum"><?= $err('emi.min') ?></div>
      </div>
      <?php endif; ?>
      <div class="grid2">
        <div class="field"><label>Note for customers</label><input name="methods[<?= $code ?>][note]" maxlength="160" value="<?= e($val($code, 'note', $m['note'])) ?>" placeholder="Optional, shown under the option"></div>
        <div class="field"><label>Position</label><input type="number" name="methods[<?= $code ?>][sort]" min="1" max="99" style="max-width:110px" value="<?= e($val($code, 'sort', $m['sort'])) ?>"><div class="hint">1 shows first.</div></div>
      </div>
    </div>
  </section>
  <?php endforeach; ?>
  <div><button class="btn gold" type="submit"><i data-lucide="check" style="width:16px"></i>Save payment methods</button></div>
</form>

<?php if ($history): ?>
<section class="card" style="margin-top:18px">
  <div class="card-h"><div><div class="eyebrow">Audit log</div><h3>Change history</h3></div></div>
  <div class="tablewrap" style="border:0;margin-top:8px"><table class="data"><thead><tr><th>When</th><th>Changes</th></tr></thead><tbody>
    <?php foreach ($history as $h): ?><tr><td class="whitespace-nowrap"><?= e(date('j M Y, g:i a', (int) strtotime((string) $h['created_at']))) ?></td><td class="text-xs"><?php foreach ($h['changes'] as $k => $c): ?><span class="sc-line"><b><?= e((string) $k) ?></b> <?= e((string) $c[0] !== '' ? (string) $c[0] : '—') ?> → <?= e((string) $c[1] !== '' ? (string) $c[1] : '—') ?></span><?php endforeach; ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
<?php include __DIR__ . '/../partials/footer.php'; ?>
