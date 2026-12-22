<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\CrossModuleEvent;
use App\Kernel\Dto;

/** Dispatched by Financial when an accepted quotation becomes a draft invoice. Safe with no listeners. */
final class QuotationConverted implements CrossModuleEvent
{
    public function __construct(public readonly QuotationConvertedDTO $dto)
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
