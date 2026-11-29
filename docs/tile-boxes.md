# Tile boxes: pieces per box and sq ft per piece

**PR 1 built (2026-11-28): migration 000022, `App\Services\Catalog\BoxContents`, admin product + variant form, show page, importer columns. PR 2 built: storefront calculator (area types, waste chips, tile filters, box panel + converter, piece-based estimate, phone bar), product page, card and bag lines. PR 3 built: order line `pack_note` (migration 000024) on order, invoice and packing slip; breakage in pieces on stock adjustments. The to-scale "how it lays out" drawing is not built yet.** Design reference: `html/storefront/calculator.html`
(`?tile=ivory-cream-tiles`, `oak-plank-200x1200`, `glossy-wall-300x450`, `subway-white-75x300`,
`old-box-tile` for a box without a piece count, `statuario-white` for stone sold by the sq ft).

## The problem

Today a box product stores only its coverage: `product_pricing.unit = box`, `pack_qty = 10.76`,
`pack_unit = sq ft` ("1 box = 10.76 sq ft"). The shop can't say how many **tiles** are in a box or
how many pieces a room needs, and admins have to work out the sq ft per box by hand.

## The model

The admin enters what is printed on the box:

| Field | Example | Meaning |
| --- | --- | --- |
| Selling unit | `box` | price is per box (unchanged) |
| **Pieces per box** (`pieces_per_box`) | `4` | tiles in one box |
| **Sq ft per piece** (`piece_area`) | `3.875` | area of one tile; auto-filled from the tile size |
| Sq ft per box (`pack_qty`, `pack_unit = sq ft`) | `15.50` | **worked out** = pieces × sq ft per piece |

- `pack_qty` stays the one number the rest of the code reads (cart coverage, inventory
  conversion, product cards). When both new fields are set, the server **recomputes and saves**
  `pack_qty = round(pieces_per_box × piece_area, 3)` and `pack_unit = 'sq ft'`. Nothing that reads
  `pack_qty` today has to change.
- Both new fields are optional. A box product without them works exactly as now (sq ft per box only).
- Variants can override all three (a 600×600 and a 600×1200 variant have different boxes), the same
  "NULL = use the product's pricing row" rule as `product_variants.pack_qty` today.
- **Sq ft per piece from the size:** `piece_area = width_mm × height_mm ÷ 92,903.04`.
  600 × 600 mm → 3.875 · 300 × 450 → 1.453 · 200 × 1200 → 2.583. The admin form fills it from the
  `slab_size` attribute ("600 × 600 mm") when blank; the admin can overwrite it (supplier figures
  sometimes differ slightly because of rectification).

## The maths (server and calculator use the same rules)

```
need sq ft = area × (1 + waste %)
pieces     = ⌈ need ÷ piece_area ⌉
boxes      = ⌈ pieces ÷ pieces_per_box ⌉        then minimum / order_step as today
you get    = boxes × pieces_per_box pieces  ·  boxes × pack_qty sq ft
spare      = you get − pieces
no piece count → boxes = ⌈ need ÷ pack_qty ⌉     ·    sq ft product → qty = ⌈ need ⌉
```

Example: 518 sq ft + 8 % = 559.44 sq ft → 145 pieces of 3.875 sq ft → **37 boxes** of 4 = 148 pieces,
3 spare, covers 573.5 sq ft.

## Storefront

**Calculator page** (as in the design):

1. **Where are you tiling?** Each row is a *Floor* (length × width − minus), a *Wall* (total wall
   width × height − doors/windows) or a plain *Sq ft* figure. Waste chips by laying pattern:
   straight 5 % / 8 %, diagonal 12 %, herringbone 15 %.
2. **Choose a tile:** filter chips (floor / wall / marble & granite); each card shows the tile size,
   "4 pcs · 15.50 sq ft / box", price per box and per sq ft.
3. **What's in a box:** a picture of one box with its pieces and "1 box = 4 pieces × 3.875 sq ft =
   15.50 sq ft", plus a **quick converter** (boxes ⇄ pieces ⇄ sq ft).
4. **How it lays out:** the first floor/wall drawn to scale with full and edge-cut pieces.
5. **Estimate panel:** boxes to order, pieces in total, area, + waste, pieces needed, spare pieces,
   tiles + GST + total + advance, a per-area breakdown, "Add 37 boxes to bag". On phones a bar at the
   bottom keeps boxes · pieces · total in view.

**Elsewhere:**

- Product page buy box: under the box stepper, "= 16 pieces · 62 sq ft"; spec table rows
  "Pieces per box" and "Coverage per box".
- Product card: "1 box = 4 pcs · 15.50 sq ft · ₹148/sq ft".
- Bag line: "4 boxes · 16 pcs · 62 sq ft".
- Order line / invoice: description note "(16 pcs, 62.00 sq ft)" so the delivery team can check it.

## Admin

Product form → Pricing → "Box / pack contents" becomes:

```
1 box = [ 4 ] pieces  ×  [ 3.875 ] sq ft each  =  15.50 sq ft     (Fill from size: 600 × 600 mm)
```

Shown when the selling unit is `box` (or another `pack` unit). The old single "1 box = __ sq ft"
input remains for boxes where the piece count isn't known. The variant editor gets the same two
inputs. Product show page: "Box: 4 pcs × 3.875 sq ft = 15.50 sq ft".

Bulk import: new optional columns `pieces_per_box`, `piece_area` (and the variant CSV the same).
If `piece_area` is blank and `attr:slab_size` parses, it is filled from the size. The 2,708 imported
tiles are enquiry-only with no prices, so they don't appear in the calculator until priced; a later
"update" import can fill their pieces per box.

## Database — migration 000022

(000021 is reserved for scenario sets.)

```
product_pricing   + pieces_per_box  integer nullable
                  + piece_area      decimal(10,4) nullable     -- in pack_unit (sq ft)
product_variants  + pieces_per_box  integer nullable
                  + piece_area      decimal(10,4) nullable
```

No backfill: existing rows keep their `pack_qty` and work as today.

## Code

| Where | Change |
| --- | --- |
| `Catalog\BoxContents` (new) | `pieceAreaFromSize('600 × 600 mm')`, `packQty(pieces, area)`, `normalise()` used by every writer |
| `Admin\ProductController` + variant save | validate (pieces 1–999, area > 0), recompute `pack_qty` / `pack_unit` |
| `Import\ProductImporter` | new columns, size fallback, recompute `pack_qty` |
| `Store\Purchasable`, `Store\Calculator::stones()`, `Store\ProductPage` | return `pieces_per_box`, `piece_area`, tile size |
| `resources/views/store/calculator.php` + `store.js` | redesign per the mockup; piece-based maths |
| product page, product card, cart view | pieces lines above |
| `Inventory\InventoryService` | PR 3: accept `piece` as an enterable unit (1 box = N pieces) for breakage write-offs; stock stays in boxes |

`/cart/add` still re-checks the quantity; the qty posted is always **boxes**.

## PRs

1. Migration 000022, `BoxContents`, admin product + variant form, show page, importer columns, tests.
2. Storefront: `Calculator::stones()` + calculator page redesign, product page / card / bag lines, tests.
3. Order line note and invoice text; inventory "pieces" unit for breakage write-offs.

## Owner decisions (2026-11-28)

1. **Full boxes only.** No loose pieces on the storefront; repairs go through WhatsApp.
2. **Breakage is written off in pieces** (PR 3 is in scope, not optional): stock stays in boxes,
   and a breakage entry in pieces reduces it by pieces ÷ pieces per box.

## Open question

3. **Waste presets:** are 5 / 8 / 12 / 15 % (straight / straight / diagonal / herringbone) the
   extra percentages your fitters add?
