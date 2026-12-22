<?php

declare(strict_types=1);

namespace Modules\Financial\Http;

use App\Kernel\Contracts\PartyDirectory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Financial\Calc\TotalsOutOfRange;
use Modules\Financial\Permissions\FinancialPermissionSync;
use Modules\Financial\Permissions\FinancialPermissions;
use Modules\Financial\Quotations\Quotation;
use Modules\Financial\Quotations\QuotationRuleViolation;
use Modules\Financial\Quotations\QuotationService;
use Modules\Financial\Tax\TaxRate;
use Modules\Financial\Tax\TaxRateService;

final class QuotationController
{
    public function __construct(
        private readonly QuotationService $quotations,
        private readonly PartyDirectory $parties,
        private readonly FinancialPermissionSync $permissions,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->permissions->ensure();
        abort_unless($this->canView($request), 403);

        $rows = Quotation::query()->orderByDesc('id')->limit(200)->get();
        $names = $this->parties->findMany($rows->pluck('customer_id')->unique()->values()->all());

        return Inertia::render('Financial/Quotations/Index', [
            'quotations' => $rows->map(fn (Quotation $q) => self::summary($q, $names[$q->customer_id]->name ?? null))->values(),
            'can' => $this->can($request),
        ]);
    }

    public function create(Request $request, TaxRateService $taxes): Response
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::QUOTATIONS_CREATE), 403);

        return Inertia::render('Financial/Quotations/Create', [
            'taxes' => $taxes->all()->map(fn (TaxRate $t) => FinancialSettingsController::taxPayload($t))->values(),
        ]);
    }

    public function show(Request $request, int $quotationId): Response
    {
        $this->permissions->ensure();
        abort_unless($this->canView($request), 403);
        $q = Quotation::query()->with(['lines', 'taxes'])->findOrFail($quotationId);
        $customer = $this->parties->find($q->customer_id);

        return Inertia::render('Financial/Quotations/Show', [
            'quotation' => self::detail($q, $customer?->name),
            'can' => $this->can($request),
        ]);
    }

    /** StoreQuotation: 201 QuotationCreatedPayload | 403 | 422. */
    public function store(Request $request): JsonResponse
    {
        $this->permissions->ensure();
        if (! $request->user('workspace')->can(FinancialPermissions::QUOTATIONS_CREATE)) {
            return response()->json(['message' => 'Missing permission to create quotations'], 403);
        }

        $input = $request->all();
        if (isset($input['currency']) && is_string($input['currency'])) {
            $input['currency'] = strtoupper(trim($input['currency']));
        }
        $v = Validator::make($input, [
            'customer_id' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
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

        // The customer must exist in Core's directory for THIS tenant (other tenants' ids are simply not found).
        if ($this->parties->find((int) $d['customer_id']) === null) {
            return self::invalid(['customer_id' => ['This customer does not exist.']]);
        }

        $taxIds = array_key_exists('tax_ids', $d) ? array_values($d['tax_ids']) : null;
        if ($taxIds !== null && TaxRate::query()->whereIn('id', $taxIds)->count() !== count($taxIds)) {
            return self::invalid(['tax_ids' => ['One or more tax rates do not exist.']]);
        }

        try {
            $q = $this->quotations->create((int) $d['customer_id'], $d['currency'], $d['valid_until'], $d['lines'], $taxIds);
        } catch (TotalsOutOfRange $e) {
            return self::invalid(['lines' => [$e->getMessage()]]);
        }

        return response()->json([
            'quotation_id' => $q->id, 'reference' => $q->reference, 'total' => self::major($q->total_minor),
            'total_minor' => $q->total_minor, 'status' => $q->status,
        ], 201);
    }

    public function send(Request $request, int $quotationId): JsonResponse
    {
        return $this->step($request, $quotationId, fn () => $this->quotations->markSent($quotationId));
    }

    public function accept(Request $request, int $quotationId): JsonResponse
    {
        return $this->step($request, $quotationId, fn () => $this->quotations->accept($quotationId));
    }

    public function decline(Request $request, int $quotationId): JsonResponse
    {
        return $this->step($request, $quotationId, fn () => $this->quotations->decline($quotationId));
    }

    /** ConvertQuotation: 201 InvoiceCreatedPayload | 403 | 409. */
    public function convert(Request $request, int $quotationId): JsonResponse
    {
        $this->permissions->ensure();
        if (! $request->user('workspace')->can(FinancialPermissions::QUOTATIONS_CONVERT)) {
            return response()->json(['message' => 'Missing permission to convert quotations'], 403);
        }

        try {
            $invoice = $this->quotations->convert($quotationId);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Quotation not found'], 404);   // also what another tenant's id gets
        } catch (QuotationRuleViolation $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json([
            'invoice_id' => $invoice->id, 'reference' => $invoice->reference,
            'total' => self::major($invoice->total_minor), 'total_minor' => $invoice->total_minor, 'currency' => $invoice->currency,
        ], 201);
    }

    private function step(Request $request, int $id, \Closure $do): JsonResponse
    {
        $this->permissions->ensure();
        if (! $request->user('workspace')->can(FinancialPermissions::QUOTATIONS_CREATE)) {
            return response()->json(['message' => 'Missing permission to manage quotations'], 403);
        }

        try {
            $q = $do();
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Quotation not found'], 404);
        } catch (QuotationRuleViolation $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['quotation_id' => $q->id, 'status' => $q->status]);
    }

    private function canView(Request $request): bool
    {
        $u = $request->user('workspace');

        return $u->can(FinancialPermissions::QUOTATIONS_CREATE) || $u->can(FinancialPermissions::QUOTATIONS_CONVERT);
    }

    private function can(Request $request): array
    {
        $u = $request->user('workspace');

        return ['create' => $u->can(FinancialPermissions::QUOTATIONS_CREATE), 'convert' => $u->can(FinancialPermissions::QUOTATIONS_CONVERT)];
    }

    private static function invalid($errors): JsonResponse
    {
        return response()->json(['message' => 'Validation failed', 'errors' => $errors], 422);
    }

    /** The spec's `total` is a double in major units; the exact integer is always alongside as total_minor. */
    private static function major(int $minor): float
    {
        return round($minor / 100, 2);
    }

    private static function summary(Quotation $q, ?string $customerName): array
    {
        return [
            'quotation_id' => $q->id, 'reference' => $q->reference, 'customer_id' => $q->customer_id, 'customer_name' => $customerName,
            'currency' => $q->currency, 'status' => $q->status, 'valid_until' => $q->valid_until->toDateString(),
            'total_minor' => $q->total_minor, 'expired' => $q->status !== 'accepted' && $q->status !== 'declined' && $q->isExpired(),
            'converted_invoice_id' => $q->converted_invoice_id,
        ];
    }

    private static function detail(Quotation $q, ?string $customerName): array
    {
        return self::summary($q, $customerName) + [
            'subtotal_minor' => $q->subtotal_minor, 'tax_minor' => $q->tax_minor,
            'lines' => $q->lines->map(fn ($l) => [
                'description' => $l->description, 'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'),
                'unit_price_minor' => (int) $l->unit_price_minor, 'net_minor' => (int) $l->net_minor,
            ])->values(),
            'taxes' => $q->taxes->map(fn ($t) => [
                'name' => $t->name, 'rate' => rtrim(rtrim((string) $t->rate, '0'), '.'), 'is_compound' => (bool) $t->is_compound, 'amount_minor' => (int) $t->amount_minor,
            ])->values(),
        ];
    }
}
