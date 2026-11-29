# Delivery screen (delivery boys)

**Built** (PRs #32 access + assignment, #33 screen, #34 money at the door, PR 4 notifications + filters). Final plan agreed with the owner 2026-11-29. Design reference: `html/admin/delivery.html`
(`?tab=todo|load|done`, `?sheet=deliver` / `?sheet=deliver&otp=wrong` / `?sheet=fail`, `?empty=1`;
demo delivery code `123456`).

## What it is

A phone-first page at `/admin/delivery` for our own delivery staff. A delivery boy sees **only the
orders assigned to him**: who, where, what to unload, and how much to collect. He marks each one
**Delivered** (with the customer's delivery code) or **Can't deliver** (with a reason). Prices,
invoices, payments, stock, customers and every other order stay hidden.

Couriers keep working as today (courier name + tracking at dispatch).

## Owner decisions (2026-11-29)

1. **Money at the door marks the order paid, and that's final.** When the delivery boy takes cash
   (or UPI) he records it and the order becomes **Paid** (or part-paid) straight away. No office
   approval and no cash-handover step.
2. **Photo proof is optional** (up to 3 photos), for Delivered and for Can't deliver.
3. **Several delivery boys:** each order has **one lead** (responsible for the code and the money)
   and optional **helpers** who see the same order but can't mark it.
4. **A delivery boy sees only today's deliveries** (IST). Orders planned for later appear on the day.
5. **No delivery or unloading charges** at the door, and **no cash alerts**.
6. **Delivery boys list (office):** each boy shows **today's deliveries** (delivered / to go / failed)
   and **today's amount received** (cash + UPI), with a date picker to look at another day.
7. The customer's 6-digit delivery code stays required. "Delivered without a code" stays office-only.

### Money rules

| Case | What happens |
| --- | --- |
| Cash, full due | Payment row `method = cash`, `collected_via = door`, `collected_by = him` → order Paid |
| Cash, less than due | Same, for the amount taken → order part-paid; "₹X still due" stays on the order |
| UPI at the door | He types the UTR (12 digits) → order Paid. A UTR already used on another payment is refused |
| More than due | Refused ("Due is only ₹X") |
| Mistake | He can't undo. Office reverses it on the order with a written reason (existing reversal path) |

### Photo rules

- Optional, up to 3, taken with the phone camera from the sheet (`<input capture>`), shrunk in the
  browser to 1600 px JPEG (~300 KB) before upload, one file per request (framework limit).
- Stored on the private disk, shown on the order detail.

### Several delivery boys

- **Dispatch:** "Our delivery: Lead [Raju ▾] · Helpers [Bapi ✕] [+]" and the planned date (default today).
- **Lead** sees the order with every button. **Helpers** see the card read-only (address, items, call);
  only the lead marks Delivered / Can't deliver or takes money.
- **Reassign / change date** (office, while dispatched) moves the lead; money already taken stays
  recorded against whoever took it.
- Load list is per lead (his van), for today.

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

- New permissions: `delivery.view` (own assigned orders, as lead or helper) and `delivery.collect`
  (record money at the door). New seeded role **Delivery** = `delivery.view`, `delivery.collect`, `orders.deliver`.
- **Delivery-only lock:** admin-access phase 5 (`can:` on every route) isn't built, and until then
  any staff login opens every page. So this ships with a small middleware, `DeliveryOnly`: a staff
  member whose permissions are **all** within the Delivery role can open only `/admin/delivery…`,
  `/admin/account…` and Log out; everything else gives 403. Login sends them straight to
  `/admin/delivery`. Built as `Delivery\DeliveryAccess`, enforced inside `AdminAuth` so every
  admin route group is covered (tests check all admin GET routes). Phase 5 later replaces it with normal `can:` checks.
- Every delivery endpoint loads the order with `WHERE status = dispatched AND (assigned_to = me OR
  I am a helper)` and answers 404 otherwise; marking and money need `assigned_to = me`. The Delivered tab shows today only, without phone or address.
- Owner / Order manager can also open the page (to see what a delivery boy sees).

## Office side

- **Dispatch dialog:** "Delivered by: ○ Our delivery boy [Raju ▾] [date: today]  ○ Courier [name,
  tracking]". Choosing a delivery boy fills `assigned_to`, `assigned_at`, `planned_date`. The
  customer gets the delivery code as today.
- **Reassign / change date** on the order detail delivery card while the order is dispatched.
- **Order list filter:** "Delivery boy" and "Failed delivery".
- **Order detail delivery card:** lead, helpers, planned date, attempts with reasons, photos, door
  payments with who took them.
- **Delivery boys list** (Staff → Delivery boys): one row per boy with today's delivered / to go /
  failed and **amount received today** (cash, UPI, total), a date picker, and a link to that day's
  orders and payments.

## Delivery boy's screen

| Tab | Shows |
| --- | --- |
| **To deliver** | His dispatched orders planned for **today** (IST) only, plus earlier days' orders still not delivered. Card: order number, customer, address + landmark, office note, Call / WhatsApp / Map, items (qty, unit, pieces), "Collect ₹X" or "Fully paid", earlier failed tries |
| **Load list** | Every product across **today's** orders added up (e.g. "Ivory Cream 600×600 · Polished — 37 boxes, 148 pcs") with which order each part is for, and a tick per item. Ticks are kept in the phone only (localStorage), not in the database |
| **Delivered** | Today only: time, outcome, money taken per order; header card shows today's cash + UPI received |

**Delivered:** sheet with 6 code boxes (paste works), optional photos (up to 3). If money is due:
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
payments             + collected_by bigint nullable index     -- delivery boy
                     (collected_via already exists: window | shop; door payments add 'door')
```

Door payments are written by `Payment\Ledger` (still the only writer of money), so
`orders.paid_amount` / `due_amount` update the usual way.

## Code

| Where | What |
| --- | --- |
| `Delivery\DeliveryService` (new) | `assign()`, `myOrders()`, `loadList()`, `markDelivered()` (OTP check → `OrderService::transition()`), `markFailed()`; only writer of `delivery_attempts` and the new `order_deliveries` columns |
| `Delivery\DoorPayments` (new) | `record()` → `Payment\Ledger` (paid at once); `dailySummary(date)` per delivery boy for the Delivery boys list |
| `Middleware\DeliveryOnly` (new) | the lock above |
| `Admin\DeliveryController` + `resources/views/admin/delivery/*` | the screen, sheets as small forms (works without JS for Delivered / Can't deliver) |
| Order dispatch dialog, order detail, order list, payments page | office side above |
| `config/permissions.php`, `Roles` seed | new permissions + Delivery role |
| Photo | browser shrink → `MediaService` (one file per request), private disk; `delivery_photos` written by `DeliveryService` |

Times and "today" use IST (project rule), computed in PHP.

## PRs

1. Migration 000023, permissions + Delivery role, `DeliveryOnly`, dispatch with lead + helpers,
   reassign, tests (lock covers every admin route; other people's orders give 404; helper can't mark).
2. Delivery screen: To deliver (today), Delivered (OTP + optional photos), Can't deliver, Load list.
3. Money at the door: paid at once through the ledger, part payments, UPI UTR, office reversal;
   Delivery boys list with today's deliveries and amount received.
4. Notifications: `delivery.assigned` to the boy, `delivery.failed` to the office.

## As built (PR 2)

- Sheets open server-side (`?deliver=ID`, `?fail=ID`) and post plain forms, so they work without JS.
  JS adds the 6 code boxes (paste fills all), photo shrink (1600 px JPEG) and load-list ticks
  (`localStorage` key `ms.load.<date>`).
- Photos: inputs `photo1`..`photo3` (one file per input name, framework limit) → `MediaService`
  private disk → `delivery_photos`. A failed photo never undoes the delivery; it shows a warning.
- The office note on the card is `orders.notes` (the one printed on documents), never `internal_note`.
- Styles: `.dl-*` classes in `resources/css/app.css` (kept apart from the admin `.btn` / `.field`).

## As built (PR 3)

- `Delivery\DoorPayments::check()` runs **before** the delivery is marked, so a bad amount or UTR
  leaves the order out for delivery and the code unused. Then `markDelivered()`, then `record()` →
  `Payment\Ledger::record()` with `collected_via = 'door'`, `collected_by`.
- UPI at the door goes to the shop's default UPI account (`Accounts::defaultUpi()`); with none set up,
  the UPI button is hidden and UPI is refused. UTR = 12 digits, refused if already on a payment.
- Taking money needs `delivery.collect`.
- Delivery boys list: `GET /admin/staff/delivery?date=` (`orders.view` + `payments.view`), linked
  under Orders ▸ Delivery boys. "To go" = orders still dispatched to him planned for that day or earlier.
- Order page, payments list and timeline label these "at the door by <name>".

## As built (PR 4)

- Admin notifications are one shared office feed, and delivery boys can't open it. So:
  - **Office → boy:** after dispatch or reassign to our delivery boy, the order page shows "Tell Raju —
    Send on WhatsApp" (wa.me link with order number, customer, area and the `/admin/delivery` link).
    Staff aren't on the WhatsApp API.
  - **On his screen:** orders given to him since he last opened the list get a **New** badge and a
    "N new orders given to you" line (last-seen time kept in his session).
  - **Boy → office:** `delivery.failed` in the bell feed (label "Couldn’t deliver", truck icon, links to the order).
- Order list filters: `?delivery=<boy id>` and `?delivery=failed` (still dispatched with a failed try).
- Not built: push / WhatsApp API messages to staff.
