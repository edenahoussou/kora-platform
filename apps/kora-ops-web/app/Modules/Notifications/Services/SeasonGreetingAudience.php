<?php

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Booking\Data\PayerType;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\IdentityAccess\Data\DevicePlatform;
use App\Modules\IdentityAccess\Data\UserDeviceStatus;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\UserDevice;
use App\Modules\Notifications\Services\Sms\SmsRecipientResolver;
use App\Modules\Ticketing\Data\TicketStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Travellers to greet at year end: whoever holds a ticket issued this year
 * that was neither cancelled nor refunded.
 *
 * Counter sales create an account from the phone number alone, so an account
 * does not mean the app is installed. Only a known Android or iOS device does:
 * those travellers get the in-app message, everyone else gets the SMS.
 *
 * @phpstan-type Audience array{app: array<int, User>, sms: list<string>, unreachable: int}
 */
final class SeasonGreetingAudience
{
    public const TIMEZONE = 'Africa/Porto-Novo';

    public function __construct(private readonly SmsRecipientResolver $smsRecipients) {}

    /** @return Audience */
    public function resolve(int $year): array
    {
        $app = [];
        $sms = [];
        $unreachable = 0;
        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0, self::TIMEZONE);
        $period = [$start->utc(), $start->addYear()->subSecond()->utc()];

        Reservation::query()
            // Company bookings resolve to the company's own phone number.
            ->where('payer_type', PayerType::Personal->value)
            ->whereHas('tickets', fn (Builder $tickets): Builder => $tickets
                ->whereIn('status', [TicketStatus::Issued->value, TicketStatus::Used->value])
                ->whereBetween('issued_at', $period))
            ->with(['payer.preference', 'payer.devices', 'passengers.user.preference', 'passengers.user.devices', 'payments', 'companyAccount'])
            ->chunkById(200, function (Collection $reservations) use (&$app, &$sms, &$unreachable): void {
                foreach ($reservations as $reservation) {
                    $appUsers = $this->appUsers($reservation);

                    foreach ($appUsers as $user) {
                        $app[$user->id] = $user;
                    }

                    if ($appUsers !== []) {
                        continue;
                    }

                    // Null when there is no phone, or the traveller declined SMS.
                    $phone = $this->smsRecipients->resolve($reservation);

                    if ($phone === null) {
                        $unreachable++;
                    } else {
                        $sms[$phone] = true;
                    }
                }
            });

        // The same person may have booked once in the app and once at a counter.
        foreach (array_chunk(array_keys($sms), 500) as $phones) {
            foreach (User::query()->whereIn('phone', $phones)->with(['devices', 'preference'])->get() as $user) {
                if ($this->hasApp($user)) {
                    unset($sms[$user->phone]);
                    $app[$user->id] = $user;
                }
            }
        }

        return ['app' => $app, 'sms' => array_map(strval(...), array_keys($sms)), 'unreachable' => $unreachable];
    }

    public function acceptsPush(User $user): bool
    {
        return (bool) $user->preference?->push_notifications
            && $user->devices->contains(fn (UserDevice $device): bool => $this->isPhone($device) && filled($device->push_token));
    }

    /** @return list<User> */
    private function appUsers(Reservation $reservation): array
    {
        $users = $reservation->payer !== null
            ? [$reservation->payer]
            : $reservation->passengers
                ->where('status', 'active')
                ->map(fn (ReservationPassenger $passenger): ?User => $passenger->user)
                ->filter()
                ->all();

        return array_values(array_filter($users, $this->hasApp(...)));
    }

    private function hasApp(User $user): bool
    {
        return $user->status === UserStatus::Active
            && $user->devices->contains($this->isPhone(...));
    }

    private function isPhone(UserDevice $device): bool
    {
        return $device->status === UserDeviceStatus::Active
            && in_array($device->platform, [DevicePlatform::Android, DevicePlatform::Ios], true);
    }
}
