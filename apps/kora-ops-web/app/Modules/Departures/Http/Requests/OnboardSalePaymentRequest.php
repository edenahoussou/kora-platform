<?php

namespace App\Modules\Departures\Http\Requests;

use App\Modules\Payments\Data\MobileMoneyNetwork;
use App\Modules\Payments\Data\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

/**
 * Encaissement déclaré d'une vente convoyeur (MEZ-197) : espèces ou Mobile
 * Money déclaré (réseau + référence, sans checkout PSP). `amount` est
 * re-validé côté serveur contre le total de la réservation — le client ne
 * fixe jamais le prix.
 */
class OnboardSalePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCash = $this->input('method') === PaymentMethod::Cash->value;
        $isMomo = $this->input('method') === PaymentMethod::MobileMoney->value;

        $counterMomo = $isMomo && $this->user()?->hasAnyRole(['agency_agent', 'agency_manager']);

        return [
            'agency_payment_account_uuid' => [new RequiredIf($counterMomo), 'nullable', 'uuid'],
            'verified_manually' => $counterMomo ? ['required', 'accepted'] : ['sometimes', 'boolean'],
            'reservation_uuid' => ['required', 'uuid', 'exists:reservations,uuid'],
            'method' => ['required', Rule::in([PaymentMethod::Cash->value, PaymentMethod::MobileMoney->value])],
            'amount' => ['required', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'payer_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'payer_phone' => [new RequiredIf($isMomo), 'nullable', 'string', 'max:32'],
            'cash_received_amount' => [new RequiredIf($isCash), 'nullable', 'integer', 'min:0'],
            'mobile_money_network' => [new RequiredIf($isMomo), 'nullable', Rule::enum(MobileMoneyNetwork::class)],
            'provider_reference' => [new RequiredIf($isMomo), 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->validated();
    }
}
