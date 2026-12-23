<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Invoice\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecimalTest extends TestCase
{
    /** @return iterable<string, array{list<float>, float}> */
    public static function sums(): iterable
    {
        yield 'three line nets' => [[8.39, 58.76, 2.25], 69.4];
        yield 'a net and its tax' => [[69.4, 13.2], 82.6];
        yield 'a difference of a cent' => [[82.6, -82.59], 0.01];
        yield 'a difference below zero' => [[98.29, -98.3], -0.01];
        yield 'mixed precision' => [[8.394958, 0.000042], 8.395];
        yield 'nothing' => [[], 0.0];
        yield 'zeros' => [[0.0, -0.0], 0.0];
        yield 'whole units' => [[69.0, 13.0], 82.0];
    }

    /** @param list<float> $values */
    #[DataProvider('sums')]
    public function testTheSumIsTheExactDecimalSum(array $values, float $expected): void
    {
        self::assertSame($expected, Decimal::sum(...$values));
    }

    public function testTheDoublesWouldMissTheseSums(): void
    {
        self::assertNotSame(82.6, 69.4 + 13.2);
        self::assertNotSame(0.01, 82.6 - 82.59);
    }

    public function testASumPastWhatAnIntegerHoldsIsRefused(): void
    {
        $this->expectException(\OverflowException::class);

        Decimal::sum(1.0e18, 1.0e-3);
    }

    public function testANonFiniteAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Decimal::sum(1.0, INF);
    }
}
