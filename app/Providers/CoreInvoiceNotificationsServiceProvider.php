<?php

declare(strict_types=1);

namespace App\Providers;

use App\Kernel\Dtos\InvoiceApproved;
use App\Kernel\Dtos\InvoiceCreated;
use App\Kernel\Dtos\InvoiceSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Notifications\NotificationTypeRegistry;
use Modules\Core\Notifications\NotifyInvoiceActivity;

/** Add to bootstrap/providers.php. Core's side of the invoice events (kept out of the big Core provider). */
final class CoreInvoiceNotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $types = $this->app->make(NotificationTypeRegistry::class);
        $types->register(NotifyInvoiceActivity::TYPE_CREATED, inApp: true, email: false);
        $types->register(NotifyInvoiceActivity::TYPE_APPROVED, inApp: true, email: false);
        $types->register(NotifyInvoiceActivity::TYPE_SENT, inApp: true, email: false);

        Event::listen(InvoiceCreated::class, [NotifyInvoiceActivity::class, 'created']);
        Event::listen(InvoiceApproved::class, [NotifyInvoiceActivity::class, 'approved']);
        Event::listen(InvoiceSent::class, [NotifyInvoiceActivity::class, 'sent']);
    }
}
