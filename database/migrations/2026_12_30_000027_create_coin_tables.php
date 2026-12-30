<?php

use Vayu\Database\Migrations\Migration;
use Vayu\Database\Schema\Blueprint;
use Vayu\Database\Schema\Schema;

/**
 * Sarada Coins: store wallet, rewards, milestones, referrals, coin shop (docs/coins.md).
 *
 *   coin_settings     one row, JSON (value per coin, caps, expiry, rewards); defaults live in Coins\Settings
 *   coin_lots         every credit, with what is left of it (spent first-to-expire first) and when it can be used
 *   coin_ledger       append-only history: every + and − (never edited; mistakes get a counter row)
 *   coin_holds        coins locked while a checkout payment window is open
 *   coin_orders       customers buying coins with money (paid through the payment window)
 *   coin_milestones   lifetime-spend tiers (₹10,000 → +500 coins …)
 *   coin_referral_codes / coin_referrals   share & earn
 *   coin_rewards / coin_vouchers           the coin shop and what customers redeemed there
 *
 * Single writer: App\Services\Coins\Wallet (lots, ledger, holds); the others write their own tables.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('coin_settings', function (Blueprint $t): void {
            $t->id();
            $t->text('settings')->nullable();
            $t->bigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('coin_lots', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('customer_id')->index();
            $t->string('kind', 8);                                // paid | promo
            $t->string('source', 20);                             // buy | milestone | streak | referral | welcome | refund | adjust
            $t->integer('coins');
            $t->integer('remaining');
            $t->dateTime('available_at')->nullable();             // rewards wait out the return window
            $t->dateTime('expires_at')->nullable();               // NULL = never (paid coins)
            $t->bigInteger('order_id')->nullable();               // the order that earned it
            $t->string('status', 10)->default('active');          // active | void (reward taken back before it was usable)
            $t->dateTime('created_at')->nullable();
            $t->addIndex(['customer_id', 'remaining']);
        });
        Schema::create('coin_ledger', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('customer_id')->index();
            $t->string('type', 20);                               // buy | earn | spend | refund | expire | adjust | redeem | void
            $t->string('source', 20)->nullable();
            $t->integer('coins');                                 // + in, − out
            $t->integer('paid_coins')->default(0);                // split of a spend (refunds go back the same way)
            $t->integer('promo_coins')->default(0);
            $t->decimal('value', 12, 2)->default(0);              // ₹ worth at the time
            $t->bigInteger('lot_id')->nullable();
            $t->bigInteger('order_id')->nullable()->index();
            $t->bigInteger('payment_id')->nullable();
            $t->bigInteger('coin_order_id')->nullable();
            $t->string('ref', 80)->nullable()->unique();          // idempotency key: one reward per event
            $t->string('note', 255)->nullable();
            $t->bigInteger('created_by')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('coin_holds', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('customer_id')->index();
            $t->bigInteger('payment_attempt_id')->nullable()->index();
            $t->integer('coins');
            $t->decimal('value', 12, 2);
            $t->text('voucher_ids')->nullable();                  // JSON: vouchers used by this checkout
            $t->string('status', 10)->default('open');            // open | captured | released
            $t->dateTime('expires_at');
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('coin_orders', function (Blueprint $t): void {
            $t->id();
            $t->string('number', 32)->unique();
            $t->bigInteger('customer_id')->index();
            $t->decimal('amount', 12, 2);                         // coin value bought
            $t->decimal('gst_amount', 12, 2)->default(0);
            $t->decimal('total', 12, 2);                          // what the customer pays
            $t->integer('coins');
            $t->integer('bonus_coins')->default(0);               // pack bonus (promo)
            $t->string('status', 10)->default('open');            // open | submitted | paid | rejected | expired
            $t->bigInteger('payment_attempt_id')->nullable();
            $t->decimal('received', 12, 2)->nullable();
            $t->dateTime('paid_at')->nullable();
            $t->timestamps();
        });
        Schema::create('coin_milestones', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 40);
            $t->decimal('threshold', 14, 2);
            $t->integer('coins');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('coin_referral_codes', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('customer_id')->unique();
            $t->string('code', 16)->unique();
            $t->integer('clicks')->default(0);
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('coin_referrals', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('referrer_id')->index();
            $t->bigInteger('referred_id')->unique();              // a customer can be referred once
            $t->string('status', 10)->default('joined');          // joined | rewarded | void
            $t->bigInteger('order_id')->nullable();
            $t->integer('referrer_coins')->default(0);
            $t->integer('referred_coins')->default(0);
            $t->dateTime('rewarded_at')->nullable();
            $t->timestamps();
        });
        Schema::create('coin_rewards', function (Blueprint $t): void {
            $t->id();
            $t->string('title', 120);
            $t->string('kind', 10);                               // gift (a product sent free with an order) | discount (₹ off)
            $t->string('description', 255)->nullable();
            $t->integer('coins');
            $t->bigInteger('product_id')->nullable();
            $t->bigInteger('variant_id')->nullable();
            $t->decimal('gift_qty', 10, 3)->default(1);
            $t->decimal('discount_value', 12, 2)->default(0);
            $t->decimal('min_order', 12, 2)->default(0);
            $t->integer('stock')->nullable();                     // NULL = unlimited
            $t->integer('per_customer')->default(1);
            $t->integer('valid_days')->default(90);               // voucher life after redeeming
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->integer('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('coin_vouchers', function (Blueprint $t): void {
            $t->id();
            $t->bigInteger('customer_id')->index();
            $t->bigInteger('reward_id')->index();
            $t->string('code', 20)->unique();
            $t->string('status', 10)->default('active');          // active | held | used | expired | refunded
            $t->integer('coins');
            $t->bigInteger('order_id')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['coin_vouchers', 'coin_rewards', 'coin_referrals', 'coin_referral_codes', 'coin_milestones', 'coin_orders', 'coin_holds', 'coin_ledger', 'coin_lots', 'coin_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
