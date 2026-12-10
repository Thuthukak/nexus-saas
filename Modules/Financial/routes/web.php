<?php

/* Financial module routes (tenant host, signed-in workspace user). Loaded by FinancialPlatformServiceProvider.
   REPLACES the empty nwidart skeleton file. */

use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;
use Modules\Financial\Http\FinancialSettingsController;

Route::middleware(['web', TenantMiddleware::class, 'auth:workspace'])->prefix('financial')->group(function () {
    Route::get('settings', [FinancialSettingsController::class, 'show'])->name('financial.settings');

    Route::get('payment-gateways', [FinancialSettingsController::class, 'listGateways']);
    Route::post('payment-gateways', [FinancialSettingsController::class, 'configureGateway'])->middleware('throttle:20,1');

    Route::get('taxes', [FinancialSettingsController::class, 'listTaxes']);
    Route::post('taxes', [FinancialSettingsController::class, 'createTax'])->middleware('throttle:30,1');
    Route::put('taxes/{taxId}', [FinancialSettingsController::class, 'updateTax'])->middleware('throttle:30,1');
    Route::delete('taxes/{taxId}', [FinancialSettingsController::class, 'deleteTax'])->middleware('throttle:30,1');
});
