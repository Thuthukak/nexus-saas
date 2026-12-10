<?php

declare(strict_types=1);

namespace Modules\Financial\Providers;

use App\Platform\Onboarding\TenantProvisioned;
use App\Tenancy\TenantRunner;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Financial\Gateways\GatewayCredentialValidator;
use Modules\Financial\Gateways\HttpGatewayCredentialValidator;
use Modules\Financial\Permissions\FinancialPermissionSync;

/**
 * Add Modules\Financial\Providers\FinancialPlatformServiceProvider to bootstrap/providers.php.
 * It is separate from nwidart's generated FinancialServiceProvider so that file can stay untouched
 * (same arrangement as Core's CorePlatformServiceProvider).
 */
final class FinancialPlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('financial.php'), 'financial');
        $this->app->bind(GatewayCredentialValidator::class, HttpGatewayCredentialValidator::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
        $this->loadRoutesFrom(dirname(__DIR__, 2).'/routes/web.php');

        // New tenants get the financial permissions on signup (existing ones are healed on first use).
        Event::listen(TenantProvisioned::class, function (TenantProvisioned $e): void {
            try {
                app(TenantRunner::class)->run($e->dto->tenantId, fn () => app(FinancialPermissionSync::class)->sync());
            } catch (\Throwable $ex) {
                report($ex); // never block signup; ensure() will retry on first use
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([\Modules\Financial\Console\SyncPermissionsCommand::class]);
        }
    }
}
