<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\TenancyServiceProvider::class,
    App\Providers\SupportDeskServiceProvider::class,
    App\Providers\CustomDomainServiceProvider::class,
    Modules\Core\Providers\CorePlatformServiceProvider::class,
    App\Providers\OnboardingServiceProvider::class,
    App\Providers\BillingServiceProvider::class,
];
