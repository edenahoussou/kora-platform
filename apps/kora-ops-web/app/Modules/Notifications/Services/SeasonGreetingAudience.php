<?php

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Booking\Data\PayerType;
use App\Modules\Booking\Models\Reservation;
use App\Modules\Booking\Models\ReservationPassenger;
use App\Modules\IdentityAccess\Contracts\PassengerIdentityResolver;
use App\Modules\IdentityAccess\Data\DevicePlatform;
use App\Modules\IdentityAccess\Data\UserDeviceStatus;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\UserDevice;
use App\Modules\Notifications\Services\Sms\SmsRecipientResolver;
use App\Modules\Passengers\Models\PassengerErasureRequest;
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
 * Anyone who asked for their account to be erased is left out everywhere, done
 * or pending: past payments may still hold their phone number.
 *
 * @phpstan-type Audience array{app: array<int, User>, sms: list<string>, unreachable: int, erased: int}
 */
final class SeasonGreetingAudience
{
    public const TIMEZONE = 'Africa/Porto-Novo';

    /** @var array<string, true>|null */
    private ?array $erasureHashes = null;

    public function __construct(
        private readonly SmsRecipientResolver $smsRecipients,
        private readonly PassengerIdentityResolver $identity,
    ) {}

    /** @return Audience */
    public function resolve(int $year): array
    {
        $app = [];
        $sms = [];
        $unreachable = 0;
        $erased = 0;
        $this->erasureHashes = null;
        $start = CarbonImmutable::create($year, 1, 1, 0, 0, 0, self::TIMEZONE);
        $period = [$start->utc(), $start->addYear()->subSecond()->utc()];

        Reservation::query()
            // Company bookings resolve to the company's own phone number.
            ->where('payer_type', PayerType::Personal->value)
            ->whereHas('tickets', fn (Builder $tickets): Builder => $tickets
                ->whereIn('status', [TicketStatus::Issued->value, TicketStatus::Used->value])
                ->whereBetween('issued_at', $period))
            ->with(['payer.preference', 'payer.devices', 'passengers.user.preference', 'passengers.user.devices', 'payments', 'companyAccount'])
            ->chunkById(200, function (Collection $reservations) use (&$app, &$sms, &$unreachable, &$erased): void {
                foreach ($reservations as $reservation) {
                    if ($this->isErased($reservation)) {
                        $erased++;

                        continue;
                    }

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
                if ($this->hasErasureRequest([$user->phone, 'email:'.$user->email])) {
                    unset($sms[$user->phone], $app[$user->id]);
                    $erased++;
                } elseif ($this->hasApp($user)) {
                    unset($sms[$user->phone]);
                    $app[$user->id] = $user;
                }
            }
        }

        return ['app' => $app, 'sms' => array_map(strval(...), array_keys($sms)), 'unreachable' => $unreachable, 'erased' => $erased];
    }

    /** @param iterable<string|null> $contacts Phone numbers, or `email:…` as stored for accounts without a phone. */
    public function hasErasureRequest(iterable $contacts): bool
    {
        $this->erasureHashes ??= array_fill_keys(PassengerErasureRequest::query()->pluck('phone_hash')->all(), true);

        if ($this->erasureHashes === []) {
            return false;
        }

        foreach ($contacts as $contact) {
            foreach ($this->spellings((string) $contact) as $spelling) {
                if (isset($this->erasureHashes[hash_hmac('sha256', $spelling, (string) config('app.key'))])) {
                    return true;
                }
            }
        }

        return false;
    }

    public function acceptsPush(User $user): bool
    {
        return (bool) $user->preference?->push_notifications
            && $user->devices->contains(fn (UserDevice $device): bool => $this->isPhone($device) && filled($device->push_token));
    }

    private function isErased(Reservation $reservation): bool
    {
        if ($reservation->passengers->contains(fn (ReservationPassenger $passenger): bool => $passenger->anonymized_at !== null)) {
            return true;
        }

        $users = $reservation->passengers->pluck('user')->push($reservation->payer)->filter();

        return $this->hasErasureRequest([
            ...$reservation->payments->pluck('payer_phone'),
            ...$reservation->passengers->pluck('phone'),
            ...$users->pluck('phone'),
            ...$users->map(fn (User $user): string => 'email:'.$user->email),
        ]);
    }

    /**
     * Requests are hashed from the number as typed or as stored, so the local
     * and international forms both have to be tried.
     *
     * @return list<string>
     */
    private function spellings(string $contact): array
    {
        $phone = str_starts_with($contact, 'email:') ? null : $this->identity->normalizePhone($contact);

        if ($phone === null) {
            return [$contact];
        }

        return [$contact, $phone, substr($phone, 1), preg_replace('/^\+229/', '', $phone) ?? $phone];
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
