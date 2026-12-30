<?php
/** Admin ▸ Coins tabs. @var string $coinTab */
$t = [['admin.coins', 'Settings & report', 'settings'], ['admin.coins.rewards', 'Coin shop', 'rewards'], ['admin.coins.wallets', 'Customer wallets', 'wallets']];
?>
<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px">
  <?php foreach ($t as [$r, $label, $k]): ?><a class="btn sm<?= $coinTab === $k ? ' gold' : '' ?>" href="<?= route($r) ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>
