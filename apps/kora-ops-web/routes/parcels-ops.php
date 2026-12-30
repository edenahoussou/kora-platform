<?php

use App\Modules\Parcels\Http\Controllers\OpsParcelController;
use App\Modules\Parcels\Http\Controllers\ParcelConfigurationController;
use Illuminate\Support\Facades\Route;

Route::controller(ParcelConfigurationController::class)->whereUuid(['hub', 'departure', 'versionUuid'])->group(function (): void {
    Route::get('configuration', 'index')->middleware('can:parcels.view')->name('configuration');
    Route::get('settings', 'settings')->middleware('can:parcels.network')->name('settings.show');
    Route::put('settings', 'saveSettings')->middleware(['can:parcels.network', 'can:parcels.configure'])->name('settings.update');
    Route::get('tariff-policy', 'tariffPolicy')->middleware('can:parcels.view')->name('tariff-policy.show');
    Route::put('tariff-policy', 'saveTariffPolicy')->middleware('can:parcels.configure')->name('tariff-policy.update');
    Route::post('tariff-policy/versions', 'createTariffDraft')->middleware('can:parcels.configure')->name('tariff-policy.versions.store');
    Route::delete('tariff-policy/versions/{versionUuid}', 'deleteTariffDraft')->middleware('can:parcels.configure')->name('tariff-policy.versions.destroy');
    Route::post('tariff-policy/publish', 'publishTariffVersion')->middleware('can:parcels.configure')->name('tariff-policy.publish');
    Route::post('tariff-policy/simulate', 'simulateTariff')->middleware('can:parcels.view')->name('tariff-policy.simulate');
    Route::post('tariff-policy/categories', 'createGoodsCategory')->middleware('can:parcels.configure')->name('tariff-policy.categories.store');
    Route::post('tariff-policy/categories/{code}/archive', 'archiveGoodsCategory')->middleware('can:parcels.configure')->name('tariff-policy.categories.archive');
    Route::post('tariff-policy/out-of-gauge-items', 'createOutOfGaugeItem')->middleware('can:parcels.configure')->name('tariff-policy.out-of-gauge-items.store');
    Route::post('tariff-policy/out-of-gauge-items/{code}/archive', 'archiveOutOfGaugeItem')->middleware('can:parcels.configure')->name('tariff-policy.out-of-gauge-items.archive');
    Route::get('goods-categories', 'goodsCategories')->middleware('can:parcels.view')->name('goods-categories.index');
    // Create or update: ParcelConfigurationRequest asks ParcelHubPolicy which one applies.
    Route::put('hubs', 'hub')->name('hubs.update');
    Route::post('hubs/{hub:uuid}/archive', 'archive')->middleware('can:archive,hub')->name('hubs.archive');
    Route::delete('hubs/{hub:uuid}', 'destroy')->middleware('can:delete,hub')->name('hubs.destroy');
    Route::get('routing/departures', 'routing')->middleware('can:parcels.view')->name('routing.departures');
    Route::get('capacity', 'capacityIndex')->middleware('can:parcels.network')->name('capacity.index');
    Route::put('departures/{departure:uuid}/capacity', 'capacity')->middleware('can:parcels.configure')->name('capacity.update');
});

Route::controller(OpsParcelController::class)->whereUuid(['parcel', 'incident', 'refund', 'departure'])->group(function (): void {
    Route::get('/', 'list')->middleware('can:parcels.view')->name('index');
    Route::get('indicators', 'indicators')->middleware('can:parcels.view')->name('indicators');
    Route::post('/', 'store')->middleware('can:parcels.intake')->name('store');
    Route::post('direct-sale', 'directSale')->middleware('can:parcels.intake')->name('direct-sale');
    Route::post('quote', 'quote')->name('quote');
    Route::get('deposit-locations', 'depositLocations')->middleware('can:parcels.intake')->name('deposit-locations');
    Route::get('departures/{departure:uuid}/manifest', 'manifest')->name('departures.manifest');
    Route::get('{parcel:uuid}', 'show')->middleware('can:parcels.view')->name('show');
    Route::get('{parcel:uuid}/tracking', 'tracking')->middleware('can:parcels.view')->name('tracking');
    Route::get('{parcel:uuid}/assignment-options', 'assignmentOptions')->middleware('can:parcels.assign')->name('assignment-options');
    Route::post('{parcel:uuid}/inspect', 'inspect')->middleware('can:parcels.intake')->name('inspect');
    Route::post('{parcel:uuid}/cancel', 'cancel')->middleware('can:parcels.intake')->name('cancel');
    Route::post('{parcel:uuid}/pay', 'pay')->middleware('can:parcels.intake')->name('pay');
    Route::get('{parcel:uuid}/payment-options', 'paymentOptions')->middleware('can:parcels.intake')->name('payment-options');
    Route::post('{parcel:uuid}/notify-recipient', 'notifyRecipient')->middleware('can:parcels.intake')->name('notify-recipient');
    Route::get('{parcel:uuid}/receipt', 'receipt')->middleware('can:parcels.intake')->name('receipt');
    Route::post('{parcel:uuid}/fiscalization/retry', 'retryFiscalization')->middleware('can:parcels.finance')->name('fiscalization.retry');
    Route::post('{parcel:uuid}/ready', 'ready')->middleware('can:parcels.intake')->name('ready');
    Route::post('{parcel:uuid}/assign', 'assign')->middleware('can:parcels.assign')->name('assign');
    Route::post('{parcel:uuid}/unload-at-origin', 'correction')->middleware('can:parcels.override')->name('unload-at-origin');
    Route::post('{parcel:uuid}/receive', 'receive')->middleware('can:parcels.handoff')->name('receive');
    Route::post('{parcel:uuid}/reissue-code', 'reissue')->middleware('can:parcels.override')->name('reissue');
    Route::post('{parcel:uuid}/release', 'release')->middleware(['can:parcels.handoff', 'throttle:20,1'])->name('release');
    Route::post('{parcel:uuid}/return-charge', 'returnCharge')->middleware('can:parcels.intake')->name('return-charge');
    Route::get('{parcel:uuid}/documents', 'documents')->middleware('can:parcels.view')->name('documents');
    Route::get('{parcel:uuid}/incidents', 'incidents')->middleware('can:parcels.view')->name('incidents.index');
    Route::get('{parcel:uuid}/incidents/{incident:uuid}', 'showIncident')->middleware('can:parcels.view')->name('incidents.show');
    Route::post('{parcel:uuid}/incidents', 'incident')->name('incidents.store');
    Route::post('{parcel:uuid}/incidents/{incident:uuid}/resolve', 'resolveIncident')->middleware('can:parcels.override')->name('incidents.resolve');
    Route::get('{parcel:uuid}/payments', 'payments')->middleware('can:parcels.finance')->name('payments.index');
    Route::post('{parcel:uuid}/refunds', 'authorizeRefund')->middleware('can:parcels.finance')->name('refunds.authorize');
    Route::post('{parcel:uuid}/refunds/{refund:uuid}/complete', 'completeRefund')->middleware('can:parcels.finance')->withoutScopedBindings()->name('refunds.complete');
});
