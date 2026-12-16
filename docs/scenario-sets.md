# Scenario sets (Option B)

**Built 2026-11-29 as PRs #26–#31 (open; merge 26 → 27 → 28 → 29 + 30 → 31). Owner decisions final 2026-11-29.** See "As built" at the end for where the build differs from the plan below. Design reference: `html/storefront/product.html?slug=sea-scenario-part-2`
(add `&set=1` for full-set mode, `&out=2` to see Part 2 out of stock). Demo data: `SCENARIO_SETS` and the
three `sea-scenario-part-*` products in `html/storefront/assets/store.js`.

## What it is

Some tiles make one picture across several boxes. Example: the **Sea scenario** comes as 3 packets,
each with its own design: Part 1 Sea (left), Part 2 Fishes (middle), Part 3 Sea shore (right). Laid
side by side they form the full scene.

A customer can buy **one part** or the **full set**.

## The model

- **Each part is an ordinary product** with its own SKU, price, stock row, images and page. Nothing in
  inventory, orders, invoices, GST or returns needs a new kind of line.
- A **set** only groups the parts. It holds the shared full-scene images, the small square image of the
  whole scene, and an optional set price.
- Buying the full set adds one cart line per part, all tagged with the set. Checkout turns the set price
  into an order-level discount.
- Stock stays **per product** (project rule). If Part 2 sells out, only Part 2 and the full set are
  blocked; Parts 1 and 3 can still be bought.

## Storefront behaviour (as in the design)

On a part's product page:

1. **Header:** "Scenario set · 3 parts", the set name, then "Part 2 · Fishes — part 2 of 3".
2. **Small square of the full scene** with "This is Part 2 of 3 — the middle section". Clicking it shows
   the "where it sits" image.
3. **Choose a part:** one square per part (its swatch, name, price or "Out of stock") plus a **Full set**
   square. A part square links to that part's own page; the Full set square stays on the page with `?set=1`.
4. **Gallery switches with the choice:**
   - one part → this part's design · where it sits in the full scene (others dimmed) · one box on a wall · full scene
   - full set → full scene · each part's design · full scene on a wall
5. **Price:** per box for a part; for the set, the set price with the parts' total crossed out and the saving.
   A "What you get" box lists the 3 boxes and the set discount.
6. **Suggestion and blocks:** a part page offers "Want the whole scene?"; when a part is out of stock the
   set shows "Unavailable" and says which part is missing.
7. **"How this scenario set works" card** replaces the variant table: wide banner split 1 | 2 | 3, three
   steps, a parts table (SKU, price, stock) and three tips.
8. **Phone buy bar:** price, "Change part", Add.

## Build plan

### 1. Database — migration 000021

| Change | Why |
| --- | --- |
| `product_sets`: id, name, slug (unique), status (`draft`/`active`/`archived`), description, `set_price` (nullable decimal), meta_title, meta_description, timestamps | The scenario |
| `product_set_items`: id, `set_id` (indexed), `product_id` (indexed, unique), `part_label`, `position` (`left`/`middle`/`right`…), sort | Parts and their order. A product belongs to at most one set |
| `cart_items.set_id` (bigInteger, default 0, indexed) | Group full-set lines; work out the discount |
| `order_items.set_id` (default 0) + `order_items.set_name` (nullable) | Orders and invoices show the set; returns know the box came from a set |

Vayu rules: no ENUM (strings with defaults), no foreign keys (checked in code), working `down()`.

### 2. Media roles

`MediaService::ROLES` gains:

- `swatch` — a part's square image in the picker (falls back to the cover)
- `scenario` — the set's small square of the full scene
- `banner` — the set's wide 3 : 1 strip for the "how it works" card

The set uses `owner_type = 'set'` in `media_links`; its full-scene images use the existing `cover` / `gallery`.

### 3. Single writer

`Catalog\SetService` is the only class that writes `product_sets` and `product_set_items`. Add it to the
single-writers table in `docs/README.md` when built.

### 4. Admin — new screen: Catalog → Scenario sets

Routes: `admin.sets.index`, `.create`, `.store`, `.edit`, `.update` (`POST …/{id}/update`), `.delete`
(`POST …/{id}/delete`).

Set form:

1. **Details:** name, slug, status, description.
2. **Parts:** product search; per part `part_label`, `position`, sort (drag to reorder); 2–6 parts.
   Rejects a product already in another set.
3. **Images:** full-scene cover, full scene on a wall (gallery), small square (`scenario`), banner.
4. **Pricing:** shows the parts' live total; optional set price; shows the saving; **rejects a set price
   above the total**.

Set list: KPI row, filter chips (active / draft / archived), parts count, stock state ("Part 2 out").

### 5. Admin — product form changes (`admin/products/create.php`)

- **Product media:** new **Swatch (square picker image)** slot next to Cover / Gallery / Room.
- **New read-only "Scenario set" box:** "Part 2 of 3 · Sea Scenario" with a link to the set. Sets are
  edited on their own screen, not in the product form.
- No new required fields. Details a part product needs, all in existing fields:

| Field | Example |
| --- | --- |
| Name | Sea Scenario · Part 2 — Fishes |
| SKU | MS-SC-SEA-2 |
| Price / selling unit | ₹1,450 per box |
| Pack quantity | 1 box = 9.69 sq ft |
| Opening stock, low-stock threshold | per part |
| Cover | the part's tile design |
| Room | one box on a wall |
| Swatch (new) | square crop for the picker |
| Attribute "Pattern" | Scenario · Part 2 of 3 (middle) |
| Short description | "… the middle box of the 3-part Sea scenario" |

### 6. Storefront code

| File | Change |
| --- | --- |
| `Store/ProductPage.php` | Load the set when the product is a part: parts (swatch, price, stock), set images, `?set=1` mode |
| `views/store/product.php` | Square picker, small scenario square, gallery by mode, "What you get", suggestion + blocked notes, "How this scenario set works" card, phone bar "Change part" |
| `Store/Cart.php` | `Cart::addSet(setId, qty)`: one transaction, adds every part with `set_id`, or nothing if any part can't be bought |
| `Store/CartController` + route | `POST /cart/add-set` |
| `views/store/cart.php` | Group lines sharing a `set_id` under the set name, with the discount line |
| `Store/Checkout.php` | Complete sets = min(qty of each part in the bag, whether added one by one or as a full set) × (parts' total − set price) → `orders.discount_amount`; copy `set_id` / `set_name` to `order_items`. Fewer than all parts → no discount |
| Product card | A part's card adds "Part 2 of 3 · Full set ₹3,999" |

### 7. Orders, invoices, returns

- Admin order view and invoice: set name above its lines. GST is still worked out on the order total after
  the discount.
- Returning one box from a set refunds its **share of the set price**, not the full part price
  (`ReturnService`).
- Admin "create order": product search offers sets too.

### 8. Import (later, optional)

Tile import gains optional `set_slug` and `set_part` columns; rows sharing a `set_slug` are linked into one set.

### 9. Tests (`tests/scenario_sets_test.php`)

- A part page loads its set and the 4 squares; `?set=1` switches mode.
- `addSet` adds all parts, or none when one is out of stock.
- The discount is right, and disappears when one part is removed.
- An order stores `set_id`, and each part's stock goes down.
- A return refunds the part's share of the set price.
- The set form rejects a set price above the total and a product already in another set.

## Build order (one PR each)

1. Migration 000021, `SetService`, admin Scenario sets screen
2. Swatch slot + "Scenario set" box on the product form
3. Product page
4. `Cart::addSet` + grouped bag
5. Checkout discount, orders, invoices
6. Returns rule, then import columns

## Owner decisions (2026-11-29)

1. **The discount is on the full set only.** A single part always costs its own price. The set price
   (optional, below the parts' total) applies only when the bag holds **every part** of the set.
   Worked out per complete set: `complete sets = min(qty of each part)`; discount =
   complete sets × (parts' total − set price). Buying all parts one by one counts the same as the
   "Full set" button, which is just a shortcut that adds one of each.
   Example: Parts ₹1,450 + ₹1,450 + ₹1,450 = ₹4,350, set price ₹3,999 → 2 of each part = ₹702 off;
   2 + 2 + 1 = one complete set → ₹351 off.
2. *(Replaced 2026-12-16, see "One part in the shop".)* **The shop lists the parts**, each as its own card ("Sea Scenario · Part 2 — Fishes"), with a small
   "Part 2 of 3 · Full set ₹3,999" line. There is **no separate set card**, because the parts together
   are the set. `show_parts_in_shop` and the set card in `Store/Listing.php` are dropped from the plan.

## As built (2026-11-29)

| PR | Step | What landed |
| --- | --- | --- |
| #26 | 1 | Migration 000021 (file `2026_11_29_000021_create_product_sets.php`), `Catalog\SetService` (+ `SetException`), media owner `set` and roles `swatch` / `scenario` / `banner`, admin Catalog → Scenario sets (`/admin/sets`) |
| #27 | 2 | Swatch upload (single `swatch` link, removable) and read-only "Scenario set" box on the product form |
| #28 | 3 | `Store\ScenarioSet` (read side), `ProductPage::load(…, $setMode)` + `?set=1`, partials `store/partials/scenario-pick.php` and `scenario-how.php` |
| #29 | 4 | `Cart::addSet`, `POST /cart/add-set` (`store.cart.add-set`), set lines grouped in the bag (`ScenarioSet::groups`) |
| #30 | 5 | `Cart::totals()['set_discount']`, checkout copies `set_id` / `set_name` to `order_items`, set row on the admin order view and invoice |
| #31 | 6 | Set discount moved onto the part lines; import columns `set_slug` / `set_part` |

Differences from the plan:

- **Discount is per line, not order-level.** Each part line gets
  `complete sets × part price × (parts' total − set price) / parts' total` in `order_items.discount_amount`
  (rounding on the last part, `ScenarioSet::lineDiscounts`); `orders.discount_amount` stays 0. The existing
  `ReturnService::valueCents` therefore refunds a returned box its share of the set price with no change to
  `ReturnService`, and ordinary lines in the same order are not reduced. Staff see an internal note
  "Scenario set Sea Scenario × 2 = −₹702.00".
- **Only active sets show** on the storefront and count for the discount. A set is blocked when any part is out
  of stock or can't be added (variants, enquiry-only, price on request).
- **Not built:** the "where it sits" image with the other parts dimmed (part pages show the part's own photos,
  then the full scene); drag-to-reorder in the set form (up/down buttons instead); admin "create order" offering
  sets.
- **Import:** rows sharing `set_slug` are linked in sheet order; a new set is created as **draft**, named from the
  slug; re-uploads append parts and keep existing labels; a set rule failure is an import warning, not an error.
- Tests: `tests/scenario_sets_test.php` covers every step.

## One part in the shop (owner, 2026-12-16)

Only **one part per set** is listed publicly. Staff pick it in the set form ("Show in shop"); with no
choice it is the first part.

- `product_sets.shown_product_id` (migration 000025), NULL = first part. Written by `SetService`; a chosen
  part that leaves the set falls back to the first. Imports keep the current choice.
- The other parts are left out of the shop, search, filters, categories, home, brands, related products, bag
  suggestions and counts. The rule lives in `Store\ScenarioSet::hiddenParts()` / `notHiddenSql()`: any new
  public product list must use it.
- Hidden parts are still picked on the shown part's page, their direct links open, and the calculator lists them.
- Searching a hidden part's name, label or SKU finds the shown part. Its card says "Part 1 of 3 · Full set ₹3,999".
- Nothing is hidden unless the set is active **and** all its parts are listed (active or coming soon),
  because otherwise the part picker is not shown and the hidden parts could not be reached.
