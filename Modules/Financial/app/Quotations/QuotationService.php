<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

use App\Kernel\Dtos\InvoiceCreated;
use App\Kernel\Dtos\InvoiceEventDTO;
use App\Kernel\Dtos\QuotationAccepted;
use App\Kernel\Dtos\QuotationAcceptedDTO;
use App\Kernel\Dtos\QuotationConverted;
use App\Kernel\Dtos\QuotationConvertedDTO;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Financial\Calc\TotalsCalculator;
use Modules\Financial\Invoices\Invoice;
use Modules\Financial\Invoices\InvoiceLine;
use Modules\Financial\Invoices\InvoiceTax;
use Modules\Financial\Support\ReferenceGenerator;
use Modules\Financial\Tax\TaxRate;

final class QuotationService
{
    public function __construct(private readonly ReferenceGenerator $references, private readonly TenantContext $context)
    {
    }

    /**
     * @param  list<array{description:string,quantity:string|int,unit_price_minor:int}>  $lines
     * @param  list<string>|null  $taxIds  null = the tenant's default rate (if any); [] = no tax
     */
    public function create(int $customerId, string $currency, string $validUntil, array $lines, ?array $taxIds): Quotation
    {
        $taxes = $this->resolveTaxes($taxIds);
        $calc = TotalsCalculator::calculate($lines, $taxes);

        return DB::transaction(function () use ($customerId, $currency, $validUntil, $calc) {
            $q = Quotation::create([
                'reference' => $this->references->next('quotation', 'QUO'),
                'customer_id' => $customerId, 'currency' => $currency, 'status' => QuotationStatus::Draft->value,
                'valid_until' => $validUntil, 'subtotal_minor' => $calc['subtotal_minor'],
                'tax_minor' => $calc['tax_minor'], 'total_minor' => $calc['total_minor'],
            ]);
            foreach ($calc['lines'] as $l) {
                QuotationLine::create($l + ['quotation_id' => $q->id]);
            }
            foreach ($calc['taxes'] as $t) {
                QuotationTax::create($t + ['quotation_id' => $q->id]);
            }

            return $q->load(['lines', 'taxes']);
        });
    }

    public function markSent(int $id): Quotation
    {
        return $this->transition($id, QuotationStatus::Sent);
    }

    public function decline(int $id): Quotation
    {
        return $this->transition($id, QuotationStatus::Declined);
    }

    public function accept(int $id): Quotation
    {
        $q = $this->transition($id, QuotationStatus::Accepted);

        event(new QuotationAccepted(new QuotationAcceptedDTO(
            $this->context->requireId(), $q->id, $q->reference, $q->customer_id, $q->currency, $q->total_minor,
        )));

        return $q;
    }

    /** Accepted -> a new Draft invoice carrying line items, tax and customer_id only. */
    public function convert(int $id): Invoice
    {
        $invoice = DB::transaction(function () use ($id) {
            $q = Quotation::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($q->status !== QuotationStatus::Accepted->value) {
                throw new QuotationRuleViolation('Only an accepted quotation can be converted to an invoice');
            }
            if ($q->converted_invoice_id !== null) {
                throw new QuotationRuleViolation('This quotation has already been converted to an invoice');
            }

            $invoice = Invoice::create([
                'reference' => $this->references->next('invoice', 'INV'),
                'customer_id' => $q->customer_id, 'currency' => $q->currency, 'status' => 'draft', 'quotation_id' => $q->id,
                'subtotal_minor' => $q->subtotal_minor, 'tax_minor' => $q->tax_minor, 'total_minor' => $q->total_minor,
            ]);
            foreach ($q->lines as $l) {
                InvoiceLine::create(['invoice_id' => $invoice->id, 'position' => $l->position, 'description' => $l->description,
                    'quantity' => $l->quantity, 'unit_price_minor' => $l->unit_price_minor, 'net_minor' => $l->net_minor]);
            }
            foreach ($q->taxes as $t) {
                InvoiceTax::create(['invoice_id' => $invoice->id, 'position' => $t->position, 'name' => $t->name, 'rate' => $t->rate,
                    'is_compound' => $t->is_compound, 'base_minor' => $t->base_minor, 'amount_minor' => $t->amount_minor]);
            }
            $q->update(['converted_invoice_id' => $invoice->id]);

            return $invoice;
        });

        event(new InvoiceCreated(new InvoiceEventDTO(
            $this->context->requireId(), $invoice->id, $invoice->reference, $invoice->customer_id, $invoice->currency, $invoice->total_minor, null, auth('workspace')->id(),
        )));
        event(new QuotationConverted(new QuotationConvertedDTO(
            $this->context->requireId(), $invoice->quotation_id, $invoice->id, $invoice->customer_id, $invoice->currency, $invoice->total_minor,
        )));

        return $invoice;
    }

    private function transition(int $id, QuotationStatus $to): Quotation
    {
        return DB::transaction(function () use ($id, $to) {
            $q = Quotation::query()->whereKey($id)->lockForUpdate()->firstOrFail();

            if (! $q->state()->canMoveTo($to)) {
                throw new QuotationRuleViolation("A {$q->status} quotation cannot be marked {$to->value}");
            }
            if ($to === QuotationStatus::Accepted && $q->isExpired()) {
                throw new QuotationRuleViolation('This quotation has expired and can no longer be accepted');
            }

            $stamp = ['status' => $to->value];
            $stamp[match ($to) { QuotationStatus::Sent => 'sent_at', QuotationStatus::Accepted => 'accepted_at', default => 'declined_at' }] = now();
            $q->update($stamp);

            return $q->load(['lines', 'taxes']);
        });
    }

    /** @return list<array{name:string,rate:string,is_compound:bool}> in application order */
    private function resolveTaxes(?array $taxIds): array
    {
        $query = TaxRate::query()->orderBy('sort_order')->orderBy('created_at');
        $query = $taxIds === null ? $query->where('is_default', true) : $query->whereIn('id', $taxIds);

        return $query->get()->map(fn (TaxRate $t) => ['name' => $t->name, 'rate' => (string) $t->rate, 'is_compound' => $t->is_compound])->all();
    }
}
