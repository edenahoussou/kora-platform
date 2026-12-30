<?php

use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Data\TerminalP501Status;

describe('SystemRole enum', function (): void {
    it('has all fourteen system roles', function (): void {
        expect(SystemRole::cases())->toHaveCount(14)
            ->and(array_column(SystemRole::cases(), 'value'))->toBe([
                'passenger',
                'bus_driver',
                'mechanic',
                'conductor',
                'agency_agent',
                'agency_manager',
                'operations_director',
                'commercial_director',
                'daf',
                'general_management',
                'system_admin',
                'kora_point_agent',
                'kora_point_supervisor',
                'kora_point_treasurer',
            ]);
    });

    it('returns permissions for each role', function (): void {
        expect(SystemRole::Passenger->permissions())->toBe(['parcels.customer', 'bookings.create', 'bookings.view-own', 'bookings.cancel', 'tickets.view', 'company-accounts.view', 'company-portal.access'])
            ->and(SystemRole::BusDriver->permissions())->toBe(['departures.progress', 'incidents.report', 'departures.view', 'notifications.view', 'trip-logs.create'])
            ->and(SystemRole::Conductor->permissions())->toContain('boarding.scan', 'seat-releases.create', 'parcels.scan')
            ->and(SystemRole::Conductor->permissions())->not->toContain('parcels.view', 'parcels.finance')
            ->and(SystemRole::GeneralManagement->permissions())->toContain('parcels.view', 'parcels.network')
            ->and(SystemRole::GeneralManagement->permissions())->not->toContain('parcels.intake', 'parcels.handoff', 'parcels.finance')
            ->and(SystemRole::KoraPointSupervisor->permissions())->toContain('kora-points.remit')
            ->and(SystemRole::KoraPointSupervisor->permissions())->not->toContain('kora-points.finance')
            ->and(SystemRole::CommercialDirector->permissions())->toContain('agencies.view', 'agencies.create', 'agencies.update', 'agencies.deactivate')
            ->and(SystemRole::SystemAdmin->permissions())->toBe(SystemRole::allPermissions());
    });

    it('grants every parcel permission to the system administrator', function (): void {
        $parcelPermissions = [
            'parcels.assign',
            'parcels.configure',
            'parcels.customer',
            'parcels.finance',
            'parcels.handoff',
            'parcels.hubs.delete',
            'parcels.intake',
            'parcels.network',
            'parcels.override',
            'parcels.scan',
            'parcels.tariffs',
            'parcels.view',
        ];

        expect(SystemRole::SystemAdmin->permissions())
            ->toContain(...$parcelPermissions);
    });

    it('differentiates bus_driver from conductor', function (): void {
        $driverPerms = SystemRole::BusDriver->permissions();
        $conductorPerms = SystemRole::Conductor->permissions();

        expect($driverPerms)->toBe(['departures.progress', 'incidents.report', 'departures.view', 'notifications.view', 'trip-logs.create'])
            ->and($conductorPerms)->not->toBe($driverPerms)
            ->and(count($conductorPerms))->toBeGreaterThan(count($driverPerms));
    });

    it('lists all permissions', function (): void {
        $all = SystemRole::allPermissions();

        expect($all)->toContain('agencies.view', 'agencies.create', 'agencies.update', 'agencies.deactivate')
            ->and($all)->toContain('bookings.create', 'boarding.scan', 'tickets.cancel', 'tickets.regularize', 'fiscalization.view')
            ->and($all)->toContain('network.view', 'network.create', 'network.update', 'network.deactivate')
            ->and($all)->toContain('cash.transfer.create', 'cash.transfer.approve', 'cash.media.view', 'cash.adjust')
            ->and($all)->toContain('cash.view-agency', 'cash.view-network')
            ->and($all)->toContain('assisted-bookings.view-agency', 'assisted-bookings.claim', 'assisted-bookings.view-network', 'assisted-bookings.refuse')
            ->and($all)->toContain('fiscalization.payload.view', 'expenses.create', 'expenses.reverse', 'expenses.export')
            ->and($all)->toContain('notifications.view', 'departures.progress', 'incidents.report')
            ->and($all)->toContain('users.view', 'users.manage', 'roles.view', 'roles.manage')
            ->and($all)->toContain('settings.general.view', 'settings.general.manage', 'settings.operations.view', 'settings.operations.manage', 'settings.integrations.view', 'settings.integrations.manage')
            ->and($all)->toContain('tracking.report', 'tracking.view-agency', 'tracking.view-network')
            ->and($all)->toContain('passengers.erase', 'sensitive-data.export')
            ->and($all)->toContain('monitoring.view')
            ->and($all)->toContain('app-releases.view', 'app-releases.manage')
            ->and($all)->toContain('kora-points.visits.actions.update')
            ->and($all)->toContain('wallet.debit-counter', 'wallet.manage-restitutions', 'wallet.adjust')
            ->and($all)->toContain('wallet.ops.view', 'wallet.loyalty-rules.view', 'wallet.loyalty-rules.manage')
            ->and($all)->toContain('trip-logs.create')
            ->and($all)->toContain('parcels.manifest')
            ->and($all)->toContain('onboard-sales.create')
            ->and($all)->toHaveCount(132)
            ->and(count(array_unique($all)))->toBe(132);
    });

    it('lets the agency roles sell from an OPS terminal, like the conductor', function (): void {
        // Retour lead : un agent ou un chef d'agence vend sur n'importe quel
        // départ depuis le mobile OPS, en plus du guichet.
        foreach ([SystemRole::Conductor, SystemRole::AgencyAgent, SystemRole::AgencyManager] as $role) {
            expect($role->permissions())->toContain($role === SystemRole::Conductor ? 'onboard-sales.create' : 'terminal-counter.create');
        }

        // Les autres rôles terrain ne vendent pas depuis le terminal.
        expect(SystemRole::BusDriver->permissions())->not->toContain('onboard-sales.create')
            ->and(SystemRole::Mechanic->permissions())->not->toContain('onboard-sales.create');
    });

    it('registers every permission declared by a system role', function (): void {
        foreach (SystemRole::cases() as $role) {
            expect(array_values(array_diff($role->permissions(), SystemRole::allPermissions())))->toBe([]);
        }
    });

    it('separates internal, field and management roles', function (): void {
        expect(SystemRole::internalRoles())
            ->toHaveCount(10)
            ->not->toContain(SystemRole::Passenger)
            ->and(SystemRole::fieldRoles())
            ->toBe([SystemRole::BusDriver, SystemRole::Mechanic, SystemRole::Conductor, SystemRole::AgencyAgent, SystemRole::AgencyManager])
            ->and(SystemRole::managementRoles())
            ->toBe([
                SystemRole::OperationsDirector,
                SystemRole::CommercialDirector,
                SystemRole::Daf,
                SystemRole::GeneralManagement,
            ]);
    });

    it('classifies system roles for administration and mobile access', function (): void {
        expect(SystemRole::BusDriver->category()->value)->toBe('terrain')
            ->and(SystemRole::AgencyManager->category()->value)->toBe('agency')
            ->and(SystemRole::OperationsDirector->category()->value)->toBe('central')
            ->and(SystemRole::SystemAdmin->category()->value)->toBe('central');
    });

    it('generates correct translation keys', function (): void {
        expect(SystemRole::Passenger->translationKey())->toBe('system_role.passenger')
            ->and(SystemRole::BusDriver->translationKey())->toBe('system_role.bus_driver')
            ->and(SystemRole::SystemAdmin->translationKey())->toBe('system_role.system_admin');
    });

    it('returns translated labels in French', function (): void {
        app()->setLocale('fr');

        expect(SystemRole::Passenger->translatedLabel())->toBe('Passager')
            ->and(SystemRole::Mechanic->translatedLabel())->toBe('Mécanicien')
            ->and(SystemRole::BusDriver->translatedLabel())->toBe('Chauffeur de bus')
            ->and(SystemRole::Conductor->translatedLabel())->toBe('Convoyeur')
            ->and(SystemRole::AgencyAgent->translatedLabel())->toBe("Agent d'agence")
            ->and(SystemRole::OperationsDirector->translatedLabel())->toBe('Directeur des opérations')
            ->and(SystemRole::SystemAdmin->translatedLabel())->toBe('Administrateur système');
    });

    it('returns translated labels in English', function (): void {
        expect(SystemRole::Passenger->translatedLabel('en'))->toBe('Passenger')
            ->and(SystemRole::BusDriver->translatedLabel('en'))->toBe('Bus Driver')
            ->and(SystemRole::Conductor->translatedLabel('en'))->toBe('Conductor')
            ->and(SystemRole::SystemAdmin->translatedLabel('en'))->toBe('System Administrator');
    });

    it('produces translated options array', function (): void {
        app()->setLocale('fr');

        $options = SystemRole::translatedOptions();

        expect($options)->toHaveKey('passenger')
            ->and($options['passenger'])->toBe('Passager')
            ->and($options['bus_driver'])->toBe('Chauffeur de bus')
            ->and($options)->toHaveCount(14);
    });

    it('falls back to headline label when translation key is missing', function (): void {
        $status = TerminalP501Status::Lost;

        expect($status->label())->toBe('Lost')
            ->and($status->translatedLabel('fr'))->toBe('Perdu');
    });
});
