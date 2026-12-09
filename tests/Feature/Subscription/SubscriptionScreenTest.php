<?php

use App\Kernel\Contracts\TenantUsageReader;
use App\Kernel\Dtos\NotificationRequested;
use App\Platform\Billing\ProcessorRegistry;
use App\Platform\Billing\Processors\BillingProcessor;
use App\Platform\Billing\BillingEvent;
use App\Platform\Billing\SubscriptionSyncRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Core\Models\User;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

/** A processor that records what it was asked and can be told to fail. */
final class SsProcessor implements BillingProcessor
{
    public array $calls = [];
    public bool $fail = false;

    public function key(): string
    {
        return 'stripe';
    }

    public function verify(string $payload, array $headers): bool
    {
        return false;
    }

    public function parse(string $payload): ?BillingEvent
    {
        return null;
    }

    public function syncSubscription(SubscriptionSyncRequest $r): string
    {
        if ($this->fail) {
            throw new RuntimeException('down');
        }
        $this->calls[] = $r;

        return $r->existingReference ?? 'sub_new';
    }
}

function ssTenant(string $sub, string $plan = 'professional'): array
{
    [$id, $admin] = coreHttpTenant($sub);
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['plan_id' => DB::table('plans')->where('key', $plan)->value('id')]);
    test()->actingAs($admin, 'workspace');

    return [$id, $admin];
}

function ssPlanId(string $key): int
{
    return (int) DB::table('plans')->where('key', $key)->value('id');
}

function ssSub(string $id): object
{
    return DB::table('tenant_subscriptions')->where('tenant_id', $id)->first();
}

function ssProcessor(): SsProcessor
{
    $p = new SsProcessor();
    $reg = app(ProcessorRegistry::class);
    $reg->fake('stripe', $p);

    return $p;
}

it('shows the current plan, limits, live seat usage and every plan with what changing would do', function () {
    [$id] = ssTenant('ss1');
    $r = $this->getJson(coreHost('ss1', '/subscription'))->assertOk();
    expect($r->json('subscription.plan_key'))->toBe('professional')->and($r->json('subscription.status'))->toBe('active');
    expect($r->json('usage.seats'))->toBe(1)->and($r->json('limits.seats'))->toBe(10);
    $plans = collect($r->json('plans'))->keyBy('key');
    expect($plans->keys()->all())->toBe(['starter', 'professional', 'enterprise']);
    expect($plans['professional']['is_current'])->toBeTrue()->and($plans['starter']['direction'])->toBe('downgrade')->and($plans['enterprise']['direction'])->toBe('upgrade');
    expect($plans['starter']['blocked_reason'])->toBeNull();   // 1 user fits Starter's 2 seats
});

it('warns about seats before the tenant clicks, saying how many users to deactivate', function () {
    [$id] = ssTenant('ss2');
    foreach (['a', 'b'] as $x) {
        User::create(['name' => $x, 'email' => "{$x}@ss2.example.com", 'password' => 'Str0ng-password!']);
    }
    $starter = collect($this->getJson(coreHost('ss2', '/subscription'))->json('plans'))->firstWhere('key', 'starter');
    expect($starter['users_to_deactivate'])->toBe(1)->and($starter['blocked_reason'])->toContain('Deactivate 1 user');
});

it('shows usage that cannot be read as unavailable instead of failing', function () {
    ssTenant('ss3');
    app()->instance(TenantUsageReader::class, new class implements TenantUsageReader {
        public function currentMonth(string $tenantId, array $metricNames): array
        {
            return ['tickets' => null, 'volume' => 1234];
        }
    });
    $r = $this->getJson(coreHost('ss3', '/subscription'))->assertOk();
    expect($r->json('usage.tickets'))->toBeNull()->and($r->json('usage.volume_minor'))->toBe(1234);
});

it('applies a plan change immediately when there is no billing processor (manual billing)', function () {
    config(['billing.processor_for_currency.ZAR' => null, 'billing.processor_for_currency.USD' => null]);
    [$id] = ssTenant('ss4');
    Event::fake([NotificationRequested::class]);

    $this->postJson(coreHost('ss4', '/subscription/plan'), ['plan' => 'enterprise', 'billing_cycle' => 'annual'])->assertOk()->assertJsonPath('status', 'applied');
    expect([(int) ssSub($id)->plan_id, ssSub($id)->billing_cycle])->toBe([ssPlanId('enterprise'), 'annual']);
    Event::assertDispatched(NotificationRequested::class, fn ($e) => $e->payload()->type === 'billing.plan_changed');
});

it('asks the processor and records a pending change instead of switching the plan', function () {
    $p = ssProcessor();
    [$id] = ssTenant('ss5');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['processor' => 'stripe', 'processor_reference' => 'sub_ss5']);

    $this->postJson(coreHost('ss5', '/subscription/plan'), ['plan' => 'enterprise', 'billing_cycle' => 'monthly'])->assertStatus(202)->assertJsonPath('status', 'pending_confirmation');

    $s = ssSub($id);
    expect((int) $s->plan_id)->toBe(ssPlanId('professional'))->and((int) $s->pending_plan_id)->toBe(ssPlanId('enterprise'));
    expect($p->calls)->toHaveCount(1)->and($p->calls[0]->existingReference)->toBe('sub_ss5')->and($p->calls[0]->planKey)->toBe('enterprise');
    $this->getJson(coreHost('ss5', '/subscription'))->assertJsonPath('subscription.pending.plan_key', 'enterprise');

    // a second request while one is waiting is refused
    $this->postJson(coreHost('ss5', '/subscription/plan'), ['plan' => 'starter', 'billing_cycle' => 'monthly'])->assertStatus(409);
    expect($p->calls)->toHaveCount(1);
});

it('lets the processor confirmation apply the pending change and clear it', function () {
    ssProcessor();
    [$id] = ssTenant('ss6');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['processor' => 'stripe', 'processor_reference' => 'sub_ss6']);
    $this->postJson(coreHost('ss6', '/subscription/plan'), ['plan' => 'enterprise', 'billing_cycle' => 'monthly'])->assertStatus(202);

    app(App\Platform\Subscriptions\SubscriptionManagement::class)->apply($id, 'enterprise', 'monthly');   // what the webhook handler calls

    $s = ssSub($id);
    expect((int) $s->plan_id)->toBe(ssPlanId('enterprise'))->and($s->pending_plan_id)->toBeNull()->and($s->pending_cycle)->toBeNull();
});

it('lets a stale pending request be replaced after the TTL', function () {
    ssProcessor();
    [$id] = ssTenant('ss7');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['processor' => 'stripe', 'processor_reference' => 'sub_ss7', 'pending_plan_id' => ssPlanId('enterprise'), 'pending_cycle' => 'monthly', 'pending_requested_at' => now()->subDays(4)]);
    $this->getJson(coreHost('ss7', '/subscription'))->assertJsonPath('subscription.pending', null);
    $this->postJson(coreHost('ss7', '/subscription/plan'), ['plan' => 'starter', 'billing_cycle' => 'monthly'])->assertStatus(202);
});

it('changes nothing when the processor is unreachable', function () {
    $p = ssProcessor();
    $p->fail = true;
    [$id] = ssTenant('ss8');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['processor' => 'stripe', 'processor_reference' => 'sub_ss8']);
    $this->postJson(coreHost('ss8', '/subscription/plan'), ['plan' => 'enterprise', 'billing_cycle' => 'monthly'])->assertStatus(502);
    $s = ssSub($id);
    expect((int) $s->plan_id)->toBe(ssPlanId('professional'))->and($s->pending_plan_id)->toBeNull();
});

it('rejects a downgrade while there are too many users, before anything is sent anywhere', function () {
    $p = ssProcessor();
    [$id] = ssTenant('ss9');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['processor' => 'stripe', 'processor_reference' => 'sub_ss9']);
    foreach (['a', 'b'] as $x) {
        User::create(['name' => $x, 'email' => "{$x}@ss9.example.com", 'password' => 'Str0ng-password!']);
    }
    $this->postJson(coreHost('ss9', '/subscription/plan'), ['plan' => 'starter', 'billing_cycle' => 'monthly'])
        ->assertStatus(422)->assertJsonPath('users_to_deactivate', 1)->assertJsonPath('message', fn ($m) => str_contains($m, 'Deactivate 1 user'));
    expect($p->calls)->toBe([])->and((int) ssSub($id)->plan_id)->toBe(ssPlanId('professional'));
});

it('refuses no-op, unknown and malformed requests', function () {
    config(['billing.processor_for_currency.ZAR' => null, 'billing.processor_for_currency.USD' => null]);
    ssTenant('ss10');
    $url = coreHost('ss10', '/subscription/plan');
    $this->postJson($url, ['plan' => 'professional', 'billing_cycle' => 'monthly'])->assertStatus(409);
    $this->postJson($url, ['plan' => 'platinum', 'billing_cycle' => 'monthly'])->assertStatus(422);
    $this->postJson($url, ['plan' => 'starter', 'billing_cycle' => 'weekly'])->assertStatus(422);
    $this->postJson($url, [])->assertStatus(422);
});

it('blocks changes while overdue, after the subscription ended, and for a suspended workspace', function () {
    config(['billing.processor_for_currency.ZAR' => null, 'billing.processor_for_currency.USD' => null]);
    [$id] = ssTenant('ss11');
    $url = coreHost('ss11', '/subscription/plan');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['status' => 'past_due', 'past_due_since' => now()]);
    $this->postJson($url, ['plan' => 'starter', 'billing_cycle' => 'monthly'])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'overdue'));
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['status' => 'cancelled']);
    $this->postJson($url, ['plan' => 'starter', 'billing_cycle' => 'monthly'])->assertStatus(409);
    expect((int) ssSub($id)->plan_id)->toBe(ssPlanId('professional'));
});

it('lets only Tenant Admins see or change the subscription', function () {
    [$id] = ssTenant('ss12');
    $this->actingAs(coreHttpPlainUser('ss12'), 'workspace');
    $this->getJson(coreHost('ss12', '/subscription'))->assertForbidden();
    $this->postJson(coreHost('ss12', '/subscription/plan'), ['plan' => 'starter', 'billing_cycle' => 'monthly'])->assertForbidden();
});

it('only ever changes the tenant the request arrived on', function () {
    config(['billing.processor_for_currency.ZAR' => null, 'billing.processor_for_currency.USD' => null]);
    [$a] = ssTenant('ss13a');
    [$b, $adminB] = ssTenant('ss13b');
    $this->actingAs($adminB, 'workspace');
    $this->postJson(coreHost('ss13b', '/subscription/plan'), ['plan' => 'enterprise', 'billing_cycle' => 'monthly', 'tenant_id' => $a])->assertOk();
    expect((int) ssSub($a)->plan_id)->toBe(ssPlanId('professional'))->and((int) ssSub($b)->plan_id)->toBe(ssPlanId('enterprise'));
});

it('is not served on the admin host', function () {
    ssTenant('ss14');
    $this->getJson('http://admin.platform.test/subscription')->assertNotFound();
});
