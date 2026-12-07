<?php

use App\Kernel\Contracts\EmailSender;
use App\Kernel\Dtos\OutboundEmailDTO;
use App\Platform\ControlPlane\Operator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

const SD_ADMIN = 'http://admin.platform.test';

function sdMail(): object
{
    $spy = new class implements EmailSender {
        public array $sent = [];

        public function send(OutboundEmailDTO $e): void
        {
            $this->sent[] = $e;
        }
    };
    app()->instance(EmailSender::class, $spy);

    return $spy;
}

function sdOperator(array $perms = ['control_plane.support.*'], string $email = 'agent@platform.test'): Operator
{
    $op = Operator::create(['name' => 'Agent', 'email' => $email, 'password' => 'Operator-pass-123', 'is_active' => true]);
    foreach ($perms as $p) {
        DB::table('operator_permissions')->insert(['operator_id' => $op->id, 'permission' => $p]);
    }

    return $op;
}

function sdTicket(string $tenantId, array $o = []): string
{
    $r = test()->postJson(SD_ADMIN.'/tickets', array_merge(['tenant_id' => $tenantId, 'subject' => 'Cannot export', 'description' => 'Export hangs', 'priority' => 'high'], $o));
    $r->assertCreated();

    return $r->json('ticket_id');
}

it('lets an operator create a ticket linked to a tenant with a sequential number', function () {
    [$id] = coreHttpTenant('sda');
    $this->actingAs(sdOperator(), 'operator');
    $t1 = sdTicket($id);
    $t2 = sdTicket($id);
    $rows = DB::table('platform_tickets')->whereIn('id', [$t1, $t2])->orderBy('number')->get();
    expect($rows[0]->number)->toMatch('/^TKT-\d{6}$/')->and($rows[0]->status)->toBe('new')->and($rows[0]->source)->toBe('operator')->and($rows[1]->number)->not->toBe($rows[0]->number);
});

it('validates ticket input and unknown tenants', function () {
    [$id] = coreHttpTenant('sdb');
    $this->actingAs(sdOperator(), 'operator');
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => $id, 'subject' => '  ', 'description' => 'x', 'priority' => 'high'])->assertStatus(422);
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => $id, 'subject' => 's', 'description' => 'x', 'priority' => 'urgent'])->assertStatus(422);
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => 'nope', 'subject' => 's', 'description' => 'x', 'priority' => 'low'])->assertStatus(422);
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => (string) fake()->uuid(), 'subject' => 's', 'description' => 'x', 'priority' => 'low'])->assertStatus(422);
});

it('enforces view and manage permissions and sign-in', function () {
    [$id] = coreHttpTenant('sdc');
    $this->getJson(SD_ADMIN.'/tickets')->assertStatus(401);
    $this->actingAs(sdOperator(['control_plane.tenants.view']), 'operator');
    $this->getJson(SD_ADMIN.'/tickets')->assertForbidden();
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => $id, 'subject' => 's', 'description' => 'd', 'priority' => 'low'])->assertForbidden();

    $this->actingAs(sdOperator(['control_plane.support.view'], 'viewer@platform.test'), 'operator');
    $this->getJson(SD_ADMIN.'/tickets')->assertOk();
    $this->postJson(SD_ADMIN.'/tickets', ['tenant_id' => $id, 'subject' => 's', 'description' => 'd', 'priority' => 'low'])->assertForbidden();
});

it('does not serve operator ticket routes on a tenant host', function () {
    coreHttpTenant('sdd');
    $this->actingAs(sdOperator(), 'operator');
    $this->getJson(coreHost('sdd', '/tickets'))->assertNotFound();
});

it('moves a ticket through the statuses, records each move and emails the tenant admins once per change', function () {
    [$id] = coreHttpTenant('sde');
    $mail = sdMail();
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($id);

    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'in_progress', 'note' => 'Looking now'])->assertOk()->assertJson(['changed' => true]);
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'in_progress'])->assertOk()->assertJson(['changed' => false]);   // no repeat email
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'pending'])->assertOk();
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'resolved'])->assertOk();

    expect($mail->sent)->toHaveCount(3)->and($mail->sent[0]->toAddress)->toBe('sde@example.com')->and($mail->sent[0]->textBody)->toContain('Looking now');
    expect(DB::table('platform_ticket_entries')->where('ticket_id', $t)->where('kind', 'status')->count())->toBe(3);
    expect(DB::table('platform_tickets')->where('id', $t)->first())->resolved_at->not->toBeNull();
    // reopen allowed; resolved -> new is not
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'new'])->assertStatus(409);
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'in_progress'])->assertOk();
    expect(DB::table('platform_tickets')->where('id', $t)->value('resolved_at'))->toBeNull();
});

it('refuses an illegal status and an unknown ticket', function () {
    [$id] = coreHttpTenant('sdf');
    sdMail();
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($id);
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'closed'])->assertStatus(422);
    $this->postJson(SD_ADMIN.'/tickets/not-a-uuid/status', ['status' => 'pending'])->assertNotFound();
    $this->postJson(SD_ADMIN.'/tickets/'.fake()->uuid().'/status', ['status' => 'pending'])->assertNotFound();
});

it('keeps the status change when the notification email fails', function () {
    [$id] = coreHttpTenant('sdg');
    app()->instance(EmailSender::class, new class implements EmailSender {
        public function send(OutboundEmailDTO $e): void
        {
            throw new RuntimeException('smtp down');
        }
    });
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($id);
    $this->postJson(SD_ADMIN."/tickets/{$t}/status", ['status' => 'pending'])->assertOk();
    expect(DB::table('platform_tickets')->where('id', $t)->value('status'))->toBe('pending');
});

it('shows the tenant registry status and subscription next to the ticket', function () {
    [$id] = coreHttpTenant('sdh');
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['status' => 'past_due', 'past_due_since' => now()]);
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($id);
    $this->getJson(SD_ADMIN."/tickets/{$t}")->assertOk()
        ->assertJsonPath('tenant.status', 'active')->assertJsonPath('subscription.status', 'past_due')->assertJsonPath('subscription.plan_name', 'Professional')
        ->assertJsonPath('next_statuses.0', 'in_progress');
});

it('defaults comments to internal notes and hides them from the tenant', function () {
    [$id, $admin] = coreHttpTenant('sdi');
    sdMail();
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($id);
    $this->postJson(SD_ADMIN."/tickets/{$t}/comments", ['body' => 'Looks like a bad import'])->assertCreated();
    $this->postJson(SD_ADMIN."/tickets/{$t}/comments", ['body' => 'We are on it', 'internal' => false])->assertCreated();
    expect(DB::table('platform_ticket_entries')->where('ticket_id', $t)->pluck('is_internal')->all())->toBe([true, false]);
});

it('lets a tenant admin raise and follow a request, seeing no internal notes or operator names', function () {
    [$id, $admin] = coreHttpTenant('sdj');
    sdMail();
    $this->actingAs($admin, 'workspace');
    $r = $this->postJson(coreHost('sdj', '/platform-support/tickets'), ['subject' => 'Invoice question', 'description' => 'Why was I charged twice?', 'priority' => 'high'])->assertCreated();
    $ticket = $r->json('ticket_id');
    expect(DB::table('platform_tickets')->where('id', $ticket)->first())->tenant_id->toBe($id)->source->toBe('tenant')->raised_by_user_id->toBe($admin->id);

    $op = sdOperator();
    DB::table('platform_ticket_entries')->insert(['ticket_id' => $ticket, 'kind' => 'comment', 'author' => 'operator', 'operator_id' => $op->id, 'body' => 'INTERNAL secret', 'is_internal' => true, 'created_at' => now()]);
    DB::table('platform_ticket_entries')->insert(['ticket_id' => $ticket, 'kind' => 'comment', 'author' => 'operator', 'operator_id' => $op->id, 'body' => 'Public answer', 'is_internal' => false, 'created_at' => now()]);

    $show = $this->getJson(coreHost('sdj', "/platform-support/tickets/{$ticket}"))->assertOk();
    $text = json_encode($show->json());
    expect($text)->toContain('Public answer')->not->toContain('INTERNAL secret')->not->toContain('Agent')->not->toContain('operator_id');
    $this->getJson(coreHost('sdj', '/platform-support'))->assertOk()->assertJsonCount(1, 'tickets');
    $this->postJson(coreHost('sdj', "/platform-support/tickets/{$ticket}/replies"), ['body' => 'Thanks'])->assertCreated();
    expect(DB::table('platform_ticket_entries')->where('ticket_id', $ticket)->where('author', 'tenant')->value('is_internal'))->toBeFalse();
});

it('keeps tenants apart: another tenant cannot read or reply to a ticket', function () {
    [$idA] = coreHttpTenant('sdk');
    [$idB, $adminB] = coreHttpTenant('sdl');
    sdMail();
    $this->actingAs(sdOperator(), 'operator');
    $t = sdTicket($idA, ['subject' => 'A only']);
    app('auth')->forgetGuards();

    $this->actingAs($adminB, 'workspace');
    $this->getJson(coreHost('sdl', "/platform-support/tickets/{$t}"))->assertNotFound();
    $this->postJson(coreHost('sdl', "/platform-support/tickets/{$t}/replies"), ['body' => 'hi'])->assertNotFound();
    $this->getJson(coreHost('sdl', '/platform-support'))->assertOk()->assertJsonCount(0, 'tickets');
    expect(DB::table('platform_ticket_entries')->where('ticket_id', $t)->count())->toBe(0);
});

it('lets only Tenant Admins use platform support and takes the tenant from the host, not the request', function () {
    [$id, $admin] = coreHttpTenant('sdm');
    [$other] = coreHttpTenant('sdn');
    $plain = coreHttpPlainUser('sdm');
    sdMail();

    $this->actingAs($plain, 'workspace');
    $this->postJson(coreHost('sdm', '/platform-support/tickets'), ['subject' => 's', 'description' => 'd'])->assertForbidden();
    $this->getJson(coreHost('sdm', '/platform-support'))->assertForbidden();

    $this->actingAs($admin, 'workspace');
    $r = $this->postJson(coreHost('sdm', '/platform-support/tickets'), ['subject' => 's', 'description' => 'd', 'tenant_id' => $other])->assertCreated();
    expect(DB::table('platform_tickets')->where('id', $r->json('ticket_id'))->value('tenant_id'))->toBe($id);

    app('auth')->forgetGuards();
    $this->getJson(coreHost('sdm', '/platform-support'))->assertStatus(401);   // not signed in
});

it('caps open tenant-raised tickets per tenant', function () {
    [$id, $admin] = coreHttpTenant('sdo');
    $this->actingAs($admin, 'workspace');
    for ($i = 0; $i < 25; $i++) {
        DB::table('platform_tickets')->insert(['id' => (string) Illuminate\Support\Str::uuid(), 'number' => 'TKT-9'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'tenant_id' => $id, 'subject' => 's', 'description' => 'd', 'priority' => 'low', 'status' => 'new', 'source' => 'tenant', 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->postJson(coreHost('sdo', '/platform-support/tickets'), ['subject' => 's', 'description' => 'd'])->assertStatus(429);
});

it('filters the list: open by default, then by status, priority and search text', function () {
    [$id] = coreHttpTenant('sdp');
    sdMail();
    $this->actingAs(sdOperator(), 'operator');
    $a = sdTicket($id, ['subject' => 'Alpha thing', 'priority' => 'low']);
    $b = sdTicket($id, ['subject' => 'Beta thing', 'priority' => 'critical']);
    $this->postJson(SD_ADMIN."/tickets/{$a}/status", ['status' => 'resolved'])->assertOk();

    $nums = fn ($r) => collect($r->json('data'))->pluck('subject')->all();
    expect($nums($this->getJson(SD_ADMIN.'/tickets')))->toBe(['Beta thing']);
    expect($nums($this->getJson(SD_ADMIN.'/tickets?status=resolved')))->toBe(['Alpha thing']);
    expect($nums($this->getJson(SD_ADMIN.'/tickets?priority=critical')))->toBe(['Beta thing']);
    expect($nums($this->getJson(SD_ADMIN.'/tickets?q=%25')))->toBe([]);
    expect($nums($this->getJson(SD_ADMIN.'/tickets?q=beta')))->toBe(['Beta thing']);
});

it('rejects bad values at the database', function () {
    [$id] = coreHttpTenant('sdq');
    $row = ['id' => (string) Illuminate\Support\Str::uuid(), 'number' => 'TKT-X', 'tenant_id' => $id, 'subject' => 's', 'description' => 'd', 'source' => 'operator', 'created_at' => now(), 'updated_at' => now()];
    expect(fn () => coreInSavepoint(fn () => DB::table('platform_tickets')->insert($row + ['priority' => 'urgent', 'status' => 'new'])))->toThrow(Illuminate\Database\QueryException::class);
    expect(fn () => coreInSavepoint(fn () => DB::table('platform_tickets')->insert($row + ['priority' => 'low', 'status' => 'closed'])))->toThrow(Illuminate\Database\QueryException::class);
});
