# Sarada Coins

**Built 2026-12-30** (migrations 000027–000028, `app/Services/Coins/`). Store credit that customers earn,
buy and spend on this website only. It can't be cashed out or moved to another account, so it
is a closed-system prepaid instrument (no RBI licence needed). Every value below is an admin
setting (**Admin ▸ Coins**). Defaults are in `Coins\Settings::DEFAULTS`.

## Rules

- **Value:** 100 coins = ₹10 by default (`value_per_100`). Checkout fixes the ₹ value on the hold
  and on the order's payment, so a later change never touches old orders.
- **Coins are a payment, not a discount.** The order, its GST and the invoice stay the same. The
  coins appear on the order as a `payments` row with `method = coins` (`collected_via = coins`).
  Staff can't record coins by hand. They can only refund *to* coins ("Coins (back to the
  customer's wallet)" in the refund dialog).
- **Limits:** coins pay at most `max_percent` (50%) of the order, and never more than what is due
  now. On a cash order they go towards the 20% advance. The customer needs at least `min_redeem`
  coins to use any. If coins cover everything due now, no payment window opens and the order is
  created at once.
- **Paid vs free:** bought coins (`kind = paid`) never expire. Free coins (rewards, bonuses,
  refunds of free coins) expire after `promo_expiry_days` (365). A spend uses free coins expiring
  soonest first, then bought coins. A refund puts back bought coins first.
- **Return window:** rewards are credited at delivery but can be used only after `hold_days` (7).
  A completed return takes back the order's rewards that are still waiting
  (`Wallet::voidOrderRewards`).
- **Declined order:** every coin paid on it goes straight back to the wallet as a coins refund
  (`Rewards::rejected`), and the vouchers used on it become usable again.

## Earning

| Source | When | Setting |
| --- | --- | --- |
| Cashback | order delivered: % of the part paid in money | `earn_percent` (1%) |
| Milestones | lifetime spend (delivered, less returns) passes a tier, paid once per tier | tiers table: Bronze ₹10,000 → 500, Silver ₹1 lakh → 3,000, Gold ₹10 lakh → 25,000 |
| Streak | an order delivered in N calendar months in a row; paid at every full run | `streak_months` (3) → `streak_coins` (300) |
| Referral | the friend's first delivered order of at least `referral_min_order` | `referrer_coins` 500 / `referred_coins` 250 |
| Welcome | once per account: at sign-up, and accounts that existed before coins got it from migration 000028 (`Rewards::welcomeExisting`); free coins, usable at once | `welcome_coins` (100) |
| Pack bonus | buying a pack with a bonus % (free coins) | `buy_packs` |

Every grant has a `ref` (`cashback:<order>`, `milestone:<tier>:<customer>`, `streak:<customer>:<YYYY-MM>`,
`referral:<id>:referrer`…), so running an event twice never pays twice.

## Refer & earn

`/wallet/refer` shows the customer's code (`MS` + 6 characters), the link `/r/{code}`, a QR of
the link (vendored qrcodejs), Copy, WhatsApp and Web Share. Opening the link keeps the code in the
`ms_ref` cookie for 30 days. Creating an account links the new customer (`coin_referrals`). Self-referral,
a second referral and customers who already have orders are ignored.

"Your friends" on `/wallet/refer` (and the admin customer's coin card) shows every referred friend with
where the reward stands (`Referrals::list` → `state`, `Referrals::label`), summed as **Reward came /
Not yet / No reward**: `paid` (usable), `hold` (usable after the return window), `ordered` (order on the
way), `waiting` (no order yet), `missed` (first delivered order under `referral_min_order`, so no
reward) and `void` (that order was returned, reward taken back).

## Buying coins

`/wallet/buy`: packs or a custom amount between `buy_min` and `buy_max`. It opens the normal payment
window (context `coins`, a `coin_orders` row, no order). Staff verify it under **Payments ▸ To verify**.
`Ledger::verify` hands coin attempts to `Purchases::verify`, which credits paid coins (in
proportion if less arrived) plus the pack bonus. Rejecting it marks the coin order rejected.

**GST:** off by default (`buy_gst`). Under CBIC circular 243/37/2024 vouchers are taxed when the
goods are supplied, so GST is charged on the order the coins pay for. Charging it on the purchase
too would tax the customer twice. The owner's CA must confirm this before it changes.

## Coin shop

**Admin ▸ Coins ▸ Coin shop** lists rewards: a **gift** (a product sent free, as a ₹0 order line) or
a **discount** (₹ off above a minimum order: an order discount, so it lowers the GST base). Each
reward has stock, a per-customer limit, dates and a voucher life. Redeeming spends the coins and
creates a voucher (`coin_vouchers`). At checkout the customer applies vouchers (one discount, any
number of gifts) and `Checkout::withVouchers` reprices the bag. A voucher that runs out unused gives
its coins back.

## Checkout flow

```
Checkout::start ─ use_coins? ─ Pay::plan (balance, cap, due now)
   ├─ coins ≥ due now → payWithCoins: hold → OrderService::create → Wallet::capture (coins payment) → order page
   └─ else PayWindow::forCheckout(amount − coins) → Wallet::hold(attempt, coins, vouchers)
          customer submits → PayWindow::submit creates the order → Wallet::capture(hold, order)
          window closes / expires → hold released (Checkout::reconcile, releaseStale, coins:expire)
```

## Pages

- Storefront: the **Wallet** tab replaces Saved in the floating tab bar (Saved stays in Account
  and the header heart). There is a coin chip in the desktop header. Pages: `/wallet` (balance card,
  quick actions, milestones + streak, refer banner, coin shop rail, activity), `/wallet/buy`,
  `/wallet/refer`, `/wallet/shop`, `/wallet/history`. Checkout has a "Use N coins" box and
  coin vouchers.
- Admin: the customer profile has a **Coins** card (usable, waiting, held, bought vs free, last
  activity, coin purchases). **Coins** page: report, coin purchase requests (to verify first), the
  customers holding the most coins, settings, milestone tiers, audit log · **Coin shop** · **Customer
  wallets** (ledger, add / take away coins with a reason). Permissions: `settings.payment` for
  settings, shop and adjustments; `payments.view` to see wallets.

## Cron

`php vayu coins:expire --quiet`, daily, expires free coins and releases holds of windows that
closed. The wallet also expires lazily on every balance read.

## Not built

Coins + ₹ prices in the coin shop, coin push / WhatsApp notices ("300 coins expire on…"), coins
on admin-created orders, and tier perks beyond coins.
