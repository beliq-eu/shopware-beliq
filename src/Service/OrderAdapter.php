<?php declare(strict_types=1);

namespace Beliq\Shopware\Service;

use Beliq\Shopware\Config\PluginConfig;
use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Invoice\Address;
use Beliq\Shopware\Invoice\Decimal;
use Beliq\Shopware\Invoice\Party;
use Beliq\Shopware\Invoice\RateTax;
use Beliq\Shopware\Invoice\SourceLine;
use Beliq\Shopware\Invoice\SourceOrder;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\Country\CountryEntity;

/**
 * Extracts a normalized SourceOrder from a Shopware OrderEntity. This is the
 * Shopware-specific half of the plugin; everything downstream (the mapper, the
 * client) is platform-agnostic.
 *
 * Shopware keeps shipping on the order rather than among its line items, so it is
 * added as its own line; without it the invoice understates what the customer paid.
 * The line is named by the order's shipping method, in the language the order was
 * loaded in. The method's current name is read, so a method renamed after the
 * order gives the new name on a later attempt or a regenerate.
 *
 * Line figures are the net figures EN 16931 works in, as the order holds them:
 * on a net order the stored unit price and line total, on a gross order the
 * stored line total less the stored line tax. A line priced at several rates is
 * one line per rate, each with that rate's share. The order's own tax per rate
 * and its total go with the lines, so the invoice states the tax the shop
 * charged and the amount it asked for.
 *
 * An order Shopware marks tax free puts every line at 0% in the VAT category
 * the merchant stated for where the order ships; Shopware records that no VAT
 * was charged, not why, and the category depends on why. In category K
 * (intra-community supply) the order also carries the actual delivery date and
 * the deliver-to country. The seller comes from plugin config, the buyer from
 * the order's billing address and customer. The plugin fills in no value the
 * order does not hold: an order without a buyer name, without the buyer
 * reference its standard needs, or with a line below zero is refused, naming
 * what is missing.
 */
final class OrderAdapter
{
    /**
     * Order custom field that holds the buyer reference (BT-10) the buyer gave,
     * such as a public buyer's Leitweg-ID.
     */
    private const BUYER_REFERENCE_FIELD = 'beliq_buyer_reference';

    /**
     * The standards that need a buyer reference, by their names: XRechnung
     * (BR-DE-15) and Peppol BIS, which takes it or a purchase order reference
     * (PEPPOL-EN16931-R003); the plugin sends no purchase order reference.
     */
    private const BUYER_REFERENCE_STANDARDS = ['xrechnung' => 'XRechnung', 'peppol-bis' => 'Peppol BIS'];

    /**
     * The labels of the tax-free settings in config.xml, named in a failure.
     */
    private const TAX_FREE_EU_BUSINESS_SETTING = 'Tax-free orders to businesses in other EU countries';
    private const TAX_FREE_NON_EU_SETTING = 'Tax-free orders outside the EU';

    private const INTRA_COMMUNITY_CATEGORY = 'K';

    /**
     * The profile the plugin no longer offers (MissingOrderDataException::retiredProfile).
     */
    private const RETIRED_PROFILE = 'extended';

    /**
     * @param (\Closure(list<string>): array<string, list<string>>)|null $shippedDates
     *                                                                                 per delivery id, the Y-m-d dates the delivery was set to shipped
     *                                                                                 (DeliveryShippedDates); read only for an order in category K
     */
    public function toSourceOrder(OrderEntity $order, PluginConfig $config, ?\Closure $shippedDates = null): SourceOrder
    {
        if ($config->effectiveProfile() === self::RETIRED_PROFILE) {
            throw MissingOrderDataException::retiredProfile($order->getOrderNumber() ?? $order->getId());
        }

        $taxStatus = $order->getTaxStatus() ?? $order->getPrice()->getTaxStatus();
        $taxFreeCategory = $taxStatus === CartPrice::TAX_STATE_FREE
            ? $this->taxFreeCategory($order, $config)
            : null;

        $deliveryDate = null;
        $deliverToCountry = null;
        if ($taxFreeCategory === self::INTRA_COMMUNITY_CATEGORY) {
            $deliveryDate = $this->shippedDate($order, $shippedDates ?? static fn (array $ids): array => []);
            $deliverToCountry = strtoupper($this->shippingCountry($order)?->getIso() ?? '');
        }

        $number = $order->getOrderNumber() ?? '';
        $label = $order->getOrderNumber() ?? $order->getId();
        $buyer = $this->buildBuyer($order, $label);
        $buyerReference = $this->buyerReference($order, $config, $label);

        $lines = [];
        foreach ($order->getLineItems() ?? [] as $item) {
            // Container line items are grouping wrappers; their children carry the
            // priced rows, so including both would double-count.
            if ($item->getType() === LineItem::CONTAINER_LINE_ITEM) {
                continue;
            }
            foreach ($this->toSourceLines($item, $taxStatus, $taxFreeCategory, $label) as $line) {
                $lines[] = $line;
            }
        }
        foreach ($this->shippingLines($order, $taxStatus, $taxFreeCategory) as $line) {
            $lines[] = $line;
        }

        $price = $order->getPrice();
        $rateTaxes = [];
        foreach ($price->getCalculatedTaxes()->getElements() as $tax) {
            $rateTaxes[] = new RateTax($tax->getTaxRate(), $tax->getTax());
        }

        return new SourceOrder(
            number: $number,
            issueDate: $order->getOrderDateTime()->format('Y-m-d'),
            currencyCode: $order->getCurrency()?->getIsoCode() ?? '',
            seller: $config->seller,
            buyer: $buyer,
            lines: $lines,
            rateTaxes: $rateTaxes,
            orderTotal: $price->getTotalPrice(),
            priceDecimals: ($order->getItemRounding() ?? throw MissingOrderDataException::roundingSettings($label))->getDecimals(),
            totalRoundingInterval: ($order->getTotalRounding() ?? throw MissingOrderDataException::roundingSettings($label))->getInterval(),
            paymentMeans: $config->paymentMeans?->withReference($number),
            buyerReference: $buyerReference,
            zeroRateCategory: $config->zeroRateCategory,
            exemptionReasons: $config->exemptionReasons,
            deliveryDate: $deliveryDate,
            deliverToCountryCode: $deliverToCountry,
        );
    }

    /**
     * Whether the buyer is a business, which the business-only setting decides
     * on: a business account, a company on the order, or a VAT ID. It reads only
     * the order's parties, so an order the setting skips is never checked for
     * values only its invoice would need.
     */
    public function buyerIsBusiness(OrderEntity $order): bool
    {
        return $order->getOrderCustomer()?->getCustomer()?->getAccountType() === CustomerEntity::ACCOUNT_TYPE_BUSINESS
            || $this->company($order) !== null
            || $this->buyerVatId($order) !== null;
    }

    private function company(OrderEntity $order): ?string
    {
        return $this->firstNonEmpty([
            $order->getBillingAddress()?->getCompany(),
            $order->getOrderCustomer()?->getCompany(),
        ]);
    }

    /**
     * The VAT category the merchant stated for a tax-free order that ships where
     * this one does. Shopware's tax detector makes an order tax free from its
     * shipping country, so that country decides, by its own EU flag: another EU
     * country than the seller's, with a buyer VAT ID, or a country outside the
     * EU. The shop does not record the ground (goods or services, for one), so
     * the category is the merchant's setting. Without one, and for any other
     * tax-free order, there is no invoice.
     */
    private function taxFreeCategory(OrderEntity $order, PluginConfig $config): string
    {
        $label = $order->getOrderNumber() ?? $order->getId();

        // Shopware creates no delivery for a cart of digital products only, so
        // such an order names no shipping country.
        $deliveries = $order->getDeliveries();
        if ($deliveries === null || $deliveries->count() === 0) {
            throw MissingOrderDataException::taxFreeOrder($label, 'it has no delivery to name its shipping country');
        }
        $country = $this->shippingCountry($order);
        if ($country === null) {
            throw MissingOrderDataException::taxFreeOrder($label, 'its deliveries name no one shipping country');
        }

        if (!$country->getIsEu()) {
            return $config->taxFreeNonEuCategory
                ?? throw MissingOrderDataException::taxFreeCategoryNotSet($label, 'outside the EU', self::TAX_FREE_NON_EU_SETTING);
        }
        if (strtoupper($country->getIso() ?? '') === $config->seller->address->countryCode) {
            throw MissingOrderDataException::taxFreeOrder($label, 'it ships within the seller\'s country');
        }
        if ($this->buyerVatId($order) === null) {
            throw MissingOrderDataException::taxFreeOrder($label, 'it ships to another EU country to a buyer with no VAT ID');
        }

        return $config->taxFreeEuBusinessCategory
            ?? throw MissingOrderDataException::taxFreeCategoryNotSet($label, 'to a business in another EU country', self::TAX_FREE_EU_BUSINESS_SETTING);
    }

    /**
     * The actual delivery date (BT-72) of an order in category K, which BR-IC-11
     * requires unless the invoice has an invoicing period, which the plugin does
     * not map. It is the day every delivery of the order was set to shipped. A
     * delivery counts on the last day it was set to shipped, even when it was
     * cancelled or returned after that: the history records that it shipped. A
     * delivery never set to shipped, or deliveries set to shipped on different
     * days, give no one date, and there is no invoice.
     *
     * @param \Closure(list<string>): array<string, list<string>> $shippedDates
     */
    private function shippedDate(OrderEntity $order, \Closure $shippedDates): string
    {
        $label = $order->getOrderNumber() ?? $order->getId();
        $deliveries = $order->getDeliveries()?->getElements() ?? [];
        $byDelivery = $shippedDates(array_values(array_map(static fn ($delivery): string => $delivery->getId(), $deliveries)));

        $days = [];
        foreach ($deliveries as $delivery) {
            $own = $byDelivery[$delivery->getId()] ?? [];
            if ($own === []) {
                throw MissingOrderDataException::intraCommunityNotShipped($label);
            }
            $days[max($own)] = true;
        }
        if (count($days) !== 1) {
            throw MissingOrderDataException::intraCommunitySeveralShippedDates($label);
        }

        return (string) array_key_first($days);
    }

    /**
     * The one country the order's deliveries ship to; null when a delivery has
     * no shipping address with a country, or they ship to several.
     */
    private function shippingCountry(OrderEntity $order): ?CountryEntity
    {
        $found = null;
        foreach ($order->getDeliveries() ?? [] as $delivery) {
            $country = $delivery->getShippingOrderAddress()?->getCountry();
            if ($country === null || ($found !== null && $found->getId() !== $country->getId())) {
                return null;
            }
            $found = $country;
        }

        return $found;
    }

    private function buyerVatId(OrderEntity $order): ?string
    {
        return $this->firstNonEmpty($order->getOrderCustomer()?->getVatIds() ?? []);
    }

    /**
     * The buyer reference (BT-10): the reference the buyer gave, which the
     * merchant sets in the order custom field. The plugin has no other source
     * for it, so without it an order for a standard that needs one is refused,
     * and other standards send none.
     */
    private function buyerReference(OrderEntity $order, PluginConfig $config, string $label): ?string
    {
        $custom = $order->getCustomFields();
        $value = is_array($custom) ? ($custom[self::BUYER_REFERENCE_FIELD] ?? null) : null;
        $reference = $this->firstNonEmpty([is_string($value) ? $value : null]);

        $standard = self::BUYER_REFERENCE_STANDARDS[$config->standard] ?? null;
        if ($reference === null && $standard !== null) {
            throw MissingOrderDataException::buyerReference($label, $standard, self::BUYER_REFERENCE_FIELD);
        }

        return $reference;
    }

    /**
     * The invoice lines of one order line: one, or one per rate for a line
     * Shopware priced at several rates. A line below zero, such as a promotion,
     * is refused (BR-27).
     *
     * @param string|null $taxFreeCategory the category of a tax-free order,
     *                                     whose lines carry no VAT: their total is their net, at 0%
     *
     * @return list<SourceLine>
     */
    private function toSourceLines(OrderLineItemEntity $item, string $taxStatus, ?string $taxFreeCategory, string $orderLabel): array
    {
        $price = $item->getPrice();
        if (!$price instanceof CalculatedPrice) {
            throw MissingOrderDataException::lineWithoutPrice($orderLabel, $item->getLabel());
        }

        $quantity = (float) $item->getQuantity();
        $taxes = $price->getCalculatedTaxes()->getElements();

        // A tax-free order holds no tax, and a line with no tax component is at
        // 0%, both in the category the order or the merchant's settings give.
        if ($taxFreeCategory !== null || $taxes === []) {
            return [$this->sourceLine($item, $quantity, $price->getTotalPrice(), 0.0, $taxFreeCategory, $price->getUnitPrice(), $orderLabel)];
        }

        $gross = $taxStatus === CartPrice::TAX_STATE_GROSS;
        if (count($taxes) === 1) {
            $tax = reset($taxes);

            // On a net order the stored line total is the net, made from the stored
            // unit price; on a gross order the net is the total less its tax.
            return [$gross
                ? $this->sourceLine($item, $quantity, Decimal::sum($price->getTotalPrice(), -$tax->getTax()), $tax->getTaxRate(), null, null, $orderLabel)
                : $this->sourceLine($item, $quantity, $price->getTotalPrice(), $tax->getTaxRate(), null, $price->getUnitPrice(), $orderLabel)];
        }

        // Each component's price is the share its tax was computed on: gross on
        // a gross order, net on a net one. The shop holds no unit price per share.
        $lines = [];
        foreach ($taxes as $tax) {
            $net = $gross ? Decimal::sum($tax->getPrice(), -$tax->getTax()) : $tax->getPrice();
            $lines[] = $this->sourceLine($item, $quantity, $net, $tax->getTaxRate(), null, null, $orderLabel);
        }

        return $lines;
    }

    private function sourceLine(
        OrderLineItemEntity $item,
        float $quantity,
        float $net,
        float $rate,
        ?string $category,
        ?float $unitNetPrice,
        string $orderLabel,
    ): SourceLine {
        if ($net < 0.0) {
            throw MissingOrderDataException::negativeLine($orderLabel, $item->getLabel());
        }

        return new SourceLine(
            description: $item->getLabel(),
            quantity: $quantity,
            lineNetTotal: $net,
            vatRate: $rate,
            vatCategoryCode: $category,
            itemId: $this->itemId($item),
            unitNetPrice: $unitNetPrice,
        );
    }

    /**
     * One line per tax component of the order's shipping costs. A shipping method
     * on tax type `auto` spreads its tax across the cart's rates, one component per
     * rate, so labelling the whole charge with a single rate would file part of it
     * in the wrong VAT group. On a tax-free order the whole charge is one line at
     * 0% in the order's category. Free shipping adds nothing.
     *
     * @return list<SourceLine>
     */
    private function shippingLines(OrderEntity $order, string $taxStatus, ?string $taxFreeCategory): array
    {
        $shipping = $order->getShippingCosts();
        $total = $shipping->getTotalPrice();
        if ($total === 0.0) {
            return [];
        }

        $name = $this->shippingMethodName($order);

        $taxes = $shipping->getCalculatedTaxes();
        if ($taxFreeCategory !== null || $taxes->count() === 0) {
            return [$this->shippingLine($name, $total, 0.0, $taxFreeCategory)];
        }

        $lines = [];
        foreach ($taxes->getElements() as $tax) {
            // A component's price is the portion its tax was computed on: gross on
            // a gross order, net on a net one.
            $net = $taxStatus === CartPrice::TAX_STATE_GROSS
                ? Decimal::sum($tax->getPrice(), -$tax->getTax())
                : $tax->getPrice();
            $lines[] = $this->shippingLine($name, $net, $tax->getTaxRate());
        }

        return $lines;
    }

    /**
     * The name of the shipping method the order's shipping costs belong to, read
     * from the deliveries that carry part of those costs. Every invoice line
     * needs an item name (BT-153, rule BR-25 of EN 16931), and no specification
     * prescribes one for shipping, so the name is the shop's own or there is no
     * invoice: an order whose charged deliveries name no method, or name
     * different ones, stops here rather than carrying a made-up name.
     */
    private function shippingMethodName(OrderEntity $order): string
    {
        $orderLabel = $order->getOrderNumber() ?? $order->getId();

        $names = [];
        foreach ($order->getDeliveries() ?? [] as $delivery) {
            if ($delivery->getShippingCosts()->getTotalPrice() === 0.0) {
                continue;
            }
            $name = $delivery->getShippingMethod()?->getTranslation('name');
            if (!is_string($name) || trim($name) === '') {
                throw MissingOrderDataException::shippingMethodName($orderLabel);
            }
            $names[trim($name)] = true;
        }

        if ($names === []) {
            throw MissingOrderDataException::noChargedDelivery($orderLabel);
        }
        if (count($names) > 1) {
            throw MissingOrderDataException::severalShippingMethods($orderLabel, array_map('strval', array_keys($names)));
        }

        return (string) array_key_first($names);
    }

    private function shippingLine(string $name, float $net, float $rate, ?string $category = null): SourceLine
    {
        return new SourceLine(
            description: $name,
            quantity: 1.0,
            lineNetTotal: $net,
            vatRate: $rate,
            vatCategoryCode: $category,
        );
    }

    /**
     * The buyer: named by the company on the order, else by the customer's own
     * name. An order with neither is refused (BR-07).
     */
    private function buildBuyer(OrderEntity $order, string $label): Party
    {
        $customer = $order->getOrderCustomer();
        $billing = $order->getBillingAddress();
        $company = $this->company($order);
        $vatId = $this->buyerVatId($order);

        $personName = trim(($customer?->getFirstName() ?? '') . ' ' . ($customer?->getLastName() ?? ''));
        $name = $company ?? ($personName !== '' ? $personName : throw MissingOrderDataException::buyerName($label));

        $address = new Address(
            city: $billing?->getCity() ?? '',
            postalCode: $billing?->getZipcode() ?? '',
            countryCode: $billing?->getCountry()?->getIso() ?? '',
            street: $this->emptyToNull($billing?->getStreet()),
            additionalStreet: $billing?->getAdditionalAddressLine1(),
        );

        return new Party(
            name: $name,
            address: $address,
            vatId: $vatId,
            email: $this->emptyToNull($customer?->getEmail()),
            contactName: $company !== null && $personName !== '' ? $personName : null,
        );
    }

    private function itemId(OrderLineItemEntity $item): ?string
    {
        $payload = $item->getPayload();
        $productNumber = is_array($payload) ? ($payload['productNumber'] ?? null) : null;

        return is_string($productNumber) && $productNumber !== '' ? $productNumber : null;
    }

    /**
     * @param array<int, string|null> $values
     */
    private function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function emptyToNull(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
