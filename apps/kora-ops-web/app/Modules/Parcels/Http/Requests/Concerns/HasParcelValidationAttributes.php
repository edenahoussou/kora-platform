<?php

namespace App\Modules\Parcels\Http\Requests\Concerns;

/**
 * French labels for parcel validation fields.
 *
 * Laravel substitutes these labels into the validation messages, so an
 * operator reads "Le champ « Poids » est obligatoire." instead of the raw
 * column name. Keys stay in English to match the request rules.
 */
trait HasParcelValidationAttributes
{
    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'agency_uuid' => 'Agence',
            'amount' => 'Montant',
            'authorized_weight_grams' => 'Poids maximal autorisé (g)',
            'empty_weight_grams' => 'Poids du bus à vide (g)',
            'base_amount' => 'Montant de base',
            'blocking' => 'Blocage',
            'capacity_grams' => 'Capacité (grammes)',
            'cash_ledger_uuid' => 'Journal de caisse',
            'cash_received_amount' => 'Montant reçu',
            'cash_value' => 'Valeur déclarée',
            'category' => 'Catégorie',
            'code' => 'Code',
            'contents' => 'Contenu déclaré',
            'departure_uuid' => 'Départ',
            'declared_value' => 'Valeur déclarée',
            'deposit_hub_uuid' => 'Lieu de dépôt',
            'deposit_kind' => 'Type de lieu de dépôt',
            'description' => 'Description',
            'destination_hub_uuid' => 'Destination',
            'direction' => 'Sens',
            'documents' => 'Documents',
            'enabled' => 'Activation',
            'goods_category' => 'Nature des biens',
            'idempotency_key' => 'Clé d’idempotence',
            'identity_type' => 'Type de pièce d’identité',
            'inspect' => 'Pesée',
            'is_out_of_gauge' => 'Hors gabarit',
            'kind' => 'Type',
            'kora_point_uuid' => 'Point Kora',
            'list' => 'Liste',
            'maximum_grams' => 'Poids maximum (grammes)',
            'method' => 'Moyen de paiement',
            'mobile_money_network' => 'Réseau Mobile Money',
            'observed_at' => 'Date d’observation',
            'operation_uuid' => 'Opération',
            'origin_hub_uuid' => 'Lieu d’origine',
            'outcome' => 'Issue',
            'out_of_gauge_item' => 'Objet hors gabarit',
            'out_of_gauge_items' => 'Articles hors gabarit',
            'out_of_gauge_items.*.code' => 'Article hors gabarit',
            'out_of_gauge_items.*.quantity' => 'Quantité',
            'out_of_gauge_items.*.registration_number' => 'Numéro de carte grise',
            'out_of_gauge_items.*.fuel_drained' => 'Vidange du réservoir',
            'page' => 'Page',
            'parcelCapacityPersonWeightGrams' => 'Poids de référence par personne (g)',
            'parcelCapacitySafetyMarginGrams' => 'Marge de charge (g)',
            'parcelPassengerBaggageAllowanceGrams' => 'Franchise bagage par passager (g)',
            'parcelPassengerBaggageExcessPerKgFcfa' => 'Prix du kilo excédentaire entamé (FCFA)',
            'payer_name' => 'Nom du payeur',
            'payer_phone' => 'Téléphone du payeur',
            'payment_uuid' => 'Paiement',
            'points_amount' => 'Montant en points',
            'print_job_uuid' => 'Impression',
            'proof' => 'Preuve',
            'provider' => 'Opérateur',
            'provider_reference' => 'Référence de l’opérateur',
            'quote' => 'Devis',
            'reason' => 'Motif',
            'recipient_name' => 'Nom du destinataire',
            'recipient_phone' => 'Téléphone du destinataire',
            'reference' => 'Référence',
            'release' => 'Remise',
            'return_amount' => 'Montant du retour',
            'scan' => 'Scan',
            'surcharge_basis_points' => 'Taux de majoration',
            'tariff_reason' => 'Motif de modification du taux',
            'sender_name' => 'Nom de l’expéditeur',
            'sender_phone' => 'Téléphone de l’expéditeur',
            'status' => 'Statut',
            'step_amount' => 'Montant du palier',
            'step_grams' => 'Poids du palier (grammes)',
            'stop_uuid' => 'Arrêt',
            'store' => 'Dépôt',
            'supports_weighing' => 'Pesée',
            'transaction_id' => 'Identifiant de transaction',
            'wallet_amount' => 'Montant wallet',
            'wallet_cash_enabled' => 'Paiement wallet',
            'weight_grams' => 'Poids',
        ];
    }

    /** @return array<string, list<mixed>> */
    protected function outOfGaugeItemRules(bool $required = false): array
    {
        return [
            'out_of_gauge_items' => ['nullable', ...($required ? ['required_if:is_out_of_gauge,1,true'] : []), 'array', 'min:1', 'max:20'],
            'out_of_gauge_items.*.code' => ['required', 'string', 'max:32', 'distinct', 'exists:parcel_out_of_gauge_items,code'],
            'out_of_gauge_items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'out_of_gauge_items.*.registration_number' => ['nullable', 'string', 'max:80'],
            'out_of_gauge_items.*.fuel_drained' => ['nullable', 'boolean'],
        ];
    }
}
