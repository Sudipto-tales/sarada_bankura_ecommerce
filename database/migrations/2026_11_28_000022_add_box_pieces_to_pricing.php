<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Tile boxes (docs/tile-boxes.md): pieces per box and sq ft per piece. When both are set the
 * writers recompute pack_qty = pieces × area (App\Services\Catalog\BoxContents). No backfill:
 * existing rows keep their pack_qty. 000021 is reserved for scenario sets.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['product_pricing', 'product_variants'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->integer('pieces_per_box')->nullable();
                $t->decimal('piece_area', 10, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        // SQLite cannot drop a column without a table rebuild; the nullable columns are harmless.
    }
};
