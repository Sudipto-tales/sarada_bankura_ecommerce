<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Scenario sets: the one part shown in the shop (docs/scenario-sets.md "One part in the shop").
 * The other parts are reached from the shown part's page. NULL = the first part.
 * Single writer: App\Services\Catalog\SetService.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_sets', function (Blueprint $t): void {
            $t->bigInteger('shown_product_id')->nullable();
        });
    }

    public function down(): void
    {
        // SQLite cannot drop a column without a table rebuild; the nullable column is harmless.
    }
};
