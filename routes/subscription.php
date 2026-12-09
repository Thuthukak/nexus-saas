<?php

/* Subscription screen routes (tenant host, Tenant Admin). Loaded by SubscriptionServiceProvider inside the `web` group. */

use App\Platform\Subscriptions\Http\TenantSubscriptionController;
use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware([TenantMiddleware::class, 'auth:workspace'])->prefix('subscription')->group(function () {
    Route::get('/', [TenantSubscriptionController::class, 'show']);
    Route::post('/plan', [TenantSubscriptionController::class, 'change'])->middleware('throttle:10,60');
});
