<?php

use App\Services\Catalog\BoxContents as Box;
use Vayu\Application;
use Vayu\Database\DB;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/** Tile boxes PR 1 (docs/tile-boxes.md): BoxContents maths + migration 000022. */
return function (Assert $assert): void {
    $app = new Application(dirname(__DIR__));
    $app->config()->set('database.default', 'sqlite');
    $app->config()->set('database.connections.sqlite.database', ':memory:');

    // --- size → sq ft per piece
    $assert->equals('600 × 600 mm', 3.875, Box::pieceAreaFromSize('600 × 600 mm'));
    $assert->equals('300x450', 1.4531, Box::pieceAreaFromSize('300x450'));
    $assert->equals('200 X 1200 mm', 2.5833, Box::pieceAreaFromSize('200 X 1200 mm'));
    $assert->equals('60 × 60 cm', 3.875, Box::pieceAreaFromSize('60 × 60 cm'));
    $assert->equals('no size', null, Box::pieceAreaFromSize('Large'));
    $assert->equals('blank size', null, Box::pieceAreaFromSize(null));

    // --- normalise
    [$b, $err] = Box::normalise(['pieces_per_box' => '4', 'piece_area' => '3.875', 'pack_qty' => '10.76', 'pack_unit' => 'box']);
    $assert->equals('pieces win: pack_qty recomputed', 15.5, $b['pack_qty']);
    $assert->equals('pieces win: pack_unit sq ft', 'sq ft', $b['pack_unit']);
    $assert->equals('pieces int', 4, $b['pieces_per_box']);
    $assert->equals('no error', null, $err);

    [$b] = Box::normalise(['pieces_per_box' => '', 'piece_area' => '', 'pack_qty' => '10.76', 'pack_unit' => 'sq ft']);
    $assert->equals('old box kept', 10.76, $b['pack_qty']);
    $assert->equals('old box unit kept', 'sq ft', $b['pack_unit']);

    [$b] = Box::normalise(['pack_qty' => '', 'pack_unit' => 'sq ft']);
    $assert->equals('no pack → no pack unit', null, $b['pack_unit']);

    [$b, $err] = Box::normalise(['pieces_per_box' => '2.5', 'piece_area' => '3']);
    $assert->that('fractional pieces rejected', $err !== null && $b['pieces_per_box'] === null && $b['pack_qty'] === null);
    [, $err] = Box::normalise(['pieces_per_box' => '1000']);
    $assert->that('over 999 rejected', $err !== null);
    [, $err] = Box::normalise(['piece_area' => '0']);
    $assert->that('zero area rejected', $err !== null);

    $assert->equals('label', '4 pcs × 3.875 sq ft = 15.50 sq ft', Box::label(4, 3.875, 15.5));
    $assert->equals('label without pieces', null, Box::label(null, 3.875, 15.5));

    // --- pick: variant's own pieces, else the product's unless the variant has its own box
    $prod = ['pieces_per_box' => 4, 'piece_area' => 3.875];
    $assert->equals('pick: product', ['pieces_per_box' => 4, 'piece_area' => 3.875], Box::pick(null, $prod));
    $assert->equals('pick: variant inherits', ['pieces_per_box' => 4, 'piece_area' => 3.875], Box::pick(['pack_qty' => null], $prod));
    $assert->equals('pick: variant own', ['pieces_per_box' => 6, 'piece_area' => 2.5833], Box::pick(['pieces_per_box' => '6', 'piece_area' => '2.5833', 'pack_qty' => 15.5], $prod));
    $assert->equals('pick: variant own box, no pieces', ['pieces_per_box' => null, 'piece_area' => null], Box::pick(['pack_qty' => '21.53'], $prod));

    // --- migration adds nullable columns to pricing and variants
    foreach (['product_pricing', 'product_variants'] as $table) {
        Schema::create($table, function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('product_id');
            $t->string('unit')->nullable();
            $t->decimal('pack_qty', 12, 3)->nullable();
            $t->string('pack_unit')->nullable();
        });
    }
    (require dirname(__DIR__) . '/database/migrations/2026_11_28_000022_add_box_pieces_to_pricing.php')->up();
    DB::table('product_pricing')->insert(['product_id' => 1, 'pack_qty' => 10.76]);
    DB::table('product_variants')->insert(['product_id' => 1, 'pieces_per_box' => 4, 'piece_area' => 3.875, 'pack_qty' => 15.5]);
    $old = DB::table('product_pricing')->where('product_id', 1)->first();
    $assert->that('existing row: pieces null', $old['pieces_per_box'] === null);
    $v = DB::table('product_variants')->where('product_id', 1)->first();
    $assert->equals('variant pieces stored', 4, (int) $v['pieces_per_box']);
    $assert->equals('variant area stored', 3.875, (float) $v['piece_area']);

    // --- order line note (PR 3)
    DB::table('product_pricing')->insert(['product_id' => 2, 'unit' => 'box', 'pack_qty' => 15.5, 'pack_unit' => 'sq ft', 'pieces_per_box' => 4, 'piece_area' => 3.875]);
    DB::table('product_pricing')->insert(['product_id' => 3, 'unit' => 'box', 'pack_qty' => 10.76, 'pack_unit' => 'sq ft']);
    DB::table('product_pricing')->insert(['product_id' => 4, 'unit' => 'sq ft']);
    $assert->equals('note with pieces', '16 pcs, 62.00 sq ft', Box::note(2, 0, 4));
    $assert->equals('note without pieces', '43.04 sq ft', Box::note(3, 0, 4));
    $assert->equals('no note for sq ft products', null, Box::note(4, 0, 100));
};
