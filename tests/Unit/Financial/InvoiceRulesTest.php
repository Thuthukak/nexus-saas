<?php

use Modules\Financial\Invoices\InvoiceStatus as S;
use Modules\Financial\Pdf\InvoiceHtml;

function sampleDoc(array $o = []): array
{
    return array_replace_recursive([
        'branding' => ['name' => 'Acme <b>Ltd</b>', 'email' => 'a@acme.example', 'phone' => null, 'address' => "1 Main Rd\nCape Town", 'tax_number' => '123',
            'logo' => null, 'primary' => '#112233', 'secondary' => '#445566', 'accent' => '#778899'],
        'customer' => ['name' => 'Jane "J" <script>x</script>', 'email' => 'j@x.example', 'phone' => null, 'address' => null, 'tax_number' => null],
        'invoice' => ['reference' => 'INV-000001', 'currency' => 'ZAR', 'status' => 'sent', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-31'],
        'lines' => [['description' => 'Consulting', 'quantity' => '2', 'unit_price_minor' => 10000, 'net_minor' => 20000]],
        'taxes' => [['name' => 'VAT', 'rate' => '15', 'amount_minor' => 3000]],
        'subtotal_minor' => 20000, 'total_minor' => 23000, 'paid_minor' => 0,
    ], $o);
}

it('follows the invoice order and never goes backwards', function () {
    expect(S::Draft->canMoveTo(S::Approved))->toBeTrue()
        ->and(S::Draft->canMoveTo(S::Sent))->toBeFalse()
        ->and(S::Approved->canMoveTo(S::Sent))->toBeTrue()
        ->and(S::Sent->canMoveTo(S::PartPaid))->toBeTrue()
        ->and(S::Sent->canMoveTo(S::Overdue))->toBeTrue()
        ->and(S::Overdue->canMoveTo(S::Paid))->toBeTrue()
        ->and(S::Paid->canMoveTo(S::Cancelled))->toBeFalse()
        ->and(S::Cancelled->canMoveTo(S::Draft))->toBeFalse()
        ->and(S::PartPaid->canMoveTo(S::Cancelled))->toBeFalse();
});

it('refuses Paid unless paid_total meets the total', function () {
    expect(S::violatesPaymentRule(S::Paid, 22999, 23000))->toBeString()
        ->and(S::violatesPaymentRule(S::Paid, 23000, 23000))->toBeNull()
        ->and(S::violatesPaymentRule(S::Paid, 25000, 23000))->toBeNull();
});

it('only allows Part-Paid for a real partial payment and Cancelled for an unpaid invoice', function () {
    expect(S::violatesPaymentRule(S::PartPaid, 0, 23000))->toBeString()
        ->and(S::violatesPaymentRule(S::PartPaid, 23000, 23000))->toBeString()
        ->and(S::violatesPaymentRule(S::PartPaid, 100, 23000))->toBeNull()
        ->and(S::violatesPaymentRule(S::Cancelled, 100, 23000))->toBeString()
        ->and(S::violatesPaymentRule(S::Cancelled, 0, 23000))->toBeNull();
});

it('treats sent, part-paid and overdue as outstanding', function () {
    expect(S::Sent->isOutstanding())->toBeTrue()->and(S::Overdue->isOutstanding())->toBeTrue()
        ->and(S::Draft->isOutstanding())->toBeFalse()->and(S::Paid->isOutstanding())->toBeFalse();
});

it('escapes everything it prints', function () {
    $html = InvoiceHtml::render(sampleDoc());

    expect($html)->not->toContain('<script>')->and($html)->not->toContain('<b>Ltd</b>')
        ->and($html)->toContain('Acme &lt;b&gt;Ltd&lt;/b&gt;')->and($html)->toContain('INV-000001')->and($html)->toContain('ZAR 230.00');
});

it('uses the palette and falls back on a bad colour', function () {
    expect(InvoiceHtml::render(sampleDoc()))->toContain('#112233');
    $bad = InvoiceHtml::render(sampleDoc(['branding' => ['primary' => 'red;}</style><script>']]));

    expect($bad)->not->toContain('<script>')->and($bad)->toContain('#b45309');
});

it('accepts only png or jpeg data URIs as a logo', function () {
    expect(InvoiceHtml::logo('data:image/png;base64,iVBORw0KGgo='))->toBeString()
        ->and(InvoiceHtml::logo('data:image/webp;base64,AAAA'))->toBeNull()
        ->and(InvoiceHtml::logo('data:image/png;base64,AA" onerror="x'))->toBeNull()
        ->and(InvoiceHtml::logo('http://evil.example/logo.png'))->toBeNull()
        ->and(InvoiceHtml::logo(null))->toBeNull();
});

it('shows paid and balance only once something is paid', function () {
    expect(InvoiceHtml::render(sampleDoc()))->not->toContain('Balance due');
    $part = InvoiceHtml::render(sampleDoc(['paid_minor' => 5000]));

    expect($part)->toContain('Balance due')->and($part)->toContain('ZAR 180.00');
});
