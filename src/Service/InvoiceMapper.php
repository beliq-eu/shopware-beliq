<?php declare(strict_types=1);

namespace Beliq\Shopware\Service;

use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Invoice\Decimal;
use Beliq\Shopware\Invoice\SourceLine;
use Beliq\Shopware\Invoice\SourceOrder;

/**
 * Turns a normalized SourceOrder into a beliq generate body. Every amount it
 * writes is a figure the shop holds, as the shop rounds it, or an exact sum or
 * difference of such figures (Decimal). It computes no tax and rounds nothing.
 *
 * Each VAT breakdown (BG-23) takes the shop's own tax at its rate as its tax
 * amount (BT-117), and the sum of its lines' nets as its taxable amount (BT-116,
 * BR-S-08). The document totals are the sums of the breakdowns (BR-CO-10,
 * BR-CO-14, BR-CO-15). Where the shop's order total differs from that gross,
 * because the shop computed its tax on the order's totals and not per line, or
 * rounded the total to a cash interval, the difference is the rounding amount
 * (BT-114), which EN 16931 adds to the gross to make the amount due (BR-CO-16).
 * A difference larger than rounding makes is no rounding, and the order is
 * refused.
 *
 * A VAT breakdown in a category that needs an exemption reason carries the
 * merchant's reason for that category. Standard rated (BR-S-10) and zero rated
 * (BR-Z-10) breakdowns must not carry one, so they never get it.
 *
 * An invoice with a line not subject to VAT (category O) carries no VAT ID of
 * the seller or the buyer (BR-O-02), so the seller is named by its legal
 * registration number (BT-30) alone (BR-CO-26).
 */
final class InvoiceMapper
{
    private const DEFAULT_STANDARD_CATEGORY = 'S';
    private const OUT_OF_SCOPE_CATEGORY = 'O';

    /**
     * The categories whose VAT breakdown needs an exemption reason code (BT-121)
     * or text (BT-120), each with the EN 16931 rule that requires it. The plugin
     * settings hold a reason for each (PluginConfigProvider).
     */
    private const REASON_REQUIRED = [
        'AE' => 'BR-AE-10',
        'E' => 'BR-E-10',
        'G' => 'BR-G-10',
        'K' => 'BR-IC-10',
        'O' => 'BR-O-10',
    ];

    /**
     * @return array<string, mixed> the JSON body for POST /v1/generate
     */
    public function toGenerateBody(
        SourceOrder $order,
        string $standard,
        string $output = 'xml',
        ?string $profile = null,
    ): array {
        if ($order->lines === []) {
            throw new \InvalidArgumentException('Cannot build an invoice with no lines.');
        }

        $lines = [];
        foreach ($order->lines as $line) {
            $lines[] = [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unitCode' => $line->unitCode,
                ...$this->price($line),
                'lineTotal' => $line->lineNetTotal,
                'vatRate' => $line->vatRate,
                'vatCategoryCode' => $this->deriveCategory($line, $order),
                ...($line->itemId !== null ? ['itemId' => $line->itemId] : []),
            ];
        }

        $seller = $order->seller->toArray();
        $buyer = $order->buyer->toArray();
        if (in_array(self::OUT_OF_SCOPE_CATEGORY, array_column($lines, 'vatCategoryCode'), true)) {
            unset($seller['vatId'], $buyer['vatId']);
            if (!isset($seller['registrationId'])) {
                throw MissingOrderDataException::outOfScopeSellerId($order->number);
            }
        }

        $taxSummary = $this->buildTaxSummary($order);

        $totalNet = Decimal::sum(...array_column($taxSummary, 'taxableAmount'));
        $totalTax = Decimal::sum(...array_column($taxSummary, 'taxAmount'));
        $totalGross = Decimal::sum($totalNet, $totalTax);
        $rounding = Decimal::sum($order->orderTotal, -$totalGross);
        $this->refuseAGapNoRoundingMakes($order, $totalGross, $rounding, $taxSummary);

        $invoice = [
            'number' => $order->number,
            'issueDate' => $order->issueDate,
            'currencyCode' => $order->currencyCode,
            'seller' => $seller,
            'buyer' => $buyer,
            'lines' => $lines,
            'taxSummary' => $taxSummary,
            'totalNetAmount' => $totalNet,
            'totalTaxAmount' => $totalTax,
            'totalGrossAmount' => $totalGross,
        ];

        if ($rounding !== 0.0) {
            $invoice['roundingAmount'] = $rounding;
        }

        if ($order->dueDate !== null) {
            $invoice['dueDate'] = $order->dueDate;
        }
        if ($order->buyerReference !== null && $order->buyerReference !== '') {
            $invoice['buyerReference'] = $order->buyerReference;
        }
        if ($order->orderReference !== null && $order->orderReference !== '') {
            $invoice['orderReference'] = $order->orderReference;
        }
        if ($order->note !== null && $order->note !== '') {
            $invoice['note'] = $order->note;
        }
        $delivery = array_filter([
            'date' => $order->deliveryDate,
            'address' => $order->deliverToCountryCode !== null && $order->deliverToCountryCode !== ''
                ? ['countryCode' => $order->deliverToCountryCode]
                : null,
        ], static fn ($value) => $value !== null && $value !== '');
        if ($delivery !== []) {
            $invoice['delivery'] = $delivery;
        }
        if ($order->paymentMeans !== null) {
            $invoice['paymentMeans'] = $order->paymentMeans->toArray();
        }
        if ($order->paymentTerms !== null && $order->paymentTerms !== '') {
            $invoice['paymentTerms'] = $order->paymentTerms;
        }

        $body = [
            'standard' => $standard,
            'output' => $output,
            'invoice' => $invoice,
        ];
        if ($profile !== null) {
            $body['profile'] = $profile;
        }

        return $body;
    }

    /**
     * A line taxed above 0% is standard rated: S is the UNCL 5305 code for the
     * standard rate, and BR-S-05 asks a rate above 0 for it. A 0% line takes the
     * order's configured zero-rate category. An explicit per-line category
     * always wins.
     */
    public function deriveCategory(SourceLine $line, SourceOrder $order): string
    {
        if ($line->vatCategoryCode !== null && $line->vatCategoryCode !== '') {
            return $line->vatCategoryCode;
        }

        return $line->vatRate > 0.0
            ? self::DEFAULT_STANDARD_CATEGORY
            : $order->zeroRateCategory;
    }

    /**
     * Each figure the shop rounded, each line's net and each rate's tax, is at
     * most half a minor unit off, and the order's total at most half its
     * rounding interval, so the rounding amount is at most their sum. A larger
     * gap between the order's total and its lines and VAT is something else,
     * and the invoice would show it as a rounding.
     *
     * @param list<array{vatCategoryCode: string, vatRate: float, taxableAmount: float, taxAmount: float, exemptionReasonCode?: string, exemptionReasonText?: string}> $taxSummary
     */
    private function refuseAGapNoRoundingMakes(SourceOrder $order, float $gross, float $rounding, array $taxSummary): void
    {
        $taxedRates = count(array_filter($taxSummary, static fn (array $group): bool => $group['vatRate'] > 0.0));
        $bound = Decimal::sum(
            $order->totalRoundingInterval / 2,
            ...array_fill(0, count($order->lines) + $taxedRates, 0.5 * 10 ** -$order->priceDecimals),
        );
        if (abs($rounding) <= $bound) {
            return;
        }

        throw MissingOrderDataException::totalOffItsItems(
            $order->number,
            Decimal::shortest($order->orderTotal),
            Decimal::shortest($gross),
            Decimal::shortest($rounding),
            Decimal::shortest($bound),
        );
    }

    /**
     * The line's price (BT-146). Where the shop holds the net unit price it made
     * the line's net from, that is the price, for one unit. Where it holds none,
     * the price is the line's net and the price base quantity (BT-149) the
     * line's quantity, the number of units the price applies to. Either way
     * BT-131 = BT-129 x BT-146 / BT-149 holds exactly (PEPPOL-EN16931-R120) with
     * no unit price divided out.
     *
     * @return array<string, float>
     */
    private function price(SourceLine $line): array
    {
        if ($line->unitNetPrice !== null) {
            return ['unitPrice' => $line->unitNetPrice];
        }

        return ['unitPrice' => $line->lineNetTotal, 'priceBaseQuantity' => $line->quantity];
    }

    /**
     * One breakdown per category and rate, sorted by category then rate. A rate
     * above 0 takes the shop's tax at that rate; a rate the lines carry with no
     * tax of the shop's, or a tax of the shop's at a rate no line carries, is an
     * order the invoice cannot state, and it is refused.
     *
     * @return list<array{vatCategoryCode: string, vatRate: float, taxableAmount: float, taxAmount: float, exemptionReasonCode?: string, exemptionReasonText?: string}>
     */
    private function buildTaxSummary(SourceOrder $order): array
    {
        $shopTax = [];
        foreach ($order->rateTaxes as $rateTax) {
            $rate = Decimal::shortest($rateTax->vatRate);
            $shopTax[$rate] = Decimal::sum($shopTax[$rate] ?? 0.0, $rateTax->amount);
        }

        /** @var array<string, array{vatCategoryCode: string, vatRate: float, nets: list<float>}> $groups */
        $groups = [];
        foreach ($order->lines as $line) {
            $category = $this->deriveCategory($line, $order);
            $key = $category . '@' . Decimal::shortest($line->vatRate);
            $groups[$key] ??= ['vatCategoryCode' => $category, 'vatRate' => $line->vatRate, 'nets' => []];
            $groups[$key]['nets'][] = $line->lineNetTotal;
        }

        uasort($groups, static function (array $a, array $b): int {
            return [$a['vatCategoryCode'], $a['vatRate']] <=> [$b['vatCategoryCode'], $b['vatRate']];
        });

        $summary = [];
        foreach ($groups as $group) {
            $rate = Decimal::shortest($group['vatRate']);
            if ($group['vatRate'] > 0.0 && !array_key_exists($rate, $shopTax)) {
                throw MissingOrderDataException::rateWithoutShopTax($order->number, $rate);
            }
            $summary[] = [
                'vatCategoryCode' => $group['vatCategoryCode'],
                'vatRate' => $group['vatRate'],
                'taxableAmount' => Decimal::sum(...$group['nets']),
                'taxAmount' => $group['vatRate'] > 0.0 ? $shopTax[$rate] : 0.0,
                ...$this->exemptionReason($group['vatCategoryCode'], $order),
            ];
            unset($shopTax[$rate]);
        }

        foreach ($shopTax as $rate => $amount) {
            if ($amount !== 0.0) {
                throw MissingOrderDataException::shopTaxWithoutLine($order->number, (string) $rate);
            }
        }

        return $summary;
    }

    /**
     * @return array{exemptionReasonCode?: string, exemptionReasonText?: string} the reason fields for a breakdown in this category
     */
    private function exemptionReason(string $category, SourceOrder $order): array
    {
        $rule = self::REASON_REQUIRED[$category] ?? null;
        if ($rule === null) {
            return [];
        }

        $reason = ($order->exemptionReasons[$category] ?? null)?->toArray() ?? [];
        if ($reason === []) {
            throw MissingOrderDataException::exemptionReason($order->number, $category, $rule);
        }

        return $reason;
    }
}
