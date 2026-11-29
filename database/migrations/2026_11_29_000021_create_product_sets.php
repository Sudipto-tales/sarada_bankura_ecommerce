<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Scenario sets (docs/scenario-sets.md, Option B): each tile part stays an ordinary product;
 * a set only groups the parts and may carry a set price (discount when the bag holds every part).
 * Single writer: App\Services\Catalog\SetService. No foreign keys (checked in code).
 *
 *   product_set_items.product_id is unique: a product belongs to at most one set.
 *   cart_items.set_id / order_items.set_id: 0 = not from a set.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('product_sets', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 150);
            $t->string('slug', 170)->unique();
            $t->string('status', 20)->default('draft'); // draft | active | archived
            $t->text('description')->nullable();
            $t->decimal('set_price', 12, 2)->nullable();
            $t->string('meta_title', 160)->nullable();
            $t->string('meta_description', 300)->nullable();
            $t->timestamps();
        });
        Schema::create('product_set_items', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('set_id')->index();
            $t->bigInteger('product_id')->unique();
            $t->string('part_label', 80)->nullable();
            $t->string('position', 20)->nullable(); // left | middle | right | top | bottom …
            $t->integer('sort')->default(0);
            $t->timestamps();
        });
        Schema::table('cart_items', function (Blueprint $t): void {
            $t->bigInteger('set_id')->default(0)->index();
        });
        Schema::table('order_items', function (Blueprint $t): void {
            $t->bigInteger('set_id')->default(0);
            $t->string('set_name', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_set_items');
        Schema::dropIfExists('product_sets');
        // SQLite cannot drop a column without a table rebuild; the set_id / set_name columns are harmless.
    }
};
