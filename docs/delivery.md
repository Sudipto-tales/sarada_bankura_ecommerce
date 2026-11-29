# Delivery screen (delivery boys)

**Planned, not built (2026-11-28).** Design reference: `html/admin/delivery.html`
(`?tab=todo|load|done`, `?sheet=deliver` / `?sheet=deliver&otp=wrong` / `?sheet=fail`, `?empty=1`;
demo delivery code `123456`).

## What it is

A phone-first page at `/admin/delivery` for our own delivery staff. A delivery boy sees **only the
orders assigned to him**: who, where, what to unload, and how much to collect. He marks each one
**Delivered** (with the customer's delivery code) or **Can't deliver** (with a reason). Prices,
invoices, payments, stock, customers and every other order stay hidden.

Couriers keep working as today (courier name + tracking at dispatch).

## Defaults used (owner to confirm)

1. **Money at the door:** yes, allowed. He records cash or UPI (+ UTR); it stays **"to confirm"**
   until the office confirms it when he hands the money over. Only then does it become a payment.
2. **Several delivery boys:** orders are assigned to one person at dispatch.
3. **Proof:** the customer's 6-digit delivery code is required. A photo of the unloaded goods is
   optional. "Delivered without a code" stays an office-only action (as today, with a written reason).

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

- New permissions: `delivery.view` (own assigned orders) and `delivery.collect` (record money at
  the door). New seeded role **Delivery** = `delivery.view`, `delivery.collect`, `orders.deliver`.
- **Delivery-only lock:** admin-access phase 5 (`can:` on every route) isn't built, and until then
  any staff login opens every page. So this ships with a small middleware, `DeliveryOnly`: a staff
  member whose permissions are **all** within the Delivery role can open only `/admin/delivery…`,
  `/admin/account…` and Log out; everything else gives 403. Login sends them straight to
  `/admin/delivery`. Phase 5 later replaces it with normal `can:` checks.
- Every delivery endpoint loads the order with `WHERE assigned_to = me AND status = dispatched`
  and answers 404 otherwise. Delivered history shows the last 7 days, without phone or address.
- Owner / Order manager can also open the page (to see what a delivery boy sees).

## Office side

- **Dispatch dialog:** "Delivered by: ○ Our delivery boy [Raju ▾] [date: today]  ○ Courier [name,
  tracking]". Choosing a delivery boy fills `assigned_to`, `assigned_at`, `planned_date`. The
  customer gets the delivery code as today.
- **Reassign / change date** on the order detail delivery card while the order is dispatched.
- **Order list filter:** "Delivery boy" and "Failed delivery".
- **Order detail delivery card:** assignee, planned date, attempts with reasons, photo, money
  "to confirm" with **Confirm** / **Not received** buttons (`payments.verify`).
- **Payments page:** new tab **From delivery** listing everything still "to confirm", grouped by
  delivery boy, so the office counts the cash he hands over in one go.

## Delivery boy's screen

| Tab | Shows |
| --- | --- |
| **To deliver** | His dispatched orders, grouped Today / Tomorrow / later by `planned_date` (IST). Card: order number, customer, address + landmark, office note, Call / WhatsApp / Map, items (qty, unit, pieces), "Collect ₹X" or "Fully paid", earlier failed tries |
| **Load list** | Every product across **today's** orders added up (e.g. "Ivory Cream 600×600 · Polished — 37 boxes, 148 pcs") with which order each part is for, and a tick per item. Ticks are kept in the phone only (localStorage), not in the database |
| **Delivered** | His last 7 days: time, code used, money collected and whether the office confirmed it |

**Delivered:** sheet with 6 code boxes (paste works). If money is due: Cash / UPI, amount (prefilled
with the due amount, editable), UTR for UPI. Optional photo. Wrong code → "Wrong code. N tries
left." On success: `delivered` transition, `delivery_attempts` row, `delivery_collections` row if
money was taken, customer's order page shows Delivered.

**Can't deliver:** reasons (not at home, phone not answered, wrong address, asked for another day,
refused, damaged on the way, vehicle problem) + optional note. Order stays `dispatched`;
`attempts` +1; office gets a `delivery.failed` notification and sets a new date or reassigns.
Goods come back on the vehicle; stock isn't touched (it left at dispatch). If the order is later
cancelled the existing return / restock flow applies.

## Database — migration 000023

(000021 scenario sets, 000022 tile boxes.)

```
order_deliveries     + assigned_to bigint nullable index     -- admin_users.id
                     + assigned_at datetime nullable
                     + planned_date date nullable            -- IST date
                     + attempts integer default 0
delivery_attempts    id, order_id idx, admin_user_id idx, outcome (delivered|failed), reason, note,
                     photo_media_id nullable, created_at
delivery_collections id, order_id idx, admin_user_id idx, amount decimal(12,2), method (cash|upi),
                     utr nullable, status (to_confirm|confirmed|rejected) default to_confirm,
                     payment_id nullable, decided_by nullable, decided_at nullable, note, created_at
```

Confirming a collection creates the `payments` row through `Order\PaymentService` (still the only
writer of money columns) with `collected_via = 'door'`. "Not received" sets `rejected` and needs a note.

## Code

| Where | What |
| --- | --- |
| `Delivery\DeliveryService` (new) | `assign()`, `myOrders()`, `loadList()`, `markDelivered()` (OTP check → `OrderService::transition()`), `markFailed()`; only writer of `delivery_attempts` and the new `order_deliveries` columns |
| `Delivery\Collections` (new) | `record()`, `confirm()` → `PaymentService`, `reject()`; only writer of `delivery_collections` |
| `Middleware\DeliveryOnly` (new) | the lock above |
| `Admin\DeliveryController` + `resources/views/admin/delivery/*` | the screen, sheets as small forms (works without JS for Delivered / Can't deliver) |
| Order dispatch dialog, order detail, order list, payments page | office side above |
| `config/permissions.php`, `Roles` seed | new permissions + Delivery role |
| Photo | `MediaService`, one file per request (framework limit), stored private |

Times and "today" use IST (project rule), computed in PHP.

## PRs

1. Migration 000023, permissions + Delivery role, `DeliveryOnly`, dispatch assignment, reassign, tests
   (lock covers every admin route; other people's orders give 404).
2. Delivery screen: To deliver, Delivered (OTP), Can't deliver, Load list, history; tests.
3. Money at the door: `delivery_collections`, office confirm / reject, Payments "From delivery" tab.
4. Photo proof and notifications (`delivery.assigned` in the delivery boy's inbox, `delivery.failed`,
   `delivery.collected` for the office).

## Open questions

1. Confirm the three defaults above.
2. Should a delivery boy see **tomorrow's** orders already (as in the design), or only today's?
3. Delivery charges or unloading charges collected separately at the door — do they exist?
