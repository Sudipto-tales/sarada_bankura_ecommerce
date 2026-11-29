<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Delivery boys (docs/delivery.md). Written only by App\Services\Delivery\DeliveryService
 * (door payments: Payment\Ledger).
 *
 *   order_deliveries   + assigned_to (lead, admin_users.id), assigned_at, planned_date (IST), attempts
 *   delivery_helpers   extra delivery boys on an order (see it, can't mark it)
 *   delivery_attempts  one row per Delivered / Can't deliver
 *   delivery_photos    optional proof photos (media on the private disk)
 *   payments           + collected_by (delivery boy who took the money; collected_via = 'door')
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_deliveries', function (Blueprint $t): void {
            $t->bigInteger('assigned_to')->nullable()->index();
            $t->dateTime('assigned_at')->nullable();
            $t->date('planned_date')->nullable()->index();
            $t->integer('attempts')->default(0);
        });
        Schema::create('delivery_helpers', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('order_id')->index();
            $t->bigInteger('admin_user_id')->index();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('delivery_attempts', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('order_id')->index();
            $t->bigInteger('admin_user_id')->index();
            $t->string('outcome', 10);                 // delivered | failed
            $t->string('reason', 40)->nullable();
            $t->text('note')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('delivery_photos', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('order_id')->index();
            $t->bigInteger('attempt_id')->nullable()->index();
            $t->bigInteger('media_id');
            $t->bigInteger('admin_user_id');
            $t->dateTime('created_at')->nullable();
        });
        Schema::table('payments', function (Blueprint $t): void {
            $t->bigInteger('collected_by')->nullable()->index();
        });
    }

    public function down(): void
    {
        foreach (['delivery_photos', 'delivery_attempts', 'delivery_helpers'] as $table) {
            Schema::dropIfExists($table);
        }
        // SQLite cannot drop a column without a table rebuild; the nullable columns are harmless.
    }
};
