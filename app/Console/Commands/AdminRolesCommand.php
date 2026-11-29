<?php

namespace App\Console\Commands;

use App\Services\AdminAccess\Roles;
use Vayu\Console\Command;

/**
 * php vayu admin:roles
 *
 * Adds starting roles from config/permissions.php that the database doesn't have yet (e.g. Delivery).
 * Existing roles are left exactly as the owner edited them, and no login is ever created — so it's
 * run by every deploy (bin/deploy/activate.sh), unlike admin:install which can print a password.
 */
class AdminRolesCommand extends Command
{
    protected static string $name = 'admin:roles';

    protected static string $description = 'Add missing starting admin roles (never touches logins or edited roles)';

    public function handle(array $args): int
    {
        try {
            $made = Roles::sync();
        } catch (\Throwable $e) {
            $this->error('Could not seed roles — did you run `php vayu migrate`? ' . $e->getMessage());

            return 1;
        }
        $made > 0 ? $this->info("Added {$made} role(s).") : $this->comment('Roles up to date.');

        return 0;
    }
}
