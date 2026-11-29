# Delivery screen (delivery boys)

**Planned, not built. Final plan agreed with the owner 2026-11-29.** Design reference: `html/admin/delivery.html`
(`?tab=todo|load|done`, `?sheet=deliver` / `?sheet=deliver&otp=wrong` / `?sheet=fail`, `?empty=1`;
demo delivery code `123456`).

## What it is

A phone-first page at `/admin/delivery` for our own delivery staff. A delivery boy sees **only the
orders assigned to him**: who, where, what to unload, and how much to collect. He marks each one
**Delivered** (with the customer's delivery code) or **Can't deliver** (with a reason). Prices,
invoices, payments, stock, customers and every other order stay hidden.

Couriers keep working as today (courier name + tracking at dispatch).

## Owner decisions (2026-11-29)

1. **Money at the door marks the order paid at once.** When the delivery boy takes cash (or UPI) he
   records it and the order becomes **Paid** (or part-paid) straight away; the customer sees it on
   their order page. The office no longer approves each payment. What the office still does is
   **count the cash he hands over** (a "cash handover"), so every rupee stays traceable.
2. **Photo proof is required** for every delivery: one photo of the unloaded goods before he can
   press Delivered (up to 3). Also required for "Damaged on the way".
3. **Several delivery boys:** each order has **one lead** (responsible for the code, the money and the
   photo) and optional **helpers** who see the same order but can't mark it.
4. The customer's 6-digit delivery code stays required. "Delivered without a code" stays office-only.

### Money rules

| Case | What happens |
| --- | --- |
| Cash, full due | Payment row `method = cash`, `collected_via = door`, `collected_by = him` → order Paid. His **cash in hand** goes up |
| Cash, less than due | Same, for the amount taken → order part-paid; "₹X still due" stays on the order and his card |
| UPI at the door | He types the UTR (12 digits) → order Paid; the payment is flagged **"UTR to check"** and shows in the office's normal UPI check list. A UTR already used on another payment is refused |
| More than due | Refused ("Due is only ₹X") |
| Mistake | He can't undo. Office reverses it on the order with a written reason (existing reversal path); the cash in hand goes back down |
| Cash handover | Office opens **Cash with delivery boys**, picks a boy, sees every door payment not yet handed over, counts the cash, and confirms the total (or marks one "short" with a note). Those payments get `handover_id`; his cash in hand drops to ₹0 |

The delivery boy sees his **cash in hand** at the top of his screen. Owner gets a notification if a
boy's cash in hand stays above a limit (setting, default ₹50,000) or isn't handed over for 2 days.

### Photo rules

- Taken with the phone camera from the Delivered sheet (`<input capture>`), shrunk in the browser to
  1600 px JPEG (~300 KB) before upload, so it works on slow mobile data.
- One file per request (framework limit): each photo uploads as soon as it is taken; Delivered stays
  disabled until at least one has uploaded.
- Stored on the private disk, shown on the order detail; kept with the order like other documents.

### Several delivery boys

- **Dispatch:** "Our delivery: Lead [Raju ▾] · Helpers [Bapi ✕] [+]" and the planned date.
- **Lead** sees the order with every button. **Helpers** see the card read-only (address, items, call)
  so they can unload; only the lead marks Delivered / Can't deliver or takes money.
- **Reassign** (office, while dispatched) moves the lead; money already taken stays in the cash in
  hand of whoever took it.
- **Office board "Today's deliveries":** one column per boy: orders to go, delivered, failed, cash in
  hand.
- Load list is per lead (his van).

## Fit with the existing system

| Already built | Used for |
| --- | --- |
| `packed → dispatched → delivered` in `OrderService::transition()` | Delivered button = the same `dispatched → delivered` step, actor = the delivery boy |
| Delivery OTP on `order_deliveries` (hash, 7 days, 5 tries) | The code he types; same check, same try limit |
| `orders.deliver` permission (`config/permissions.php`) | Part of the new Delivery role |
| Staff login by mobile, WhatsApp invite (`Staff`, `Invites`) | Adding a delivery boy |
| Packing slip (items + qty, no prices) | Same item list on his cards |
| `orders.due_amount` (`PaymentService::syncOrder()`) | "Collect ₹X" |
| `InventoryService::consumeForOrder()` at dispatch | Unchanged: stock already left at dispatch |
| Tile boxes plan ([tile-boxes.md](tile-boxes.md)) | "37 boxes · 148 pcs · 573.5 sq ft" on each line |

## Access

- New permissions: `delivery.view` (own assigned orders, as lead or helper), `delivery.collect`
  (record money at the door) and, for the office, `delivery.handover` (count cash handed over). New seeded role **Delivery** = `delivery.view`, `delivery.collect`, `orders.deliver`.
- **Delivery-only lock:** admin-access phase 5 (`can:` on every route) isn't built, and until then
  any staff login opens every page. So this ships with a small middleware, `DeliveryOnly`: a staff
  member whose permissions are **all** within the Delivery role can open only `/admin/delivery…`,
  `/admin/account…` and Log out; everything else gives 403. Login sends them straight to
  `/admin/delivery`. Phase 5 later replaces it with normal `can:` checks.
- Every delivery endpoint loads the order with `WHERE status = dispatched AND (assigned_to = me OR
  I am a helper)` and answers 404 otherwise; marking and money need `assigned_to = me`. Delivered history shows the last 7 days, without phone or address.
- Owner / Order manager can also open the page (to see what a delivery boy sees).

## Office side

- **Dispatch dialog:** "Delivered by: ○ Our delivery boy [Raju ▾] [date: today]  ○ Courier [name,
  tracking]". Choosing a delivery boy fills `assigned_to`, `assigned_at`, `planned_date`. The
  customer gets the delivery code as today.
- **Reassign / change date** on the order detail delivery card while the order is dispatched.
- **Order list filter:** "Delivery boy" and "Failed delivery".
- **Order detail delivery card:** lead, helpers, planned date, attempts with reasons, photos, door
  payments with who took them and whether they were handed over.
- **Cash with delivery boys** (Payments menu, `delivery.handover`): per boy, the open door payments
  and the count-and-confirm form above.
- **Today's deliveries** board (see above).

## Delivery boy's screen

| Tab | Shows |
| --- | --- |
| **To deliver** | His dispatched orders, grouped Today / Tomorrow / later by `planned_date` (IST). Card: order number, customer, address + landmark, office note, Call / WhatsApp / Map, items (qty, unit, pieces), "Collect ₹X" or "Fully paid", earlier failed tries |
| **Load list** | Every product across **today's** orders added up (e.g. "Ivory Cream 600×600 · Polished — 37 boxes, 148 pcs") with which order each part is for, and a tick per item. Ticks are kept in the phone only (localStorage), not in the database |
| **Delivered** | His last 7 days: time, money collected and whether it has been handed over |

**Delivered:** sheet with 6 code boxes (paste works), photo (1 required, up to 3). If money is due:
Cash / UPI / Not collected, amount (prefilled with the due amount, editable, not above it), UTR for UPI. Wrong code → "Wrong code. N tries
left." On success: `delivered` transition, `delivery_attempts` row, `delivery_collections` row if
money was taken (a payment through `Payment\Ledger`, so the order shows Paid at once), customer's
order page shows Delivered.

**Can't deliver:** reasons (not at home, phone not answered, wrong address, asked for another day,
refused, damaged on the way, vehicle problem) + optional note. Order stays `dispatched`;
`attempts` +1; office gets a `delivery.failed` notification and sets a new date or reassigns.
Goods come back on the vehicle; stock isn't touched (it left at dispatch). If the order is later
cancelled the existing return / restock flow applies.

## Database — migration 000023

(000021 scenario sets, 000022 tile boxes, 000024 order line pack note.)

```
order_deliveries     + assigned_to bigint nullable index     -- lead, admin_users.id
                     + assigned_at datetime nullable
                     + planned_date date nullable            -- IST date
                     + attempts integer default 0
delivery_helpers     id, order_id idx, admin_user_id idx, created_at
delivery_attempts    id, order_id idx, admin_user_id idx, outcome (delivered|failed), reason, note, created_at
delivery_photos      id, order_id idx, attempt_id nullable idx, media_id, admin_user_id, created_at
payments             + collected_via string default 'office'  -- office | door
                     + collected_by bigint nullable index     -- delivery boy
                     + utr_check string nullable             -- pending | ok | wrong (door UPI)
                     + handover_id bigint nullable index
cash_handovers       id, admin_user_id idx (delivery boy), amount decimal(12,2), counted decimal(12,2),
                     short_note nullable, received_by, created_at
```

Door payments are written by `Payment\Ledger` (still the only writer of money), so
`orders.paid_amount` / `due_amount` update the usual way.

## Code

| Where | What |
| --- | --- |
| `Delivery\DeliveryService` (new) | `assign()`, `myOrders()`, `loadList()`, `markDelivered()` (OTP check → `OrderService::transition()`), `markFailed()`; only writer of `delivery_attempts` and the new `order_deliveries` columns |
| `Delivery\DoorPayments` (new) | `record()` → `Payment\Ledger` (paid at once), `cashInHand()`, `handover()`; only writer of `cash_handovers` and the `handover_id` / `utr_check` columns |
| `Middleware\DeliveryOnly` (new) | the lock above |
| `Admin\DeliveryController` + `resources/views/admin/delivery/*` | the screen, sheets as small forms (works without JS for Delivered / Can't deliver) |
| Order dispatch dialog, order detail, order list, payments page | office side above |
| `config/permissions.php`, `Roles` seed | new permissions + Delivery role |
| Photo | browser shrink → `MediaService` (one file per request), private disk; `delivery_photos` written by `DeliveryService` |

Times and "today" use IST (project rule), computed in PHP.

## PRs

1. Migration 000023, permissions + Delivery role, `DeliveryOnly`, dispatch with lead + helpers,
   reassign, tests (lock covers every admin route; other people's orders give 404; helper can't mark).
2. Delivery screen: To deliver, Delivered (OTP + required photo), Can't deliver, Load list, history.
3. Money at the door: paid at once through the ledger, part payments, UPI "UTR to check", cash in
   hand, Cash with delivery boys + handover, office reversal.
4. Today's deliveries board and notifications (`delivery.assigned` to the boy, `delivery.failed`,
   cash-in-hand limit / 2-day reminder to the owner).

## Still open (small)

1. Should a delivery boy see **tomorrow's** orders already (as in the design), or only today's?
   Proposed: yes, today and tomorrow.
2. Delivery or unloading charges collected at the door — do they exist? Proposed: no; add later as an
   order line if needed.
3. Cash-in-hand alert limit: ₹50,000 and 2 days?
