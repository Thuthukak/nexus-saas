<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\Dto;

/**
 * Everything a module needs to brand a document (letterhead + palette), supplied by Core.
 * The logo travels as a data URI so no file path or storage detail crosses the module boundary.
 */
final readonly class BrandingDTO extends Dto
{
    public function __construct(
        public string $organisationName,
        public ?string $email,
        public ?string $phone,
        public ?string $address,
        public ?string $taxRegistrationNumber,
        public ?string $logoDataUri,      // data:image/png|jpeg|webp;base64,... or null
        public string $primaryColour,     // #rrggbb
        public string $secondaryColour,
        public string $accentColour,
    ) {
    }
}
