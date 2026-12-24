<?php

namespace App\Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegularizeTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('regularize', $this->route('ticket'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'quote' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'in:'.implode(',', array_keys(RefundTicketRequest::REASONS))],
            'real_cancelled_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:128'],
            'comment' => ['nullable', 'string', 'max:500'],
            'attested' => ['required', 'accepted'],
        ];
    }
}
