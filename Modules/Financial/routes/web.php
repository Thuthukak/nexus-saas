<?php

/* Financial module routes (tenant host, signed-in workspace user). Loaded by FinancialPlatformServiceProvider.
   REPLACES the overlay-18 file. */

use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;
use Modules\Financial\Http\FinancialSettingsController;
use Modules\Financial\Http\InvoiceController;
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

    Route::get('invoices', [InvoiceController::class, 'index'])->name('financial.invoices');
    Route::get('invoices/create', [InvoiceController::class, 'create']);
    Route::post('invoices', [InvoiceController::class, 'store'])->middleware('throttle:60,1');
    Route::get('invoices/{invoiceId}', [InvoiceController::class, 'show'])->whereNumber('invoiceId');
    Route::get('invoices/{invoiceId}/pdf', [InvoiceController::class, 'pdf'])->whereNumber('invoiceId')->middleware('throttle:30,1');
    Route::post('invoices/{invoiceId}/approve', [InvoiceController::class, 'approve'])->whereNumber('invoiceId')->middleware('throttle:60,1');
    Route::post('invoices/{invoiceId}/send', [InvoiceController::class, 'send'])->whereNumber('invoiceId')->middleware('throttle:20,1');
    Route::post('invoices/{invoiceId}/cancel', [InvoiceController::class, 'cancel'])->whereNumber('invoiceId')->middleware('throttle:30,1');

    Route::get('widgets/invoices', [InvoiceController::class, 'widget']);
});

/* The customer's link from the invoice email: no login, but the signature must verify (and it expires). */
Route::middleware(['web', TenantMiddleware::class, 'signed', 'throttle:30,1'])
    ->get('financial/invoices/{invoiceId}/document', [InvoiceController::class, 'publicPdf'])
    ->whereNumber('invoiceId')->name('financial.invoices.document');
