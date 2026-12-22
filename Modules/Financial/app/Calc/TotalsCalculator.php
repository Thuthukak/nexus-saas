<?php

declare(strict_types=1);

namespace Modules\Financial\Calc;

/**
 * Pure line, tax and grand-total maths in integer minor units.
 * - line net = quantity x unit price, rounded half up to a minor unit
 * - simple taxes apply to the subtotal; compound taxes apply to the subtotal plus every tax before them
 * - each tax amount is rounded half up
 */
final class TotalsCalculator
{
    public const MAX_SUBTOTAL_MINOR = 1_000_000_000_000;

    /**
     * @param  list<array{description:string,quantity:string|int,unit_price_minor:int}>  $lines
     * @param  list<array{name:string,rate:string|int|float,is_compound:bool}>  $taxes  already in application order
     * @return array{lines:list<array<string,mixed>>,taxes:list<array<string,mixed>>,subtotal_minor:int,tax_minor:int,total_minor:int}
     */
    public static function calculate(array $lines, array $taxes): array
    {
        $outLines = [];
        $subtotal = 0;
        foreach (array_values($lines) as $i => $l) {
            if ($l['unit_price_minor'] < 0 || $l['unit_price_minor'] > 1_000_000_000) {
                throw new TotalsOutOfRange();
            }
            $qty = Decimal::scaled($l['quantity'], 3);
            if ($qty > 99_999_999) {
                throw new TotalsOutOfRange();
            }
            $net = Decimal::divRound($qty * $l['unit_price_minor'], 1000);   // <= 1e17: fits in int64
            $subtotal += $net;
            if ($subtotal > self::MAX_SUBTOTAL_MINOR) {
                throw new TotalsOutOfRange();
            }
            $outLines[] = [
                'position' => $i + 1, 'description' => $l['description'],
                'quantity' => self::fmtQty($qty), 'unit_price_minor' => $l['unit_price_minor'], 'net_minor' => $net,
            ];
        }

        $outTaxes = [];
        $taxTotal = 0;
        foreach (array_values($taxes) as $i => $t) {
            $rate = Decimal::scaled($t['rate'], 4);             // 15.0000 => 150000
            $base = $t['is_compound'] ? $subtotal + $taxTotal : $subtotal;
            $amount = Decimal::divRound($base * $rate, 1_000_000);   // base <= ~2e12 x 1e6: fits in int64
            $taxTotal += $amount;
            $outTaxes[] = [
                'position' => $i + 1, 'name' => $t['name'], 'rate' => number_format($rate / 10000, 4, '.', ''),
                'is_compound' => $t['is_compound'], 'base_minor' => $base, 'amount_minor' => $amount,
            ];
        }

        return [
            'lines' => $outLines, 'taxes' => $outTaxes,
            'subtotal_minor' => $subtotal, 'tax_minor' => $taxTotal, 'total_minor' => $subtotal + $taxTotal,
        ];
    }

    private static function fmtQty(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }
}
