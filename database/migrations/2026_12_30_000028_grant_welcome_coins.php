<?php

use App\Services\Coins\Rewards;
use Vayu\Database\Migrations\Migration;

/**
 * Sarada Coins: accounts that existed before coins launched get the one-time welcome bonus
 * (welcome_coins, 100 by default), the same grant a new sign-up gets (docs/coins.md).
 * The grant's ref is per customer, so running this again never pays twice.
 */
return new class extends Migration {
    public function up(): void
    {
        Rewards::welcomeExisting();
    }

    public function down(): void
    {
        // Coins already granted stay in the wallets: the ledger is append-only.
    }
};
