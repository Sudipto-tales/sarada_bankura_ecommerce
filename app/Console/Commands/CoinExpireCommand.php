<?php

namespace App\Console\Commands;

use App\Services\Coins\Wallet;
use Vayu\Console\Command;

/**
 * php vayu coins:expire [--quiet]
 *
 * Expires free (promo) coins past their date and releases coin holds of payment windows that
 * closed. Wallet pages also expire lazily, so the cron only keeps reports exact. Cron, daily:
 *   15 2 * * * cd /path/to/project && php vayu coins:expire --quiet
 */
class CoinExpireCommand extends Command
{
    protected static string $name = 'coins:expire';

    protected static string $description = 'Expire free coins past their date and release stale coin holds (cron)';

    public function handle(array $args): int
    {
        try {
            $n = Wallet::expireAll();
        } catch (\Throwable $e) {
            $this->error('Could not expire coins: ' . $e->getMessage());

            return 1;
        }
        if (!in_array('--quiet', $args, true) && !in_array('-q', $args, true)) {
            $this->info(number_format($n) . ' coin' . ($n === 1 ? '' : 's') . ' expired.');
        }

        return 0;
    }
}
