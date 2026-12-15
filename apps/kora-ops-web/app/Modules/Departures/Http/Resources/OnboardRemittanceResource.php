<?php

namespace App\Modules\Departures\Http\Resources;

use App\Modules\Departures\Data\OnboardRemittanceStatus;
use App\Modules\Departures\Models\OnboardRemittance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vue d'une remise d'espèces : montant, état de double confirmation et qui
 * a confirmé quoi. Partagée par le téléphone du convoyeur et le guichet de
 * l'agence pour que les deux voient exactement la même chose.
 *
 * @mixin OnboardRemittance
 */
class OnboardRemittanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $awaiting = [];

        if ($this->status === OnboardRemittanceStatus::Declared) {
            if ($this->conductor_confirmed_at === null) {
                $awaiting[] = 'conductor';
            }
            if ($this->receiver_confirmed_at === null) {
                $awaiting[] = 'receiver';
            }
        }

        return [
            'uuid' => $this->uuid,
            'holder_type' => $this->holder_type->value,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'reference' => $this->reference,
            'declared_at' => $this->declared_at?->toIso8601String(),
            'declared_by' => $this->declarer === null ? null : [
                'uuid' => $this->declarer->uuid,
                'name' => $this->declarer->name,
            ],
            'conductor_confirmed_at' => $this->conductor_confirmed_at?->toIso8601String(),
            'conductor_confirmed_by' => $this->conductorConfirmer?->name,
            'receiver_confirmed_at' => $this->receiver_confirmed_at?->toIso8601String(),
            'receiver_confirmed_by' => $this->receiverConfirmer?->name,
            'awaiting' => $awaiting,
            'rejection_reason' => $this->rejection_reason,
            'conductor' => $this->conductor === null ? null : [
                'uuid' => $this->conductor->uuid,
                'name' => $this->conductor->name,
            ],
            'agency' => $this->agency === null ? null : [
                'uuid' => $this->agency->uuid,
                'name' => $this->agency->name,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
