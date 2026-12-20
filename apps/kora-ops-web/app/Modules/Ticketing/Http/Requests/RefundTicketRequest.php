<?php

namespace App\Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RefundTicketRequest extends FormRequest
{
    public const REASONS = [
        'customer' => 'Demande du client',
        'counter_error' => 'Erreur de saisie au guichet',
        'schedule' => 'Modification ou annulation du départ',
        'fraud' => 'Suspicion de fraude',
        'company' => 'Annulation par la compagnie',
        'exception' => 'Force majeure',
    ];

    public function authorize(): bool
    {
        return $this->user()->can('refund', $this->route('ticket'));
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'quote' => ['required', 'string', 'size:64'],
            'reason' => ['required', 'in:'.implode(',', array_keys(self::REASONS))],
            'comment' => ['nullable', 'string', 'max:500'],
            'destination' => ['required', 'in:wallet_cash,agency_cash,provider_external,company_credit'],
            'reference' => ['exclude_unless:destination,provider_external', 'required_if:destination,provider_external', 'string', 'max:128'],
            'attested' => ['exclude_unless:destination,provider_external', 'required_if:destination,provider_external', 'accepted'],
        ];
    }
}
