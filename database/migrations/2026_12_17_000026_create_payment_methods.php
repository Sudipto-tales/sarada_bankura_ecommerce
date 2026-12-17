<?php

use Vayu\Database\DB;
use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * "How you pay" at checkout (docs/payments.md "Payment methods").
 *
 *   payment_methods          one row per method once the admin saved it (defaults live in PaymentMethods)
 *   product_payment_blocks   methods switched OFF for a product; no rows = every method is allowed
 *   orders / payment_attempts.payment_method   what the customer chose (NULL on older and shop orders)
 *
 * Single writer: App\Services\Payment\PaymentMethods.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 12)->unique();                     // cash | upi | netbanking | emi
            $t->boolean('is_active')->default(true);
            $t->integer('sort')->default(0);
            $t->string('note', 160)->nullable();
            $t->text('settings')->nullable();                     // JSON: cash limit / EMI company
            $t->timestamps();
        });
        Schema::create('product_payment_blocks', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('product_id')->index();
            $t->string('method', 12);
        });
        // down() leaves these columns behind, so a re-run must not add them twice.
        if (!self::has('orders', 'payment_method')) {
            Schema::table('orders', function (Blueprint $t): void {
                $t->string('payment_method', 12)->nullable();
                $t->integer('emi_months')->nullable();
                $t->string('emi_provider', 120)->nullable();      // copied at order time
            });
        }
        if (!self::has('payment_attempts', 'payment_method')) {
            Schema::table('payment_attempts', function (Blueprint $t): void {
                $t->string('payment_method', 12)->nullable();
            });
        }
    }

    private static function has(string $table, string $column): bool
    {
        try {
            DB::select("SELECT $column FROM $table LIMIT 1");

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_payment_blocks');
        Schema::dropIfExists('payment_methods');
        // SQLite cannot drop a column without a table rebuild; the nullable columns are harmless.
    }
};
