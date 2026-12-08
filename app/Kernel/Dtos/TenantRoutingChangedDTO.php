<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\Dto;

final readonly class TenantRoutingChangedDTO extends Dto
{
    public function __construct(public string $tenantId, public ?string $customDomain, public string $action)   // activated | deactivated
    {
    }
}
