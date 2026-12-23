<?php declare(strict_types=1);

namespace Beliq\Shopware\Invoice;

/**
 * Exact decimal arithmetic over the figures a shop gives as floats. A shop's
 * 8.39 is the double nearest to 8.39, and its shortest decimal reads back as
 * 8.39, so each figure is taken as that decimal. Sums and differences are then
 * exact: 69.4 + 13.2 is 82.6 and 82.6 - 82.59 is 0.01, where the doubles give
 * 82.60000000000001 and 0.009999999999990905. Nothing here rounds.
 */
final class Decimal
{
    /**
     * The decimal exponents json_encode writes a float at without an exponent
     * part, from 0.0001 up to below 1.0e+17.
     */
    private const POSITIONAL_EXPONENT_MIN = -4;
    private const POSITIONAL_EXPONENT_MAX = 16;

    /**
     * The exact sum of the figures, as the double that reads back as it.
     */
    public static function sum(float ...$values): float
    {
        $terms = [];
        $lowest = 0;
        foreach ($values as $value) {
            $terms[] = $term = self::parts($value);
            $lowest = min($lowest, $term[1]);
        }

        $total = 0;
        foreach ($terms as [$coefficient, $exponent]) {
            $total += $coefficient * 10 ** ($exponent - $lowest);
            if (!is_int($total)) {
                throw new \OverflowException('A sum of amounts has more digits than a 64-bit integer holds.');
            }
        }

        return (float) ($total . 'e' . $lowest);
    }

    /**
     * How many decimals the figure's shortest decimal has: 2 for 13.2, 6 for 13.187437.
     */
    public static function places(float $value): int
    {
        return max(0, -self::parts($value)[1]);
    }

    /**
     * The shortest decimal that reads back as the same double, laid out as
     * json_encode lays it out at `serialize_precision` -1. json_encode writes
     * zero, and refuses INF and NaN, alike at any precision.
     */
    public static function shortest(float $value): string
    {
        if ($value === 0.0 || !is_finite($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }
        [$digits, $scale] = self::digits(abs($value));

        return ($value < 0 ? '-' : '') . self::layOut($digits, $scale + strlen($digits) - 1);
    }

    /**
     * The value as an integer coefficient times ten to an exponent, from its
     * shortest decimal.
     *
     * @return array{int, int}
     */
    private static function parts(float $value): array
    {
        if (!is_finite($value)) {
            throw new \InvalidArgumentException('An amount is not a finite number.');
        }
        if ($value === 0.0) {
            return [0, 0];
        }
        [$digits, $scale] = self::digits(abs($value));
        $coefficient = (int) $digits;

        return [$value < 0 ? -$coefficient : $coefficient, $scale];
    }

    /**
     * The fewest significant digits that read back as the magnitude, and the
     * power of ten they are scaled by. sprintf's `%e` uses `.` as the decimal
     * point in every locale.
     *
     * @return array{string, int}
     */
    private static function digits(float $magnitude): array
    {
        $count = 0;
        while (true) {
            ++$count;
            [$mantissa, $exponent] = explode('e', sprintf('%.' . ($count - 1) . 'e', $magnitude));
            $nearest = str_replace('.', '', $mantissa);
            $scale = (int) $exponent - $count + 1;
            // Next to a power of two the next double down is half as far as the
            // next one up, so the decimal one step up can read back where the
            // nearest one, below, does not. 17 digits always read back
            // (IEEE 754-2019, section 5.12.2), which ends the loop.
            foreach ([$nearest, (string) ((int) $nearest + 1)] as $candidate) {
                if ((float) ($candidate . 'e' . $scale) === $magnitude) {
                    return [$candidate, $scale];
                }
            }
        }
    }

    /**
     * `$digits` with the decimal point after its first digit, times ten to the
     * `$exponent`, written as json_encode writes a float.
     */
    private static function layOut(string $digits, int $exponent): string
    {
        if ($exponent < self::POSITIONAL_EXPONENT_MIN || $exponent > self::POSITIONAL_EXPONENT_MAX) {
            return $digits[0] . '.' . (substr($digits, 1) ?: '0') . sprintf('e%+d', $exponent);
        }
        if ($exponent < 0) {
            return '0.' . str_repeat('0', -$exponent - 1) . $digits;
        }
        $whole = str_pad(substr($digits, 0, $exponent + 1), $exponent + 1, '0');
        $fraction = substr($digits, $exponent + 1);

        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }
}
