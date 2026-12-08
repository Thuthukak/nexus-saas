<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\SweepCustomDomainsCommand;
use App\Platform\Domains\Certificates\CaddyOnDemandIssuer;
use App\Platform\Domains\Certificates\CertificateIssuer;
use App\Platform\Domains\Dns\DnsResolver;
use App\Platform\Domains\Dns\PhpDnsResolver;
use App\Platform\Domains\Http\TlsAllowedController;
use App\Tenancy\Middleware\ControlPlaneOnly;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Add to bootstrap/providers.php (after the support desk provider). */
final class CustomDomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DnsResolver::class, PhpDnsResolver::class);
        $this->app->bind(CertificateIssuer::class, CaddyOnDemandIssuer::class);
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/../../routes/custom-domain.php');
            // Caddy's `ask` call: stateless on purpose (no session/cookie per probe), admin host only, secret-guarded.
            Route::domain(config('tenancy.control_plane_host'))->middleware([ControlPlaneOnly::class, 'throttle:1200,1'])
                ->get('/_internal/tls-allowed', TlsAllowedController::class)->name('internal.tls-allowed');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([SweepCustomDomainsCommand::class]);
        }
        $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('domains:sweep')->everyFiveMinutes()->withoutOverlapping());
    }
}
