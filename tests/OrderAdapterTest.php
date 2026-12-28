<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Config\PluginConfig;
use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Invoice\Address;
use Beliq\Shopware\Invoice\ExemptionReason;
use Beliq\Shopware\Invoice\Party;
use Beliq\Shopware\Invoice\PaymentMeans;
use Beliq\Shopware\Service\InvoiceMapper;
use Beliq\Shopware\Service\OrderAdapter;
use Beliq\Shopware\Tests\Support\OrderPrice;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;

final class OrderAdapterTest extends TestCase
{
    private OrderAdapter $adapter;

    protected function setUp(): void
    {
        $this->adapter = new OrderAdapter();
    }

    public function testGrossBusinessOrderIsConvertedToNet(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_GROSS,
            lines: [
                // 2 x 119 gross at 19% => net 200, unit net 100.
                $this->line('Widget', 2, 238.0, [[38.0, 19.0, 238.0]], 'SW-1'),
            ],
            customer: $this->customer('buyer@acme.test', 'Ada', 'Byte', 'ACME GmbH', ['DE123456789'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('Hauptstrasse 1', '10115', 'Berlin', 'DE', 'ACME GmbH'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('SW10001', $source->number);
        self::assertSame('2026-06-30', $source->issueDate);
        self::assertSame('EUR', $source->currencyCode);
        self::assertSame('Z', $source->zeroRateCategory);

        self::assertSame('ACME GmbH', $source->buyer->name);
        self::assertSame('DE123456789', $source->buyer->vatId);
        self::assertSame('buyer@acme.test', $source->buyer->email);
        self::assertSame('Ada Byte', $source->buyer->contactName);
        self::assertSame('Berlin', $source->buyer->address->city);
        self::assertSame('10115', $source->buyer->address->postalCode);
        self::assertSame('DE', $source->buyer->address->countryCode);
        self::assertSame('Hauptstrasse 1', $source->buyer->address->street);
        self::assertTrue($this->adapter->buyerIsBusiness($order));

        self::assertCount(1, $source->lines);
        self::assertEqualsWithDelta(200.0, $source->lines[0]->lineNetTotal, 0.001);
        // A gross order stores a gross unit price, and no net one.
        self::assertNull($source->lines[0]->unitNetPrice);
        self::assertEqualsWithDelta(19.0, $source->lines[0]->vatRate, 0.001);
        self::assertSame('SW-1', $source->lines[0]->itemId);
        self::assertSame('Widget', $source->lines[0]->description);
    }

    public function testNetOrderPassesLineTotalsThrough(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [
                $this->line('Service', 1, 500.0, [[95.0, 19.0, 500.0]], 'SV-1'),
            ],
            customer: $this->customer('b@x.test', 'Max', 'Muster', 'X SARL', ['FR12345678901'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('Rue 2', '75001', 'Paris', 'FR', 'X SARL'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertEqualsWithDelta(500.0, $source->lines[0]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(500.0, $source->lines[0]->unitNetPrice, 0.001);
        self::assertEqualsWithDelta(19.0, $source->lines[0]->vatRate, 0.001);
    }

    /**
     * Shopware records that no VAT was charged, not why. The merchant states the
     * category for an order to a business in another EU country, and every line
     * and the shipping take it at 0%, whatever tax component Shopware kept.
     */
    public function testTaxFreeOrderToAnEuBusinessTakesTheStatedCategory(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);

        $source = $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE', nonEu: 'G'));

        self::assertCount(2, $source->lines);
        foreach ($source->lines as $line) {
            self::assertSame('AE', $line->vatCategoryCode);
            self::assertSame(0.0, $line->vatRate);
        }
        self::assertEqualsWithDelta(300.0, $source->lines[0]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(100.0, $source->lines[0]->unitNetPrice, 0.001);
        self::assertSame('Standard', $source->lines[1]->description);
        self::assertEqualsWithDelta(10.0, $source->lines[1]->lineNetTotal, 0.001);
    }

    public function testTaxFreeOrderOutsideTheEuTakesTheStatedCategory(): void
    {
        $order = $this->taxFreeOrder([$this->address('Bahnhofstr 3', '8001', 'Zurich', 'CH', 'Overseas Inc')], vatIds: []);

        $source = $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE', nonEu: 'G'));

        self::assertSame(['G', 'G'], array_map(static fn ($line) => $line->vatCategoryCode, $source->lines));
    }

    public function testATaxFreeOrderGoesThroughTheMapperAsOneZeroTaxGroup(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);
        $config = $this->config(euBusiness: 'AE', reasons: ['AE' => new ExemptionReason('VATEX-EU-AE', 'Reverse charge')]);

        $invoice = (new InvoiceMapper())->toGenerateBody($this->adapter->toSourceOrder($order, $config), 'xrechnung')['invoice'];

        self::assertSame([[
            'vatCategoryCode' => 'AE',
            'vatRate' => 0.0,
            'taxableAmount' => 310.0,
            'taxAmount' => 0.0,
            'exemptionReasonCode' => 'VATEX-EU-AE',
            'exemptionReasonText' => 'Reverse charge',
        ]], $invoice['taxSummary']);
        self::assertSame(310.0, $invoice['totalGrossAmount']);
    }

    /**
     * An invoice in category K needs the actual delivery date (BT-72, BR-IC-11)
     * and the deliver-to country (BT-80, BR-IC-12). The date is the day the
     * delivery was set to shipped.
     */
    public function testATaxFreeOrderInCategoryKCarriesTheShippedDayAndTheShippingCountry(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);
        $config = $this->config(euBusiness: 'K', reasons: ['K' => new ExemptionReason('VATEX-EU-IC', 'Intra-community supply')]);

        $source = $this->adapter->toSourceOrder($order, $config, $this->shippedOn($order, [['2026-07-02']]));

        self::assertSame(['K', 'K'], array_map(static fn ($line) => $line->vatCategoryCode, $source->lines));
        self::assertSame('2026-07-02', $source->deliveryDate);
        self::assertSame('AT', $source->deliverToCountryCode);

        $invoice = (new InvoiceMapper())->toGenerateBody($source, 'xrechnung')['invoice'];
        self::assertSame(['date' => '2026-07-02', 'address' => ['countryCode' => 'AT']], $invoice['delivery']);
        self::assertSame([[
            'vatCategoryCode' => 'K',
            'vatRate' => 0.0,
            'taxableAmount' => 310.0,
            'taxAmount' => 0.0,
            'exemptionReasonCode' => 'VATEX-EU-IC',
            'exemptionReasonText' => 'Intra-community supply',
        ]], $invoice['taxSummary']);
    }

    public function testTwoDeliveriesShippedOnOneDayGiveThatDay(): void
    {
        $austria = $this->austria();
        $order = $this->taxFreeOrder([$austria, $austria]);

        $source = $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'K'), $this->shippedOn($order, [['2026-07-02'], ['2026-07-02']]));

        self::assertSame('2026-07-02', $source->deliveryDate);
    }

    public function testAnOrderInAnotherCategoryReadsNoShippedDates(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);
        $unread = static function (array $ids): array {
            throw new \LogicException('shipped dates read');
        };

        $source = $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE'), $unread);

        self::assertNull($source->deliveryDate);
        self::assertNull($source->deliverToCountryCode);
    }

    /**
     * @return iterable<string, array{0: list<list<string>>, 1: string}>
     */
    public static function categoryKOrdersWithNoOneShippedDay(): iterable
    {
        $notShipped = 'Order SW10001 is in VAT category K, which needs the actual delivery date (BT-72, BR-IC-11), and a delivery of the order was never set to shipped. Set it to shipped, then generate the invoice again.';
        $severalDays = 'Order SW10001 is in VAT category K, which needs one actual delivery date (BT-72, BR-IC-11), and its deliveries were set to shipped on more than one day, so the plugin cannot tell which date applies.';

        yield 'not shipped' => [[[]], $notShipped];
        yield 'one of two deliveries not shipped' => [[['2026-07-02'], []], $notShipped];
        yield 'two deliveries shipped on two days' => [[['2026-07-02'], ['2026-07-03']], $severalDays];
        yield 'two deliveries, the later shipping of one on another day' => [[['2026-07-02'], ['2026-07-01', '2026-07-03']], $severalDays];
    }

    /** Shopware moves a delivery from shipped to shipped again only through a cancel and a reopen. */
    public function testADeliveryShippedAgainTakesTheLaterDay(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);

        $source = $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'K'), $this->shippedOn($order, [['2026-07-09', '2026-07-02']]));

        self::assertSame('2026-07-09', $source->deliveryDate);
    }

    /**
     * @param list<list<string>> $days
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('categoryKOrdersWithNoOneShippedDay')]
    public function testCategoryKStopsWithoutOneShippedDay(array $days, string $message): void
    {
        $order = $this->taxFreeOrder(array_fill(0, count($days), $this->austria()));

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage($message);
        $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'K'), $this->shippedOn($order, $days));
    }

    public function testCategoryKWithNoShippedDatesGivenStops(): void
    {
        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('was never set to shipped');
        $this->adapter->toSourceOrder($this->taxFreeOrder([$this->austria()]), $this->config(euBusiness: 'K'));
    }

    public function testATaxFreeOrderToAnEuBusinessStopsWhenNoCategoryIsSet(): void
    {
        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Shopware marked order SW10001 as tax free, and it ships to a business in another EU country. Choose the VAT category for such orders in "Tax-free orders to businesses in other EU countries", then generate the invoice again.');
        $this->adapter->toSourceOrder($this->taxFreeOrder([$this->austria()]), $this->config(nonEu: 'G'));
    }

    public function testATaxFreeOrderOutsideTheEuStopsWhenNoCategoryIsSet(): void
    {
        $order = $this->taxFreeOrder([$this->address('Bahnhofstr 3', '8001', 'Zurich', 'CH', 'Overseas Inc')]);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('it ships outside the EU. Choose the VAT category for such orders in "Tax-free orders outside the EU"');
        $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE'));
    }

    /**
     * The settings name a category only for the two destinations. Any other
     * tax-free order does not say which category applies.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>, 2: string}>
     */
    public static function taxFreeOrdersWithNoStatedCategory(): iterable
    {
        yield 'shipped within the seller\'s country' => [['DE'], ['DE123456789'], 'it ships within the seller\'s country'];
        yield 'an EU buyer with no VAT ID' => [['AT'], [], 'it ships to another EU country to a buyer with no VAT ID'];
        yield 'a delivery with no shipping address' => [[], ['ATU12345678'], 'its deliveries name no one shipping country'];
        yield 'two shipping countries' => [['AT', 'FR'], ['ATU12345678'], 'its deliveries name no one shipping country'];
    }

    /**
     * @param list<string> $countries
     * @param list<string> $vatIds
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('taxFreeOrdersWithNoStatedCategory')]
    public function testOtherTaxFreeOrdersStop(array $countries, array $vatIds, string $cause): void
    {
        $order = $this->taxFreeOrder(
            array_map(fn (string $iso) => $this->address('Street 1', '1000', 'City', $iso, 'Kaeufer GmbH', isEu: true), $countries),
            $vatIds,
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Shopware marked order SW10001 as tax free, and ' . $cause . ', so the plugin cannot tell which VAT category applies and generates no e-invoice for the order.');
        $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE', nonEu: 'G'));
    }

    /** A cart of digital products only: Shopware creates no delivery for it. */
    public function testATaxFreeOrderWithNoDeliveryStops(): void
    {
        $order = $this->taxFreeOrder([$this->austria()]);
        $order->setShippingCosts($this->shipping(0.0, []));
        $order->setDeliveries(new OrderDeliveryCollection());

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Shopware marked order SW10001 as tax free, and it has no delivery to name its shipping country, so the plugin cannot tell');
        $this->adapter->toSourceOrder($order, $this->config(euBusiness: 'AE', nonEu: 'G'));
    }

    /**
     * The failure field keeps 255 characters (RetrySchedule). An order without a
     * number is named by its 32-character id.
     */
    public function testEveryTaxFreeStopFitsTheFailureField(): void
    {
        $orders = [
            [$this->taxFreeOrder([$this->austria()]), $this->config(), null],
            [$this->taxFreeOrder([$this->address('Bahnhofstr 3', '8001', 'Zurich', 'CH', null)]), $this->config(), null],
        ];
        foreach (self::taxFreeOrdersWithNoStatedCategory() as [$countries, $vatIds]) {
            $orders[] = [
                $this->taxFreeOrder(array_map(fn (string $iso) => $this->address('Street 1', '1000', 'City', $iso, null, isEu: true), $countries), $vatIds),
                $this->config(euBusiness: 'AE', nonEu: 'G'),
                null,
            ];
        }

        $noDelivery = $this->taxFreeOrder([$this->austria()]);
        $noDelivery->setDeliveries(new OrderDeliveryCollection());
        $orders[] = [$noDelivery, $this->config(euBusiness: 'AE'), null];

        foreach (self::categoryKOrdersWithNoOneShippedDay() as [$days]) {
            $order = $this->taxFreeOrder(array_fill(0, count($days), $this->austria()));
            $orders[] = [$order, $this->config(euBusiness: 'K'), $this->shippedOn($order, $days)];
        }

        foreach ($orders as [$order, $config, $shippedDates]) {
            $order->setOrderNumber(str_repeat('9', 32));
            try {
                $this->adapter->toSourceOrder($order, $config, $shippedDates);
                self::fail('no exception');
            } catch (MissingOrderDataException $e) {
                self::assertLessThanOrEqual(255, mb_strlen($e->getMessage()), $e->getMessage());
            }
        }
    }

    /**
     * Shipping lives on the order, not among its line items. Before it was read,
     * the invoice left it out and understated what the customer paid.
     */
    public function testShippingOnAGrossOrderBecomesANetLine(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_GROSS,
            // 4.95 gross at 19% => tax 0.79, net 4.16.
            $this->shipping(4.95, [[0.79, 19.0, 4.95]]),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertCount(2, $source->lines);
        $shipping = $source->lines[1];
        self::assertSame('Standard', $shipping->description);
        self::assertEqualsWithDelta(1.0, $shipping->quantity, 0.001);
        self::assertEqualsWithDelta(4.16, $shipping->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(19.0, $shipping->vatRate, 0.001);
    }

    /**
     * A shipping method on tax type `auto` spreads its tax across the cart's
     * rates. One line at a single rate would put part of it in the wrong group.
     */
    public function testProportionallyTaxedShippingSplitsIntoOneLinePerRate(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_GROSS,
            // 10.00 gross split 60/40: 6.00 at 19% (tax 0.96), 4.00 at 7% (tax 0.26).
            $this->shipping(10.0, [[0.96, 19.0, 6.0], [0.26, 7.0, 4.0]]),
        );

        $shipping = array_slice($this->adapter->toSourceOrder($order, $this->config())->lines, 1);

        self::assertCount(2, $shipping);
        self::assertEqualsWithDelta(5.04, $shipping[0]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(19.0, $shipping[0]->vatRate, 0.001);
        self::assertEqualsWithDelta(3.74, $shipping[1]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(7.0, $shipping[1]->vatRate, 0.001);
    }

    public function testShippingOnANetOrderPassesThrough(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_NET,
            $this->shipping(5.0, [[0.95, 19.0, 5.0]]),
        );

        $shipping = $this->adapter->toSourceOrder($order, $this->config())->lines[1];

        self::assertEqualsWithDelta(5.0, $shipping->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(19.0, $shipping->vatRate, 0.001);
    }

    public function testFreeShippingAddsNoLine(): void
    {
        $order = $this->businessOrder(CartPrice::TAX_STATE_GROSS, $this->shipping(0.0, []));

        self::assertCount(1, $this->adapter->toSourceOrder($order, $this->config())->lines);
    }

    /**
     * Free shipping adds no line, so an order without a delivery still converts.
     */
    public function testFreeShippingNeedsNoShippingMethod(): void
    {
        $order = $this->businessOrder(CartPrice::TAX_STATE_GROSS, $this->shipping(0.0, []), shippingMethods: []);

        self::assertCount(1, $this->adapter->toSourceOrder($order, $this->config())->lines);
    }

    /**
     * Every shipping line of a split charge carries the one method's name.
     */
    public function testEveryLineOfASplitShippingChargeTakesTheMethodName(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_GROSS,
            $this->shipping(10.0, [[0.96, 19.0, 6.0], [0.26, 7.0, 4.0]]),
            shippingMethods: ['Express', 'Express'],
        );

        $shipping = array_slice($this->adapter->toSourceOrder($order, $this->config())->lines, 1);

        self::assertSame(['Express', 'Express'], array_map(static fn ($line) => $line->description, $shipping));
    }

    /**
     * A free delivery carries none of the shipping costs, so its method does not
     * name the line and does not count as a second method.
     */
    public function testAFreeDeliveryUnderAnotherMethodDoesNotNameTheLine(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_GROSS,
            $this->shipping(4.95, [[0.79, 19.0, 4.95]]),
            shippingMethods: ['Express'],
            freeShippingMethods: ['Pickup'],
        );

        self::assertSame('Express', $this->adapter->toSourceOrder($order, $this->config())->lines[1]->description);
    }

    public function testShippingWithoutADeliveryStops(): void
    {
        $order = $this->businessOrder(CartPrice::TAX_STATE_GROSS, $this->shipping(4.95, [[0.79, 19.0, 4.95]]), shippingMethods: []);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order SW10001 has shipping costs but no delivery that carries them');
        $this->adapter->toSourceOrder($order, $this->config());
    }

    public function testShippingWhoseMethodHasNoNameStops(): void
    {
        $order = $this->businessOrder(CartPrice::TAX_STATE_GROSS, $this->shipping(4.95, [[0.79, 19.0, 4.95]]), shippingMethods: ['Standard', null]);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('whose shipping method has no name');
        $this->adapter->toSourceOrder($order, $this->config());
    }

    public function testShippingAcrossDifferentMethodsStops(): void
    {
        $order = $this->businessOrder(CartPrice::TAX_STATE_GROSS, $this->shipping(4.95, [[0.79, 19.0, 4.95]]), shippingMethods: ['Standard', 'Express']);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('different shipping methods');
        $this->adapter->toSourceOrder($order, $this->config());
    }

    /**
     * The claim the fix exists for: the invoice's gross total is what the
     * customer paid, products plus shipping.
     */
    public function testInvoiceGrossTotalIncludesShipping(): void
    {
        $order = $this->businessOrder(
            CartPrice::TAX_STATE_GROSS,
            $this->shipping(4.95, [[0.79, 19.0, 4.95]]),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());
        $invoice = (new InvoiceMapper())->toGenerateBody($source, 'xrechnung')['invoice'];

        // 238.00 for the widget plus 4.95 shipping.
        self::assertEqualsWithDelta(242.95, $invoice['totalGrossAmount'], 0.001);
        self::assertEqualsWithDelta(204.16, $invoice['totalNetAmount'], 0.001);
    }

    public function testPrivateConsumerIsNotFlaggedBusiness(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_GROSS,
            lines: [
                $this->line('Book', 1, 21.4, [[1.4, 7.0, 21.4]], 'BK-1'),
            ],
            customer: $this->customer('jane@home.test', 'Jane', 'Roe', null, [], CustomerEntity::ACCOUNT_TYPE_PRIVATE),
            billing: $this->address('Wohnweg 4', '20095', 'Hamburg', 'DE', null),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('Jane Roe', $source->buyer->name);
        self::assertNull($source->buyer->vatId);
        self::assertNull($source->buyer->contactName);
        self::assertFalse($this->adapter->buyerIsBusiness($order));
        self::assertEqualsWithDelta(20.0, $source->lines[0]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(7.0, $source->lines[0]->vatRate, 0.001);
    }

    public function testCompanyWithoutVatIdStillCountsAsBusiness(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_GROSS,
            lines: [$this->line('Item', 1, 119.0, [[19.0, 19.0, 119.0]], 'I-1')],
            customer: $this->customer('k@co.test', 'Kim', 'Lee', 'Kim Trading', [], CustomerEntity::ACCOUNT_TYPE_PRIVATE),
            billing: $this->address('Str 5', '50667', 'Koeln', 'DE', 'Kim Trading'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('Kim Trading', $source->buyer->name);
        self::assertNull($source->buyer->vatId);
        self::assertTrue($this->adapter->buyerIsBusiness($order));
    }

    public function testContainerLineItemIsSkipped(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_GROSS,
            lines: [
                $this->line('Bundle', 1, 119.0, [[19.0, 19.0, 119.0]], 'B-1', LineItem::CONTAINER_LINE_ITEM),
                $this->line('Part', 1, 119.0, [[19.0, 19.0, 119.0]], 'P-1'),
            ],
            customer: $this->customer('d@x.test', 'D', 'E', 'Co', ['DE9'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 6', '1', 'C', 'DE', 'Co'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertCount(1, $source->lines);
        self::assertSame('P-1', $source->lines[0]->itemId);
    }

    public function testMixedRateLinesKeepTheirOwnRates(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_GROSS,
            lines: [
                $this->line('Standard', 1, 119.0, [[19.0, 19.0, 119.0]], 'S-1'),
                $this->line('Reduced', 1, 107.0, [[7.0, 7.0, 107.0]], 'R-1'),
            ],
            customer: $this->customer('m@x.test', 'M', 'X', 'MX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 7', '1', 'C', 'DE', 'MX'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertCount(2, $source->lines);
        self::assertEqualsWithDelta(100.0, $source->lines[0]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(19.0, $source->lines[0]->vatRate, 0.001);
        self::assertEqualsWithDelta(100.0, $source->lines[1]->lineNetTotal, 0.001);
        self::assertEqualsWithDelta(7.0, $source->lines[1]->vatRate, 0.001);
    }

    public function testBuyerReferenceComesFromLeitwegCustomField(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@ba.test', 'B', 'A', 'Behoerde', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS, 'C-9001'),
            billing: $this->address('Amtsweg 1', '10115', 'Berlin', 'DE', 'Behoerde'),
            customFields: ['beliq_buyer_reference' => '04011000-12345-67'],
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('04011000-12345-67', $source->buyerReference);
    }

    /**
     * The customer number and the order number are the seller's references,
     * not one the buyer gave, so neither stands in for the buyer reference.
     */
    public function testWithoutTheCustomFieldNoBuyerReferenceIsSent(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@x.test', 'B', 'X', 'BX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS, 'C-9001'),
            billing: $this->address('S 1', '10115', 'Berlin', 'DE', 'BX'),
            customFields: ['beliq_buyer_reference' => '  '],
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertNull($source->buyerReference);
    }

    public function testTheExtendedProfileIsRefusedNamingTheSetting(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@x.test', 'B', 'X', 'BX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 1', '10115', 'Berlin', 'DE', 'BX'),
        );

        try {
            $this->adapter->toSourceOrder($order, $this->config(profile: 'extended'));
            self::fail('An order under the profile Extended got an invoice.');
        } catch (MissingOrderDataException $e) {
            self::assertStringStartsWith('Order SW10001 is under the profile Extended, no longer offered', $e->getMessage());
            // The description is cut at 255 characters, and the end says what to do.
            self::assertStringEndsWith('under "Profile" and save, then generate the invoice again.', $e->getMessage());
            self::assertLessThanOrEqual(255, mb_strlen($e->getMessage()));
        }
    }

    public function testAStoredExtendedProfileIsNoRefusalWhereTheStandardPinsItsOwn(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@x.test', 'B', 'X', 'BX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 1', '10115', 'Berlin', 'DE', 'BX'),
            customFields: ['beliq_buyer_reference' => '04011000-12345-67'],
        );

        $source = $this->adapter->toSourceOrder($order, $this->config(standard: 'xrechnung', profile: 'extended'));

        self::assertSame('SW10001', $source->number);
    }

    public function testPaymentMeansCarriesTheOrderNumberAsReference(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@x.test', 'B', 'X', 'BX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 1', '10115', 'Berlin', 'DE', 'BX'),
        );

        $config = $this->config(new PaymentMeans('58', 'DE89370400440532013000', 'COBADEFFXXX', 'Commerzbank'));
        $source = $this->adapter->toSourceOrder($order, $config);

        self::assertNotNull($source->paymentMeans);
        self::assertSame('58', $source->paymentMeans->typeCode);
        self::assertSame('DE89370400440532013000', $source->paymentMeans->iban);
        self::assertSame('COBADEFFXXX', $source->paymentMeans->bic);
        self::assertSame('Commerzbank', $source->paymentMeans->bankName);
        // The configured template carries no reference; the adapter injects the order number (BT-83).
        self::assertSame('SW10001', $source->paymentMeans->paymentReference);
    }

    public function testNoPaymentMeansWhenConfigHasNone(): void
    {
        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lines: [$this->line('Item', 1, 100.0, [[19.0, 19.0, 100.0]], 'I-1')],
            customer: $this->customer('b@x.test', 'B', 'X', 'BX', ['DE1'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 1', '10115', 'Berlin', 'DE', 'BX'),
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertNull($source->paymentMeans);
    }

    public function testALineWithoutACalculatedPriceIsRefused(): void
    {
        $item = new OrderLineItemEntity();
        $item->setUniqueIdentifier(Uuid::randomHex());
        $item->setId(Uuid::randomHex());
        $item->setLabel('Manual');
        $item->setQuantity(4);
        $item->setType(LineItem::CUSTOM_LINE_ITEM_TYPE);
        $item->setTotalPrice(40.0);

        $order = $this->order(
            taxStatus: CartPrice::TAX_STATE_NET,
            lineItems: new OrderLineItemCollection([$item]),
            customer: $this->customer('f@x.test', 'F', 'G', 'FG', ['DE2'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('S 8', '1', 'C', 'DE', 'FG'),
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order SW10001, line "Manual" has no calculated price, so its tax and VAT rate are unknown.');

        $this->adapter->toSourceOrder($order, $this->config());
    }

    /**
     * @param array<string, ExemptionReason> $reasons
     */
    private function config(
        ?PaymentMeans $paymentMeans = null,
        ?string $euBusiness = null,
        ?string $nonEu = null,
        array $reasons = [],
        string $standard = 'zugferd',
        string $profile = 'en16931',
    ): PluginConfig {
        return new PluginConfig(
            enabled: true,
            apiKey: 'test-key',
            baseUrl: 'https://api.beliq.eu',
            standard: $standard,
            profile: $profile,
            output: 'pdf',
            businessOnly: true,
            triggerEvent: 'state_enter.order_transaction.state.paid',
            zeroRateCategory: 'Z',
            seller: new Party('Seller GmbH', new Address('Berlin', '10115', 'DE'), vatId: 'DE999999999'),
            paymentMeans: $paymentMeans,
            exemptionReasons: $reasons,
            taxFreeEuBusinessCategory: $euBusiness,
            taxFreeNonEuCategory: $nonEu,
        );
    }

    /**
     * A company order Shopware marks tax free: three goods at 300 and shipping
     * at 10, the shipping with the 19% component Shopware can keep on it. One
     * charged delivery per shipping address, each to its own address.
     *
     * @param list<OrderAddressEntity> $shipTo
     * @param list<string> $vatIds
     */
    private function taxFreeOrder(array $shipTo, array $vatIds = ['ATU12345678']): OrderEntity
    {
        return $this->order(
            taxStatus: CartPrice::TAX_STATE_FREE,
            lines: [$this->line('Export good', 3, 300.0, [], 'EX-1')],
            customer: $this->customer('c@x.test', 'Jo', 'Doe', 'Kaeufer GmbH', $vatIds, CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $shipTo[0] ?? $this->austria(),
            shipping: $this->shipping(10.0, [[0.0, 19.0, 10.0]]),
            shippingMethods: array_fill(0, max(1, count($shipTo)), 'Standard'),
            shippingAddresses: $shipTo,
        );
    }

    /**
     * The shipped dates DeliveryShippedDates would read: $days[i] for the
     * order's delivery at index i.
     *
     * @param list<list<string>> $days
     */
    private function shippedOn(OrderEntity $order, array $days): \Closure
    {
        $byDelivery = [];
        foreach (array_values($order->getDeliveries()?->getElements() ?? []) as $i => $delivery) {
            $byDelivery[$delivery->getId()] = $days[$i] ?? [];
        }

        return static fn (array $ids): array => array_intersect_key($byDelivery, array_flip($ids));
    }

    private function austria(): OrderAddressEntity
    {
        return $this->address('Ring 1', '1010', 'Wien', 'AT', 'Kaeufer GmbH', isEu: true);
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: float}> $taxes tuples of (tax, rate, price)
     */
    private function line(
        string $label,
        int $quantity,
        float $totalPrice,
        array $taxes,
        string $productNumber,
        string $type = LineItem::PRODUCT_LINE_ITEM_TYPE,
    ): OrderLineItemEntity {
        $collection = new CalculatedTaxCollection();
        foreach ($taxes as $tax) {
            $collection->add(new CalculatedTax($tax[0], $tax[1], $tax[2]));
        }

        $item = new OrderLineItemEntity();
        $item->setUniqueIdentifier(Uuid::randomHex());
        $item->setId(Uuid::randomHex());
        $item->setLabel($label);
        $item->setQuantity($quantity);
        $item->setType($type);
        $item->setUnitPrice($quantity > 0 ? $totalPrice / $quantity : $totalPrice);
        $item->setTotalPrice($totalPrice);
        $item->setPayload(['productNumber' => $productNumber]);
        $item->setPrice(new CalculatedPrice(
            $quantity > 0 ? $totalPrice / $quantity : $totalPrice,
            $totalPrice,
            $collection,
            new TaxRuleCollection(),
            $quantity,
        ));

        return $item;
    }

    /**
     * @param list<string> $vatIds
     */
    private function customer(
        string $email,
        string $firstName,
        string $lastName,
        ?string $company,
        array $vatIds,
        string $accountType,
        ?string $customerNumber = null,
    ): OrderCustomerEntity {
        $customer = new CustomerEntity();
        $customer->setUniqueIdentifier(Uuid::randomHex());
        $customer->setId(Uuid::randomHex());
        $customer->setAccountType($accountType);

        $orderCustomer = new OrderCustomerEntity();
        $orderCustomer->setUniqueIdentifier(Uuid::randomHex());
        $orderCustomer->setId(Uuid::randomHex());
        $orderCustomer->setEmail($email);
        $orderCustomer->setFirstName($firstName);
        $orderCustomer->setLastName($lastName);
        $orderCustomer->setVatIds($vatIds);
        if ($company !== null) {
            $orderCustomer->setCompany($company);
        }
        if ($customerNumber !== null) {
            $orderCustomer->setCustomerNumber($customerNumber);
        }
        $orderCustomer->setCustomer($customer);

        return $orderCustomer;
    }

    private function address(
        string $street,
        string $zipcode,
        string $city,
        string $countryIso,
        ?string $company,
        bool $isEu = false,
    ): OrderAddressEntity {
        $country = new CountryEntity();
        $country->setUniqueIdentifier(Uuid::randomHex());
        $country->setId(Uuid::randomHex());
        $country->setIso($countryIso);
        $country->setIsEu($isEu);

        $address = new OrderAddressEntity();
        $address->setUniqueIdentifier(Uuid::randomHex());
        $address->setId(Uuid::randomHex());
        $address->setStreet($street);
        $address->setZipcode($zipcode);
        $address->setCity($city);
        $address->setCountry($country);
        if ($company !== null) {
            $address->setCompany($company);
        }

        return $address;
    }

    /**
     * @param list<string|null> $shippingMethods
     * @param list<string> $freeShippingMethods
     */
    private function businessOrder(string $taxStatus, CalculatedPrice $shipping, array $shippingMethods = ['Standard'], array $freeShippingMethods = []): OrderEntity
    {
        // Two widgets at 100 net / 119 gross each, in the order's own tax status.
        $widget = match ($taxStatus) {
            CartPrice::TAX_STATE_GROSS => $this->line('Widget', 2, 238.0, [[38.0, 19.0, 238.0]], 'SW-1'),
            CartPrice::TAX_STATE_NET => $this->line('Widget', 2, 200.0, [[38.0, 19.0, 200.0]], 'SW-1'),
            default => $this->line('Widget', 2, 200.0, [], 'SW-1'),
        };

        return $this->order(
            taxStatus: $taxStatus,
            lines: [$widget],
            customer: $this->customer('buyer@acme.test', 'Ada', 'Byte', 'ACME GmbH', ['DE123456789'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            billing: $this->address('Hauptstrasse 1', '10115', 'Berlin', 'DE', 'ACME GmbH'),
            shipping: $shipping,
            shippingMethods: $shippingMethods,
            freeShippingMethods: $freeShippingMethods,
        );
    }

    /**
     * @param list<array{0: float, 1: float, 2: float}> $taxes tax, rate, price per component
     */
    private function shipping(float $total, array $taxes): CalculatedPrice
    {
        $collection = new CalculatedTaxCollection();
        foreach ($taxes as $tax) {
            $collection->add(new CalculatedTax($tax[0], $tax[1], $tax[2]));
        }

        return new CalculatedPrice($total, $total, $collection, new TaxRuleCollection());
    }

    /**
     * One delivery per entry of $methodNames, each carrying the shipping costs,
     * and one free delivery per entry of $freeMethods. A method's name is the
     * loaded language's, as the DAL puts it in `translated`; null stands for a
     * method that has no name. The charged delivery at index i ships to
     * $shippingAddresses[i], when there is one.
     *
     * @param list<string|null> $methodNames
     * @param list<string> $freeMethods
     * @param list<OrderAddressEntity> $shippingAddresses
     */
    private function deliveries(array $methodNames, CalculatedPrice $charged, array $freeMethods = [], array $shippingAddresses = []): OrderDeliveryCollection
    {
        $free = $this->shipping(0.0, []);
        $deliveries = new OrderDeliveryCollection();
        foreach ([...array_map(static fn ($name) => [$name, $charged], $methodNames), ...array_map(static fn ($name) => [$name, $free], $freeMethods)] as [$name, $costs]) {
            $method = new ShippingMethodEntity();
            $method->setUniqueIdentifier(Uuid::randomHex());
            $method->setId(Uuid::randomHex());
            $method->setTranslated(['name' => $name]);

            $delivery = new OrderDeliveryEntity();
            $delivery->setUniqueIdentifier(Uuid::randomHex());
            $delivery->setId(Uuid::randomHex());
            $delivery->setShippingMethodId($method->getId());
            $delivery->setShippingMethod($method);
            $delivery->setShippingCosts($costs);
            $address = $shippingAddresses[$deliveries->count()] ?? null;
            if ($address !== null) {
                $delivery->setShippingOrderAddress($address);
            }
            $deliveries->add($delivery);
        }

        return $deliveries;
    }

    /**
     * @param list<OrderLineItemEntity> $lines
     * @param list<string|null> $shippingMethods
     * @param list<string> $freeShippingMethods
     * @param list<OrderAddressEntity> $shippingAddresses
     */
    private function order(
        string $taxStatus,
        OrderCustomerEntity $customer,
        OrderAddressEntity $billing,
        array $lines = [],
        ?OrderLineItemCollection $lineItems = null,
        string $currency = 'EUR',
        ?array $customFields = null,
        ?CalculatedPrice $shipping = null,
        array $shippingMethods = ['Standard'],
        array $freeShippingMethods = [],
        array $shippingAddresses = [],
    ): OrderEntity {
        $currencyEntity = new CurrencyEntity();
        $currencyEntity->setUniqueIdentifier(Uuid::randomHex());
        $currencyEntity->setId(Uuid::randomHex());
        $currencyEntity->setIsoCode($currency);

        $order = new OrderEntity();
        $order->setUniqueIdentifier(Uuid::randomHex());
        $order->setId(Uuid::randomHex());
        $order->setOrderNumber('SW10001');
        $order->setOrderDateTime(new \DateTimeImmutable('2026-06-30T10:00:00+00:00'));
        $order->setTaxStatus($taxStatus);
        $order->setCurrency($currencyEntity);
        $order->setLineItems($lineItems ?? new OrderLineItemCollection($lines));
        $order->setOrderCustomer($customer);
        $order->setBillingAddress($billing);
        $order->setShippingCosts($shipping ?? $this->shipping(0.0, []));
        $order->setDeliveries($this->deliveries($shippingMethods, $order->getShippingCosts(), $freeShippingMethods, $shippingAddresses));
        if ($customFields !== null) {
            $order->setCustomFields($customFields);
        }
        $order->setItemRounding(new CashRoundingConfig(2, 0.01, true));
        $order->setTotalRounding(new CashRoundingConfig(2, 0.01, true));
        $order->setPrice(OrderPrice::of($order));

        return $order;
    }
}
