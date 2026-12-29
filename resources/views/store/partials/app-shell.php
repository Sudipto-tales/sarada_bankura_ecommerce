<?php
/**
 * Floating glass tab bar, offline pill, navigation progress and pull-to-refresh (docs/mobile-app.md).
 * @var bool $tabbar @var string $active @var bool $cartpill
 */
use App\Services\Store\AppMode;
use App\Services\Store\Context;

$customer = Context::customer();
$cartCount = 0;
try {
    $cartCount = Context::cartCount();
} catch (\Throwable) {
}
// Wallet (Sarada Coins, docs/coins.md) took Saved's place; Saved lives in Account and the header heart.
$coinsOn = false;
$coinBal = 0;
try {
    $coinsOn = \App\Services\Coins\Settings::on();
    $coinBal = $coinsOn && $customer && !empty($customer['customer_id']) ? \App\Services\Coins\Wallet::chip((int) $customer['customer_id']) : 0;
} catch (\Throwable) {
}
$tabs = [
    ['/', 'house', 'Home', 'home'],
    ['/shop', 'layout-grid', 'Shop', 'shop'],
    $coinsOn ? ['/wallet', 'wallet', 'Wallet', 'wallet'] : ['/saved', 'heart', 'Saved', 'saved'],
    ['/cart', 'shopping-cart', 'Cart', 'bag'],
    [$customer ? '/account' : '/signin', 'user-round', $customer ? 'Account' : 'Sign in', 'account'],
];
?>
<div id="navProgress" class="np" aria-hidden="true"></div>
<div id="netBar" class="netbar" role="status" hidden><?= store_icon('wifi-off') ?> You’re offline · showing saved pages</div>
<?php if (AppMode::active()): ?><div id="ptr" class="ptr" aria-hidden="true"><?= store_icon('rotate-cw') ?></div><?php endif; ?>
<?php if ($tabbar): ?>
<nav id="tabBar" class="tabbar" aria-label="Quick">
  <?php foreach ($tabs as [$href, $icon, $label, $key]): $on = $active === $key; ?>
  <a href="<?= e(store_url($href)) ?>" class="tab-i"<?= $on ? ' aria-current="page"' : '' ?>>
    <span class="relative"><?= store_icon($icon) ?><?php if ($key === 'bag'): ?><b data-count="bag" class="<?= $cartCount ? 'grid' : 'hidden' ?> tab-badge bg-copper"><?= (int) $cartCount ?></b><?php elseif ($key === 'saved'): ?><b data-count="saved" class="hidden tab-badge bg-teal">0</b><?php elseif ($key === 'wallet' && $coinBal > 0): ?><b class="tab-coin" data-coin-badge><?= $coinBal >= 10000 ? e(rtrim(rtrim(number_format($coinBal / 1000, 1), '0'), '.')) . 'K' : number_format($coinBal) ?></b><?php endif; ?></span>
    <span><?= e($label) ?></span>
  </a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if (!empty($cartpill)): ?><?= store_partial('cart-pill') ?><?php endif; ?>
