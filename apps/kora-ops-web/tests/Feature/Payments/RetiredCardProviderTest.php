<?php

use App\Modules\Payments\PaymentManager;
use Illuminate\Support\Facades\Route;

it('retires Stripe without enabling card payments on mobile money providers', function (): void {
    $manager = app(PaymentManager::class);
    expect($manager->supports('stripe'))->toBeFalse()
        ->and(config('payments.providers.stripe'))->toBeNull()
        ->and(config('payments.method_mapping.card'))->toBeNull()
        ->and(config('services.stripe'))->toBeNull()
        ->and(collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'stripe')))->toBeFalse();
    foreach (['kkiapay', 'fedapay'] as $provider) {
        expect($manager->resolve($provider)->supports('card', $provider))->toBeFalse();
    }
});
