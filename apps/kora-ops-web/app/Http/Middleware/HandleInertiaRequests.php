<?php

namespace App\Http\Middleware;

use App\Modules\BusNetwork\Models\MapSetting;
use App\Modules\Cash\Models\CashSession;
use App\Modules\Cash\Services\CashSupervision;
use App\Modules\CompanyAccounts\Actions\ResolveReferentCompanyAccountAction;
use App\Modules\Dashboard\Data\FestiveSeason;
use App\Modules\IdentityAccess\Models\UserPreference;
use App\Modules\Monitoring\Services\SalesAnalytics;
use App\Modules\Notifications\Actions\BuildSupportChatVisitorAction;
use App\Modules\Settings\Settings\IntegrationsSettings;
use App\Modules\Settings\Settings\WalletSettings;
use App\Modules\Ticketing\Models\Ticket;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletLoyaltyRuleVersion;
use App\Modules\Wallet\Models\WalletRestitution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $settings = app(IntegrationsSettings::class);
        $referentResolver = app(ResolveReferentCompanyAccountAction::class);
        $referentAccount = $referentResolver->handle($user);
        $walletCapabilities = $user === null ? [] : [
            'walletOpsView' => Gate::forUser($user)->allows('viewAny', Wallet::class),
            'walletRulesView' => Gate::forUser($user)->allows('viewAny', WalletLoyaltyRuleVersion::class),
            'walletSettingsView' => Gate::forUser($user)->allows('view', WalletSettings::class),
            'walletRestitutionQueueView' => Gate::forUser($user)->allows('viewQueue', WalletRestitution::class),
            'walletRestitutionOwnView' => Gate::forUser($user)->allows('viewOwn', WalletRestitution::class),
            'walletRestitutionRequest' => Gate::forUser($user)->allows('request', WalletRestitution::class),
        ];

        return [
            'salesContext' => Inertia::always(fn () => $user ? app(SalesAnalytics::class)->context($user, $request->route()?->getName()) : null),
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'uuid' => $user->uuid,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar' => $user->getFirstMediaUrl('avatar', 'thumb') ?: null,
                    'pushNotifications' => $user->preference->push_notifications ?? UserPreference::defaultPushNotificationsFor($user),
                    'canViewCash' => $user->can('viewAny', CashSession::class),
                    'canViewTickets' => $user->can('viewAny', Ticket::class),
                    'email_verified_at' => $user->email_verified_at?->toISOString(),
                    'permissions' => $user->getAllPermissions()->pluck('name')->toArray(),
                    'roles' => $user->getRoleNames()->toArray(),
                    'walletCapabilities' => $walletCapabilities,
                    'reversementsPending' => app(CashSupervision::class)->pendingActionsCount($user),
                ] : null,
            ],
            'companyPortal' => $referentAccount === null ? null : [
                'uuid' => $referentAccount->uuid,
                'name' => $referentAccount->name,
                'reference' => $referentAccount->reference,
            ],
            'portalOnly' => $referentResolver->isPortalOnlyUser($user),
            'festiveSeason' => FestiveSeason::current(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'mapConfig' => [
                'provider' => MapSetting::resolvedProvider()->value,
                'osm' => [
                    'tileUrl' => $settings->mapOsmTileUrl,
                    // Leaflet inserts attribution as HTML; only expose text
                    // so legacy rows cannot become stored XSS in map views.
                    'attribution' => strip_tags($settings->mapOsmAttribution),
                ],
                // Google Maps JS API keys are meant to be used client-side —
                // they're restricted by HTTP referrer/domain on the Google
                // Cloud console, not a secret like an OAuth client secret.
                'google' => [
                    'apiKey' => $settings->mapGoogleApiKey,
                ],
            ],
            'supportChat' => [
                'enabled' => $settings->tawktoEnabled
                    && filled($settings->tawktoPropertyId)
                    && filled($settings->tawktoWidgetId),
                'propertyId' => $settings->tawktoPropertyId,
                'widgetId' => $settings->tawktoWidgetId,
                // tawk.to Secure Mode : on ne partage que le HMAC de
                // l'email de l'utilisateur, jamais la clé API.
                'visitorHash' => $user?->email && $settings->tawktoApiKey
                    ? hash_hmac('sha256', $user->email, $settings->tawktoApiKey)
                    : null,
                'visitor' => $user ? app(BuildSupportChatVisitorAction::class)->execute($user) : null,
            ],
        ];
    }
}
