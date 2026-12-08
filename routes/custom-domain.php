<?php

/*
| Custom domain routes, loaded by CustomDomainServiceProvider inside the `web` group (no earlier routes file is touched).
|   tenant host: MapCustomDomain for Tenant Admins (TenantMiddleware + workspace login)
*/

use App\Platform\Domains\Http\TenantDomainController;
use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware([TenantMiddleware::class, 'auth:workspace'])->group(function () {
    Route::get('/domain-settings', [TenantDomainController::class, 'page']);
    Route::get('/tenants/{tenantId}/domain', [TenantDomainController::class, 'show']);
    Route::post('/tenants/{tenantId}/domain', [TenantDomainController::class, 'store'])->middleware('throttle:10,60');
    Route::post('/tenants/{tenantId}/domain/verify', [TenantDomainController::class, 'verify'])->middleware('throttle:12,1');
    Route::delete('/tenants/{tenantId}/domain', [TenantDomainController::class, 'destroy']);
});
