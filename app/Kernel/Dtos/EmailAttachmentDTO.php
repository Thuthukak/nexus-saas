<?php

declare(strict_types=1);

namespace App\Kernel\Dtos;

use App\Kernel\Dto;

/** One file attached to an outbound email. Core validates type, size and name before anything is queued. */
final readonly class EmailAttachmentDTO extends Dto
{
    public function __construct(
        public string $filename,   // e.g. 'INV-000001.pdf' (no path)
        public string $mimeType,   // must match the extension and an allowed type
        public string $contents,   // raw bytes
    ) {
    }
}
