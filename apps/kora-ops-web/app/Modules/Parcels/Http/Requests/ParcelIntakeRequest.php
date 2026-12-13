<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelInspectionCategory;
use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ParcelIntakeRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return true;
        }

        $routeName = (string) $this->route()?->getName();

        return ! str_starts_with($routeName, 'api.v1.parcels.')
            || $user->can('parcels.customer');
    }

    /** @return array<string, array<string, mixed>> */
    public function bodyParameters(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'quote' => [
                'deposit_hub_uuid' => ['description' => 'UUID du lieu de dépôt.', 'required' => true],
                'destination_hub_uuid' => ['description' => 'UUID du lieu de destination.', 'required' => true],
                'weight_grams' => [
                    'description' => 'Poids déclaré en grammes, entre 1 et 1 000 000. Le prix est calculé par le serveur.',
                    'example' => 5000,
                    'required' => true,
                ],
            ],
            'store' => [
                'deposit_hub_uuid' => [
                    'description' => 'UUID du lieu de dépôt retourné par GET /parcels/routes.',
                    'example' => '00000000-0000-4000-8000-000000000002',
                    'required' => true,
                ],
                'destination_hub_uuid' => [
                    'description' => 'UUID du lieu de destination retourné par GET /parcels/routes.',
                    'example' => '00000000-0000-4000-8000-000000000003',
                    'required' => true,
                ],
                'idempotency_key' => [
                    'description' => 'Clé d’idempotence UUID générée par le client. Rejouer la même clé avec le même contenu renvoie le même colis sans doublon.',
                    'example' => '00000000-0000-4000-8000-000000000099',
                    'required' => true,
                ],
                'weight_grams' => [
                    'description' => 'Poids déclaré en grammes, entre 1 et 1 000 000.',
                    'example' => 5000,
                    'required' => true,
                ],
                'sender_name' => [
                    'description' => 'Nom complet de l’expéditeur, 120 caractères maximum.',
                    'example' => 'Expéditeur test',
                    'required' => true,
                ],
                'sender_phone' => [
                    'description' => 'Téléphone de l’expéditeur, 32 caractères maximum. Facultatif.',
                    'example' => '+22990000000',
                    'required' => false,
                ],
                'recipient_name' => [
                    'description' => 'Nom complet du destinataire, 120 caractères maximum.',
                    'example' => 'Destinataire test',
                    'required' => true,
                ],
                'recipient_phone' => [
                    'description' => 'Téléphone du destinataire, requis pour la notification d’arrivée.',
                    'example' => '+22991111111',
                    'required' => true,
                ],
                'contents' => [
                    'description' => 'Description factuelle du contenu, 500 caractères maximum. Ne jamais y mettre de secret.',
                    'example' => 'Documents administratifs',
                    'required' => true,
                ],
            ],
            default => [],
        };
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'quote' => [
                'deposit_hub_uuid' => ['required', 'uuid'],
                'destination_hub_uuid' => ['required', 'uuid', 'different:deposit_hub_uuid'],
                'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
                'declared_value' => ['nullable', 'integer', 'between:0,1000000000'],
                'goods_category' => ['nullable', 'string', 'exists:parcel_goods_categories,code'],
                'is_out_of_gauge' => ['nullable', 'boolean'],
                ...$this->outOfGaugeItemRules(true),
            ],
            'store' => [
                'deposit_hub_uuid' => ['required', 'uuid'],
                'destination_hub_uuid' => ['required', 'uuid', 'different:deposit_hub_uuid'],
                'idempotency_key' => ['required', 'uuid'],
                'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
                'sender_name' => ['required', 'string', 'max:120'],
                'sender_phone' => ['nullable', 'string', 'max:32'],
                'recipient_name' => ['required', 'string', 'max:120'],
                'recipient_phone' => ['required', 'string', 'max:32'],
                'contents' => ['required', 'string', 'max:500'],
                'declared_value' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
                'goods_category' => ['nullable', 'string', Rule::exists('parcel_goods_categories', 'code')->where('active', true)],
                'is_out_of_gauge' => ['nullable', 'boolean'],
                ...$this->outOfGaugeItemRules(true),
                'out_of_gauge_item' => ['nullable', 'string', 'min:2', 'max:80'],
                'itinerary_departure_uuids' => ['sometimes', 'array', 'min:1', 'max:10'],
                'itinerary_departure_uuids.*' => ['required', 'uuid', 'distinct', 'exists:departures,uuid'],
            ],
            'inspect' => [
                'approve_tariff' => ['sometimes', 'boolean'],
                'tariff_reason' => ['nullable', 'string', 'min:5', 'max:500'],
                'surcharge_basis_points' => ['nullable', 'integer', 'between:0,10000'],
                'weight_grams' => [
                    Rule::requiredIf(fn (): bool => ! in_array($this->input('category'), [
                        ParcelInspectionCategory::Flammable->value,
                        ParcelInspectionCategory::Chemical->value,
                        ParcelInspectionCategory::UndeclaredMedicine->value,
                        ParcelInspectionCategory::Weapon->value,
                        ParcelInspectionCategory::Refused->value,
                    ], true)),
                    'nullable', 'integer', 'min:1', 'max:1000000',
                ],
                'category' => ['required', Rule::enum(ParcelInspectionCategory::class)],
                'cash_value' => ['required_if:category,cash', 'nullable', 'integer', 'min:0', 'max:1000000000'],
                'reason' => ['nullable', 'string', 'min:5', 'max:500'],
            ],
            default => [],
        };
    }
}
