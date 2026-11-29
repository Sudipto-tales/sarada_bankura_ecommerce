<?php
/**
 * Delivery boy's phone screen (docs/delivery.md; design: html/admin/delivery.html).
 * $me, $tab (todo|load|done), $orders (DeliveryService::myOrders), $load, $done, $sheet, $reasons, $today.
 */
use App\Services\Delivery\DeliveryService as Delivery;

$inr = static fn(float $n): string => '₹' . \App\Services\Order\Money::format($n);
$short = static function (string $number): string { $p = explode('/', $number); return (string) end($p); };
$first = static fn(string $name): string => (string) strtok($name, ' ');
$lead = array_values(array_filter($orders, static fn($o) => $o['is_lead']));
$toCollect = array_sum(array_column($lead, 'due'));
$doneCount = count(array_filter($done, static fn($d) => $d['outcome'] === 'delivered'));
$todayLabel = (new DateTimeImmutable($today))->format('l, j M') . ' · IST';
$url = static fn(array $q = []): string => route('admin.delivery') . ($q ? '?' . http_build_query($q) : '');
$flash = [];
foreach (['error', 'warning', 'success'] as $k) {
    $m = session()->get($k);
    if (is_string($m) && $m !== '') {
        $flash[$k] = $m;
    }
}
$sheetOrder = $sheet['order'] ?? null;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#eee6d6">
<title>Deliveries · Maa Sarada</title>
<link rel="icon" type="image/png" href="<?= base_url('assets/image/favicon.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= base_url('assets/css/app.css') ?>">
<script src="https://unpkg.com/lucide@0.544.0/dist/umd/lucide.min.js"></script>
</head>
<body class="dlv min-h-screen<?= $sheetOrder ? ' dl-locked' : '' ?>">
<div class="max-w-[480px] md:max-w-3xl lg:max-w-6xl mx-auto min-h-screen flex flex-col pb-[env(safe-area-inset-bottom)]">

  <header class="sticky top-0 z-20 bg-sand/95 backdrop-blur px-4 lg:px-8 pt-4 lg:pt-6 pb-3 lg:pb-4 lg:grid lg:grid-cols-[440px_1fr] lg:gap-x-6 lg:items-center">
    <div class="flex items-center gap-3 lg:col-span-2">
      <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-yellow-300 to-amber-500 grid place-items-center text-amber-950"><i data-lucide="truck" class="w-5 h-5"></i></div>
      <div class="min-w-0 flex-1"><p class="font-extrabold text-[17px] leading-tight">Hi, <?= e($first((string) $me['name'])) ?></p><p class="text-[12px] text-muted"><?= e($todayLabel) ?></p></div>
      <a class="dl-ico !w-10 !h-10" aria-label="Refresh" href="<?= e($url(['tab' => $tab])) ?>"><i data-lucide="refresh-cw"></i></a>
      <form method="post" action="<?= route('admin.logout') ?>"><?= csrf_field() ?><button class="dl-ico !w-10 !h-10" aria-label="Log out" type="submit"><i data-lucide="log-out"></i></button></form>
    </div>
    <div class="mt-3 grid grid-cols-3 gap-2 lg:col-start-2 lg:row-start-2 lg:w-[420px] lg:justify-self-end">
      <div class="dl-panel rounded-2xl px-3 py-2.5"><p class="font-extrabold text-[20px] leading-none dl-num"><?= count($orders) ?></p><p class="text-[11px] text-muted mt-1">to deliver</p></div>
      <div class="dl-panel rounded-2xl px-3 py-2.5"><p class="font-extrabold text-[20px] leading-none dl-num text-[#1f7a4d]"><?= $doneCount ?></p><p class="text-[11px] text-muted mt-1">done today</p></div>
      <div class="dl-panel rounded-2xl px-3 py-2.5"><p class="font-extrabold text-[20px] leading-none dl-num<?= $toCollect > 0 ? ' text-[#a35d12]' : '' ?>"><?= e($inr($toCollect)) ?></p><p class="text-[11px] text-muted mt-1">to collect</p></div>
    </div>
    <nav class="mt-3 flex gap-1 p-1 rounded-2xl bg-[#e4dac7] lg:col-start-1 lg:row-start-2" role="tablist">
      <?php foreach ([['todo', 'To deliver', 'map-pin', count($orders)], ['load', 'Load list', 'package', null], ['done', 'Delivered', 'circle-check', null]] as [$k, $l, $ic, $c]): ?>
      <a class="dl-tab" role="tab" aria-selected="<?= $tab === $k ? 'true' : 'false' ?>" href="<?= e($url(['tab' => $k])) ?>"><i data-lucide="<?= $ic ?>" class="w-4 h-4"></i><?= $l ?><?php if ($c !== null): ?> <span class="dl-badge bg-ink text-white !px-1.5 !py-0.5"><?= (int) $c ?></span><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
  </header>

  <main class="flex-1 px-4 lg:px-8 pb-8 space-y-3 md:space-y-0 md:grid md:grid-cols-2 xl:grid-cols-3 md:gap-4 md:items-start md:content-start">
    <?php foreach (['error' => 'bg-red-50 text-[#a3401f]', 'warning' => 'bg-amber-100 text-amber-900'] as $k => $cls): if (isset($flash[$k]) && !$sheetOrder): ?>
      <p class="md:col-span-full rounded-2xl px-4 py-3 text-[13.5px] font-semibold <?= $cls ?>" role="alert"><?= e($flash[$k]) ?></p>
    <?php endif; endforeach; ?>

    <?php if ($tab === 'todo'): ?>
      <?php if ($newCount > 0): ?><p class="md:col-span-full rounded-2xl px-4 py-3 text-[13.5px] font-semibold bg-mint text-[#1f6a45] flex gap-2 items-center" role="status"><i data-lucide="bell-ring" class="w-4 h-4"></i><?= $newCount ?> new order<?= $newCount === 1 ? '' : 's' ?> given to you</p><?php endif; ?>
      <?php if (!$orders): ?>
        <div class="md:col-span-full dl-panel rounded-[22px] p-8 text-center mt-2"><div class="w-14 h-14 mx-auto rounded-2xl bg-mint grid place-items-center text-[#1f7a4d]"><i data-lucide="party-popper"></i></div>
          <h2 class="font-extrabold text-[18px] mt-3">Nothing to deliver</h2><p class="text-[13.5px] text-muted mt-1">The office will assign new orders here.</p></div>
      <?php else: ?>
        <?php foreach ([['Earlier — still to deliver', array_filter($orders, fn($o) => $o['late'])], ['Today', array_filter($orders, fn($o) => !$o['late'])]] as [$gLabel, $group]): if (!$group) continue; ?>
        <p class="md:col-span-full text-[11px] font-extrabold tracking-[.08em] uppercase text-muted pt-2"><?= e($gLabel) ?> · <?= count($group) ?></p>
        <?php foreach ($group as $o): $tel = preg_replace('/[^\d+]/', '', $o['phone']) ?? ''; $wa = preg_replace('/\D/', '', $o['phone']) ?? ''; if (strlen($wa) === 10) { $wa = '91' . $wa; } ?>
        <article class="dl-panel rounded-[22px] p-4" id="o<?= $o['id'] ?>">
          <div class="flex items-start gap-2">
            <div class="min-w-0 flex-1"><p class="text-[11.5px] font-semibold text-muted dl-num"><?= e($o['number']) ?></p><h2 class="font-extrabold text-[18px] leading-tight mt-0.5"><?= e($o['name']) ?></h2></div>
            <?php if (!empty($o['is_new'])): ?><span class="dl-badge bg-[#1f7a4d] text-white">New</span><?php endif; ?>
            <?php if (!$o['is_lead']): ?><span class="dl-badge bg-stone-200 text-stone-600">Helper</span><?php elseif ($o['late']): ?><span class="dl-badge bg-orange-100 text-orange-800">From <?= e(date('j M', (int) strtotime($o['planned']))) ?></span><?php else: ?><span class="dl-badge bg-amber-100 text-amber-800">Today</span><?php endif; ?>
          </div>
          <?php if ($o['attempts'] > 0): ?><p class="mt-2 text-[12.5px] rounded-xl bg-orange-50 text-orange-800 px-3 py-2 flex gap-2"><i data-lucide="rotate-ccw" class="w-4 h-4 shrink-0 mt-px"></i>Try <?= $o['attempts'] + 1 ?><?= $o['last_fail'] ? ' · last time: ' . e($o['last_fail']) : '' ?></p><?php endif; ?>
          <?php if ($o['address']): ?>
          <div class="mt-3 flex gap-3"><i data-lucide="map-pin" class="w-4 h-4 text-muted shrink-0 mt-0.5"></i><div class="text-[14px] leading-snug"><?= implode('<br>', array_map('e', $o['address'])) ?></div></div>
          <?php endif; ?>
          <?php if ($o['note'] !== ''): ?><p class="mt-2 text-[12.5px] text-muted flex gap-3"><i data-lucide="message-square-text" class="w-4 h-4 shrink-0"></i><?= e($o['note']) ?></p><?php endif; ?>
          <div class="mt-3 grid grid-cols-3 gap-2">
            <a class="dl-btn dl-btn-ghost !h-11 !text-[13px] !px-2" href="tel:<?= e($tel) ?>"><i data-lucide="phone"></i>Call</a>
            <a class="dl-btn dl-btn-ghost !h-11 !text-[13px] !px-2" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener"><i data-lucide="message-circle"></i>WhatsApp</a>
            <a class="dl-btn dl-btn-ghost !h-11 !text-[13px] !px-2" href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($o['map'])) ?>" target="_blank" rel="noopener"><i data-lucide="navigation"></i>Map</a>
          </div>
          <ul class="mt-3 rounded-2xl bg-white border border-line divide-y divide-line">
            <?php foreach ($o['items'] as $it): ?>
            <li class="px-3 py-2.5 flex items-start gap-3">
              <div class="min-w-0 flex-1"><p class="text-[14px] font-semibold leading-tight"><?= e($it['name']) ?></p><?php if ($it['opt'] !== ''): ?><p class="text-[12px] text-muted"><?= e($it['opt']) ?></p><?php endif; ?></div>
              <div class="text-right shrink-0"><p class="text-[14px] font-extrabold dl-num"><?= e(Delivery::qty($it['qty'], $it['unit'])) ?></p><?php if ($it['pack'] !== ''): ?><p class="text-[11.5px] text-muted dl-num"><?= e($it['pack']) ?></p><?php endif; ?></div>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php if ($o['is_lead']): ?>
          <div class="mt-3 rounded-2xl px-3 py-2.5 flex items-center gap-2 <?= $o['due'] > 0 ? 'bg-amber-100 text-amber-900' : 'bg-mint text-[#1f6a45]' ?>">
            <i data-lucide="<?= $o['due'] > 0 ? 'hand-coins' : 'badge-check' ?>" class="w-5 h-5"></i>
            <span class="text-[14px] font-bold"><?= $o['due'] > 0 ? 'Collect ' . e($inr($o['due'])) : 'Fully paid — collect nothing' ?></span></div>
          <div class="mt-3 grid grid-cols-[1fr,auto] gap-2">
            <a class="dl-btn dl-btn-go" href="<?= e($url(['deliver' => $o['id']])) ?>"><i data-lucide="circle-check"></i>Delivered</a>
            <a class="dl-btn dl-btn-ghost !px-4 text-[#a3401f]" href="<?= e($url(['fail' => $o['id']])) ?>"><i data-lucide="circle-x"></i>Can’t deliver</a>
          </div>
          <?php else: ?>
          <p class="mt-3 text-[12.5px] text-muted flex gap-2"><i data-lucide="info" class="w-4 h-4 shrink-0"></i>You’re helping on this one — the lead marks it delivered.</p>
          <?php endif; ?>
        </article>
        <?php endforeach; endforeach; ?>
      <?php endif; ?>

    <?php elseif ($tab === 'load'): ?>
      <div class="md:col-span-full dl-panel rounded-[22px] p-4" data-load-list="<?= e($today) ?>">
        <div class="flex items-center justify-between gap-2"><div><h2 class="font-extrabold text-[17px]">Load for today</h2><p class="text-[12.5px] text-muted"><?= count($lead) ?> order<?= count($lead) === 1 ? '' : 's' ?> · tick each item as it goes on the vehicle</p></div>
          <span class="dl-badge bg-stone-200 text-stone-700" data-load-count><?= count($load) ?> items</span></div>
        <?php if (!$load): ?><p class="text-[13.5px] text-muted mt-4">Nothing to load — no orders where you’re the lead today.</p><?php endif; ?>
        <ul class="mt-3 space-y-2 lg:space-y-0 lg:grid lg:grid-cols-2 lg:gap-2">
          <?php foreach ($load as $row): ?>
          <li><label class="dl-load flex items-start gap-3 rounded-2xl bg-white border border-line p-3 cursor-pointer">
            <input type="checkbox" class="mt-1 w-5 h-5 accent-[#1f7a4d]" data-load="<?= e($row['key']) ?>">
            <div class="min-w-0 flex-1"><p class="text-[14.5px] font-semibold leading-tight dl-load-name"><?= e($row['name']) ?><?php if ($row['opt'] !== ''): ?> <span class="text-muted font-normal">· <?= e($row['opt']) ?></span><?php endif; ?></p>
              <p class="text-[11.5px] text-muted mt-1"><?= implode('<br>', array_map('e', $row['parts'])) ?></p></div>
            <div class="text-right shrink-0"><p class="font-extrabold text-[17px] dl-num"><?= e(Delivery::qty($row['qty'], $row['unit'])) ?></p></div></label></li>
          <?php endforeach; ?>
        </ul>
        <p class="text-[12px] text-muted mt-3 flex gap-2"><i data-lucide="info" class="w-4 h-4 shrink-0"></i>Count boxes, not pieces. Orders planned for later days are not in this list.</p>
      </div>

    <?php else: ?>
      <?php $takenBy = []; foreach ($taken as $tp) { $takenBy[(int) $tp['order_id']][] = $tp; } $cashT = array_sum(array_map(fn($p) => $p['method'] === 'cash' ? (float) $p['amount'] : 0, $taken)); $upiT = array_sum(array_map(fn($p) => $p['method'] === 'upi' ? (float) $p['amount'] : 0, $taken)); ?>
      <div class="md:col-span-full dl-panel rounded-[22px] p-4 mt-2 flex items-center gap-3"><div class="w-10 h-10 rounded-xl bg-mint text-[#1f7a4d] grid place-items-center shrink-0"><i data-lucide="wallet" class="w-5 h-5"></i></div>
        <div class="min-w-0 flex-1"><p class="text-[12px] text-muted">Received today</p><p class="font-extrabold text-[20px] leading-tight dl-num"><?= e($inr($cashT + $upiT)) ?></p></div>
        <div class="text-right text-[12px] text-muted dl-num">Cash <?= e($inr($cashT)) ?><br>UPI <?= e($inr($upiT)) ?></div></div>
      <p class="md:col-span-full text-[11px] font-extrabold tracking-[.08em] uppercase text-muted pt-2">Today · <?= count($done) ?></p>
      <?php if (!$done): ?><div class="md:col-span-full dl-panel rounded-[22px] p-6 text-center text-[13.5px] text-muted">Nothing marked yet today.</div><?php endif; ?>
      <?php foreach ($done as $d): $ok = $d['outcome'] === 'delivered'; ?>
      <article class="dl-panel rounded-[20px] p-4">
        <div class="flex items-start gap-3"><div class="w-10 h-10 rounded-xl <?= $ok ? 'bg-mint text-[#1f7a4d]' : 'bg-orange-50 text-[#a3401f]' ?> grid place-items-center shrink-0"><i data-lucide="<?= $ok ? 'circle-check' : 'circle-x' ?>" class="w-5 h-5"></i></div>
          <div class="min-w-0 flex-1"><p class="font-bold text-[15px] leading-tight"><?= e($d['name']) ?></p><p class="text-[12px] text-muted dl-num"><?= e($d['number']) ?> · <?= $d['items'] ?> item<?= $d['items'] === 1 ? '' : 's' ?></p>
            <p class="text-[12px] text-muted mt-1"><?= e(date('g:i a', (int) strtotime($d['at']))) ?> · <?= $ok ? 'Delivered with customer code' : 'Couldn’t deliver: ' . e((string) $d['reason']) ?></p></div></div>
        <?php if ($ok): foreach ($takenBy[$d['id']] ?? [] as $tp): ?>
        <div class="mt-3 rounded-xl px-3 py-2 text-[13px] flex items-center justify-between gap-2 bg-mint text-[#1f6a45]"><span><b class="dl-num"><?= e($inr((float) $tp['amount'])) ?></b> <?= $tp['method'] === 'upi' ? 'UPI · ' . e((string) $tp['reference']) : 'Cash' ?></span><span class="dl-badge bg-white/70">Paid</span></div>
        <?php endforeach; endif; ?>
      </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </main>
</div>

<?php if ($sheetOrder): $o = $sheetOrder; $isDeliver = $sheet['kind'] === 'deliver'; ?>
<a class="fixed inset-0 z-30 bg-black/35" href="<?= e($url()) ?>" aria-label="Close" data-sheet-close></a>
<section class="fixed inset-x-0 bottom-0 md:bottom-auto md:top-1/2 md:-translate-y-1/2 z-40 max-w-[480px] md:max-w-[520px] mx-auto bg-cream rounded-t-[28px] md:rounded-[28px] p-5 md:p-6 pb-[calc(20px+env(safe-area-inset-bottom))] max-h-[92vh] md:max-h-[88vh] overflow-y-auto md:shadow-2xl" role="dialog" aria-modal="true">
  <div class="w-10 h-1.5 rounded-full bg-stone-300 mx-auto -mt-1 mb-4 md:hidden"></div>
  <div class="flex items-start gap-3"><div class="min-w-0 flex-1"><h2 class="font-extrabold text-[20px] leading-tight"><?= $isDeliver ? 'Mark delivered' : 'Can’t deliver' ?></h2><p class="text-[13px] text-muted dl-num"><?= e($o['number']) ?> · <?= e($o['name']) ?></p></div>
    <a class="dl-ico !w-10 !h-10" href="<?= e($url()) ?>" aria-label="Close"><i data-lucide="x"></i></a></div>
  <?php if (isset($flash['error'])): ?><p class="mt-4 rounded-2xl px-4 py-3 text-[13.5px] font-semibold bg-red-50 text-[#a3401f]" role="alert"><?= e($flash['error']) ?></p><?php endif; ?>

  <?php if ($isDeliver): ?>
  <form method="post" enctype="multipart/form-data" action="<?= route('admin.delivery.delivered', ['id' => $o['id']]) ?>" data-deliver-form><?= csrf_field() ?>
    <p class="mt-5 text-[14px] font-semibold">Ask <?= e($first($o['name'])) ?> for the 6-digit delivery code</p>
    <p class="text-[12.5px] text-muted">We sent it to the customer when the order left the shop.</p>
    <input class="dl-field mt-3 dl-num text-center tracking-[.4em] font-extrabold" name="otp" inputmode="numeric" maxlength="7" autocomplete="one-time-code" placeholder="••••••" required data-otp-plain aria-label="Delivery code">
    <div class="mt-3 flex justify-between gap-1.5" data-otp-row hidden><?php for ($i = 0; $i < 6; $i++): ?><input class="dl-otp dl-num" inputmode="numeric" maxlength="1" aria-label="Digit <?= $i + 1 ?>" data-otp="<?= $i ?>"><?php endfor; ?></div>
    <?php if ($o['due'] > 0): $om = $oldMoney; $m = in_array($om['collect'] ?? '', ['cash', 'upi', 'none'], true) ? $om['collect'] : 'cash'; ?>
    <div class="mt-5 rounded-2xl bg-amber-100 p-4" data-money>
      <p class="text-[14px] font-bold text-amber-900">Collect <?= e($inr($o['due'])) ?></p>
      <div class="mt-3 grid grid-cols-3 gap-2">
        <?php foreach (['cash' => ['Cash', 'banknote'], 'upi' => ['UPI', 'smartphone'], 'none' => ['Not collected', 'circle-slash']] as $k => [$l, $ic]): if ($k === 'upi' && !$upiReady) continue; ?>
        <label class="dl-pick"><input type="radio" name="collect" value="<?= $k ?>" class="sr-only" data-collect<?= $m === $k ? ' checked' : '' ?>><span class="dl-btn dl-btn-ghost !h-11 !text-[13px] !px-2 w-full"><i data-lucide="<?= $ic ?>"></i><?= $l ?></span></label>
        <?php endforeach; ?>
      </div>
      <div data-amount-box<?= $m === 'none' ? ' hidden' : '' ?>>
        <label class="block mt-3"><span class="text-[12px] text-amber-900/80">Amount received (up to <?= e($inr($o['due'])) ?>)</span><input class="dl-field mt-1 dl-num" name="amount" inputmode="decimal" value="<?= e((string) (($om['amount'] ?? '') !== '' ? $om['amount'] : rtrim(rtrim(number_format($o['due'], 2, '.', ''), '0'), '.'))) ?>"></label>
        <label class="block mt-2" data-utr-box<?= $m === 'upi' ? '' : ' hidden' ?>><span class="text-[12px] text-amber-900/80">UPI reference (UTR), 12 digits</span><input class="dl-field mt-1 dl-num" name="utr" inputmode="numeric" maxlength="14" placeholder="e.g. 432188761290" value="<?= e((string) ($om['utr'] ?? '')) ?>"></label>
      </div>
      <p class="text-[12px] text-amber-900/80 mt-2">What you record here marks the order paid straight away. A mistake can only be fixed by the office.</p>
    </div>
    <?php endif; ?>
    <?php for ($i = 1; $i <= Delivery::MAX_PHOTOS; $i++): ?>
    <label class="mt-<?= $i === 1 ? '5' : '2' ?> flex items-center gap-3 rounded-2xl bg-white border border-dashed border-line p-3 cursor-pointer" data-photo-slot="<?= $i ?>"<?= $i > 1 ? ' data-later' : '' ?>><i data-lucide="camera" class="w-5 h-5 text-muted"></i><span class="text-[14px] flex-1" data-photo-label><?= $i === 1 ? 'Photo of the unloaded goods' : 'Another photo' ?> <span class="text-muted">(optional)</span></span><input type="file" name="photo<?= $i ?>" accept="image/*" capture="environment" class="sr-only" data-photo></label>
    <?php endfor; ?>
    <button class="dl-btn dl-btn-go w-full mt-5" type="submit" data-confirm><i data-lucide="circle-check"></i>Confirm delivery</button>
    <p class="text-[12px] text-muted mt-3 text-center">Customer lost the code? Call the office — only they can mark it without a code.</p>
  </form>
  <?php else: ?>
  <form method="post" enctype="multipart/form-data" action="<?= route('admin.delivery.failed', ['id' => $o['id']]) ?>"><?= csrf_field() ?>
    <p class="mt-5 text-[14px] font-semibold">What happened?</p>
    <div class="mt-2 space-y-2">
      <?php foreach ($reasons as $k => $label): ?>
      <label class="flex items-center gap-3 rounded-2xl bg-white border border-line px-3 h-12 cursor-pointer"><input type="radio" name="reason" value="<?= e($k) ?>" class="w-5 h-5 accent-[#a3401f]" required><span class="text-[14px]"><?= e($label) ?></span></label>
      <?php endforeach; ?>
    </div>
    <label class="block mt-3"><span class="text-[12px] text-muted">Note for the office (optional)</span><textarea class="dl-field !h-20 py-3 mt-1" name="note" maxlength="300" placeholder="e.g. Neighbour says they come back after 6 pm"></textarea></label>
    <label class="mt-3 flex items-center gap-3 rounded-2xl bg-white border border-dashed border-line p-3 cursor-pointer" data-photo-slot="1"><i data-lucide="camera" class="w-5 h-5 text-muted"></i><span class="text-[14px] flex-1" data-photo-label>Photo <span class="text-muted">(optional)</span></span><input type="file" name="photo1" accept="image/*" capture="environment" class="sr-only" data-photo></label>
    <button class="dl-btn w-full mt-5 bg-[#a3401f] text-white" type="submit" data-confirm><i data-lucide="circle-x"></i>Report to office</button>
    <p class="text-[12px] text-muted mt-3 text-center">The goods come back with you. The office will set a new day or call the customer.</p>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if (isset($flash['success'])): ?><div class="dl-toast" role="status"><?= e($flash['success']) ?></div><?php endif; ?>

<script>
lucide.createIcons();
(function(){
  // Load-list ticks stay on this phone only (per day).
  var list=document.querySelector('[data-load-list]');
  if(list){
    var key='ms.load.'+list.dataset.loadList, ticks={};
    try{ticks=JSON.parse(localStorage.getItem(key)||'{}')||{}}catch(e){}
    var boxes=[].slice.call(list.querySelectorAll('[data-load]'));
    var paint=function(){var n=0;boxes.forEach(function(b){b.checked=!!ticks[b.dataset.load];b.closest('.dl-load').classList.toggle('is-done',b.checked);if(b.checked)n++;});
      var c=list.querySelector('[data-load-count]');if(c&&boxes.length){c.textContent=n+'/'+boxes.length+' loaded';c.className='dl-badge '+(n===boxes.length?'bg-mint text-[#1f6a45]':'bg-stone-200 text-stone-700');}};
    boxes.forEach(function(b){b.addEventListener('change',function(){ticks[b.dataset.load]=b.checked;try{localStorage.setItem(key,JSON.stringify(ticks))}catch(e){}paint();});});
    paint();
  }

  // 6 code boxes (paste fills all) in place of the plain field.
  var f=document.querySelector('[data-deliver-form]');
  if(f){
    var plain=f.querySelector('[data-otp-plain]'), row=f.querySelector('[data-otp-row]'), d=[].slice.call(row.querySelectorAll('[data-otp]')), go=f.querySelector('[data-confirm]');
    plain.hidden=true;plain.removeAttribute('required');row.hidden=false;
    var sync=function(){plain.value=d.map(function(x){return x.value}).join('');go.disabled=plain.value.length!==6;};
    d.forEach(function(b,i){
      b.addEventListener('input',function(){b.value=b.value.replace(/\D/g,'').slice(-1);if(b.value&&d[i+1])d[i+1].focus();sync();});
      b.addEventListener('keydown',function(e){if(e.key==='Backspace'&&!b.value&&d[i-1])d[i-1].focus();});
      b.addEventListener('paste',function(e){var g=((e.clipboardData||window.clipboardData).getData('text').match(/\d/g)||[]).slice(0,6);if(g.length){e.preventDefault();d.forEach(function(x,j){x.value=g[j]||''});sync();}});
    });
    sync();setTimeout(function(){d[0].focus()},150);
    var money=f.querySelector('[data-money]');
    if(money){var paintM=function(){var c=money.querySelector('[data-collect]:checked'),v=c?c.value:'none';money.querySelector('[data-amount-box]').hidden=v==='none';money.querySelector('[data-utr-box]').hidden=v!=='upi';};
      money.addEventListener('change',paintM);paintM();}
    [].slice.call(f.querySelectorAll('[data-later]')).forEach(function(l){l.hidden=true;});
  }

  // Photos: shrink to 1600 px JPEG in the browser before upload.
  [].slice.call(document.querySelectorAll('[data-photo]')).forEach(function(inp){
    inp.addEventListener('change',function(){
      var file=inp.files&&inp.files[0], slot=inp.closest('[data-photo-slot]'), lab=slot.querySelector('[data-photo-label]');
      if(!file)return;
      lab.textContent='Photo added ✓ '+file.name.slice(0,24);
      var next=document.querySelector('[data-photo-slot="'+(+slot.dataset.photoSlot+1)+'"]');if(next)next.hidden=false;
      if(!window.DataTransfer||!/^image\//.test(file.type))return;
      var img=new Image(),u=URL.createObjectURL(file);
      img.onload=function(){
        var s=Math.min(1,1600/Math.max(img.width,img.height)),c=document.createElement('canvas');c.width=Math.round(img.width*s);c.height=Math.round(img.height*s);
        c.getContext('2d').drawImage(img,0,0,c.width,c.height);URL.revokeObjectURL(u);
        c.toBlob(function(b){if(!b||b.size>=file.size)return;var dt=new DataTransfer();dt.items.add(new File([b],file.name.replace(/\.\w+$/,'')+'.jpg',{type:'image/jpeg'}));inp.files=dt.files;},'image/jpeg',0.82);
      };img.src=u;
    });
  });

  // One submit per form; Escape closes the sheet.
  [].slice.call(document.querySelectorAll('form')).forEach(function(fm){fm.addEventListener('submit',function(){var b=fm.querySelector('[type=submit]');if(b)setTimeout(function(){b.disabled=true},0);});});
  document.addEventListener('keydown',function(e){var c=document.querySelector('[data-sheet-close]');if(e.key==='Escape'&&c)location.href=c.href;});
  var t=document.querySelector('.dl-toast');if(t)setTimeout(function(){t.style.opacity=0},2600);
})();
</script>
</body>
</html>
