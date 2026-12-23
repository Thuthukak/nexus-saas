<?php

declare(strict_types=1);

namespace Modules\Financial\Providers;

use App\Kernel\Contracts\DashboardWidgetRegistrar;
use App\Kernel\Contracts\ReportingRegistrar;
use App\Platform\Onboarding\TenantProvisioned;
use App\Tenancy\TenantRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Financial\Gateways\GatewayCredentialValidator;
use Modules\Financial\Gateways\HttpGatewayCredentialValidator;
use Modules\Financial\Pdf\DompdfInvoicePdfRenderer;
use Modules\Financial\Pdf\InvoicePdfRenderer;
use Modules\Financial\Permissions\FinancialPermissionSync;
use Modules\Financial\Permissions\FinancialPermissions;
use Modules\Financial\Reporting\InvoiceMetricSource;

/** REPLACES the overlay-17 file. Adds the PDF engine binding, dashboard widget, report metrics and the overdue sweep. */
final class FinancialPlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('financial.php'), 'financial');
        $this->app->bind(GatewayCredentialValidator::class, HttpGatewayCredentialValidator::class);
        $this->app->bind(InvoicePdfRenderer::class, DompdfInvoicePdfRenderer::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
        $this->loadRoutesFrom(dirname(__DIR__, 2).'/routes/web.php');

        Event::listen(TenantProvisioned::class, function (TenantProvisioned $e): void {
            try {
                app(TenantRunner::class)->run($e->dto->tenantId, fn () => app(FinancialPermissionSync::class)->sync());
            } catch (\Throwable $ex) {
                report($ex); // never block signup; ensure() will retry on first use
            }
        });

        // Core's dashboard and reporting pipeline: Financial registers, Core never queries Financial's tables.
        $this->app->make(DashboardWidgetRegistrar::class)->register(
            'Financial', 'outstanding-invoices', 'Outstanding invoices', '/financial/widgets/invoices', 0, 6, 6, 3,
            permission: FinancialPermissions::INVOICES_CREATE,
        );
        $this->app->make(ReportingRegistrar::class)->register(new InvoiceMetricSource());

        $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('financial:mark-overdue')->dailyAt('01:00')->withoutOverlapping());

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Financial\Console\SyncPermissionsCommand::class,
                \Modules\Financial\Console\MarkOverdueCommand::class,
            ]);
        }
    }
}
