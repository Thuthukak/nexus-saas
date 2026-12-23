<?php

declare(strict_types=1);

namespace Modules\Core\Notifications;

use App\Kernel\Dtos\InvoiceApproved;
use App\Kernel\Dtos\InvoiceCreated;
use App\Kernel\Dtos\InvoiceEventDTO;
use App\Kernel\Dtos\InvoiceSent;
use App\Kernel\Dtos\NotificationRequestedDTO;
use App\Tenancy\TenantContext;
use Modules\Core\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Invoice events reach the user who triggered them and every active user holding financial.invoices.create
 * (directly or through a role). Core knows the permission only as a string; it never touches Financial's code.
 */
final class NotifyInvoiceActivity
{
    public const PERMISSION = 'financial.invoices.create';
    public const TYPE_CREATED = 'financial.invoice_created';
    public const TYPE_APPROVED = 'financial.invoice_approved';
    public const TYPE_SENT = 'financial.invoice_sent';

    public function __construct(private readonly TenantContext $context, private readonly Notifier $notifier)
    {
    }

    public function created(InvoiceCreated $e): void
    {
        $this->fan($e->dto, self::TYPE_CREATED, "Invoice {$e->dto->reference} created");
    }

    public function approved(InvoiceApproved $e): void
    {
        $this->fan($e->dto, self::TYPE_APPROVED, "Invoice {$e->dto->reference} approved");
    }

    public function sent(InvoiceSent $e): void
    {
        $this->fan($e->dto, self::TYPE_SENT, "Invoice {$e->dto->reference} sent to the customer");
    }

    /** @return list<int> the actor first, then permission holders, each once */
    public static function recipientIds(?int $actorId, array $holderIds): array
    {
        return array_values(array_unique(array_filter([$actorId, ...$holderIds], fn ($id) => $id !== null)));
    }

    private function fan(InvoiceEventDTO $dto, string $type, string $title): void
    {
        $previous = $this->context->id();
        $this->context->set($dto->tenantId);

        try {
            try {
                $holders = User::permission(self::PERMISSION)->where('is_active', true)->pluck('id')->all();
            } catch (PermissionDoesNotExist) {
                $holders = [];   // the permission has not been created for this tenant yet
            }

            $body = sprintf('%s %s%s', $dto->currency, number_format($dto->totalMinor / 100, 2, '.', ' '), $dto->dueDate ? ", due {$dto->dueDate}" : '');
            $data = json_encode(['invoice_id' => $dto->invoiceId, 'url' => '/financial/invoices/'.$dto->invoiceId], JSON_THROW_ON_ERROR);

            foreach (self::recipientIds($dto->actorUserId, $holders) as $userId) {
                try {
                    $this->notifier->notify(new NotificationRequestedDTO($dto->tenantId, $userId, $type, $title, $body, $data));
                } catch (NotificationTenantMismatch) {
                    // an actor id that is not a user of this tenant: skip, never notify across tenants
                }
            }
        } finally {
            $previous !== null ? $this->context->set($previous) : $this->context->clear();
        }
    }
}
