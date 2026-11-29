<?php

namespace App\Modules\Departures\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignDepartureCrewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('departures.manage') ?? false;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'driver_uuid' => ['nullable', 'uuid', 'exists:users,uuid'],
            'secondary_driver_uuid' => ['nullable', 'uuid', 'exists:users,uuid'],
            'conductor_uuid' => ['nullable', 'uuid', 'exists:users,uuid'],
            'mechanic_uuid' => ['nullable', 'uuid', 'exists:users,uuid'],
        ];
    }

    /** @return array{driver_uuid: ?string, secondary_driver_uuid: ?string, conductor_uuid: ?string, mechanic_uuid: ?string} */
    public function crew(): array
    {
        $data = $this->validated();

        return [
            'driver_uuid' => $data['driver_uuid'] ?? null,
            'secondary_driver_uuid' => $data['secondary_driver_uuid'] ?? null,
            'conductor_uuid' => $data['conductor_uuid'] ?? null,
            'mechanic_uuid' => $data['mechanic_uuid'] ?? null,
        ];
    }
}
