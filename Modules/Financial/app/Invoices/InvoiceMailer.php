<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

use App\Kernel\Contracts\DocumentBranding;
use App\Kernel\Contracts\EmailSender;
use App\Kernel\Contracts\PartyDirectory;
use App\Kernel\Dtos\EmailAttachmentDTO;
use App\Kernel\Dtos\OutboundEmailDTO;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\URL;
use Modules\Financial\Pdf\InvoiceDocument;
use Modules\Financial\Pdf\InvoiceHtml;

/**
 * Emails the customer through Core's EmailSender with the PDF attached, plus a signed, expiring link to the
 * same document as a fallback (for mail clients that strip attachments).
 */
final class InvoiceMailer
{
    public function __construct(
        private readonly EmailSender $email,
        private readonly PartyDirectory $parties,
        private readonly DocumentBranding $branding,
        private readonly TenantContext $context,
        private readonly InvoiceDocument $document,
    ) {
    }

    /** @throws InvoiceRuleViolation when the customer has no usable email address; PdfUnavailable when no PDF engine exists */
    public function send(Invoice $inv, ?int $senderUserId): void
    {
        $customer = $this->parties->find($inv->customer_id);
        if ($customer === null || trim($customer->email) === '') {
            throw new InvoiceRuleViolation('The customer has no email address on file');
        }

        $pdf = $this->document->pdf($inv);   // before anything is queued: a missing PDF engine stops the send
        $link = URL::temporarySignedRoute('financial.invoices.document', now()->addDays((int) config('financial.invoice_link_days', 30)), ['invoiceId' => $inv->id]);
        $org = $this->branding->current()->organisationName;
        $amount = InvoiceHtml::money($inv->total_minor - $inv->paid_total_minor, $inv->currency);
        $due = $inv->due_date ? " It is due on {$inv->due_date->toDateString()}." : '';

        $text = "Hello {$customer->name},\n\n{$org} has sent you invoice {$inv->reference} for {$amount}.{$due}\n\nThe invoice is attached as a PDF. You can also view or download it here:\n{$link}\n\nThis link expires in ".(int) config('financial.invoice_link_days', 30)." days.\n";
        $h = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p>Hello '.$h($customer->name).',</p><p>'.$h($org).' has sent you invoice <strong>'.$h($inv->reference).'</strong> for '.$h($amount).'.'.$h($due)
            .'</p><p>The invoice is attached as a PDF. You can also <a href="'.$h($link).'">view or download it online</a>.</p><p>This link expires in '.(int) config('financial.invoice_link_days', 30).' days.</p>';

        $this->email->send(new OutboundEmailDTO(
            tenantId: $this->context->requireId(), toAddress: $customer->email, subject: "Invoice {$inv->reference} from {$org}",
            textBody: $text, htmlBody: $html, toName: $customer->name, senderUserId: $senderUserId,
            attachments: [new EmailAttachmentDTO($inv->reference.'.pdf', 'application/pdf', $pdf)],
        ));
    }
}
