<?php declare(strict_types=1);

namespace Beliq\Shopware\Invoice;

/**
 * The VAT a shop charged at one rate, as the shop holds it. vatRate is a percentage.
 */
final readonly class RateTax
{
    public function __construct(
        public float $vatRate,
        public float $amount,
    ) {
    }
}
