<?php

use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RestrictPartnerAccess;
use App\Modules\CompanyAccounts\Http\Middleware\EnsureCompanyReferent;
use App\Modules\IdentityAccess\Http\Middleware\EnsureOpsSession;
use App\Modules\IdentityAccess\Http\Middleware\EnsureTerminalIsUsable;
use App\Modules\IdentityAccess\Services\OpsSessionAuthenticationFailureResponder;
use App\Modules\Notifications\Http\Middleware\EnsureNotificationsAccess;
use App\Modules\Settings\Middleware\ApplyKoraSettings;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api/v1', 'middleware' => ['auth:sanctum']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Trust the Nginx reverse proxy on the VPS so Laravel generates
        // HTTPS URLs when behind the Let's Encrypt terminating proxy.
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            ApplyKoraSettings::class,
            HandleAppearance::class,
            RestrictPartnerAccess::class,
            HandleInertiaRequests::class,
            EnsurePasswordChanged::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->api(append: [ApplyKoraSettings::class, RestrictPartnerAccess::class]);

        $middleware->alias([
            'terminal.active' => EnsureTerminalIsUsable::class,
            'ops.session' => EnsureOpsSession::class,
            'notifications.access' => EnsureNotificationsAccess::class,
            'ops.notifications' => EnsureNotificationsAccess::class,
            'company.referent' => EnsureCompanyReferent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Colis : un 404 ne révèle ni la classe interne ni l'identifiant en base.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! str_contains($request->path(), 'parcel') || ! $request->expectsJson()
                || ! $exception->getPrevious() instanceof ModelNotFoundException) {
                return null;
            }

            return response()->json(['message' => __('parcels.not_found')], 404);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $errors = $exception->errors();
            $message = $errors['payer.phone'][0] ?? null;
            if (! is_string($message)) {
                return null;
            }

            return response()->json([
                'message' => $message,
                'errors' => $errors,
                'error' => [
                    'code' => 'payer_phone_required',
                    'message' => $message,
                ],
            ], 422);
        });

        // Routes OPS Mobile : un état d'authentification déterministe
        // (session_expired / session_revoked / session_invalid) à la place du
        // 401 générique. Retourne null ailleurs : rendu Laravel par défaut.
        $exceptions->render(
            fn (AuthenticationException $exception, Request $request) => app(OpsSessionAuthenticationFailureResponder::class)->respond($request),
        );
        // Colis : le quota de requêtes répond en français, le message du
        // framework étant anglais par défaut.
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if (! str_contains($request->path(), 'parcel')) {
                return null;
            }

            return response()->json(
                ['message' => __('parcels.throttled')],
                429,
                $exception->getHeaders(),
            );
        });

        Integration::handles($exceptions);
    })->create();
