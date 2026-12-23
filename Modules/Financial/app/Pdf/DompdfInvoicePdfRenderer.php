<?php

declare(strict_types=1);

namespace Modules\Financial\Pdf;

/** Needs `composer require dompdf/dompdf`. Remote files and PHP in templates are disabled. */
final class DompdfInvoicePdfRenderer implements InvoicePdfRenderer
{
    public function render(string $html): string
    {
        if (! class_exists(\Dompdf\Dompdf::class)) {
            throw new PdfUnavailable('PDF generation is not installed (composer require dompdf/dompdf).');
        }
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $pdf = new \Dompdf\Dompdf($options);
        $pdf->loadHtml($html);
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
