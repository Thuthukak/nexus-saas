<?php

declare(strict_types=1);

namespace Modules\Financial\Calc;

/** Exact decimal-string to scaled-integer conversion (no floats anywhere in money maths). */
final class Decimal
{
    /** "15.5" with scale 4 => 155000. Throws InvalidArgumentException for anything but a plain non-negative decimal. */
    public static function scaled(string|int|float $value, int $scale): int
    {
        $s = is_float($value) ? rtrim(rtrim(number_format($value, $scale, '.', ''), '0'), '.') : (string) $value;
        if (! preg_match('/^(\d{1,15})(?:\.(\d{1,'.$scale.'}))?$/D', $s, $m)) {
            throw new \InvalidArgumentException("Not a valid decimal with at most {$scale} places: {$s}");
        }

        return (int) ($m[1].str_pad($m[2] ?? '', $scale, '0'));
    }

    /** Round-half-up integer division for non-negative operands. */
    public static function divRound(int $numerator, int $denominator): int
    {
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
