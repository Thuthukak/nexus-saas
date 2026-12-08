<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\CrossModuleEvent;
use App\Kernel\Dto;

/** Dispatched by the control plane when a tenant's custom domain starts or stops routing to its workspace. */
final class TenantRoutingChanged implements CrossModuleEvent
{
    public function __construct(public readonly TenantRoutingChangedDTO $dto)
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
