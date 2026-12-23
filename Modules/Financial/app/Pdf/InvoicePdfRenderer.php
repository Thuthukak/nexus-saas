<?php

declare(strict_types=1);

namespace Modules\Financial\Pdf;

interface InvoicePdfRenderer
{
    /** @throws PdfUnavailable when no PDF engine is installed */
    public function render(string $html): string;
}
