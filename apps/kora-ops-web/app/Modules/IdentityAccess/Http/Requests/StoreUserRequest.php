<?php

namespace App\Modules\IdentityAccess\Http\Requests;

use App\Models\User;
use App\Modules\IdentityAccess\Contracts\PassengerIdentityResolver;
use App\Modules\IdentityAccess\Data\SystemRole;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Models\Role;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public const string DUPLICATE_EMAIL = 'Cette adresse e-mail est déjà associée à un compte. Affectez ce compte existant au lieu de créer un doublon.';

    public const string DUPLICATE_PHONE = 'Ce numéro de téléphone est déjà associé à un compte.';

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        $this->merge([
            'email' => is_string($email) ? strtolower(trim($email)) : $email,
        ]);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email:rfc',
                'max:255',
                Rule::unique('users', 'email')->whereNull('deleted_at'),
            ],
            'phone' => ['nullable', 'string', 'max:32'],
            'country_code' => ['nullable', 'string', 'size:2', 'alpha'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'agency_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('agencies', 'uuid')->whereNull('deleted_at'),
            ],
            'kora_point_organization_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('kora_point_organizations', 'uuid')->where('status', 'active'),
            ],
            'role' => [
                'required',
                'string',
                Rule::exists('roles', 'name')->where(fn ($query) => $query
                    ->where('guard_name', 'web')
                    ->where('is_active', true)),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $this->validatePhoneUniqueness($validator);

            if ($validator->errors()->has('role')) {
                return;
            }

            $role = Role::query()
                ->where('name', $this->input('role'))
                ->where('guard_name', 'web')
                ->where('is_active', true)
                ->first();

            if ($role === null) {
                return;
            }

            $requiresAgency = in_array($role->category->value, ['agency', 'terrain'], true);
            $hasAgency = filled($this->input('agency_uuid'));

            if ($requiresAgency && ! $hasAgency) {
                $validator->errors()->add('agency_uuid', 'Une agence est obligatoire pour ce rôle.');
            }

            if ($role->category->value === 'central' && $hasAgency) {
                $validator->errors()->add('agency_uuid', 'Un rôle central ne peut pas être rattaché à une agence.');
            }

            $systemRole = SystemRole::tryFrom($role->name);
            $requiresKoraPointOrganization = in_array(
                $systemRole,
                [SystemRole::KoraPointSupervisor, SystemRole::KoraPointTreasurer],
                true,
            );

            if ($requiresKoraPointOrganization && ! filled($this->input('kora_point_organization_uuid'))) {
                $validator->errors()->add('kora_point_organization_uuid', 'Une organisation KORA POINT est obligatoire pour ce rôle.');
            }

            if (! $requiresKoraPointOrganization && filled($this->input('kora_point_organization_uuid'))) {
                $validator->errors()->add('kora_point_organization_uuid', 'Ce rattachement est réservé aux rôles superviseur et trésorier KORA POINT.');
            }
        });
    }

    private function validatePhoneUniqueness(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['phone', 'country_code']) || ! $this->filled('phone')) {
            return;
        }

        $phone = app(PassengerIdentityResolver::class)->normalizePhone(
            $this->input('phone'),
            $this->input('country_code'),
        );

        if ($phone === null) {
            return;
        }

        $user = $this->route('user');
        $matches = User::query()->where('phone', $phone);

        if ($user instanceof User) {
            $matches->whereKeyNot($user->getKey());
        }

        if ($matches->exists()) {
            $validator->errors()->add('phone', self::DUPLICATE_PHONE);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Le nom complet est obligatoire.',
            'name.string' => 'Le nom complet doit être du texte.',
            'name.max' => 'Le nom complet ne doit pas dépasser :max caractères.',
            'email.required' => 'L’adresse e-mail est obligatoire.',
            'email.email' => 'Saisissez une adresse e-mail valide.',
            'email.max' => 'L’adresse e-mail ne doit pas dépasser :max caractères.',
            'email.unique' => self::DUPLICATE_EMAIL,
            'phone.string' => 'Le numéro de téléphone doit être du texte.',
            'phone.max' => 'Le numéro de téléphone ne doit pas dépasser :max caractères.',
            'country_code.*' => 'Le code pays doit contenir exactement deux lettres.',
            'birth_date.date' => 'Saisissez une date de naissance valide.',
            'birth_date.before_or_equal' => 'La date de naissance ne peut pas être dans le futur.',
            'status.required' => 'Le statut est obligatoire.',
            'status.in' => 'Sélectionnez le statut Actif ou Suspendu.',
            'agency_uuid.*' => 'Sélectionnez une agence existante et non archivée.',
            'kora_point_organization_uuid.*' => 'Sélectionnez une organisation KORA POINT active.',
            'role.required' => 'Le rôle est obligatoire.',
            'role.string' => 'Sélectionnez un rôle valide.',
            'role.exists' => 'Sélectionnez un rôle web actif.',
        ];
    }

    /**
     * @return array{name: string, email: string, phone: string|null, country_code: string|null, birth_date: string|null, status: string, agency_uuid: string|null, kora_point_organization_uuid: string|null, role: string}
     */
    public function payload(): array
    {
        return [
            'name' => $this->string('name')->trim()->value(),
            'email' => strtolower($this->string('email')->trim()->value()),
            'phone' => $this->string('phone')->trim()->value() ?: null,
            'country_code' => strtoupper($this->string('country_code')->trim()->value()) ?: null,
            'birth_date' => $this->input('birth_date') ?: null,
            'status' => $this->string('status')->trim()->value(),
            'agency_uuid' => $this->input('agency_uuid') ?: null,
            'kora_point_organization_uuid' => $this->input('kora_point_organization_uuid') ?: null,
            'role' => $this->string('role')->trim()->value(),
        ];
    }
}
