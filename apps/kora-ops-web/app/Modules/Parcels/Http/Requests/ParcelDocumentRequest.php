<?php

namespace App\Modules\Parcels\Http\Requests;

use App\Modules\Parcels\Http\Requests\Concerns\HasParcelValidationAttributes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Demande de document Colis côté client (étiquette QR, reçu, reçu de retour).
 */
class ParcelDocumentRequest extends FormRequest
{
    use HasParcelValidationAttributes;

    public function authorize(): bool
    {
        return $this->user()?->can('parcels.customer') ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', Rule::in(['label', 'receipt', 'return_receipt', 'handoff_proof'])],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public function queryParameters(): array
    {
        return [
            'kind' => [
                'description' => 'Document demandé : label (étiquette QR, défaut), receipt (reçu) ou return_receipt (reçu de retour).',
                'example' => 'label',
                'required' => false,
            ],
        ];
    }
}
