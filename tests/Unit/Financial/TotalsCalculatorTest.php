<?php

use Modules\Financial\Calc\Decimal;
use Modules\Financial\Calc\TotalsCalculator;
use Modules\Financial\Calc\TotalsOutOfRange;
use Modules\Financial\Quotations\QuotationStatus;

function calc(array $lines, array $taxes = []): array
{
    return TotalsCalculator::calculate($lines, $taxes);
}

it('rounds a line half up', function () {
    $r = calc([['description' => 'A', 'quantity' => '1.5', 'unit_price_minor' => 3333]]);   // 4999.5 -> 5000

    expect($r['lines'][0]['net_minor'])->toBe(5000)->and($r['lines'][0]['quantity'])->toBe('1.500');
});

it('applies a simple tax to the subtotal', function () {
    $r = calc([['description' => 'A', 'quantity' => '1', 'unit_price_minor' => 10000]], [['name' => 'VAT', 'rate' => '15', 'is_compound' => false]]);

    expect($r['tax_minor'])->toBe(1500)->and($r['total_minor'])->toBe(11500)->and($r['taxes'][0]['rate'])->toBe('15.0000');
});

it('applies a compound tax on subtotal plus earlier taxes', function () {
    $r = calc([['description' => 'A', 'quantity' => '1', 'unit_price_minor' => 10000]], [
        ['name' => 'VAT', 'rate' => '15', 'is_compound' => false],
        ['name' => 'Levy', 'rate' => '10', 'is_compound' => true],
    ]);

    expect($r['taxes'][1]['base_minor'])->toBe(11500)->and($r['taxes'][1]['amount_minor'])->toBe(1150)->and($r['total_minor'])->toBe(12650);
});

it('keeps two simple taxes both on the subtotal', function () {
    $r = calc([['description' => 'A', 'quantity' => '1', 'unit_price_minor' => 10000]], [
        ['name' => 'X', 'rate' => '5', 'is_compound' => false], ['name' => 'Y', 'rate' => '5', 'is_compound' => false],
    ]);

    expect($r['taxes'][1]['base_minor'])->toBe(10000)->and($r['tax_minor'])->toBe(1000);
});

it('handles fractional rates and no tax at all', function () {
    expect(calc([['description' => 'A', 'quantity' => '1', 'unit_price_minor' => 10000]], [['name' => 'T', 'rate' => '7.5', 'is_compound' => false]])['tax_minor'])->toBe(750)
        ->and(calc([['description' => 'A', 'quantity' => '3', 'unit_price_minor' => 100]])['total_minor'])->toBe(300);
});

it('refuses amounts beyond the safe range', function () {
    expect(fn () => calc([['description' => 'A', 'quantity' => '99999', 'unit_price_minor' => 1000000000]]))->toThrow(TotalsOutOfRange::class);
});

it('parses decimals exactly and rejects junk', function () {
    expect(Decimal::scaled('15.5', 4))->toBe(155000)->and(Decimal::scaled('0.001', 3))->toBe(1);
    expect(fn () => Decimal::scaled('1.23456', 4))->toThrow(InvalidArgumentException::class);
    expect(fn () => Decimal::scaled("1\n", 2))->toThrow(InvalidArgumentException::class);
});

it('only allows Draft -> Sent -> Accepted|Declined', function () {
    expect(QuotationStatus::Draft->canMoveTo(QuotationStatus::Sent))->toBeTrue()
        ->and(QuotationStatus::Draft->canMoveTo(QuotationStatus::Accepted))->toBeFalse()
        ->and(QuotationStatus::Sent->canMoveTo(QuotationStatus::Accepted))->toBeTrue()
        ->and(QuotationStatus::Sent->canMoveTo(QuotationStatus::Declined))->toBeTrue()
        ->and(QuotationStatus::Accepted->canMoveTo(QuotationStatus::Declined))->toBeFalse()
        ->and(QuotationStatus::Declined->canMoveTo(QuotationStatus::Sent))->toBeFalse();
});
