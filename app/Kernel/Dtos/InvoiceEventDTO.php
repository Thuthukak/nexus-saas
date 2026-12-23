<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\Dto;

/** REPLACES the overlay-19 file: adds actorUserId (the workspace user who triggered the event, if any). */
final readonly class InvoiceEventDTO extends Dto
{
    public function __construct(
        public string $tenantId,
        public int $invoiceId,
        public string $reference,
        public int $customerId,
        public string $currency,
        public int $totalMinor,
        public ?string $dueDate,
        public ?int $actorUserId = null,
    ) {
    }
}
