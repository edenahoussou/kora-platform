<?php

namespace App\Modules\IdentityAccess\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Actions\ConsumeVerifiedOtpChallengeAction;
use App\Modules\IdentityAccess\Actions\IssueDeviceTokenAction;
use App\Modules\IdentityAccess\Actions\UpsertTrustedDeviceAction;
use App\Modules\IdentityAccess\Data\OAuthProvider;
use App\Modules\IdentityAccess\Data\OtpPurpose;
use App\Modules\IdentityAccess\Data\UserStatus;
use App\Modules\IdentityAccess\Exceptions\AuthSuspendedException;
use App\Modules\IdentityAccess\Exceptions\OAuthEmailRequiredException;
use App\Modules\IdentityAccess\Exceptions\OAuthProviderNotConfiguredException;
use App\Modules\IdentityAccess\Exceptions\OAuthTokenRejectedException;
use App\Modules\IdentityAccess\Jobs\SendAccountWelcomeJob;
use App\Modules\IdentityAccess\Models\UserSocialAccount;
use App\Modules\Notifications\Channels\OtpCodeChannel;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Throwable;

class AuthSocialService
{
    public function __construct(
        private IssueDeviceTokenAction $issueDeviceToken,
        private UpsertTrustedDeviceAction $upsertTrustedDevice,
        private OAuthProviderConfigurator $configurator,
        private ConsumeVerifiedOtpChallengeAction $consumeVerifiedOtpChallenge,
    ) {}

    /**
     * Authentifie (ou crée) un utilisateur via un provider OAuth 2.0.
     *
     * Le token fourni par le SDK mobile est validé côté backend via
     * Socialite::driver($provider)->userFromToken($token). Le profil
     * récupéré (ID provider, nom, email, avatar) permet de retrouver
     * ou créer le User, lier le compte social, télécharger l'avatar
     * via Spatie Media Library et émettre un token Sanctum.
     *
     * @param  array{provider: OAuthProvider, provider_token: string, device_name: string, platform: string, device_fingerprint: string, push_token?: string|null, otp_challenge_uuid?: string|null, verification_token?: string|null}  $input
     * @return array{user: User, device: mixed, token: string, token_expires_at: CarbonInterface|null, created: bool}
     *
     * @throws AuthSuspendedException Si le compte est suspendu.
     * @throws OAuthProviderNotConfiguredException Si le fournisseur n'a pas encore d'identifiants.
     * @throws Throwable Si le token OAuth est invalide ou le provider injoignable.
     */
    public function loginWithOAuth(array $input): array
    {
        if (! $this->configurator->isConfigured($input['provider'])) {
            throw new OAuthProviderNotConfiguredException($input['provider']);
        }

        $this->configurator->applyToSocialite($input['provider']);

        try {
            $socialUser = Socialite::driver($input['provider']->value)
                ->userFromToken($input['provider_token']); // @phpstan-ignore-line — userFromToken() est défini sur Two\Provider, pas sur l'interface Provider
        } catch (Throwable $e) {
            throw new OAuthTokenRejectedException($e);
        }

        $this->ensureTokenWasIssuedForKora($input['provider'], $socialUser);

        $created = false;
        $user = DB::transaction(function () use ($input, $socialUser, &$created): User {
            $user = $this->findOrCreateUser($input, $socialUser, $created);

            // Lever l'exception dans la transaction rend le code OTP
            // réutilisable : il n'est pas consommé par un refus.
            if ($user->status === UserStatus::Suspended) {
                throw new AuthSuspendedException;
            }

            $this->syncSocialAccount($user, $input['provider'], $socialUser);

            return $user;
        });

        // Réactiver un compte verrouillé via OAuth : le passager prouve
        // son identité auprès du provider, on déverrouille.
        if ($user->status === UserStatus::Locked) {
            $user->forceFill([
                'failed_pin_attempts' => 0,
                'locked_until' => null,
                'status' => UserStatus::Active,
            ])->save();
        }

        $this->syncAvatar($user, $socialUser);

        $device = $this->upsertTrustedDevice->handle($user, [
            'name' => $input['device_name'],
            'platform' => $input['platform'],
            'fingerprint' => $input['device_fingerprint'],
            'push_token' => $input['push_token'] ?? null,
        ]);

        // Connexion OAuth = appareil de confiance immédiat (le provider
        // a déjà validé l'identité de l'utilisateur).
        if (! $device->trusted_at) {
            $device->forceFill(['trusted_at' => now()])->save();
        }

        $token = $this->issueDeviceToken->handle($user, $device);

        if ($created) {
            SendAccountWelcomeJob::dispatch($user->uuid, passengerApp: true)->afterCommit();
        }

        return [
            'user' => $user->refresh(),
            'device' => $device,
            'token' => $token->plainTextToken,
            'token_expires_at' => $token->accessToken->expires_at,
            'created' => $created,
        ];
    }

    /**
     * Google accepte aussi un jeton d'accès, qui ne dit pas pour quelle
     * application il a été émis : un jeton obtenu par une autre application
     * ouvrirait alors le compte KORA de la même personne. On exige donc le
     * jeton d'identité (`idToken`), dont l'audience est notre Client ID.
     *
     * Facebook est couvert par `appsecret_proof`, et TikTok par son
     * identifiant de compte propre à chaque application.
     */
    private function ensureTokenWasIssuedForKora(OAuthProvider $provider, SocialiteUser $socialUser): void
    {
        if ($provider !== OAuthProvider::Google) {
            return;
        }

        $audience = $socialUser->getRaw()['aud'] ?? null;

        if (! is_string($audience) || ! hash_equals((string) config('services.google.client_id'), $audience)) {
            throw new OAuthTokenRejectedException;
        }
    }

    /**
     * Recherche un utilisateur via son compte social lié, sinon par
     * email, sinon par la coordonnée vérifiée par OTP. Crée un passager
     * quand aucun compte ne correspond.
     *
     * @param  array{provider: OAuthProvider, otp_challenge_uuid?: string|null, verification_token?: string|null}  $input
     *
     * @throws OAuthEmailRequiredException Si le provider ne retourne pas d'email
     *                                     et qu'aucune coordonnée n'est vérifiée.
     */
    private function findOrCreateUser(array $input, SocialiteUser $socialUser, bool &$created): User
    {
        $account = UserSocialAccount::query()
            ->where('provider', $input['provider']->value)
            ->where('provider_user_id', $socialUser->getId())
            ->first();

        if ($account?->user) {
            return $account->user;
        }

        $email = $this->verifiedEmail($socialUser);
        $phone = null;

        // TikTok ne transmet jamais d'email : le passager prouve alors une
        // coordonnée par OTP, comme pour une inscription classique.
        if ($email === null) {
            $identifier = $this->identifierProvenByOtp($input);

            if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
                $email = Str::lower($identifier);
            } else {
                $phone = $identifier;
            }
        }

        $existing = User::query()
            ->where($phone !== null ? 'phone' : 'email', $phone ?? $email)
            ->first();

        if ($existing) {
            return $existing;
        }

        $user = User::create([
            'registration_origin' => 'social',
            'name' => $socialUser->getName() ?: $socialUser->getNickname() ?: 'Passager KORA',
            'email' => $email ?? 'traveler+'.Str::uuid().'@'.OtpCodeChannel::PLACEHOLDER_EMAIL_DOMAIN,
            'phone' => $phone,
            'status' => UserStatus::Active,
            'password' => Str::password(32),
        ]);

        $user->forceFill(['email_verified_at' => $email !== null ? now() : null])->save();
        $user->assignRole('passenger');
        $created = true;

        return $user;
    }

    private function verifiedEmail(SocialiteUser $socialUser): ?string
    {
        $email = $socialUser->getEmail();

        // Une adresse que le fournisseur déclare non vérifiée ne prouve rien :
        // elle ne doit pas ouvrir le compte de son vrai propriétaire.
        if (! $email || ($socialUser->getRaw()['email_verified'] ?? true) === false) {
            return null;
        }

        return Str::lower($email);
    }

    /**
     * @param  array{otp_challenge_uuid?: string|null, verification_token?: string|null}  $input
     */
    private function identifierProvenByOtp(array $input): string
    {
        if (! isset($input['otp_challenge_uuid'], $input['verification_token'])) {
            throw new OAuthEmailRequiredException;
        }

        return $this->consumeVerifiedOtpChallenge->handle(
            $input['otp_challenge_uuid'],
            OtpPurpose::Registration,
            $input['verification_token'],
            lockForUpdate: true,
        )->identifier;
    }

    /**
     * Crée ou met à jour le lien entre le User et son compte social.
     */
    private function syncSocialAccount(User $user, OAuthProvider $provider, SocialiteUser $socialUser): void
    {
        UserSocialAccount::updateOrCreate(
            [
                'provider' => $provider->value,
                'provider_user_id' => $socialUser->getId(),
            ],
            [
                'user_id' => $user->id,
                'nickname' => $socialUser->getNickname(),
                'name' => $socialUser->getName(),
                'email' => $socialUser->getEmail(),
                // KORA n'appelle jamais le fournisseur après la connexion :
                // conserver ses jetons serait un risque sans utilité.
                'token' => null,
                'refresh_token' => null,
                'token_expires_at' => null,
                'raw_attributes' => $socialUser->getRaw(),
            ],
        );
    }

    /**
     * Télécharge l'avatar du provider via Spatie Media Library si
     * l'utilisateur n'en a pas déjà un.
     */
    private function syncAvatar(User $user, SocialiteUser $socialUser): void
    {
        $avatarUrl = $socialUser->getAvatar();

        if (! $avatarUrl || $user->getFirstMedia('avatar')) {
            return;
        }

        try {
            $user->addMediaFromUrl($avatarUrl)->toMediaCollection('avatar');
        } catch (Throwable) {
            // L'avatar social est optionnel : on ignore silencieusement
            // les échecs de téléchargement (URL expirée, réseau, etc.).
        }
    }
}
