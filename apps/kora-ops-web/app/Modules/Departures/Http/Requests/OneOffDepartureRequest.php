<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Departures\Models\Departure;
use App\Modules\Departures\Services\OneOffDepartureService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OneOffDepartureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Departure::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $preview = $this->routeIs('programming.one-off.preview');

        return [
            'id' => [$preview ? 'sometimes' : 'required', 'uuid'],
            'revision' => [$preview ? 'sometimes' : 'required', 'integer', 'min:0'],
            'state' => [$preview ? 'sometimes' : 'required', Rule::in(['draft', 'published'])],
            'stop_uuids' => ['required', 'array', 'list', 'min:2', 'max:30'],
            'stop_uuids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', Rule::in(array_keys(OneOffDepartureService::TIMEZONES))],
            'duration' => ['nullable', 'integer', 'between:1,4320'],
            'bus_uuid' => ['nullable', 'uuid'],
            'crew' => ['sometimes', 'array:driver_uuid,secondary_driver_uuid,conductor_uuid,mechanic_uuid'],
            'crew.*' => ['nullable', 'uuid'],
            'prices' => ['sometimes', 'array', 'list', 'max:435'],
            'prices.*' => ['required', 'array:origin,destination,amount'],
            'prices.*.origin' => ['required', 'uuid'],
            'prices.*.destination' => ['required', 'uuid'],
            'prices.*.amount' => ['present', 'nullable', 'integer', 'between:1,999999999'],
        ];
    }
}
