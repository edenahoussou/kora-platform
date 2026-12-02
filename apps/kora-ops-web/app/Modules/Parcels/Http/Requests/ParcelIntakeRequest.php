<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Data\ParcelGoodsCategory;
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
                'corridor_uuid' => [
                    'description' => 'UUID public du corridor retourné par GET /parcels/corridors.',
                    'example' => '00000000-0000-4000-8000-000000000001',
                    'required' => true,
                ],
                'weight_grams' => [
                    'description' => 'Poids déclaré en grammes, entre 1 et 1 000 000. Le prix est calculé par le serveur.',
                    'example' => 5000,
                    'required' => true,
                ],
            ],
            'store' => [
                'corridor_uuid' => [
                    'description' => 'UUID public du corridor. Obligatoire sauf si deposit_hub_uuid et destination_hub_uuid sont fournis.',
                    'example' => '00000000-0000-4000-8000-000000000001',
                    'required' => false,
                ],
                'deposit_hub_uuid' => [
                    'description' => 'UUID public du hub de dépôt, utilisé avec destination_hub_uuid quand aucun corridor n’est fourni.',
                    'example' => '00000000-0000-4000-8000-000000000002',
                    'required' => false,
                ],
                'destination_hub_uuid' => [
                    'description' => 'UUID public du hub d’arrivée, utilisé avec deposit_hub_uuid quand aucun corridor n’est fourni.',
                    'example' => '00000000-0000-4000-8000-000000000003',
                    'required' => false,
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
                'corridor_uuid' => ['required', 'uuid'],
                'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
            ],
            'store' => [
                'corridor_uuid' => ['nullable', 'uuid'],
                'deposit_hub_uuid' => ['required_without:corridor_uuid', 'uuid'],
                'destination_hub_uuid' => ['required_without:corridor_uuid', 'uuid'],
                'idempotency_key' => ['required', 'uuid'],
                'weight_grams' => ['required', 'integer', 'min:1', 'max:1000000'],
                'sender_name' => ['required', 'string', 'max:120'],
                'sender_phone' => ['nullable', 'string', 'max:32'],
                'recipient_name' => ['required', 'string', 'max:120'],
                'recipient_phone' => ['required', 'string', 'max:32'],
                'contents' => ['required', 'string', 'max:500'],
                'declared_value' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
                'goods_category' => ['nullable', Rule::enum(ParcelGoodsCategory::class)],
                'is_out_of_gauge' => ['nullable', 'boolean'],
                'out_of_gauge_item' => ['required_if:is_out_of_gauge,1,true', 'nullable', 'string', 'min:2', 'max:80'],
            ],
            'inspect' => [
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
