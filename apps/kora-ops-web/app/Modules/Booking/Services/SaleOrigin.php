<?php

namespace App\Modules\Booking\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Models\TerminalP501;

final class SaleOrigin
{
    /** @return array{sale_support:string,sale_terminal_id:int|null} */
    public static function current(): array
    {
        $terminal = request()->attributes->get('terminal');
        if ($terminal instanceof TerminalP501 && request()->attributes->get('ops_session')) {
            return ['sale_support' => 'p501', 'sale_terminal_id' => $terminal->getKey()];
        }

        return ['sale_support' => match (true) {
            request()->route() === null => 'unknown',
            request()->is('api/v1/passenger/*') => 'passenger_app',
            request()->is('api/*') => 'unknown',
            default => 'web',
        }, 'sale_terminal_id' => null];
    }

    /** @return array<string,mixed> */
    public static function payment(User $user): array
    {
        $origin = self::current();

        return $origin + ['seller_snapshot' => [
            'uuid' => $user->uuid, 'name' => $user->name,
            'role' => match (true) {
                $user->hasRole('agency_manager') => 'agency_manager',
                $user->hasRole('agency_agent') => 'agency_agent',
                $user->hasRole('conductor') => 'conductor',
                default => $user->getRoleNames()->first(),
            },
            'agency_uuid' => $user->agency?->uuid, 'agency_name' => $user->agency?->name,
            'terminal' => $origin['sale_terminal_id'] !== null ? request()->attributes->get('terminal')->serial_number : null,
        ]];
    }
}
