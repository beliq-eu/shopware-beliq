<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Invoice\Address;
use Beliq\Shopware\Invoice\ExemptionReason;
use Beliq\Shopware\Invoice\Party;
use Beliq\Shopware\Invoice\PaymentMeans;
use Beliq\Shopware\Invoice\RateTax;
use Beliq\Shopware\Invoice\SourceLine;
use Beliq\Shopware\Invoice\SourceOrder;
use Beliq\Shopware\Service\InvoiceMapper;
use PHPUnit\Framework\TestCase;

final class InvoiceMapperTest extends TestCase
{
    private InvoiceMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new InvoiceMapper();
    }

    public function testStandardRatedSingleLine(): void
    {
        $order = $this->order([
            new SourceLine('Consulting', 10.0, 1000.0, 19.0, 'HUR'),
        ]);

        $body = $this->mapper->toGenerateBody($order, 'xrechnung', 'xml');

        self::assertSame('xrechnung', $body['standard']);
        self::assertSame('xml', $body['output']);
        self::assertArrayNotHasKey('profile', $body);

        $invoice = $body['invoice'];
        self::assertSame('S', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('HUR', $invoice['lines'][0]['unitCode']);

        self::assertCount(1, $invoice['taxSummary']);
        self::assertSame('S', $invoice['taxSummary'][0]['vatCategoryCode']);
        self::assertEqualsWithDelta(1000.0, $invoice['taxSummary'][0]['taxableAmount'], 0.001);
        self::assertEqualsWithDelta(190.0, $invoice['taxSummary'][0]['taxAmount'], 0.001);

        self::assertEqualsWithDelta(1000.0, $invoice['totalNetAmount'], 0.001);
        self::assertEqualsWithDelta(190.0, $invoice['totalTaxAmount'], 0.001);
        self::assertEqualsWithDelta(1190.0, $invoice['totalGrossAmount'], 0.001);
    }

    public function testMixedRatesProduceTwoGroupsSortedByRate(): void
    {
        $order = $this->order([
            new SourceLine('Standard item', 1.0, 1000.0, 19.0),
            new SourceLine('Reduced item', 1.0, 100.0, 7.0),
        ]);

        $summary = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['taxSummary'];

        self::assertCount(2, $summary);
        // Sorted by category then rate ascending: 7% before 19%.
        self::assertEqualsWithDelta(7.0, $summary[0]['vatRate'], 0.001);
        self::assertEqualsWithDelta(7.0, $summary[0]['taxAmount'], 0.001);
        self::assertEqualsWithDelta(19.0, $summary[1]['vatRate'], 0.001);
        self::assertEqualsWithDelta(190.0, $summary[1]['taxAmount'], 0.001);
    }

    public function testTotalsAreConsistentAcrossGroups(): void
    {
        $order = $this->order([
            new SourceLine('Standard item', 1.0, 1000.0, 19.0),
            new SourceLine('Reduced item', 1.0, 100.0, 7.0),
        ]);

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertEqualsWithDelta(1100.0, $invoice['totalNetAmount'], 0.001);
        self::assertEqualsWithDelta(197.0, $invoice['totalTaxAmount'], 0.001);
        self::assertEqualsWithDelta(1297.0, $invoice['totalGrossAmount'], 0.001);
        // BR-CO-15: gross equals net plus tax.
        self::assertEqualsWithDelta(
            $invoice['totalNetAmount'] + $invoice['totalTaxAmount'],
            $invoice['totalGrossAmount'],
            0.001,
        );
    }

    public function testZeroRateUsesConfiguredCategory(): void
    {
        $order = $this->order(
            [new SourceLine('Zero-rated', 1.0, 500.0, 0.0)],
            ['zeroRateCategory' => 'Z'],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('Z', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('Z', $invoice['taxSummary'][0]['vatCategoryCode']);
        self::assertEqualsWithDelta(0.0, $invoice['taxSummary'][0]['taxAmount'], 0.001);
        self::assertEqualsWithDelta(500.0, $invoice['totalNetAmount'], 0.001);
        self::assertEqualsWithDelta(500.0, $invoice['totalGrossAmount'], 0.001);
    }

    public function testExemptBreakdownCarriesTheConfiguredReason(): void
    {
        $order = $this->order(
            [
                new SourceLine('Taxed', 1.0, 100.0, 19.0),
                new SourceLine('Exempt', 1.0, 500.0, 0.0),
            ],
            [
                'zeroRateCategory' => 'E',
                'exemptionReasons' => [
                    'E' => new ExemptionReason('VATEX-EU-132', 'Exempt under Article 132'),
                    'S' => new ExemptionReason('VATEX-EU-O', 'never sent'),
                ],
            ],
        );

        $summary = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['taxSummary'];

        self::assertSame('E', $summary[0]['vatCategoryCode']);
        self::assertSame('VATEX-EU-132', $summary[0]['exemptionReasonCode']);
        self::assertSame('Exempt under Article 132', $summary[0]['exemptionReasonText']);
        self::assertSame('S', $summary[1]['vatCategoryCode']);
        self::assertArrayNotHasKey('exemptionReasonCode', $summary[1]);
        self::assertArrayNotHasKey('exemptionReasonText', $summary[1]);
    }

    public function testAReasonWithOnlyATextSendsOnlyTheText(): void
    {
        $order = $this->order(
            [new SourceLine('Export', 1.0, 500.0, 0.0)],
            ['zeroRateCategory' => 'G', 'exemptionReasons' => ['G' => new ExemptionReason(null, 'Export outside the EU')]],
        );

        $summary = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['taxSummary'];

        self::assertSame('Export outside the EU', $summary[0]['exemptionReasonText']);
        self::assertArrayNotHasKey('exemptionReasonCode', $summary[0]);
    }

    public function testZeroRatedBreakdownNeverCarriesAReason(): void
    {
        $order = $this->order(
            [new SourceLine('Zero-rated', 1.0, 500.0, 0.0)],
            ['zeroRateCategory' => 'Z', 'exemptionReasons' => ['Z' => new ExemptionReason('VATEX-EU-132', 'x')]],
        );

        $summary = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['taxSummary'];

        self::assertArrayNotHasKey('exemptionReasonCode', $summary[0]);
        self::assertArrayNotHasKey('exemptionReasonText', $summary[0]);
    }

    public function testExemptLinesWithoutAReasonStopWithTheRuleNamed(): void
    {
        $order = $this->order(
            [new SourceLine('Exempt', 1.0, 500.0, 0.0)],
            ['zeroRateCategory' => 'E', 'exemptionReasons' => ['G' => new ExemptionReason('VATEX-EU-G')]],
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 has lines in VAT category E, which needs a VAT exemption reason code (BT-121) or text (BT-120) (BR-E-10).');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    /** The missing-reason message sends the merchant to the plugin settings, so each category needs one. */
    public function testEveryCategoryThatNeedsAReasonHasASetting(): void
    {
        $required = (new \ReflectionClassConstant(InvoiceMapper::class, 'REASON_REQUIRED'))->getValue();
        $settings = (new \ReflectionClassConstant(\Beliq\Shopware\Config\PluginConfigProvider::class, 'EXEMPTION_REASON_KEYS'))->getValue();
        self::assertIsArray($required);
        self::assertIsArray($settings);

        self::assertSame([], array_values(array_diff(array_keys($required), array_keys($settings))));
    }

    public function testTaxFreeCategoryReasonsAreSettings(): void
    {
        foreach (['AE' => 'BR-AE-10', 'K' => 'BR-IC-10', 'O' => 'BR-O-10'] as $category => $rule) {
            $order = $this->order(
                [new SourceLine('Tax-free line', 1.0, 500.0, 0.0, 'C62', $category)],
                ['sellerRegistrationId' => 'HRB 12345'],
            );
            try {
                $this->mapper->toGenerateBody($order, 'xrechnung');
                self::fail('no exception for ' . $category);
            } catch (MissingOrderDataException $e) {
                self::assertStringContainsString('(' . $rule . ')', $e->getMessage());
                self::assertStringContainsString('Set the exemption reason for category ' . $category . ' in the plugin settings', $e->getMessage());
            }
        }
    }

    /**
     * BR-O-02: an invoice with a line not subject to VAT carries no seller or
     * buyer VAT ID. BR-CO-26 then leaves the registration number to name the
     * seller.
     */
    public function testAnOutOfScopeInvoiceCarriesNoVatId(): void
    {
        $order = $this->order(
            [new SourceLine('Consulting', 1.0, 500.0, 0.0, 'C62', 'O')],
            [
                'buyerVatId' => 'CHE123456789',
                'sellerRegistrationId' => 'HRB 12345',
                'exemptionReasons' => ['O' => new ExemptionReason('VATEX-EU-O', 'Not subject to VAT')],
            ],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertArrayNotHasKey('vatId', $invoice['seller']);
        self::assertArrayNotHasKey('vatId', $invoice['buyer']);
        self::assertSame('HRB 12345', $invoice['seller']['registrationId']);
        self::assertSame('O', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('O', $invoice['taxSummary'][0]['vatCategoryCode']);
        self::assertSame('VATEX-EU-O', $invoice['taxSummary'][0]['exemptionReasonCode']);
        self::assertSame(0.0, $invoice['totalTaxAmount']);
    }

    public function testAnInvoiceInAnotherCategoryKeepsTheVatIds(): void
    {
        $order = $this->order(
            [new SourceLine('Service', 1.0, 500.0, 0.0, 'C62', 'AE')],
            ['buyerVatId' => 'ATU12345678', 'exemptionReasons' => ['AE' => new ExemptionReason('VATEX-EU-AE')]],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('DE123456789', $invoice['seller']['vatId']);
        self::assertSame('ATU12345678', $invoice['buyer']['vatId']);
    }

    public function testAnOutOfScopeInvoiceWithoutARegistrationNumberStops(): void
    {
        $order = $this->order(
            [new SourceLine('Consulting', 1.0, 500.0, 0.0, 'C62', 'O')],
            ['exemptionReasons' => ['O' => new ExemptionReason('VATEX-EU-O')]],
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 is in VAT category O, so the invoice carries no VAT ID (BR-O-02) and names the seller by its registration number (BT-30, BR-CO-26).');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testAnEmptyReasonCountsAsMissing(): void
    {
        $order = $this->order(
            [new SourceLine('Export', 1.0, 500.0, 0.0)],
            ['zeroRateCategory' => 'G', 'exemptionReasons' => ['G' => new ExemptionReason('', '')]],
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('(BR-G-10)');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testExplicitLineCategoryWins(): void
    {
        $order = $this->order(
            [new SourceLine('Reverse charge', 1.0, 500.0, 0.0, 'C62', 'AE')],
            ['exemptionReasons' => ['AE' => new ExemptionReason('VATEX-EU-AE')]],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('AE', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('AE', $invoice['taxSummary'][0]['vatCategoryCode']);
    }

    /**
     * The tax is the shop's own at each rate, not a tax worked out from the
     * nets: 16.81 at 19 % would be 3.19, and the shop holds 3.20, as it does
     * when it rounds the tax per line.
     */
    public function testTheShopsTaxIsSentAsItHoldsIt(): void
    {
        $order = $this->order(
            [new SourceLine('First', 1.0, 8.4, 19.0), new SourceLine('Second', 1.0, 8.41, 19.0)],
            ['rateTaxes' => [new RateTax(19.0, 3.2)], 'orderTotal' => 20.01],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame(16.81, $invoice['taxSummary'][0]['taxableAmount']);
        self::assertSame(3.2, $invoice['taxSummary'][0]['taxAmount']);
        self::assertSame(16.81, $invoice['totalNetAmount']);
        self::assertSame(3.2, $invoice['totalTaxAmount']);
        self::assertSame(20.01, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    /** BR-CO-16: the amount due is the gross plus the rounding amount (BT-114). */
    public function testTheOrderTotalsDifferenceIsTheRoundingAmount(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 1.0, 69.4, 19.0)],
            ['rateTaxes' => [new RateTax(19.0, 13.19)], 'orderTotal' => 82.6],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame(82.59, $invoice['totalGrossAmount']);
        self::assertSame(0.01, $invoice['roundingAmount']);
    }

    /** An order total not recalculated after an edit is no rounding. */
    public function testAGapLargerThanRoundingMakesIsRefused(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 2.0, 200.0, 19.0)],
            ['rateTaxes' => [new RateTax(19.0, 38.0)], 'orderTotal' => 119.0],
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 totals 119, and its lines and VAT add up to 238. The difference, -119, is more than rounding makes (at most 0.015 for this order)');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    /**
     * A total rounded to 0.05, as a Swiss shop rounds it, can be off by half
     * that on top of half a cent for the line and for the rate.
     */
    public function testACashRoundingWidensWhatRoundingMakes(): void
    {
        $lines = [new SourceLine('Item', 1.0, 69.4, 8.1)];
        $taxes = ['rateTaxes' => [new RateTax(8.1, 5.62)], 'orderTotal' => 75.05, 'totalRoundingInterval' => 0.05];

        self::assertSame(0.03, $this->mapper->toGenerateBody($this->order($lines, $taxes), 'xrechnung')['invoice']['roundingAmount']);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('The difference, 0.04, is more than rounding makes (at most 0.035 for this order)');
        $this->mapper->toGenerateBody($this->order($lines, ['orderTotal' => 75.06] + $taxes), 'xrechnung');
    }

    /** PEPPOL-EN16931-R120: the price states the line's net exactly. */
    public function testThePriceIsTheShopsUnitPriceOrTheNetForTheQuantity(): void
    {
        $order = $this->order(
            [
                new SourceLine('Net unit', 7.0, 58.73, 19.0, unitNetPrice: 8.39),
                new SourceLine('No unit', 7.0, 58.76, 19.0),
            ],
            ['rateTaxes' => [new RateTax(19.0, 22.33)]],
        );

        $lines = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['lines'];

        self::assertSame(8.39, $lines[0]['unitPrice']);
        self::assertArrayNotHasKey('priceBaseQuantity', $lines[0]);
        self::assertSame(58.76, $lines[1]['unitPrice']);
        self::assertSame(7.0, $lines[1]['priceBaseQuantity']);
        self::assertSame(58.76, $lines[1]['lineTotal']);
    }

    public function testARateWithNoTaxOfTheShopsIsRefused(): void
    {
        $order = $this->order([new SourceLine('Item', 1.0, 100.0, 19.0)], ['rateTaxes' => []]);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 has lines at 19 % VAT and no tax of the order at that rate.');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testATaxOfTheShopsAtNoLinesRateIsRefused(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 1.0, 100.0, 19.0)],
            ['rateTaxes' => [new RateTax(19.0, 19.0), new RateTax(7.0, 0.7)]],
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 holds tax at 7 % VAT, which none of its lines carries.');
        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testOptionalFieldsIncludedWhenSet(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 1.0, 100.0, 19.0)],
            [
                'dueDate' => '2026-02-14',
                'buyerReference' => 'BUYER-01',
                'orderReference' => 'ORDER-01',
                'note' => 'Thank you',
                'paymentTerms' => 'Net 30',
                'paymentMeans' => new PaymentMeans('58', 'DE89370400440532013000'),
            ],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('2026-02-14', $invoice['dueDate']);
        self::assertSame('BUYER-01', $invoice['buyerReference']);
        self::assertSame('ORDER-01', $invoice['orderReference']);
        self::assertSame('Thank you', $invoice['note']);
        self::assertSame('Net 30', $invoice['paymentTerms']);
        self::assertSame('58', $invoice['paymentMeans']['typeCode']);
        self::assertSame('DE89370400440532013000', $invoice['paymentMeans']['iban']);
    }

    public function testOptionalFieldsOmittedWhenAbsent(): void
    {
        $invoice = $this->mapper->toGenerateBody(
            $this->order([new SourceLine('Item', 1.0, 100.0, 19.0)]),
            'xrechnung',
        )['invoice'];

        self::assertArrayNotHasKey('dueDate', $invoice);
        self::assertArrayNotHasKey('buyerReference', $invoice);
        self::assertArrayNotHasKey('orderReference', $invoice);
        self::assertArrayNotHasKey('note', $invoice);
        self::assertArrayNotHasKey('paymentMeans', $invoice);
        self::assertArrayNotHasKey('paymentTerms', $invoice);
        self::assertArrayNotHasKey('delivery', $invoice);
    }

    /** BR-IC-11 and BR-IC-12: the actual delivery date (BT-72) and the deliver-to country (BT-80). */
    public function testTheDeliveryDateAndCountryAreSentAsTheDelivery(): void
    {
        $order = $this->order(
            [new SourceLine('Intra-community supply', 1.0, 500.0, 0.0, 'C62', 'K')],
            [
                'buyerVatId' => 'FR12345678901',
                'exemptionReasons' => ['K' => new ExemptionReason('VATEX-EU-IC', null)],
                'deliveryDate' => '2026-01-14',
                'deliverToCountryCode' => 'FR',
            ],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame(['date' => '2026-01-14', 'address' => ['countryCode' => 'FR']], $invoice['delivery']);
        self::assertSame('VATEX-EU-IC', $invoice['taxSummary'][0]['exemptionReasonCode']);
    }

    public function testAnEmptyDeliverToCountryIsNotSent(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 1.0, 100.0, 19.0)],
            ['deliveryDate' => '2026-01-14', 'deliverToCountryCode' => ''],
        );

        self::assertSame(['date' => '2026-01-14'], $this->mapper->toGenerateBody($order, 'xrechnung')['invoice']['delivery']);
    }

    public function testProfilePassedThroughWhenGiven(): void
    {
        $body = $this->mapper->toGenerateBody(
            $this->order([new SourceLine('Item', 1.0, 100.0, 19.0)]),
            'xrechnung',
            'xml',
            'en16931',
        );

        self::assertSame('en16931', $body['profile']);
    }

    public function testEmptyLinesThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mapper->toGenerateBody($this->order([]), 'xrechnung');
    }

    /**
     * @param list<SourceLine> $lines
     * @param array<string, mixed> $overrides
     */
    private function order(array $lines, array $overrides = []): SourceOrder
    {
        // Unless a test gives the shop's tax, each rate's is its nets times the
        // rate, which the round figures here make exact.
        $rateTaxes = $overrides['rateTaxes'] ?? null;
        if ($rateTaxes === null) {
            $nets = [];
            foreach ($lines as $line) {
                if ($line->vatRate > 0.0) {
                    $nets[(string) $line->vatRate][] = $line->lineNetTotal;
                }
            }
            $rateTaxes = array_map(
                static fn (string $rate, array $net): RateTax => new RateTax((float) $rate, array_sum($net) * (float) $rate / 100),
                array_keys($nets),
                $nets,
            );
        }
        $orderTotal = $overrides['orderTotal']
            ?? array_sum(array_map(static fn (SourceLine $line): float => $line->lineNetTotal, $lines))
            + array_sum(array_map(static fn (RateTax $tax): float => $tax->amount, $rateTaxes));

        $seller = new Party(
            'Seller GmbH',
            new Address('Berlin', '10115', 'DE', 'Hauptstrasse 1'),
            'DE123456789',
            registrationId: $overrides['sellerRegistrationId'] ?? null,
        );
        $buyer = new Party(
            'Buyer SARL',
            new Address('Paris', '75002', 'FR', 'Rue de la Paix 2'),
            $overrides['buyerVatId'] ?? null,
        );

        return new SourceOrder(
            number: 'INV-2026-001',
            issueDate: '2026-01-15',
            currencyCode: 'EUR',
            seller: $seller,
            buyer: $buyer,
            lines: $lines,
            rateTaxes: $rateTaxes,
            orderTotal: $orderTotal,
            priceDecimals: 2,
            totalRoundingInterval: $overrides['totalRoundingInterval'] ?? 0.01,
            dueDate: $overrides['dueDate'] ?? null,
            paymentMeans: $overrides['paymentMeans'] ?? null,
            paymentTerms: $overrides['paymentTerms'] ?? null,
            buyerReference: $overrides['buyerReference'] ?? null,
            orderReference: $overrides['orderReference'] ?? null,
            note: $overrides['note'] ?? null,
            zeroRateCategory: $overrides['zeroRateCategory'] ?? 'Z',
            exemptionReasons: $overrides['exemptionReasons'] ?? [],
            deliveryDate: $overrides['deliveryDate'] ?? null,
            deliverToCountryCode: $overrides['deliverToCountryCode'] ?? null,
        );
    }
}
