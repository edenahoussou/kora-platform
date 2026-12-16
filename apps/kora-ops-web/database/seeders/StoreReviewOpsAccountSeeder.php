<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Departures\Actions\AssignDepartureCrewAction;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\Departures\Models\Departure;
use App\Modules\IdentityAccess\Actions\AssignTerminalAction;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Data\TerminalP501Status;
use App\Modules\IdentityAccess\Data\TerminalType;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\TerminalP501;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Prepares dedicated KORA OPS Mobile review accounts on staging.
 */
class StoreReviewOpsAccountSeeder extends Seeder
{
    private const string CONDUCTOR_NAME = 'KORA OPS Store Review Convoyeur';

    private const string DRIVER_NAME = 'KORA OPS Store Review Chauffeur';

    private const string TERMINAL_DEFAULT_SERIAL = 'P501-STORE-REVIEW-01';

    public function run(
        AssignTerminalAction $assignTerminal,
        AssignDepartureCrewAction $assignDepartureCrew,
    ): void {
        if (app()->isProduction()) {
            throw new RuntimeException(
                'StoreReviewOpsAccountSeeder est réservé à staging et ne prépare aucun compte OPS en production.',
            );
        }

        $configuration = $this->configuration();

        $this->call(KoraBusRolePermissionSeeder::class);

        [$conductor, $driver, $terminal, $departure] = DB::transaction(function () use (
            $configuration,
            $assignTerminal,
            $assignDepartureCrew,
        ): array {
            $actor = User::query()->where('email', 'ops.director@kora.demo')->first();

            if ($actor === null) {
                throw new RuntimeException(
                    'StoreReviewOpsAccountSeeder requiert ops.director@kora.demo comme acteur d’administration.',
                );
            }

            $conductor = $this->seedAccount(
                $configuration['conductor_identifier'],
                self::CONDUCTOR_NAME,
                SystemRole::Conductor,
                $configuration['pin'],
            );
            $driver = $this->seedAccount(
                $configuration['driver_identifier'],
                self::DRIVER_NAME,
                SystemRole::BusDriver,
                $configuration['pin'],
            );

            $terminal = $this->seedTerminal($configuration['terminal_serial']);

            if ($terminal->assigned_user_id !== $conductor->id || $terminal->agency_id !== null) {
                $terminal = $assignTerminal->execute($terminal, [
                    'assigned_user_id' => $conductor->id,
                    'agency_id' => null,
                    'reason' => 'Compte de revue store KORA OPS Mobile',
                ], $actor);
            }

            $departure = $this->findReviewDeparture($conductor, $driver);
            $this->assignReviewCrew($departure, $conductor, $driver, $actor, $assignDepartureCrew);

            return [$conductor, $driver, $terminal, $departure];
        });

        $this->command->info(sprintf(
            'Comptes OPS de revue prêts : %s, %s ; terminal %s ; départ %s.',
            $conductor->email,
            $driver->email,
            $terminal->serial_number,
            $departure->uuid,
        ));
    }

    /**
     * @return array{conductor_identifier: string, driver_identifier: string, terminal_serial: string, pin: string}
     */
    private function configuration(): array
    {
        $conductorIdentifier = Str::lower(trim((string) config(
            'services.store_review.ops.conductor_identifier',
            'ops-conductor-review@koraexpress.app',
        )));
        $driverIdentifier = Str::lower(trim((string) config(
            'services.store_review.ops.driver_identifier',
            'ops-driver-review@koraexpress.app',
        )));
        $terminalSerial = Str::upper(trim((string) config(
            'services.store_review.ops.terminal_serial',
            self::TERMINAL_DEFAULT_SERIAL,
        )));
        $pin = (string) config('services.store_review.pin', '');

        if (! filter_var($conductorIdentifier, FILTER_VALIDATE_EMAIL)
            || ! filter_var($driverIdentifier, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Les identifiants OPS de revue doivent être des adresses email valides.');
        }

        if ($conductorIdentifier === $driverIdentifier) {
            throw new RuntimeException('Les identifiants OPS convoyeur et chauffeur doivent être distincts.');
        }

        if (preg_match('/^\d{4}$/', $pin) !== 1) {
            throw new RuntimeException('STORE_REVIEW_PIN doit contenir exactement 4 chiffres.');
        }

        if ($terminalSerial === '' || Str::length($terminalSerial) > 64) {
            throw new RuntimeException('STORE_REVIEW_OPS_TERMINAL_SERIAL doit contenir entre 1 et 64 caractères.');
        }

        $identifiers = $this->reviewIdentifiers();

        foreach ([$conductorIdentifier, $driverIdentifier] as $identifier) {
            if (! in_array($identifier, $identifiers, true)) {
                throw new RuntimeException(sprintf(
                    'L’identifiant OPS %s doit figurer dans STORE_REVIEW_IDENTIFIERS.',
                    $identifier,
                ));
            }
        }

        return [
            'conductor_identifier' => $conductorIdentifier,
            'driver_identifier' => $driverIdentifier,
            'terminal_serial' => $terminalSerial,
            'pin' => $pin,
        ];
    }

    /**
     * @return list<string>
     */
    private function reviewIdentifiers(): array
    {
        $identifiers = config('services.store_review.identifiers', []);

        if (is_string($identifiers)) {
            $identifiers = explode(',', $identifiers);
        }

        return array_values(array_filter(array_map(
            static fn (mixed $value): string => Str::lower(trim((string) $value)),
            (array) $identifiers,
        ), static fn (string $value): bool => $value !== ''));
    }

    private function seedAccount(
        string $email,
        string $name,
        SystemRole $role,
        string $pin,
    ): User {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'uuid' => (string) Str::uuid(),
                'name' => $name,
                'phone' => null,
                'country_code' => '+229',
                'status' => UserStatus::Active,
                'password' => Hash::make(Str::random(32)),
            ],
        );

        $user->forceFill([
            'name' => $name,
            'phone' => null,
            'pin_hash' => Hash::make($pin),
            'status' => UserStatus::Active,
            'failed_pin_attempts' => 0,
            'locked_until' => null,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'initial_web_access_pending' => false,
            'must_change_password' => false,
        ])->save();

        $user->syncRoles([$role->value]);

        return $user->refresh();
    }

    private function seedTerminal(string $serialNumber): TerminalP501
    {
        $terminal = TerminalP501::query()->firstOrCreate(
            ['serial_number' => $serialNumber],
            [
                'uuid' => (string) Str::uuid(),
                'type' => TerminalType::P501,
                'status' => TerminalP501Status::Active,
                'assigned_user_id' => null,
                'agency_id' => null,
            ],
        );

        $terminal->forceFill([
            'type' => TerminalType::P501,
            'status' => TerminalP501Status::Active,
        ])->save();

        return $terminal->refresh();
    }

    private function findReviewDeparture(User $conductor, User $driver): Departure
    {
        $futureDeparture = function ($query): void {
            $query->where('scheduled_at', '>=', now()->addMinutes(30))
                ->orWhere(function ($fallback): void {
                    $fallback->whereNull('scheduled_at')
                        ->whereDate('departure_date', '>', now()->toDateString());
                });
        };

        $reviewDeparture = Departure::query()
            ->where('status', '!=', DepartureStatus::Cancelled->value)
            ->where($futureDeparture)
            ->where(function ($query) use ($conductor, $driver): void {
                $query->where('driver_id', $driver->id)
                    ->orWhere('conductor_id', $conductor->id);
            })
            ->orderByDesc('scheduled_at')
            ->first();

        if ($reviewDeparture !== null) {
            return $reviewDeparture;
        }

        $reviewDeparture = Departure::query()
            ->where('status', DepartureStatus::Scheduled->value)
            ->where($futureDeparture)
            ->orderBy('departure_date')
            ->orderBy('departure_time')
            ->first();

        if ($reviewDeparture === null) {
            throw new RuntimeException(
                'StoreReviewOpsAccountSeeder : aucun départ futur disponible pour les comptes OPS de revue.',
            );
        }

        return $reviewDeparture;
    }

    private function assignReviewCrew(
        Departure $departure,
        User $conductor,
        User $driver,
        User $actor,
        AssignDepartureCrewAction $assignDepartureCrew,
    ): void {
        $departure->load(['driver', 'secondaryDriver', 'conductor', 'mechanic']);

        $crew = [
            'driver_uuid' => $driver->uuid,
            'secondary_driver_uuid' => $departure->secondaryDriver?->uuid,
            'conductor_uuid' => $conductor->uuid,
            'mechanic_uuid' => $departure->mechanic?->uuid,
        ];

        if ($departure->driver_id === $driver->id && $departure->conductor_id === $conductor->id) {
            return;
        }

        Departure::withoutEvents(function () use ($assignDepartureCrew, $departure, $crew, $actor): void {
            $assignDepartureCrew->execute($departure, $crew, $actor);
        });
    }
}
