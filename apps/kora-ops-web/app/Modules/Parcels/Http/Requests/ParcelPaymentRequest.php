<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ParcelPaymentRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $routeName = (string) $this->route()?->getName();

        return ! str_starts_with($routeName, 'api.v1.parcels.')
            || $user->can('parcels.customer');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'pay' => [
                'idempotency_key' => ['required', 'uuid'],
                'method' => ['required', Rule::in($this->clientParcelRoute()
                    ? ['mobile_money', 'card', 'wallet']
                    : ['cash', 'mobile_money', 'card', 'wallet'])],
                'amount' => ['required', 'integer', 'min:1'],
                'provider' => ['nullable', 'string', 'max:32'],
                'mobile_money_network' => ['nullable', 'string', 'max:32'],
                'wallet_amount' => ['nullable', 'integer', 'min:0'],
                'points_amount' => ['nullable', 'integer', 'min:0'],
                'cash_received_amount' => ['nullable', 'integer', 'min:1'],
                'agency_payment_account_uuid' => ['nullable', 'uuid'],
                'provider_reference' => ['nullable', 'string', 'max:128'],
                'payer_name' => ['nullable', 'string', 'max:120'],
                'payer_phone' => ['nullable', 'string', 'max:32'],
            ],
            'verify' => [
                'transaction_id' => ['nullable', 'string', 'max:128'],
            ],
            default => [],
        };
    }

    /** @return array<string, array<string, mixed>> */
    public function bodyParameters(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'pay' => [
                'idempotency_key' => [
                    'description' => 'Clé d’idempotence UUID. Rejouer la même clé évite tout double débit.',
                    'example' => '00000000-0000-4000-8000-000000000098',
                    'required' => true,
                ],
                'method' => [
                    'description' => 'Moyen de paiement : mobile_money, card ou wallet depuis l’application (cash réservé au guichet).',
                    'example' => 'mobile_money',
                    'required' => true,
                ],
                'amount' => [
                    'description' => 'Montant à régler, identique au dernier devis pesé renvoyé par le serveur. Un écart déclenche un 409.',
                    'example' => 1500,
                    'required' => true,
                ],
                'provider' => [
                    'description' => 'Prestataire souhaité, facultatif. Le serveur retient un prestataire autorisé pour le pays du corridor.',
                    'example' => 'fedapay',
                    'required' => false,
                ],
                'mobile_money_network' => [
                    'description' => 'Réseau Mobile Money visé, facultatif (mtn, moov…).',
                    'example' => 'mtn',
                    'required' => false,
                ],
                'wallet_amount' => [
                    'description' => 'Montant payé depuis le Wallet KORA. Requis lorsque le moyen wallet est utilisé.',
                    'example' => 1500,
                    'required' => false,
                ],
                'points_amount' => [
                    'description' => 'Nombre de points de fidélité appliqués, facultatif. Borné par le minimum du corridor.',
                    'example' => 100,
                    'required' => false,
                ],
                'cash_received_amount' => [
                    'description' => 'Montant espèces reçu au guichet, facultatif (routes OPS uniquement).',
                    'example' => 2000,
                    'required' => false,
                ],
                'agency_payment_account_uuid' => [
                    'description' => 'Compte d’encaissement de l’agence, facultatif (routes OPS uniquement).',
                    'example' => '00000000-0000-4000-8000-000000000080',
                    'required' => false,
                ],
                'provider_reference' => [
                    'description' => 'Référence externe déjà connue du client, facultatif. Jamais de secret.',
                    'example' => 'TEST-REF-001',
                    'required' => false,
                ],
                'payer_name' => [
                    'description' => 'Nom du payeur si différent de l’expéditeur, facultatif.',
                    'example' => 'Payeur test',
                    'required' => false,
                ],
                'payer_phone' => [
                    'description' => 'Téléphone du payeur si différent de l’expéditeur, facultatif.',
                    'example' => '+22992222222',
                    'required' => false,
                ],
            ],
            'verify' => [
                'transaction_id' => [
                    'description' => 'Identifiant de transaction renvoyé par le prestataire, 128 caractères maximum. Facultatif : sans lui, la vérification reprend la référence enregistrée.',
                    'example' => 'TEST-TX-001',
                    'required' => false,
                ],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'method.in' => 'Le moyen de paiement cash n’est pas disponible depuis l’application.',
        ];
    }

    private function clientParcelRoute(): bool
    {
        return str_starts_with((string) $this->route()?->getName(), 'api.v1.parcels.');
    }
}
