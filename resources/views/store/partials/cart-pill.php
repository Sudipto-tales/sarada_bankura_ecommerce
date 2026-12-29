<?php
/**
 * Floating "View cart" pill: up to 3 product photos, item count, opens /cart. Sits above the tab
 * bar or the product buy bar on phones and in the corner on desktop (store.css .cartpill).
 * store.js cartPill() keeps it in step after add / update / remove; hidden when the cart is empty.
 * #cart-lines feeds the − qty + steppers that replace "Add" buttons once a stone is in the cart.
 */
use App\Services\Store\Cart;

$peek = ['count' => 0, 'thumbs' => [], 'lines' => []];
try {
    $peek = Cart::peek();
} catch (\Throwable) {
}
$n = (int) $peek['count'];
$label = $n . ' item' . ($n === 1 ? '' : 's');
?>
<a href="<?= e(store_url('/cart')) ?>" id="cartPill" class="cartpill" data-n="<?= $n ?>" data-no-prefetch aria-label="View cart, <?= e($label) ?>"<?= $n ? '' : ' hidden' ?>>
  <span class="cp-thumbs" aria-hidden="true">
    <?php foreach ($peek['thumbs'] as $src): ?><img src="<?= e($src) ?>" alt="" width="40" height="40" loading="lazy" decoding="async"><?php endforeach; ?>
    <?php if ($peek['thumbs'] === []): ?><span class="cp-ph"><?= store_icon('shopping-cart') ?></span><?php endif; ?>
  </span>
  <span class="cp-txt"><b>View cart</b><small data-cp-count><?= e($label) ?></small></span>
  <span class="cp-go" aria-hidden="true"><?= store_icon('chevron-right') ?></span>
</a>
<script type="application/json" id="cart-lines"><?= store_json((object) $peek['lines']) ?></script>
