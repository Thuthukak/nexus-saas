<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\TenancyServiceProvider::class,
    App\Providers\SupportDeskServiceProvider::class,
    App\Providers\CustomDomainServiceProvider::class,
    App\Providers\SubscriptionServiceProvider::class,
    Modules\Core\Providers\CorePlatformServiceProvider::class,
    App\Providers\CoreInvoiceNotificationsServiceProvider::class,
    App\Providers\CoreBrandingServiceProvider::class,
    App\Providers\OnboardingServiceProvider::class,
    App\Providers\BillingServiceProvider::class,
    Modules\Financial\Providers\FinancialPlatformServiceProvider::class,
];
