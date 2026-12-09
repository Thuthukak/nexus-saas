<?php

declare(strict_types=1);

namespace App\Platform\Subscriptions;

use App\Kernel\Contracts\TenantUsageReader;
use App\Kernel\Contracts\WorkspaceUserCounter;
use App\Platform\Billing\PriceCatalogue;
use Illuminate\Support\Facades\DB;

/** Everything the tenant admin's subscription screen shows: current plan, usage against limits, and every plan with what changing to it would do. */
final class SubscriptionOverview
{
    public function __construct(
        private readonly WorkspaceUserCounter $users,
        private readonly TenantUsageReader $usage,
        private readonly SubscriptionManagement $management,
        private readonly PriceCatalogue $prices,
    ) {
    }

    /** @return array<string,mixed>|null */
    public function for(string $tenantId): ?array
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->first(['billing_currency', 'status']);
        $sub = DB::table('tenant_subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.tenant_id', $tenantId)->orderByDesc('s.created_at')
            ->first(['s.id', 's.plan_id', 's.billing_cycle', 's.currency', 's.status', 's.current_period_end', 's.past_due_since', 's.processor', 's.custom_price_minor',
                's.pending_plan_id', 's.pending_cycle', 's.pending_requested_at', 'p.key as plan_key', 'p.name as plan_name', 'p.sort_order']);
        if ($tenant === null || $sub === null) {
            return null;
        }
        $currency = $tenant->billing_currency;

        $plans = DB::table('plans')->where('is_active', true)->orderBy('sort_order')->get();
        $limits = DB::table('plan_limits')->where('currency', $currency)->get()->keyBy('plan_id');
        $modules = DB::table('plan_modules')->get()->groupBy('plan_id');
        $priceRows = DB::table('plan_prices')->where('currency', $currency)->get()->groupBy('plan_id');
        $names = (array) config('subscription.usage_metrics', []);
        $used = $this->usage->currentMonth($tenantId, $names);
        $enabled = DB::table('tenant_modules')->where('tenant_id', $tenantId)->where('is_enabled', true)->pluck('module_key')->all();

        $current = $limits[$sub->plan_id] ?? null;
        $pendingValid = $sub->pending_plan_id !== null
            && PlanDirection::pendingStillValid($sub->pending_requested_at ? new \DateTimeImmutable($sub->pending_requested_at) : null, new \DateTimeImmutable(), (int) config('subscription.pending_ttl_hours', 72));
        $pendingPlan = $pendingValid ? $plans->firstWhere('id', $sub->pending_plan_id) : null;

        $charge = $this->prices->quote($sub->plan_key, $currency, $sub->billing_cycle, $sub->custom_price_minor);

        return [
            'subscription' => [
                'plan_key' => $sub->plan_key, 'plan_name' => $sub->plan_name, 'billing_cycle' => $sub->billing_cycle, 'currency' => $currency,
                'status' => $sub->status, 'tenant_status' => $tenant->status,
                'current_period_end' => $sub->current_period_end, 'past_due_since' => $sub->past_due_since,
                'charge_minor' => $charge['charge_minor'] ?? null, 'is_starting_from' => $charge['is_starting_from'] ?? false,
                'pending' => $pendingPlan ? ['plan_key' => $pendingPlan->key, 'plan_name' => $pendingPlan->name, 'billing_cycle' => $sub->pending_cycle, 'requested_at' => $sub->pending_requested_at] : null,
            ],
            'limits' => $current ? $this->limitsOf($current) : null,
            'usage' => [
                'seats' => $this->users->activeUsers($tenantId),
                'tickets' => $used['tickets'] ?? null,
                'volume_minor' => $used['volume'] ?? null,
            ],
            'modules' => $enabled,
            'plans' => $plans->map(function ($p) use ($sub, $limits, $modules, $priceRows, $tenantId, $current) {
                $same = (int) $p->id === (int) $sub->plan_id;
                $lim = $limits[$p->id] ?? null;
                $cycles = ($priceRows[$p->id] ?? collect())->keyBy('cycle');
                $firstCycle = $cycles->has($sub->billing_cycle) ? $sub->billing_cycle : ($cycles->keys()->first());
                $check = $same || $firstCycle === null ? null : $this->management->check($tenantId, $p->key, $firstCycle);

                return [
                    'key' => $p->key, 'name' => $p->name, 'is_current' => $same,
                    'direction' => PlanDirection::between((int) $sub->sort_order, (int) $p->sort_order, $same),
                    'modules' => ($modules[$p->id] ?? collect())->pluck('module_key')->values(),
                    'limits' => $lim ? $this->limitsOf($lim) : null,
                    'prices' => $cycles->map(fn ($r) => ['charge' => (int) $r->charge_minor, 'monthly_equivalent' => (int) $r->monthly_equivalent_minor, 'starting_from' => (bool) $r->is_starting_from])->all(),
                    // What changing to this plan would run into, so the screen can warn before the tenant clicks.
                    'blocked_reason' => $check && ! $check->ok ? $check->reason : null,
                    'users_to_deactivate' => $check?->usersToDeactivate ?? 0,
                    'modules_lost' => $check?->modulesToDisable ?? [],
                    'loses_custom_domain' => $current && $lim && (bool) $current->custom_domain_allowed && ! (bool) $lim->custom_domain_allowed,
                ];
            })->values()->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function limitsOf(object $l): array
    {
        return ['seats' => $l->seats, 'tickets_per_month' => $l->tickets_per_month, 'volume_per_month_minor' => $l->volume_per_month_minor, 'custom_domain' => (bool) $l->custom_domain_allowed];
    }
}
