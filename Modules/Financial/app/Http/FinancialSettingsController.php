<?php

declare(strict_types=1);

namespace Modules\Financial\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Financial\Gateways\Gateway;
use Modules\Financial\Gateways\GatewayConfig;
use Modules\Financial\Gateways\GatewayConfigService;
use Modules\Financial\Gateways\GatewayValidationFailed;
use Modules\Financial\Permissions\FinancialPermissionSync;
use Modules\Financial\Permissions\FinancialPermissions;
use Modules\Financial\Tax\TaxRate;
use Modules\Financial\Tax\TaxRateService;

final class FinancialSettingsController
{
    public function __construct(
        private readonly TaxRateService $taxes,
        private readonly GatewayConfigService $gateways,
        private readonly FinancialPermissionSync $permissions,
    ) {
    }

    public function show(Request $request): Response
    {
        $this->permissions->ensure();
        abort_unless($request->user('workspace')->can(FinancialPermissions::SETTINGS_MANAGE), 403);

        return Inertia::render('Financial/Settings', [
            'taxes' => $this->taxes->all()->map(fn (TaxRate $t) => self::taxPayload($t))->values(),
            'gateways' => $this->gateways->all()->map(fn (GatewayConfig $g) => self::gatewayPayload($g))->values(),
        ]);
    }

    /** ConfigurePaymentGateway: 200 GatewayConfiguredPayload | 403 | 422. */
    public function configureGateway(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        $v = Validator::make($request->all(), [
            'gateway' => ['required', Rule::enum(Gateway::class)],
            'api_key' => ['required', 'string', 'max:255'],
            'api_secret' => ['required', 'string', 'max:255'],
            'is_enabled' => ['required', 'boolean'],
        ]);
        if ($v->fails()) {
            return self::invalid($v);
        }

        $d = $v->validated();
        try {
            $config = $this->gateways->configure(Gateway::from($d['gateway']), $d['api_key'], $d['api_secret'], (bool) $d['is_enabled']);
        } catch (GatewayValidationFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['gateway' => $config->gateway, 'is_enabled' => $config->is_enabled]);
    }

    public function listGateways(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        return response()->json(['gateways' => $this->gateways->all()->map(fn (GatewayConfig $g) => self::gatewayPayload($g))->values()]);
    }

    public function listTaxes(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        return response()->json(['taxes' => $this->taxes->all()->map(fn (TaxRate $t) => self::taxPayload($t))->values()]);
    }

    public function createTax(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $v = $this->taxValidator($request);
        if ($v->fails()) {
            return self::invalid($v);
        }

        return response()->json(self::taxPayload($this->taxes->create(self::taxData($v->validated()))), 201);
    }

    public function updateTax(Request $request, string $taxId): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $tax = TaxRate::query()->find($taxId);
        if (! $tax) {
            return response()->json(['message' => 'Tax rate not found'], 404);
        }
        $v = $this->taxValidator($request, $tax->id);
        if ($v->fails()) {
            return self::invalid($v);
        }

        return response()->json(self::taxPayload($this->taxes->update($tax, self::taxData($v->validated()))));
    }

    public function deleteTax(Request $request, string $taxId): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }
        $tax = TaxRate::query()->find($taxId);
        if (! $tax) {
            return response()->json(['message' => 'Tax rate not found'], 404);
        }
        $this->taxes->delete($tax);

        return response()->json(['deleted' => true]);
    }

    private function deny(Request $request): ?JsonResponse
    {
        $this->permissions->ensure();

        return $request->user('workspace')->can(FinancialPermissions::SETTINGS_MANAGE)
            ? null
            : response()->json(['message' => 'Missing permission to manage financial settings'], 403);
    }

    private function taxValidator(Request $request, ?string $ignoreId = null)
    {
        return Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:100', function ($attr, $value, $fail) use ($ignoreId) {
                $exists = TaxRate::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $value))])
                    ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
                if ($exists) {
                    $fail('A tax rate with this name already exists.');
                }
            }],
            'rate' => ['required', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
            'is_compound' => ['required', 'boolean'],
            'is_default' => ['required', 'boolean'],
        ]);
    }

    private static function taxData(array $v): array
    {
        return [
            'name' => trim($v['name']),
            'rate' => (string) $v['rate'],
            'is_compound' => (bool) $v['is_compound'],
            'is_default' => (bool) $v['is_default'],
        ];
    }

    private static function invalid($validator): JsonResponse
    {
        return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
    }

    /** @return array<string, mixed> */
    public static function taxPayload(TaxRate $t): array
    {
        return [
            'tax_id' => $t->id, 'name' => $t->name, 'rate' => rtrim(rtrim(number_format((float) $t->rate, 4, '.', ''), '0'), '.'),
            'is_compound' => $t->is_compound, 'is_default' => $t->is_default, 'sort_order' => $t->sort_order,
        ];
    }

    /** Never includes the key or secret: only the masked reference. */
    public static function gatewayPayload(GatewayConfig $g): array
    {
        return ['gateway' => $g->gateway, 'is_enabled' => $g->is_enabled, 'key_hint' => $g->key_hint, 'validated_at' => $g->validated_at?->toIso8601String()];
    }
}
