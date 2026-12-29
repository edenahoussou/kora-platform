<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelInspectionCategory;
use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\RequiredIf;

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
        $pricing = [
            'deposit_hub_uuid' => ['description' => 'Origin UUID from GET /parcels/routes.', 'example' => '00000000-0000-4000-8000-000000000002', 'required' => true],
            'destination_hub_uuid' => ['description' => 'Destination UUID from the same route.', 'example' => '00000000-0000-4000-8000-000000000003', 'required' => true],
            'weight_grams' => ['description' => 'Declared weight in grams. The published grid determines the standard weight limit.', 'example' => 5000, 'required' => true],
            'declared_value' => ['description' => 'Declared value in FCFA. Must be positive for international routes.', 'example' => 75000, 'required' => false],
            'goods_category' => ['description' => 'Active code from meta.goods_categories. Required for international routes.', 'example' => 'personal_goods', 'required' => false],
            'is_out_of_gauge' => ['description' => 'Use the item catalogue instead of the standard weight tariff.', 'example' => false, 'required' => false],
            'out_of_gauge_items' => ['description' => 'Supply catalogue lines only for out-of-gauge shipments.', 'example' => null, 'required' => false],
        ];

        return match ($this->route()?->getActionMethod()) {
            'quote' => $pricing,
            'store' => [
                ...$pricing,
                'idempotency_key' => [
                    'description' => 'Clé d’idempotence UUID générée par le client. Rejouer la même clé avec le même contenu renvoie le même colis sans doublon.',
                    'example' => '00000000-0000-4000-8000-000000000099',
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

    /** @return array<string, list<string|Exists|Enum|RequiredIf>> */
    public function rules(): array
    {
        $pricing = [
            'deposit_hub_uuid' => ['required', 'uuid'],
            'destination_hub_uuid' => ['required', 'uuid', 'different:deposit_hub_uuid'],
            'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
            'declared_value' => ['nullable', 'integer', 'between:0,1000000000'],
            'goods_category' => ['nullable', 'string', Rule::exists('parcel_goods_categories', 'code')->where('active', true)],
            'is_out_of_gauge' => ['nullable', 'boolean'],
            ...$this->outOfGaugeItemRules(true),
        ];
        if ($this->routeIs('api.v1.parcels.*')) {
            if ($this->has('corridor_uuid')) {
                $pricing['corridor_uuid'] = ['missing'];
            }
            $pricing['out_of_gauge_items'][] = 'prohibited_unless:is_out_of_gauge,1,true';
        }

        return match ($this->route()?->getActionMethod()) {
            'quote' => $pricing,
            'store' => [
                ...$pricing,
                'idempotency_key' => ['required', 'uuid'],
                'sender_name' => ['required', 'string', 'max:120', 'regex:/\p{L}/u'],
                'sender_phone' => ['nullable', 'string', 'max:32'],
                'recipient_name' => ['required', 'string', 'max:120', 'regex:/\p{L}/u'],
                'recipient_phone' => ['required', 'string', 'max:32'],
                'contents' => ['required', 'string', 'max:500'],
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
