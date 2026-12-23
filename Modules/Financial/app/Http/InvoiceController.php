<?php

declare(strict_types=1);

namespace Modules\Financial\Http;

use App\Kernel\Contracts\PartyDirectory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Financial\Calc\TotalsOutOfRange;
use Modules\Financial\Invoices\Invoice;
use Modules\Financial\Invoices\InvoiceMailer;
use Modules\Financial\Invoices\InvoiceRuleViolation;
use Modules\Financial\Invoices\InvoiceService;
use Modules\Financial\Pdf\InvoiceDocument;
use Modules\Financial\Pdf\PdfUnavailable;
use Modules\Financial\Permissions\FinancialPermissionSync;
use Modules\Financial\Permissions\FinancialPermissions;
use Modules\Financial\Tax\TaxRate;
use Modules\Financial\Tax\TaxRateService;

final class InvoiceController
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PartyDirectory $parties,
        private readonly FinancialPermissionSync $permissions,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE), 403);

        $rows = Invoice::query()->orderByDesc('id')->limit(200)->get();
        $names = $this->parties->findMany($rows->pluck('customer_id')->unique()->values()->all());

        return Inertia::render('Financial/Invoices/Index', [
            'invoices' => $rows->map(fn (Invoice $i) => self::summary($i, $names[$i->customer_id]->name ?? null))->values(),
        ]);
    }

    public function create(Request $request, TaxRateService $taxes): Response
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE), 403);

        return Inertia::render('Financial/Invoices/Create', [
            'taxes' => $taxes->all()->map(fn (TaxRate $t) => FinancialSettingsController::taxPayload($t))->values(),
        ]);
    }

    public function show(Request $request, int $invoiceId): Response
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE), 403);
        $i = Invoice::query()->with(['lines', 'taxes'])->findOrFail($invoiceId);

        return Inertia::render('Financial/Invoices/Show', ['invoice' => self::detail($i, $this->parties->find($i->customer_id)?->name)]);
    }

    /** StoreInvoice: 201 InvoiceCreatedPayload | 403 | 422. */
    public function store(Request $request): JsonResponse
    {
        $this->permissions->ensure();
        if (! $request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE)) {
            return response()->json(['message' => 'Missing permission to create invoices'], 403);
        }

        $input = $request->all();
        if (isset($input['currency']) && is_string($input['currency'])) {
            $input['currency'] = strtoupper(trim($input['currency']));
        }
        $v = Validator::make($input, [
            'customer_id' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'tax_ids' => ['sometimes', 'array', 'max:10'],
            'tax_ids.*' => ['string', 'distinct'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'regex:/^\d{1,5}(\.\d{1,3})?$/D', 'gt:0'],
            'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ]);
        if ($v->fails()) {
            return self::invalid($v->errors());
        }
        $d = $v->validated();

        if ($this->parties->find((int) $d['customer_id']) === null) {
            return self::invalid(['customer_id' => ['This customer does not exist.']]);
        }
        $taxIds = array_key_exists('tax_ids', $d) ? array_values($d['tax_ids']) : null;
        if ($taxIds !== null && TaxRate::query()->whereIn('id', $taxIds)->count() !== count($taxIds)) {
            return self::invalid(['tax_ids' => ['One or more tax rates do not exist.']]);
        }

        try {
            $i = $this->invoices->create((int) $d['customer_id'], $d['currency'], $d['due_date'], $d['lines'], $taxIds);
        } catch (TotalsOutOfRange $e) {
            return self::invalid(['lines' => [$e->getMessage()]]);
        }

        return response()->json(self::created($i), 201);
    }

    public function approve(Request $request, int $invoiceId): JsonResponse
    {
        $due = $request->input('due_date');
        if ($due !== null) {
            $v = Validator::make(['due_date' => $due], ['due_date' => ['date_format:Y-m-d', 'after_or_equal:today']]);
            if ($v->fails()) {
                return self::invalid($v->errors());
            }
        }

        return $this->step($request, fn () => $this->invoices->approve($invoiceId, $due));
    }

    public function cancel(Request $request, int $invoiceId): JsonResponse
    {
        return $this->step($request, fn () => $this->invoices->cancel($invoiceId));
    }

    /** Emails the customer. Approved -> Sent; re-sending an already-sent invoice just emails it again. */
    public function send(Request $request, InvoiceMailer $mailer, int $invoiceId): JsonResponse
    {
        return $this->step($request, function () use ($mailer, $invoiceId, $request) {
            $inv = Invoice::query()->findOrFail($invoiceId);
            $first = $inv->status === 'approved';
            if (! $first && ! in_array($inv->status, ['sent', 'part_paid', 'overdue'], true)) {
                throw new InvoiceRuleViolation("A {$inv->status} invoice cannot be sent");
            }
            $mailer->send($inv, $request->user('workspace')->id);   // throws before any status change if it cannot be emailed

            return $first ? $this->invoices->markSent($invoiceId) : $inv;
        });
    }

    /** Signed-in staff download. */
    public function pdf(Request $request, InvoiceDocument $doc, int $invoiceId): HttpResponse|JsonResponse
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE), 403);

        return $this->pdfResponse($doc, Invoice::query()->findOrFail($invoiceId));
    }

    /** Customer download through the signed, expiring link in the email (route middleware: signed). */
    public function publicPdf(InvoiceDocument $doc, int $invoiceId): HttpResponse|JsonResponse
    {
        $inv = Invoice::query()->findOrFail($invoiceId);
        abort_if(in_array($inv->status, ['draft', 'cancelled'], true), 404);

        return $this->pdfResponse($doc, $inv);
    }

    /** Dashboard widget data (Core's `list` contract): money still owed, per currency. */
    public function widget(Request $request): JsonResponse
    {
        abort_unless($request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE), 403);

        $rows = Invoice::query()->whereIn('status', ['sent', 'part_paid', 'overdue'])
            ->select('currency', DB::raw('COUNT(*) AS n'), DB::raw("COUNT(*) FILTER (WHERE status = 'overdue') AS late"),
                DB::raw('SUM(total_minor - paid_total_minor) AS owed'))
            ->groupBy('currency')->orderBy('currency')->get();

        return response()->json([
            'type' => 'list', 'label' => 'Outstanding invoices',
            'items' => $rows->map(fn ($r) => [
                'text' => \Modules\Financial\Pdf\InvoiceHtml::money((int) $r->owed, $r->currency),
                'detail' => $r->n.' outstanding'.($r->late > 0 ? ', '.$r->late.' overdue' : ''),
            ])->values(),
        ]);
    }

    private function pdfResponse(InvoiceDocument $doc, Invoice $inv): HttpResponse|JsonResponse
    {
        try {
            $bytes = $doc->pdf($inv);
        } catch (PdfUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$inv->reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function step(Request $request, \Closure $do): JsonResponse
    {
        $this->permissions->ensure();
        if (! $request->user('workspace')->can(FinancialPermissions::INVOICES_CREATE)) {
            return response()->json(['message' => 'Missing permission to manage invoices'], 403);
        }
        try {
            $i = $do();
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Invoice not found'], 404);
        } catch (InvoiceRuleViolation $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (PdfUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['invoice_id' => $i->id, 'status' => $i->status]);
    }

    private static function invalid($errors): JsonResponse
    {
        return response()->json(['message' => 'Validation failed', 'errors' => $errors], 422);
    }

    private static function created(Invoice $i): array
    {
        return ['invoice_id' => $i->id, 'reference' => $i->reference, 'total' => round($i->total_minor / 100, 2), 'total_minor' => $i->total_minor, 'currency' => $i->currency];
    }

    private static function summary(Invoice $i, ?string $name): array
    {
        return [
            'invoice_id' => $i->id, 'reference' => $i->reference, 'customer_id' => $i->customer_id, 'customer_name' => $name,
            'currency' => $i->currency, 'status' => $i->status, 'due_date' => $i->due_date?->toDateString(),
            'total_minor' => $i->total_minor, 'paid_total_minor' => $i->paid_total_minor,
        ];
    }

    private static function detail(Invoice $i, ?string $name): array
    {
        return self::summary($i, $name) + [
            'subtotal_minor' => $i->subtotal_minor, 'tax_minor' => $i->tax_minor, 'quotation_id' => $i->quotation_id,
            'lines' => $i->lines->map(fn ($l) => ['description' => $l->description, 'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'),
                'unit_price_minor' => (int) $l->unit_price_minor, 'net_minor' => (int) $l->net_minor])->values(),
            'taxes' => $i->taxes->map(fn ($t) => ['name' => $t->name, 'rate' => rtrim(rtrim((string) $t->rate, '0'), '.'), 'amount_minor' => (int) $t->amount_minor])->values(),
        ];
    }
}
