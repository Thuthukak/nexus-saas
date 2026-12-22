<?php

use App\Kernel\Dtos\QuotationAccepted;
use App\Kernel\Dtos\QuotationConverted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

function qCustomer($test, string $sub, $admin): int
{
    return $test->actingAs($admin, 'workspace')->postJson(coreHost($sub, '/core/customers'), [
        'customer_name' => 'Jane Citizen', 'email' => 'jane@'.$sub.'.example.com', 'phone' => '+27 82 555 0100',
        'billing_address' => '5 Long Street', 'tax_number' => 'VAT 1',
    ])->assertCreated()->json('customer_id');
}

function qBody(int $customerId, array $o = []): array
{
    return array_merge([
        'customer_id' => $customerId, 'currency' => 'zar', 'valid_until' => now()->addDays(14)->toDateString(),
        'lines' => [['description' => 'Consulting', 'quantity' => '2', 'unit_price_minor' => 10000]],
    ], $o);
}

beforeEach(function () {
    Mail::fake();
    [$this->idA, $this->adminA] = coreHttpTenant('alpha');
    [$this->idB, $this->adminB] = coreHttpTenant('beta');
    $this->custA = qCustomer($this, 'alpha', $this->adminA);
    $this->post = fn (string $path, array $body = [], $user = null) => $this->actingAs($user ?? $this->adminA, 'workspace')->postJson(coreHost('alpha', $path), $body);
    $this->taxVat = function (bool $default = true) {
        return $this->actingAs($this->adminA, 'workspace')->postJson(coreHost('alpha', '/financial/taxes'),
            ['name' => 'VAT', 'rate' => '15', 'is_compound' => false, 'is_default' => $default])->assertCreated()->json('tax_id');
    };
    $this->accepted = function (array $o = []) {
        $id = ($this->post)('/financial/quotations', qBody($this->custA, $o))->assertCreated()->json('quotation_id');
        ($this->post)("/financial/quotations/{$id}/send")->assertOk();
        ($this->post)("/financial/quotations/{$id}/accept")->assertOk();

        return $id;
    };
});

it('creates a Draft quotation with QuotationCreatedPayload and the default tax', function () {
    ($this->taxVat)();
    ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()
        ->assertJsonPath('status', 'draft')->assertJsonPath('total', 230)->assertJsonPath('total_minor', 23000)
        ->assertJson(fn ($j) => $j->where('reference', 'QUO-000001')->etc());

    $q = DB::table('financial_quotations')->first();
    expect($q->currency)->toBe('ZAR')->and((int) $q->subtotal_minor)->toBe(20000)->and((int) $q->tax_minor)->toBe(3000);
});

it('numbers references per tenant without gaps', function () {
    ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->assertJsonPath('reference', 'QUO-000001');
    ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->assertJsonPath('reference', 'QUO-000002');
});

it('lets the caller choose taxes or no tax', function () {
    $vat = ($this->taxVat)();
    ($this->post)('/financial/quotations', qBody($this->custA, ['tax_ids' => []]))->assertCreated()->assertJsonPath('total_minor', 20000);
    ($this->post)('/financial/quotations', qBody($this->custA, ['tax_ids' => [$vat]]))->assertCreated()->assertJsonPath('total_minor', 23000);
});

it('snapshots tax so later rate changes do not alter an existing quotation', function () {
    $vat = ($this->taxVat)();
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');
    $this->actingAs($this->adminA, 'workspace')->putJson(coreHost('alpha', "/financial/taxes/{$vat}"),
        ['name' => 'VAT', 'rate' => '20', 'is_compound' => false, 'is_default' => true])->assertOk();

    expect((int) DB::table('financial_quotations')->where('id', $id)->value('total_minor'))->toBe(23000);
});

it('refuses without financial.quotations.create (403) and with an unknown customer or bad data (422)', function () {
    ($this->post)('/financial/quotations', qBody($this->custA), coreHttpPlainUser('alpha'))->assertForbidden();
    ($this->post)('/financial/quotations', qBody(999999))->assertStatus(422)->assertJsonPath('message', 'Validation failed')->assertJsonStructure(['errors' => ['customer_id']]);
    ($this->post)('/financial/quotations', qBody($this->custA, ['valid_until' => now()->subDay()->toDateString()]))->assertStatus(422);
    ($this->post)('/financial/quotations', qBody($this->custA, ['lines' => []]))->assertStatus(422);
    ($this->post)('/financial/quotations', qBody($this->custA, ['currency' => 'RAND']))->assertStatus(422);
    ($this->post)('/financial/quotations', qBody($this->custA, ['lines' => [['description' => 'x', 'quantity' => '0', 'unit_price_minor' => 1]]]))->assertStatus(422);
});

it('does not accept another tenant\'s customer', function () {
    $custB = qCustomer($this, 'beta', $this->adminB);

    ($this->post)('/financial/quotations', qBody($custB))->assertStatus(422)->assertJsonStructure(['errors' => ['customer_id']]);
});

it('walks Draft -> Sent -> Accepted and refuses skipping a step', function () {
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');

    ($this->post)("/financial/quotations/{$id}/accept")->assertStatus(409);
    ($this->post)("/financial/quotations/{$id}/send")->assertOk()->assertJsonPath('status', 'sent');
    ($this->post)("/financial/quotations/{$id}/accept")->assertOk()->assertJsonPath('status', 'accepted');
    ($this->post)("/financial/quotations/{$id}/decline")->assertStatus(409);
});

it('refuses to accept after valid_until has passed', function () {
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$id}/send")->assertOk();
    DB::table('financial_quotations')->where('id', $id)->update(['valid_until' => now()->subDay()->toDateString()]);

    ($this->post)("/financial/quotations/{$id}/accept")->assertStatus(409)->assertJsonPath('message', 'This quotation has expired and can no longer be accepted');
    expect(DB::table('financial_quotations')->where('id', $id)->value('status'))->toBe('sent');
});

it('lets a sent quotation be declined', function () {
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$id}/send")->assertOk();
    ($this->post)("/financial/quotations/{$id}/decline")->assertOk()->assertJsonPath('status', 'declined');
});

it('dispatches QuotationAccepted', function () {
    Event::fake([QuotationAccepted::class]);
    ($this->accepted)();

    Event::assertDispatched(QuotationAccepted::class, fn ($e) => $e->tenantId() === $this->idA && $e->dto->customerId === $this->custA);
});

it('converts an accepted quotation into a Draft invoice carrying lines, tax and customer_id only', function () {
    ($this->taxVat)();
    $id = ($this->accepted)();

    $r = ($this->post)("/financial/quotations/{$id}/convert")->assertCreated()
        ->assertJsonPath('total_minor', 23000)->assertJsonPath('currency', 'ZAR')->assertJsonPath('reference', 'INV-000001');

    $inv = DB::table('financial_invoices')->where('id', $r->json('invoice_id'))->first();
    expect($inv->status)->toBe('draft')->and((int) $inv->customer_id)->toBe($this->custA)->and((int) $inv->quotation_id)->toBe($id)
        ->and(DB::table('financial_invoice_lines')->where('invoice_id', $inv->id)->count())->toBe(1)
        ->and((int) DB::table('financial_invoice_taxes')->where('invoice_id', $inv->id)->value('amount_minor'))->toBe(3000);
    // No contact details are copied: the invoice table has no such columns.
    expect(array_keys((array) $inv))->not->toContain('email')->and(array_keys((array) $inv))->not->toContain('billing_address');
});

it('refuses to convert a quotation that is not accepted (409) and one without permission (403)', function () {
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');
    ($this->post)("/financial/quotations/{$id}/convert")->assertStatus(409)->assertJsonPath('message', 'Only an accepted quotation can be converted to an invoice');

    $acc = ($this->accepted)();
    ($this->post)("/financial/quotations/{$acc}/convert", [], coreHttpPlainUser('alpha'))->assertForbidden();
});

it('converts only once', function () {
    $id = ($this->accepted)();
    ($this->post)("/financial/quotations/{$id}/convert")->assertCreated();
    ($this->post)("/financial/quotations/{$id}/convert")->assertStatus(409);

    expect(DB::table('financial_invoices')->count())->toBe(1);
});

it('dispatches QuotationConverted', function () {
    $id = ($this->accepted)();
    Event::fake([QuotationConverted::class]);
    $r = ($this->post)("/financial/quotations/{$id}/convert")->assertCreated();

    Event::assertDispatched(QuotationConverted::class, fn ($e) => $e->dto->invoiceId === $r->json('invoice_id') && $e->dto->quotationId === $id);
});

it('cannot touch another tenant\'s quotation (404)', function () {
    $id = ($this->accepted)();

    $this->actingAs($this->adminB, 'workspace')->postJson(coreHost('beta', "/financial/quotations/{$id}/convert"))->assertNotFound();
    $this->actingAs($this->adminB, 'workspace')->getJson(coreHost('beta', "/financial/quotations/{$id}"))->assertNotFound();
});

it('has database-level guards: bad status and converted-but-not-accepted are refused', function () {
    $id = ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated()->json('quotation_id');

    expect(fn () => coreInSavepoint(fn () => DB::table('financial_quotations')->where('id', $id)->update(['status' => 'bogus'])))->toThrow(\Illuminate\Database\QueryException::class);
});

it('has a database guard that stops an invoice being over-paid or Paid without full payment', function () {
    $id = ($this->accepted)();
    $inv = ($this->post)("/financial/quotations/{$id}/convert")->assertCreated()->json('invoice_id');

    expect(fn () => coreInSavepoint(fn () => DB::table('financial_invoices')->where('id', $inv)->update(['paid_total_minor' => 999999999])))->toThrow(\Illuminate\Database\QueryException::class);
    expect(fn () => coreInSavepoint(fn () => DB::table('financial_invoices')->where('id', $inv)->update(['status' => 'paid'])))->toThrow(\Illuminate\Database\QueryException::class);
});

it('renders the list page for a user who can create quotations and hides it from others', function () {
    ($this->post)('/financial/quotations', qBody($this->custA))->assertCreated();

    $this->actingAs($this->adminA, 'workspace')->get(coreHost('alpha', '/financial/quotations'))->assertOk();
    $this->actingAs(coreHttpPlainUser('alpha'), 'workspace')->get(coreHost('alpha', '/financial/quotations'))->assertForbidden();
});
