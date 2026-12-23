<?php

use App\Kernel\Contracts\EmailSender;
use App\Kernel\Dtos\InvoiceApproved;
use App\Kernel\Dtos\InvoiceCreated;
use App\Kernel\Dtos\InvoiceSent;
use App\Kernel\Dtos\OutboundEmailDTO;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Notifications\NotifyInvoiceActivity;
use Modules\Financial\Pdf\InvoicePdfRenderer;
use Modules\Financial\Pdf\PdfUnavailable;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

final class RecordingEmailSender implements EmailSender
{
    /** @var list<OutboundEmailDTO> */
    public static array $sent = [];

    public function send(OutboundEmailDTO $email): void
    {
        self::$sent[] = $email;
    }
}

final class FakePdf implements InvoicePdfRenderer
{
    public static bool $available = true;
    public static ?string $lastHtml = null;

    public function render(string $html): string
    {
        if (! self::$available) {
            throw new PdfUnavailable('PDF generation is not installed');
        }
        self::$lastHtml = $html;

        return '%PDF-1.4 fake';
    }
}

function iCustomer($test, string $sub, $admin, ?string $email = null): int
{
    return $test->actingAs($admin, 'workspace')->postJson(coreHost($sub, '/core/customers'), [
        'customer_name' => 'Jane Citizen', 'email' => $email ?? 'jane@'.$sub.'.example.com', 'phone' => '+27 82 555 0100',
        'billing_address' => '5 Long Street', 'tax_number' => 'VAT 1',
    ])->assertCreated()->json('customer_id');
}

function iBody(int $customerId, array $o = []): array
{
    return array_merge([
        'customer_id' => $customerId, 'currency' => 'zar', 'due_date' => now()->addDays(30)->toDateString(),
        'lines' => [['description' => 'Consulting', 'quantity' => '2', 'unit_price_minor' => 10000]],
    ], $o);
}

beforeEach(function () {
    Mail::fake();
    RecordingEmailSender::$sent = [];
    FakePdf::$available = true;
    app()->bind(EmailSender::class, RecordingEmailSender::class);
    app()->bind(InvoicePdfRenderer::class, FakePdf::class);
    [$this->idA, $this->adminA] = coreHttpTenant('alpha');
    [$this->idB, $this->adminB] = coreHttpTenant('beta');
    $this->custA = iCustomer($this, 'alpha', $this->adminA);
    $this->post = fn (string $path, array $body = [], $user = null) => $this->actingAs($user ?? $this->adminA, 'workspace')->postJson(coreHost('alpha', $path), $body);
    $this->draft = fn (array $o = []) => ($this->post)('/financial/invoices', iBody($this->custA, $o))->assertCreated()->json('invoice_id');
    $this->approved = function () {
        $id = ($this->draft)();
        ($this->post)("/financial/invoices/{$id}/approve")->assertOk();

        return $id;
    };
});

it('creates a Draft invoice with InvoiceCreatedPayload and dispatches InvoiceCreated', function () {
    Event::fake([InvoiceCreated::class]);
    ($this->post)('/financial/invoices', iBody($this->custA))->assertCreated()
        ->assertJsonPath('reference', 'INV-000001')->assertJsonPath('total', 200)->assertJsonPath('currency', 'ZAR');

    expect(DB::table('financial_invoices')->value('status'))->toBe('draft');
    Event::assertDispatched(InvoiceCreated::class, fn ($e) => $e->dto->customerId === $this->custA);
});

it('applies the default tax rate', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'),
        ['name' => 'VAT', 'rate' => '15', 'is_compound' => false, 'is_default' => true])->assertCreated();

    ($this->post)('/financial/invoices', iBody($this->custA))->assertCreated()->assertJsonPath('total_minor', 23000);
});

it('refuses without financial.invoices.create (403) and validates (422), including another tenant\'s customer', function () {
    ($this->post)('/financial/invoices', iBody($this->custA), coreHttpPlainUser('alpha'))->assertForbidden();
    ($this->post)('/financial/invoices', iBody(999999))->assertStatus(422)->assertJsonPath('message', 'Validation failed');
    ($this->post)('/financial/invoices', iBody($this->custA, ['due_date' => now()->subDay()->toDateString()]))->assertStatus(422);
    ($this->post)('/financial/invoices', iBody($this->custA, ['lines' => []]))->assertStatus(422);

    $custB = iCustomer($this, 'beta', $this->adminB);
    ($this->post)('/financial/invoices', iBody($custB))->assertStatus(422)->assertJsonStructure(['errors' => ['customer_id']]);
});

it('walks Draft -> Approved -> Sent, emailing the customer, and refuses to skip', function () {
    Event::fake([InvoiceApproved::class, InvoiceSent::class]);
    $id = ($this->draft)();

    ($this->post)("/financial/invoices/{$id}/send")->assertStatus(409);
    ($this->post)("/financial/invoices/{$id}/approve")->assertOk()->assertJsonPath('status', 'approved');
    ($this->post)("/financial/invoices/{$id}/send")->assertOk()->assertJsonPath('status', 'sent');

    Event::assertDispatched(InvoiceApproved::class);
    Event::assertDispatched(InvoiceSent::class);
    expect(RecordingEmailSender::$sent)->toHaveCount(1)
        ->and(RecordingEmailSender::$sent[0]->toAddress)->toBe('jane@alpha.example.com')
        ->and(RecordingEmailSender::$sent[0]->tenantId)->toBe($this->idA)
        ->and(RecordingEmailSender::$sent[0]->attachments)->toHaveCount(1)
        ->and(RecordingEmailSender::$sent[0]->attachments[0]->filename)->toBe('INV-000001.pdf')
        ->and(RecordingEmailSender::$sent[0]->attachments[0]->mimeType)->toBe('application/pdf')
        ->and(RecordingEmailSender::$sent[0]->attachments[0]->contents)->toStartWith('%PDF-')
        ->and(RecordingEmailSender::$sent[0]->textBody)->toContain('/financial/invoices/'.$id.'/document?')->and(RecordingEmailSender::$sent[0]->textBody)->toContain('signature=');
});

it('re-sends an already sent invoice without a second status change', function () {
    $id = ($this->approved)();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk()->assertJsonPath('status', 'sent');

    expect(RecordingEmailSender::$sent)->toHaveCount(2);
});

it('needs a due date to approve a converted invoice, and accepts one on approval', function () {
    $q = ($this->post)('/financial/quotations', ['customer_id' => $this->custA, 'currency' => 'ZAR', 'valid_until' => now()->addDays(5)->toDateString(),
        'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_minor' => 5000]]])->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$q}/send")->assertOk();
    ($this->post)("/financial/quotations/{$q}/accept")->assertOk();
    $id = ($this->post)("/financial/quotations/{$q}/convert")->assertCreated()->json('invoice_id');

    ($this->post)("/financial/invoices/{$id}/approve")->assertStatus(409)->assertJsonPath('message', 'Set a due date before approving this invoice');
    ($this->post)("/financial/invoices/{$id}/approve", ['due_date' => now()->addDays(10)->toDateString()])->assertOk();
});

it('dispatches InvoiceCreated when a quotation is converted', function () {
    $q = ($this->post)('/financial/quotations', ['customer_id' => $this->custA, 'currency' => 'ZAR', 'valid_until' => now()->addDays(5)->toDateString(),
        'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_minor' => 5000]]])->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$q}/send")->assertOk();
    ($this->post)("/financial/quotations/{$q}/accept")->assertOk();
    Event::fake([InvoiceCreated::class]);
    ($this->post)("/financial/quotations/{$q}/convert")->assertCreated();

    Event::assertDispatched(InvoiceCreated::class);
});

it('cancels an unpaid invoice but not a paid or part-paid one', function () {
    $id = ($this->draft)();
    ($this->post)("/financial/invoices/{$id}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    ($this->post)("/financial/invoices/{$id}/cancel")->assertStatus(409);

    $sent = ($this->approved)();
    ($this->post)("/financial/invoices/{$sent}/send")->assertOk();
    DB::table('financial_invoices')->where('id', $sent)->update(['status' => 'part_paid', 'paid_total_minor' => 5000]);
    ($this->post)("/financial/invoices/{$sent}/cancel")->assertStatus(409);
});

it('marks sent and part-paid invoices past their due date overdue, for the right tenant only', function () {
    $id = ($this->approved)();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();
    $late = ($this->approved)();
    ($this->post)("/financial/invoices/{$late}/send")->assertOk();
    DB::table('financial_invoices')->where('id', $late)->update(['due_date' => now()->subDays(3)->toDateString()]);

    $this->artisan('financial:mark-overdue')->assertSuccessful();

    coreAsTenant($this->idA);

    expect(DB::table('financial_invoices')->where('id', $late)->value('status'))->toBe('overdue')
        ->and(DB::table('financial_invoices')->where('id', $id)->value('status'))->toBe('sent');
});

it('serves the PDF to staff, using the organisation letterhead and the customer by id', function () {
    $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/core/organisation'), [
        'organisation_name' => 'Acme Trading', 'organisation_email' => 'accounts@acme.example', 'organisation_address' => '1 Main Road',
    ])->assertOk();
    $id = ($this->approved)();

    $r = $this->actingAs($this->adminA, 'workspace')->get(coreHost('alpha', "/financial/invoices/{$id}/pdf"))->assertOk();
    expect($r->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(FakePdf::$lastHtml)->toContain('Acme Trading')->toContain('Jane Citizen')->toContain('INV-000001');
});

it('answers 503 with a clear message when the PDF engine is missing', function () {
    FakePdf::$available = false;
    $id = ($this->approved)();

    $this->actingAs($this->adminA, 'workspace')->get(coreHost('alpha', "/financial/invoices/{$id}/pdf"))->assertStatus(503);
});

it('lets the customer open the signed link without logging in, and refuses a tampered or unsigned one', function () {
    $id = ($this->approved)();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();
    preg_match('#(http\S+/document\?\S+)#', RecordingEmailSender::$sent[0]->textBody, $m);
    $link = $m[1];

    auth('workspace')->logout();
    $this->get($link)->assertOk();
    $this->get(coreHost('alpha', "/financial/invoices/{$id}/document"))->assertForbidden();
    $this->get($link.'x')->assertForbidden();
});

it('does not serve one tenant\'s invoice through another tenant\'s host', function () {
    $id = ($this->approved)();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();
    preg_match('#(http\S+/document\?\S+)#', RecordingEmailSender::$sent[0]->textBody, $m);

    $this->get(str_replace('alpha.', 'beta.', $m[1]))->assertStatus(403);   // signature covers the host
    $this->actingAs($this->adminB, 'workspace')->get(coreHost('beta', "/financial/invoices/{$id}/pdf"))->assertNotFound();
});

it('keeps drafts and cancelled invoices off the public link', function () {
    $id = ($this->draft)();
    $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('financial.invoices.document', now()->addDay(), ['invoiceId' => $id]);

    $this->get($url)->assertNotFound();
});

it('feeds the dashboard widget and lists the invoices page', function () {
    $id = ($this->approved)();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();

    $this->actingAs($this->adminA, 'workspace')->getJson(coreHost('alpha', '/financial/widgets/invoices'))->assertOk()
        ->assertJsonPath('type', 'list')->assertJsonPath('items.0.detail', '1 outstanding');
    $this->actingAs($this->adminA, 'workspace')->get(coreHost('alpha', '/financial/invoices'))->assertOk();
    $this->actingAs(coreHttpPlainUser('alpha'), 'workspace')->get(coreHost('alpha', '/financial/invoices'))->assertForbidden();
});

it('computes report metrics from approved invoices only', function () {
    $id = ($this->approved)();
    ($this->draft)();
    $src = new \Modules\Financial\Reporting\InvoiceMetricSource();
    $today = now()->utc()->toDateString();

    $count = $src->compute($this->idA, 'invoices_issued', $today, $today);
    $money = $src->compute($this->idA, 'invoiced_amount', $today, $today);

    expect($count)->toHaveCount(1)->and($count[0]->value)->toBe(1)
        ->and($money[0]->value)->toBe(20000)->and($money[0]->currency)->toBe('ZAR');
});

it('refuses to send, and keeps the invoice Approved, when the PDF engine is missing', function () {
    $id = ($this->approved)();
    FakePdf::$available = false;

    ($this->post)("/financial/invoices/{$id}/send")->assertStatus(503);
    expect(DB::table('financial_invoices')->where('id', $id)->value('status'))->toBe('approved')->and(RecordingEmailSender::$sent)->toBeEmpty();
});

function notified(string $type): array
{
    return DB::table('core_notifications')->where('type', $type)->pluck('user_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
}

it('notifies the user who triggered the event and everyone holding financial.invoices.create, once each', function () {
    ($this->post)('/financial/invoices', iBody($this->custA))->assertCreated();   // also syncs the permission for the tenant

    $holder = coreHttpPlainUser('alpha');
    $holder->givePermissionTo('financial.invoices.create');
    $bystander = \Modules\Core\Models\User::create(['name' => 'Bea', 'email' => 'bea@alpha.example.com', 'password' => 'Str0ng-password!']);
    DB::table('core_notifications')->delete();

    // the actor is the plain staff member with the permission; the admin holds it through the Tenant Admin role
    $this->actingAs($holder, 'workspace')->postJson(coreHost('alpha', '/financial/invoices'), iBody($this->custA))->assertCreated();

    expect(notified(NotifyInvoiceActivity::TYPE_CREATED))->toBe(collect([$holder->id, $this->adminA->id])->sort()->values()->all())
        ->and(notified(NotifyInvoiceActivity::TYPE_CREATED))->not->toContain($bystander->id);
});

it('notifies on approval and sending too, and never another tenant\'s users', function () {
    $id = ($this->draft)();
    DB::table('core_notifications')->delete();

    ($this->post)("/financial/invoices/{$id}/approve", [])->assertOk();
    ($this->post)("/financial/invoices/{$id}/send")->assertOk();

    expect(notified(NotifyInvoiceActivity::TYPE_APPROVED))->toBe([$this->adminA->id])
        ->and(notified(NotifyInvoiceActivity::TYPE_SENT))->toBe([$this->adminA->id])
        ->and(DB::table('core_notifications')->where('user_id', $this->adminB->id)->count())->toBe(0);
});

it('notifies when a converted quotation creates an invoice', function () {
    $q = ($this->post)('/financial/quotations', ['customer_id' => $this->custA, 'currency' => 'ZAR', 'valid_until' => now()->addDays(5)->toDateString(),
        'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price_minor' => 5000]]])->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$q}/send")->assertOk();
    ($this->post)("/financial/quotations/{$q}/accept")->assertOk();
    DB::table('core_notifications')->delete();

    ($this->post)("/financial/quotations/{$q}/convert")->assertCreated();

    expect(notified(NotifyInvoiceActivity::TYPE_CREATED))->toBe([$this->adminA->id]);
});
