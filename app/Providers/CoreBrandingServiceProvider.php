<?php

declare(strict_types=1);

namespace App\Providers;

use App\Kernel\Contracts\DocumentBranding;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Branding\DocumentBrandingService;

/** Add to bootstrap/providers.php. Core's side of the DocumentBranding contract (kept out of the big Core provider). */
final class CoreBrandingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DocumentBranding::class, DocumentBrandingService::class);
    }
}
