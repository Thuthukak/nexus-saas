<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\CrossModuleEvent;
use App\Kernel\Dto;

/** Dispatched by Financial when a quotation is accepted. Safe with no listeners. */
final class QuotationAccepted implements CrossModuleEvent
{
    public function __construct(public readonly QuotationAcceptedDTO $dto)
    {
    }

    public function tenantId(): string
    {
        return $this->dto->tenantId;
    }

    public function payload(): Dto
    {
        return $this->dto;
    }
}
