<?php

declare(strict_types=1);

namespace App\Kernel\Contracts;

use App\Kernel\Dtos\BrandingDTO;

/** Core's organisation profile and theme palette, read-only, for the AMBIENT tenant. */
interface DocumentBranding
{
    public function current(): BrandingDTO;
}
