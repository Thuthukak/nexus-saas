<?php

/* Financial module routes (tenant host, signed-in workspace user). Loaded by FinancialPlatformServiceProvider.
   REPLACES the overlay-17 file. */

use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;
use Modules\Financial\Http\FinancialSettingsController;
use Modules\Financial\Http\QuotationController;

Route::middleware(['web', TenantMiddleware::class, 'auth:workspace'])->prefix('financial')->group(function () {
    Route::get('settings', [FinancialSettingsController::class, 'show'])->name('financial.settings');

    Route::get('payment-gateways', [FinancialSettingsController::class, 'listGateways']);
    Route::post('payment-gateways', [FinancialSettingsController::class, 'configureGateway'])->middleware('throttle:20,1');

    Route::get('taxes', [FinancialSettingsController::class, 'listTaxes']);
    Route::post('taxes', [FinancialSettingsController::class, 'createTax'])->middleware('throttle:30,1');
    Route::put('taxes/{taxId}', [FinancialSettingsController::class, 'updateTax'])->middleware('throttle:30,1');
    Route::delete('taxes/{taxId}', [FinancialSettingsController::class, 'deleteTax'])->middleware('throttle:30,1');

    Route::get('quotations', [QuotationController::class, 'index'])->name('financial.quotations');
    Route::get('quotations/create', [QuotationController::class, 'create']);
    Route::post('quotations', [QuotationController::class, 'store'])->middleware('throttle:60,1');
    Route::get('quotations/{quotationId}', [QuotationController::class, 'show'])->whereNumber('quotationId');
    Route::post('quotations/{quotationId}/send', [QuotationController::class, 'send'])->whereNumber('quotationId')->middleware('throttle:60,1');
    Route::post('quotations/{quotationId}/accept', [QuotationController::class, 'accept'])->whereNumber('quotationId')->middleware('throttle:60,1');
    Route::post('quotations/{quotationId}/decline', [QuotationController::class, 'decline'])->whereNumber('quotationId')->middleware('throttle:60,1');
    Route::post('quotations/{quotationId}/convert', [QuotationController::class, 'convert'])->whereNumber('quotationId')->middleware('throttle:30,1');
});
