<?php

declare(strict_types=1);

namespace Modules\Core\Branding;

use App\Kernel\Contracts\DocumentBranding;
use App\Kernel\Dtos\BrandingDTO;
use Modules\Core\Organisation\OrganisationProfileService;
use Modules\Core\Theming\ThemeService;

final class DocumentBrandingService implements DocumentBranding
{
    private const MAX_LOGO_BYTES = 1_000_000;

    public function __construct(private readonly OrganisationProfileService $profiles, private readonly ThemeService $theme)
    {
    }

    public function current(): BrandingDTO
    {
        $p = $this->profiles->current();
        $palette = $this->theme->current();

        return new BrandingDTO(
            organisationName: $p?->name ?? 'Your organisation',
            email: $p?->email, phone: $p?->phone, address: $p?->address, taxRegistrationNumber: $p?->tax_registration_number,
            logoDataUri: $this->logo(),
            primaryColour: $palette->primary, secondaryColour: $palette->secondary, accentColour: $palette->accent,
        );
    }

    private function logo(): ?string
    {
        $file = $this->profiles->logoStream();
        if ($file === null || ! is_file($file['path']) || filesize($file['path']) > self::MAX_LOGO_BYTES) {
            return null;
        }
        $mime = $file['mime'];
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file['path']));
    }
}
