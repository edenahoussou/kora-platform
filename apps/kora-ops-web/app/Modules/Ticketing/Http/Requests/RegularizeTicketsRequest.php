<?php

namespace App\Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegularizeTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('tickets.regularize');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tickets' => ['required', 'array', 'min:1', 'max:100'],
            'tickets.*' => ['required', 'string', 'uuid'],
            'reason' => ['required', 'in:'.implode(',', array_keys(RefundTicketRequest::REASONS))],
            'real_cancelled_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:128'],
            'comment' => ['nullable', 'string', 'max:500'],
            'attested' => ['required', 'accepted'],
        ];
    }
}
