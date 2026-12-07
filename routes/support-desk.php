<?php

/*
| Platform support desk routes. Loaded by SupportDeskServiceProvider inside the `web` group, so no earlier routes file is touched.
|   admin host : operator screens/JSON (ControlPlaneOnly + OperatorOnly)
|   tenant host: /platform-support/* for Tenant Admins (TenantMiddleware + workspace login)
*/

use App\Platform\ControlPlane\Middleware\OperatorOnly;
use App\Platform\SupportDesk\Http\OperatorTicketController;
use App\Platform\SupportDesk\Http\TenantTicketController;
use App\Tenancy\Middleware\ControlPlaneOnly;
use App\Tenancy\Middleware\TenantMiddleware;
use Illuminate\Support\Facades\Route;

Route::domain(config('tenancy.control_plane_host'))->middleware([ControlPlaneOnly::class, OperatorOnly::class])->group(function () {
    Route::get('/tickets', [OperatorTicketController::class, 'index']);
    Route::post('/tickets', [OperatorTicketController::class, 'store']);
    Route::get('/tickets/{ticket}', [OperatorTicketController::class, 'show']);
    Route::post('/tickets/{ticket}/status', [OperatorTicketController::class, 'status']);
    Route::post('/tickets/{ticket}/comments', [OperatorTicketController::class, 'comment']);
    Route::post('/tickets/{ticket}/assign-to-me', [OperatorTicketController::class, 'assignToMe']);
});

Route::middleware([TenantMiddleware::class, 'auth:workspace'])->prefix('platform-support')->group(function () {
    Route::get('/', [TenantTicketController::class, 'index']);
    Route::post('/tickets', [TenantTicketController::class, 'store'])->middleware('throttle:10,60');
    Route::get('/tickets/{ticket}', [TenantTicketController::class, 'show']);
    Route::post('/tickets/{ticket}/replies', [TenantTicketController::class, 'reply'])->middleware('throttle:30,60');
});
