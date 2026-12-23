<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

use App\Kernel\Dtos\InvoiceApproved;
use App\Kernel\Dtos\InvoiceCreated;
use App\Kernel\Dtos\InvoiceEventDTO;
use App\Kernel\Dtos\InvoiceSent;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Financial\Calc\TotalsCalculator;
use Modules\Financial\Support\ReferenceGenerator;
use Modules\Financial\Tax\TaxRate;

final class InvoiceService
{
    public function __construct(private readonly ReferenceGenerator $references, private readonly TenantContext $context)
    {
    }

    /**
     * @param  list<array{description:string,quantity:string|int,unit_price_minor:int}>  $lines
     * @param  list<string>|null  $taxIds  null = the tenant's default rate (if any); [] = no tax
     */
    public function create(int $customerId, string $currency, string $dueDate, array $lines, ?array $taxIds): Invoice
    {
        $query = TaxRate::query()->orderBy('sort_order')->orderBy('created_at');
        $query = $taxIds === null ? $query->where('is_default', true) : $query->whereIn('id', $taxIds);
        $taxes = $query->get()->map(fn (TaxRate $t) => ['name' => $t->name, 'rate' => (string) $t->rate, 'is_compound' => $t->is_compound])->all();
        $calc = TotalsCalculator::calculate($lines, $taxes);

        $invoice = DB::transaction(function () use ($customerId, $currency, $dueDate, $calc) {
            $inv = Invoice::create([
                'reference' => $this->references->next('invoice', 'INV'), 'customer_id' => $customerId, 'currency' => $currency,
                'status' => InvoiceStatus::Draft->value, 'due_date' => $dueDate, 'subtotal_minor' => $calc['subtotal_minor'],
                'tax_minor' => $calc['tax_minor'], 'total_minor' => $calc['total_minor'],
            ]);
            foreach ($calc['lines'] as $l) {
                InvoiceLine::create($l + ['invoice_id' => $inv->id]);
            }
            foreach ($calc['taxes'] as $t) {
                InvoiceTax::create($t + ['invoice_id' => $inv->id]);
            }

            return $inv->load(['lines', 'taxes']);
        });

        $this->dispatch(InvoiceCreated::class, $invoice);

        return $invoice;
    }

    /** Draft -> Approved. A due date must exist (converted invoices arrive without one). */
    public function approve(int $id, ?string $dueDate = null): Invoice
    {
        $invoice = DB::transaction(function () use ($id, $dueDate) {
            $inv = Invoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->guard($inv, InvoiceStatus::Approved);
            $due = $dueDate ?? $inv->due_date?->toDateString();
            if ($due === null) {
                throw new InvoiceRuleViolation('Set a due date before approving this invoice');
            }
            $inv->update(['status' => InvoiceStatus::Approved->value, 'due_date' => $due, 'approved_at' => now()]);

            return $inv;
        });
        $this->dispatch(InvoiceApproved::class, $invoice);

        return $invoice;
    }

    /** Approved -> Sent (called once the email has been handed to the sender). */
    public function markSent(int $id): Invoice
    {
        $invoice = DB::transaction(function () use ($id) {
            $inv = Invoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->guard($inv, InvoiceStatus::Sent);
            $inv->update(['status' => InvoiceStatus::Sent->value, 'sent_at' => now()]);

            return $inv;
        });
        $this->dispatch(InvoiceSent::class, $invoice);

        return $invoice;
    }

    public function cancel(int $id): Invoice
    {
        return $this->moveTo($id, InvoiceStatus::Cancelled);
    }

    /** The single door for status changes (the payments overlay uses it too): order and payment rules enforced. */
    public function moveTo(int $id, InvoiceStatus $to): Invoice
    {
        return DB::transaction(function () use ($id, $to) {
            $inv = Invoice::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->guard($inv, $to);
            $inv->update(['status' => $to->value]);

            return $inv;
        });
    }

    /** Sent / Part-Paid invoices past their due date become Overdue. Returns how many changed (current tenant). */
    public function markOverdue(): int
    {
        return Invoice::query()->whereIn('status', ['sent', 'part_paid'])->whereDate('due_date', '<', today())
            ->update(['status' => InvoiceStatus::Overdue->value]);
    }

    private function guard(Invoice $inv, InvoiceStatus $to): void
    {
        $from = InvoiceStatus::from($inv->status);
        if (! $from->canMoveTo($to)) {
            throw new InvoiceRuleViolation("A {$inv->status} invoice cannot be marked {$to->value}");
        }
        if (($msg = InvoiceStatus::violatesPaymentRule($to, $inv->paid_total_minor, $inv->total_minor)) !== null) {
            throw new InvoiceRuleViolation($msg);
        }
    }

    /** @param class-string $event */
    public function dispatch(string $event, Invoice $inv): void
    {
        event(new $event(new InvoiceEventDTO(
            $this->context->requireId(), $inv->id, $inv->reference, $inv->customer_id, $inv->currency, $inv->total_minor, $inv->due_date?->toDateString(), auth('workspace')->id(),
        )));
    }
}
