<?php

namespace App\Services\Delivery;

use App\Services\AdminAccess\Roles;

/**
 * The delivery-only lock (docs/delivery.md → Access). A staff member whose permissions all sit
 * inside the Delivery role's set may open only the delivery screen, their account and Log out;
 * every other /admin page answers 403. Enforced by App\Middleware\AdminAuth for every admin route.
 * Admin-access phase 5 (`can:` on every route) will replace this.
 */
final class DeliveryAccess
{
    /** Paths a delivery-only login may open (exact, or followed by "/…"). */
    public const ALLOWED = ['/admin/delivery', '/admin/account', '/admin/password/set', '/admin/logout'];

    /** @return list<string> the Delivery role's permissions as shipped in config */
    public static function rolePermissions(): array
    {
        return array_values((array) (config('permissions.roles.delivery.permissions') ?? ['delivery.view', 'delivery.collect', 'orders.deliver']));
    }

    /** True when every permission this user holds is a delivery one (and they hold delivery.view). */
    public static function isDeliveryOnly(int $userId): bool
    {
        $perms = Roles::permissions($userId);
        if ($perms === [] || in_array('*', $perms, true) || !in_array('delivery.view', $perms, true)) {
            return false;
        }

        return array_diff($perms, self::rolePermissions()) === [];
    }

    public static function allows(string $path): bool
    {
        $path = '/' . trim($path, '/');
        foreach (self::ALLOWED as $p) {
            if ($path === $p || str_starts_with($path, $p . '/')) {
                return true;
            }
        }

        return false;
    }
}
