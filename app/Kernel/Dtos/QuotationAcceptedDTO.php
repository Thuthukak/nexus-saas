<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\Dto;

final readonly class QuotationAcceptedDTO extends Dto
{
    public function __construct(
        public string $tenantId,
        public int $quotationId,
        public string $reference,
        public int $customerId,
        public string $currency,
        public int $totalMinor,
    ) {
    }
}
