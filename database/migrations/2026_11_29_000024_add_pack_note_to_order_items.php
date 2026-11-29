<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Tile boxes PR 3 (docs/tile-boxes.md): snapshot of what a box line holds, e.g. "16 pcs, 62.00 sq ft",
 * shown on the order, invoice and packing slip so the delivery team can check it.
 * Written by OrderService from App\Services\Catalog\BoxContents::note(). 000023 is reserved for delivery.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $t): void {
            $t->string('pack_note', 80)->nullable();
        });
    }

    public function down(): void
    {
        // SQLite cannot drop a column without a table rebuild; the nullable column is harmless.
    }
};
