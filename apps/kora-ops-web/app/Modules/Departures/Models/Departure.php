<?php

namespace App\Modules\Departures\Models;

use App\Casts\UtcDateTime;
use App\Models\User;
use App\Modules\Booking\Models\ReservationSegment;
use App\Modules\BusNetwork\Models\Bus;
use App\Modules\BusNetwork\Models\Line;
use App\Modules\BusNetwork\Models\Stop;
use App\Modules\Departures\Data\DepartureStatus;
use App\Modules\DynamicPricing\Models\Fare;
use App\Modules\FleetLite\Models\Incident;
use App\Modules\Notifications\Observers\DepartureOpsNotificationObserver;
use App\Modules\Parcels\Observers\ParcelDepartureObserver;
use App\Modules\Support\Models\KoraModel;
use App\Modules\Tracking\Models\TrackingSession;
use App\Modules\Tracking\Observers\TrackingSessionObserver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property CarbonImmutable|null $scheduled_at
 * @property array<int, array<string, mixed>>|null $stop_times
 * @property Carbon|null $departure_date
 * @property Carbon|null $estimated_arrival_at
 * @property DepartureStatus $status
 * @property int $delay_minutes
 * @property string|null $delay_reason
 * @property CarbonImmutable|null $delay_recorded_at
 * @property Carbon|null $boarding_started_at
 * @property Carbon|null $departed_at
 * @property Carbon|null $arrived_at
 */
#[ObservedBy([DepartureOpsNotificationObserver::class, TrackingSessionObserver::class, ParcelDepartureObserver::class])]
class Departure extends KoraModel
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'scheduled_at',
        'departure_timezone',
        'stop_times',
        'secondary_driver_id',
        'mechanic_id',
        'line_id',
        'bus_id',
        'departure_date',
        'departure_time',
        'delay_minutes',
        'delay_reason',
        'delay_recorded_at',
        'delay_recorded_by',
        'boarding_started_at',
        'departed_at',
        'arrived_at',
        'estimated_arrival_at',
        'driver_id',
        'conductor_id',
        'created_by',
        'status',
    ];

    /**
     * @return BelongsTo<Line, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    /**
     * @return BelongsTo<Bus, $this>
     */
    public function bus(): BelongsTo
    {
        return $this->belongsTo(Bus::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function secondaryDriver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'secondary_driver_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function mechanic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mechanic_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function delayRecorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delay_recorded_by');
    }

    /** @return HasOne<PlannedDeparture, $this> */
    public function plannedOccurrence(): HasOne
    {
        return $this->hasOne(PlannedDeparture::class, 'departure_id');
    }

    /** @return HasOne<OneOffDeparture, $this> */
    public function oneOff(): HasOne
    {
        return $this->hasOne(OneOffDeparture::class);
    }

    /** @return HasMany<Fare, $this> */
    public function punctualFares(): HasMany
    {
        return $this->hasMany(Fare::class)->withoutGlobalScope('commercial')->where('status', 'active');
    }

    /** @return HasMany<Incident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    public function scheduledDepartureAt(): CarbonImmutable
    {
        if ($this->scheduled_at !== null) {
            return CarbonImmutable::instance($this->scheduled_at);
        }

        return CarbonImmutable::parse(
            $this->departure_date?->toDateString().' '.substr((string) $this->departure_time, 0, 8),
            $this->departure_timezone ?? config('app.timezone'),
        );
    }

    /**
     * Stops in actual circulation order — `stop_times` when present (return
     * departures store the reversed order), else the line's canonical order.
     *
     * @return EloquentCollection<int, Stop>
     */
    public function tripStops(): EloquentCollection
    {
        $lineStops = $this->line->stops;
        $stopTimes = $this->stop_times ?? [];

        if ($stopTimes === []) {
            return $lineStops->reject(fn (Stop $stop): bool => $stop->getRawOriginal('status') === 'archived')->values();
        }

        $byUuid = $lineStops->keyBy('uuid');
        /** @var EloquentCollection<int, Stop> $ordered */
        $ordered = new EloquentCollection;
        foreach ($stopTimes as $stopTime) {
            $stop = $byUuid->get($stopTime['stop_uuid'] ?? '');
            if ($stop !== null) {
                $ordered->push($stop);
            }
        }

        return $ordered->isNotEmpty() ? $ordered : $lineStops->reject(fn (Stop $stop): bool => $stop->getRawOriginal('status') === 'archived')->values();
    }

    /** Whether this departure runs the line in reverse direction (return leg). */
    public function isReturnTrip(): bool
    {
        $tripStops = $this->tripStops();

        if ($tripStops->count() < 2) {
            return false;
        }
        $first = (float) $tripStops->first()->km_from_origin;
        $last = (float) $tripStops->last()->km_from_origin;

        return $first !== $last ? $first > $last : $tripStops->first()->stop_order > $tripStops->last()->stop_order;
    }

    /**
     * @return HasMany<ReservationSegment, $this>
     */
    public function reservationSegments(): HasMany
    {
        return $this->hasMany(ReservationSegment::class);
    }

    /** @return HasOne<TrackingSession, $this> */
    public function latestTrackingSession(): HasOne
    {
        return $this->hasOne(TrackingSession::class)->latestOfMany();
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => UtcDateTime::class,
            'stop_times' => 'array',
            'departure_date' => 'date',
            'estimated_arrival_at' => 'datetime',
            'delay_recorded_at' => 'datetime',
            'boarding_started_at' => 'datetime',
            'departed_at' => 'datetime',
            'arrived_at' => 'datetime',
            'delay_minutes' => 'integer',
            'status' => DepartureStatus::class,
        ];
    }
}
