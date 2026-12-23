<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests\Support;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * An order's price as Shopware's AmountCalculator makes it from the order's
 * line prices and shipping costs (vendor/shopware/core/Checkout/Cart/Price/AmountCalculator.php,
 * calculateGrossAmount, calculateNetAmount and calculateNetDeliveryAmount), at
 * two decimals for items and the total. Set it after the order's lines, shipping
 * and tax status, and again after changing any of them.
 */
final class OrderPrice
{
    public static function of(OrderEntity $order, string $calculationType = SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL): CartPrice
    {
        $prices = [];
        foreach ($order->getLineItems() ?? [] as $item) {
            $price = $item->getPrice();
            if ($item->getType() !== LineItem::CONTAINER_LINE_ITEM && $price instanceof CalculatedPrice) {
                $prices[] = $price;
            }
        }
        $positions = new PriceCollection($prices);
        $all = $positions->merge(new PriceCollection([$order->getShippingCosts()]));
        $taxStatus = $order->getTaxStatus() ?? CartPrice::TAX_STATE_GROSS;
        $rounding = new CashRounding();
        $config = new CashRoundingConfig(2, 0.01, true);

        if ($taxStatus === CartPrice::TAX_STATE_FREE) {
            $total = $all->getTotalPriceAmount();

            return new CartPrice($total, $total, $positions->getTotalPriceAmount(), new CalculatedTaxCollection([]), new TaxRuleCollection([]), $taxStatus);
        }

        $taxes = (new AmountCalculator($rounding, new PercentageTaxRuleBuilder(), new TaxCalculator()))
            ->calculateTaxes($all, $calculationType, $taxStatus, $config);

        if ($taxStatus === CartPrice::TAX_STATE_GROSS) {
            $total = $all->getTotalPriceAmount();

            return new CartPrice(
                $rounding->mathRound($total - $taxes->getAmount(), $config),
                $rounding->cashRound($total, $config),
                $positions->getTotalPriceAmount(),
                $taxes,
                $all->getTaxRules(),
                $taxStatus,
                $total,
            );
        }

        $net = $all->getTotalPriceAmount();

        return new CartPrice(
            $net,
            $rounding->cashRound($net + $taxes->getAmount(), $config),
            $positions->getTotalPriceAmount(),
            $taxes,
            $all->getTaxRules(),
            $taxStatus,
            $net + $taxes->getAmount(),
        );
    }
}
