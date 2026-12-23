<?php

declare(strict_types=1);

namespace Modules\Financial\Pdf;

use App\Kernel\Contracts\DocumentBranding;
use App\Kernel\Contracts\PartyDirectory;
use Modules\Financial\Invoices\Invoice;

/** Gathers branding (Core), the customer (Core directory, by customer_id, never stored here) and the invoice. */
final class InvoiceDocument
{
    public function __construct(
        private readonly DocumentBranding $branding,
        private readonly PartyDirectory $parties,
        private readonly InvoicePdfRenderer $renderer,
    ) {
    }

    /** @return array<string,mixed> */
    public function build(Invoice $inv): array
    {
        $inv->loadMissing(['lines', 'taxes']);
        $b = $this->branding->current();
        $c = $this->parties->find($inv->customer_id);

        return [
            'branding' => [
                'name' => $b->organisationName, 'email' => $b->email, 'phone' => $b->phone, 'address' => $b->address,
                'tax_number' => $b->taxRegistrationNumber, 'logo' => $b->logoDataUri,
                'primary' => $b->primaryColour, 'secondary' => $b->secondaryColour, 'accent' => $b->accentColour,
            ],
            'customer' => [
                'name' => $c?->name ?? 'Customer #'.$inv->customer_id, 'email' => $c?->email, 'phone' => $c?->phone,
                'address' => $c?->billingAddress, 'tax_number' => $c?->taxNumber,
            ],
            'invoice' => [
                'reference' => $inv->reference, 'currency' => $inv->currency, 'status' => $inv->status,
                'issue_date' => ($inv->approved_at ?? $inv->created_at)->toDateString(), 'due_date' => $inv->due_date?->toDateString(),
            ],
            'lines' => $inv->lines->map(fn ($l) => [
                'description' => $l->description, 'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'),
                'unit_price_minor' => (int) $l->unit_price_minor, 'net_minor' => (int) $l->net_minor,
            ])->all(),
            'taxes' => $inv->taxes->map(fn ($t) => [
                'name' => $t->name, 'rate' => rtrim(rtrim((string) $t->rate, '0'), '.'), 'amount_minor' => (int) $t->amount_minor,
            ])->all(),
            'subtotal_minor' => $inv->subtotal_minor, 'total_minor' => $inv->total_minor, 'paid_minor' => $inv->paid_total_minor,
        ];
    }

    public function pdf(Invoice $inv): string
    {
        return $this->renderer->render(InvoiceHtml::render($this->build($inv)));
    }
}
