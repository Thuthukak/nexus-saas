<?php

declare(strict_types=1);

namespace App\Platform\Subscriptions;

use App\Platform\Billing\PriceCatalogue;
use App\Platform\Billing\ProcessorRegistry;
use App\Platform\Billing\SubscriptionSyncRequest;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The tenant-initiated plan change. Validates through SubscriptionManagement (seats, plan, cycle), then either
 *   - applies it immediately (manual billing: no processor for this tenant), or
 *   - asks the processor to change the subscription and records it as PENDING; the processor's webhook (overlay 13) confirms and applies it.
 * Nothing about the tenant's plan changes until one of those two things happens.
 */
final class PlanChangeRequester
{
    public function __construct(
        private readonly SubscriptionManagement $management,
        private readonly ProcessorRegistry $processors,
        private readonly PriceCatalogue $prices,
    ) {
    }

    /** @return array{status:'applied'|'pending_confirmation', plan:string, billing_cycle:string, modules_to_disable:list<string>} */
    public function request(string $tenantId, string $planKey, string $cycle, string $adminEmail, string $adminName): array
    {
        $tenant = DB::table('tenants')->where('id', $tenantId)->first(['status', 'name', 'billing_currency']) ?? throw PlanChangeException::unknown();
        if ($tenant->status !== 'active') {
            throw PlanChangeException::inactive();
        }
        $sub = DB::table('tenant_subscriptions')->where('tenant_id', $tenantId)->orderByDesc('created_at')->first() ?? throw PlanChangeException::unknown();
        if ($sub->status === 'cancelled') {
            throw PlanChangeException::ended();
        }
        if ($sub->status === 'past_due') {
            throw PlanChangeException::overdue();
        }
        $plan = DB::table('plans')->where('key', $planKey)->where('is_active', true)->first(['id', 'key', 'name']) ?? throw PlanChangeException::unknown();
        if ((int) $sub->plan_id === (int) $plan->id && $sub->billing_cycle === $cycle) {
            throw PlanChangeException::same();
        }
        if ($sub->pending_plan_id !== null && PlanDirection::pendingStillValid($sub->pending_requested_at ? new \DateTimeImmutable($sub->pending_requested_at) : null, new \DateTimeImmutable(), (int) config('subscription.pending_ttl_hours', 72))) {
            throw PlanChangeException::pending();
        }

        $check = $this->management->check($tenantId, $planKey, $cycle);
        if (! $check->ok) {
            throw PlanChangeException::blocked((string) $check->reason, ['users_to_deactivate' => $check->usersToDeactivate]);
        }

        $key = $sub->processor ?? $this->processors->keyForCurrency($tenant->billing_currency);
        if ($key === null) {
            $this->management->apply($tenantId, $planKey, $cycle);   // manual billing: change now

            return ['status' => 'applied', 'plan' => $planKey, 'billing_cycle' => $cycle, 'modules_to_disable' => $check->modulesToDisable];
        }

        $processor = $this->processors->get($key) ?? throw PlanChangeException::provider();
        $quote = $this->prices->quote($planKey, $sub->currency, $cycle, $sub->custom_price_minor) ?? throw PlanChangeException::unknown();

        try {
            $reference = $processor->syncSubscription(new SubscriptionSyncRequest($tenantId, $planKey, $plan->name, $cycle, $sub->currency, $quote['charge_minor'], $adminEmail, $adminName, $sub->processor_reference));
        } catch (Throwable $e) {
            report($e);

            throw PlanChangeException::provider();   // nothing was recorded, the plan is untouched
        }

        DB::table('tenant_subscriptions')->where('id', $sub->id)->update([
            'processor' => $key, 'processor_reference' => $reference,
            'pending_plan_id' => $plan->id, 'pending_cycle' => $cycle, 'pending_requested_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => 'pending_confirmation', 'plan' => $planKey, 'billing_cycle' => $cycle, 'modules_to_disable' => $check->modulesToDisable];
    }
}
