<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Config\PluginConfig;
use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Invoice\Address;
use Beliq\Shopware\Invoice\Party;
use Beliq\Shopware\Service\InvoiceMapper;
use Beliq\Shopware\Service\OrderAdapter;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * The request carries the shop's own figures: each one a figure the order
 * holds, an exact sum or difference of them, or a refusal that names the
 * missing field. Every order here is priced by Shopware's own calculators
 * (vendor/shopware/core 6.7.14.1) at two decimals, so its figures are the ones a
 * store holds, not ones this test works out.
 *
 * The gross order holds the prices of WooCommerce's order W1 (3 x 3.33,
 * 7 x 9.99 and shipping at 2.68, all with 19 % VAT), whose nets are 8.39, 58.76
 * and 2.25. The net order holds the net unit prices 2.80 and 8.39 and shipping
 * at 2.25.
 */
final class ShopFiguresTest extends TestCase
{
    private const LEITWEG_ID = '04011000-12345-67';

    public function testGrossOrderSendsTheShopsNetsAndTax(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL);

        $invoice = $this->invoice($order);

        // The shop holds no net unit price on a gross order, so each line's price
        // is its net for the whole quantity.
        self::assertSame([
            [8.39, 3, 8.39],
            [58.76, 7, 58.76],
            [2.25, 1, 2.25],
        ], array_map(static fn (array $line): array => [
            $line['unitPrice'],
            $line['priceBaseQuantity'] ?? null,
            $line['lineTotal'],
        ], $invoice['lines']));

        self::assertSame(13.2, $order->getPrice()->getCalculatedTaxes()->getAmount());
        self::assertSame(13.2, $invoice['taxSummary'][0]['taxAmount']);
        self::assertSame(69.4, $invoice['totalNetAmount']);
        self::assertSame(13.2, $invoice['totalTaxAmount']);
        self::assertSame(82.6, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    /**
     * With the vertical tax calculation, Shopware computes the tax on the
     * order's total per rate, not per line, and the lines' nets plus that tax
     * miss the order total by a cent.
     */
    public function testVerticalTaxCarriesTheDifferenceAsTheRoundingAmount(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_VERTICAL);

        $invoice = $this->invoice($order);

        self::assertSame(13.19, $order->getPrice()->getCalculatedTaxes()->getAmount());
        self::assertSame(82.6, $order->getPrice()->getTotalPrice());
        self::assertSame(13.19, $invoice['totalTaxAmount']);
        self::assertSame(82.59, $invoice['totalGrossAmount']);
        self::assertSame(0.01, $invoice['roundingAmount']);
    }

    public function testNetOrderSendsTheShopsUnitPricesAndTax(): void
    {
        $order = $this->order(CartPrice::TAX_STATE_NET, [
            $this->line('Widget', 3, 2.80, [new TaxRule(19.0)], CartPrice::TAX_STATE_NET),
            $this->line('Gadget', 7, 8.39, [new TaxRule(19.0)], CartPrice::TAX_STATE_NET),
        ], $this->price(2.25, [new TaxRule(19.0)], CartPrice::TAX_STATE_NET));

        $invoice = $this->invoice($order);

        // A net order holds the unit price it made the line total from.
        self::assertSame([
            [2.8, null, 8.4],
            [8.39, null, 58.73],
            [2.25, null, 2.25],
        ], array_map(static fn (array $line): array => [
            $line['unitPrice'],
            $line['priceBaseQuantity'] ?? null,
            $line['lineTotal'],
        ], $invoice['lines']));

        self::assertSame(13.19, $order->getPrice()->getCalculatedTaxes()->getAmount());
        self::assertSame(13.19, $invoice['totalTaxAmount']);
        self::assertSame(82.57, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    /**
     * A line priced under two rates, as Shopware prices a line whose tax rules
     * split its price: one invoice line per rate, each with that rate's share,
     * and each share's tax in that rate's breakdown.
     */
    public function testLineAtTwoRatesIsOneLinePerRate(): void
    {
        $order = $this->order(CartPrice::TAX_STATE_NET, [
            $this->line('Bundle', 2, 10.0, [new TaxRule(19.0, 60.0), new TaxRule(7.0, 40.0)], CartPrice::TAX_STATE_NET),
        ]);

        $invoice = $this->invoice($order);

        self::assertSame([
            ['Bundle', 19.0, 12.0],
            ['Bundle', 7.0, 8.0],
        ], array_map(static fn (array $line): array => [
            $line['description'],
            $line['vatRate'],
            $line['lineTotal'],
        ], $invoice['lines']));
        self::assertSame([[7.0, 8.0, 0.56], [19.0, 12.0, 2.28]], array_map(static fn (array $group): array => [
            $group['vatRate'],
            $group['taxableAmount'],
            $group['taxAmount'],
        ], $invoice['taxSummary']));
    }

    public function testBuyerWithNoNameIsRefused(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL, customer: $this->customer(null, '', ''));

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('buyer name');

        $this->invoice($order);
    }

    public function testZugferdSendsNoBuyerReferenceTheBuyerDidNotGive(): void
    {
        $invoice = $this->invoice($this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL));

        self::assertArrayNotHasKey('buyerReference', $invoice);
    }

    public function testXrechnungWithoutBuyerReferenceIsRefused(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('beliq_buyer_reference');

        $this->invoice($order, 'xrechnung');
    }

    public function testPeppolWithoutBuyerReferenceIsRefused(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('beliq_buyer_reference');

        $this->invoice($order, 'peppol-bis');
    }

    public function testMappedBuyerReferenceIsSent(): void
    {
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL);
        $order->setCustomFields(['beliq_buyer_reference' => self::LEITWEG_ID]);

        self::assertSame(self::LEITWEG_ID, $this->invoice($order, 'xrechnung')['buyerReference']);
    }

    /**
     * A promotion is a line below zero, spread over the rates of the goods it
     * discounts. An invoice line cannot carry a negative price (EN 16931 BR-27),
     * so the order is refused, naming the line.
     */
    public function testPromotionLineIsRefused(): void
    {
        $promotion = $this->line('Winter sale', 1, -5.0, [new TaxRule(19.0)], CartPrice::TAX_STATE_GROSS, LineItem::PROMOTION_LINE_ITEM_TYPE);
        $order = $this->grossOrder(SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL, extraLines: [$promotion]);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('"Winter sale"');

        $this->invoice($order);
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(OrderEntity $order, string $standard = 'zugferd'): array
    {
        $config = $this->config($standard);
        $source = (new OrderAdapter())->toSourceOrder($order, $config);
        $body = (new InvoiceMapper())->toGenerateBody($source, $config->standard, 'xml', $config->effectiveProfile());

        return $body['invoice'];
    }

    /**
     * @param list<OrderLineItemEntity> $extraLines
     */
    private function grossOrder(string $calculationType, ?OrderCustomerEntity $customer = null, array $extraLines = []): OrderEntity
    {
        $gross = CartPrice::TAX_STATE_GROSS;

        return $this->order($gross, [
            $this->line('Widget', 3, 3.33, [new TaxRule(19.0)], $gross),
            $this->line('Gadget', 7, 9.99, [new TaxRule(19.0)], $gross),
            ...$extraLines,
        ], $this->price(2.68, [new TaxRule(19.0)], $gross), $calculationType, $customer);
    }

    /**
     * @param list<OrderLineItemEntity> $lines
     */
    private function order(
        string $taxStatus,
        array $lines,
        ?CalculatedPrice $shipping = null,
        string $calculationType = SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
        ?OrderCustomerEntity $customer = null,
    ): OrderEntity {
        $shipping ??= new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());

        $currency = new CurrencyEntity();
        $currency->setUniqueIdentifier(Uuid::randomHex());
        $currency->setId(Uuid::randomHex());
        $currency->setIsoCode('EUR');

        $order = new OrderEntity();
        $order->setUniqueIdentifier(Uuid::randomHex());
        $order->setId(Uuid::randomHex());
        $order->setOrderNumber('SW10001');
        $order->setOrderDateTime(new \DateTimeImmutable('2026-12-23T10:00:00+00:00'));
        $order->setTaxStatus($taxStatus);
        $order->setCurrency($currency);
        $order->setLineItems(new OrderLineItemCollection($lines));
        $order->setOrderCustomer($customer ?? $this->customer('ACME GmbH', 'Ada', 'Byte'));
        $order->setBillingAddress($this->billing());
        $order->setShippingCosts($shipping);
        $order->setDeliveries($this->delivery($shipping));
        $order->setPrice($this->cartPrice($lines, $shipping, $taxStatus, $calculationType));

        return $order;
    }

    /**
     * The order's price as AmountCalculator::calculateGrossAmount and
     * calculateNetAmount make it (vendor/shopware/core/Checkout/Cart/Price/AmountCalculator.php),
     * at a total rounding of two decimals.
     *
     * @param list<OrderLineItemEntity> $lines
     */
    private function cartPrice(array $lines, CalculatedPrice $shipping, string $taxStatus, string $calculationType): CartPrice
    {
        $rounding = new CashRounding();
        $config = $this->rounding();
        $positions = new PriceCollection(array_map(static fn (OrderLineItemEntity $line): CalculatedPrice => $line->getPrice() ?? throw new \LogicException('unpriced line'), $lines));
        $all = $positions->merge(new PriceCollection([$shipping]));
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

    /**
     * @param list<TaxRule> $rules
     */
    private function line(string $label, int $quantity, float $unitPrice, array $rules, string $taxStatus, string $type = LineItem::PRODUCT_LINE_ITEM_TYPE): OrderLineItemEntity
    {
        $price = $this->price($unitPrice, $rules, $taxStatus, $quantity);

        $item = new OrderLineItemEntity();
        $item->setUniqueIdentifier(Uuid::randomHex());
        $item->setId(Uuid::randomHex());
        $item->setLabel($label);
        $item->setQuantity($quantity);
        $item->setType($type);
        $item->setUnitPrice($price->getUnitPrice());
        $item->setTotalPrice($price->getTotalPrice());
        $item->setPrice($price);

        return $item;
    }

    /**
     * @param list<TaxRule> $rules
     */
    private function price(float $unitPrice, array $rules, string $taxStatus, int $quantity = 1): CalculatedPrice
    {
        $definition = new QuantityPriceDefinition($unitPrice, new TaxRuleCollection($rules), $quantity);
        $calculator = $taxStatus === CartPrice::TAX_STATE_GROSS
            ? new GrossPriceCalculator(new TaxCalculator(), new CashRounding())
            : new NetPriceCalculator(new TaxCalculator(), new CashRounding());

        return $calculator->calculate($definition, $this->rounding());
    }

    private function rounding(): CashRoundingConfig
    {
        return new CashRoundingConfig(2, 0.01, true);
    }

    private function customer(?string $company, string $firstName, string $lastName): OrderCustomerEntity
    {
        $customer = new CustomerEntity();
        $customer->setUniqueIdentifier(Uuid::randomHex());
        $customer->setId(Uuid::randomHex());
        $customer->setAccountType(CustomerEntity::ACCOUNT_TYPE_BUSINESS);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setUniqueIdentifier(Uuid::randomHex());
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setEmail('buyer@acme.test');
        $orderCustomer->setFirstName($firstName);
        $orderCustomer->setLastName($lastName);
        $orderCustomer->setVatIds(['DE123456789']);
        $orderCustomer->setCustomerNumber('C-1001');
        if ($company !== null) {
            $orderCustomer->setCompany($company);
        }
        $orderCustomer->setCustomer($customer);

        return $orderCustomer;
    }

    private function billing(): OrderAddressEntity
    {
        $country = new CountryEntity();
        $country->setUniqueIdentifier(Uuid::randomHex());
        $country->setId(Uuid::randomHex());
        $country->setIso('DE');
        $country->setIsEu(true);

        $address = new OrderAddressEntity();
        $address->setUniqueIdentifier(Uuid::randomHex());
        $address->setId(Uuid::randomHex());
        $address->setStreet('Hauptstrasse 1');
        $address->setZipcode('10115');
        $address->setCity('Berlin');
        $address->setCountry($country);

        return $address;
    }

    private function delivery(CalculatedPrice $shipping): OrderDeliveryCollection
    {
        $method = new ShippingMethodEntity();
        $method->setUniqueIdentifier(Uuid::randomHex());
        $method->setId(Uuid::randomHex());
        $method->setTranslated(['name' => 'Standard']);

        $delivery = new OrderDeliveryEntity();
        $delivery->setUniqueIdentifier(Uuid::randomHex());
        $delivery->setId(Uuid::randomHex());
        $delivery->setShippingMethodId($method->getId());
        $delivery->setShippingMethod($method);
        $delivery->setShippingCosts($shipping);

        return new OrderDeliveryCollection([$delivery]);
    }

    private function config(string $standard): PluginConfig
    {
        return new PluginConfig(
            enabled: true,
            apiKey: 'test-key',
            baseUrl: 'https://api.beliq.eu',
            standard: $standard,
            profile: in_array($standard, ['zugferd', 'facturx'], true) ? 'en16931' : null,
            output: 'xml',
            businessOnly: true,
            triggerEvent: 'state_enter.order_transaction.state.paid',
            zeroRateCategory: 'Z',
            seller: new Party('Seller GmbH', new Address('Berlin', '10115', 'DE'), vatId: 'DE999999999'),
        );
    }
}
