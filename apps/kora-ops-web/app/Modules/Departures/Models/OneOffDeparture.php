<?php

namespace App\Modules\Departures\Models;

use App\Modules\Support\Models\KoraModel;
use Database\Factories\Modules\Departures\OneOffDepartureFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property array<string, mixed> $payload */
#[UseFactory(OneOffDepartureFactory::class)]
class OneOffDeparture extends KoraModel
{
    /** @use HasFactory<OneOffDepartureFactory> */
    use HasFactory;

    protected $fillable = ['uuid', 'service_date', 'departure_id', 'created_by', 'revision', 'payload'];

    protected $attributes = ['revision' => 1];

    /** @return BelongsTo<Departure, $this> */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(Departure::class);
    }

    protected function casts(): array
    {
        return ['payload' => 'array', 'revision' => 'integer'];
    }
}
