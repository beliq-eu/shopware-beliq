<?php declare(strict_types=1);

namespace Beliq\Shopware\Exception;

/**
 * Raised when the order lacks a value the invoice needs and no specification
 * prescribes one. No invoice is generated; the message is what the order's
 * failure fields show, so it names the missing value and where to set it.
 */
final class MissingOrderDataException extends \RuntimeException
{
    /**
     * Every invoice names its buyer (BT-44, EN 16931 BR-07).
     */
    public static function buyerName(string $order): self
    {
        return new self(sprintf(
            'Order %s has no buyer name: neither its billing address nor its customer gives a company, a first name or a last name, and the invoice needs one (BT-44, EN 16931 BR-07). Add it to the order, then generate the invoice again.',
            $order,
        ));
    }

    /**
     * Up to 0.2.16 the plugin offered the profile Extended. Factur-X's Extended
     * rules apply BR-CO-25, which needs a due date (BT-9) or payment terms
     * (BT-20) when an amount is due, and the plugin sends neither, so no
     * Extended invoice from it passed. A shop that chose it still holds the
     * value, which the settings no longer show, so the message says to save.
     */
    public static function retiredProfile(string $order): self
    {
        return new self(sprintf(
            'Order %s is under the profile Extended, no longer offered: it needs a due date (BT-9) or payment terms (BT-20) (BR-CO-25), and the plugin sends neither. Choose EN 16931 or Basic WL under "Profile" and save, then generate the invoice again.',
            $order,
        ));
    }

    /**
     * XRechnung requires the buyer reference (BR-DE-15), and Peppol BIS a buyer
     * reference or a purchase order reference (PEPPOL-EN16931-R003), of which
     * the plugin sends no purchase order reference. It is a reference the buyer
     * gave, so the plugin reads it only from the order's custom field.
     *
     * @param string $standard the standard's name, as a merchant knows it
     * @param string $field the order custom field that holds the reference
     */
    public static function buyerReference(string $order, string $standard, string $field): self
    {
        return new self(sprintf(
            'Order %s has no buyer reference (BT-10), which %s needs. Set the reference the buyer gave, such as a Leitweg-ID, in the order\'s custom field "%s", then generate the invoice again.',
            $order,
            $standard,
            $field,
        ));
    }

    /**
     * An invoice line's price is never below zero (BT-146, EN 16931 BR-27).
     * A promotion is such a line in Shopware.
     */
    public static function negativeLine(string $order, string $line): self
    {
        return new self(sprintf(
            'Order %s, line "%s" has a net below zero, and an invoice line cannot carry a negative price (BT-146, EN 16931 BR-27). Promotions and discounts are such lines, and the plugin generates no e-invoice for an order with one.',
            $order,
            $line,
        ));
    }

    public static function lineWithoutPrice(string $order, string $line): self
    {
        return new self(sprintf(
            'Order %s, line "%s" has no calculated price, so its tax and VAT rate are unknown.',
            $order,
            $line,
        ));
    }

    public static function roundingSettings(string $order): self
    {
        return new self(sprintf(
            'Order %s was loaded without the rounding settings it was priced under (itemRounding, totalRounding).',
            $order,
        ));
    }

    /**
     * @param string $total the order's total
     * @param string $gross the sum of its lines and VAT
     * @param string $difference the first less the second
     * @param string $bound the most rounding makes for the order
     */
    public static function totalOffItsItems(string $order, string $total, string $gross, string $difference, string $bound): self
    {
        return new self(sprintf(
            'Order %s totals %s, and its lines and VAT add up to %s. The difference, %s, is more than rounding makes (at most %s for this order), so the total does not match the order\'s items. Check the order\'s total against its items, then generate the invoice again.',
            $order,
            $total,
            $gross,
            $difference,
            $bound,
        ));
    }

    public static function rateWithoutShopTax(string $order, string $rate): self
    {
        return new self(sprintf(
            'Order %s has lines at %s %% VAT and no tax of the order at that rate.',
            $order,
            $rate,
        ));
    }

    public static function shopTaxWithoutLine(string $order, string $rate): self
    {
        return new self(sprintf(
            'Order %s holds tax at %s %% VAT, which none of its lines carries.',
            $order,
            $rate,
        ));
    }

    public static function shippingMethodName(string $order): self
    {
        return new self(sprintf(
            'Order %s has shipping costs on a delivery whose shipping method has no name, which the invoice needs as the shipping line\'s item name (BT-153). Give the shipping method a name, then generate the invoice again.',
            $order,
        ));
    }

    public static function noChargedDelivery(string $order): self
    {
        return new self(sprintf(
            'Order %s has shipping costs but no delivery that carries them, so no shipping method names the shipping line (BT-153).',
            $order,
        ));
    }

    /**
     * Shopware's tax detector marks an order tax free from the shipping country's
     * settings (tax free for every customer, or for companies), not from a VAT
     * ground. The merchant states a category only for an order that ships to a
     * business in another EU country or outside the EU; any other tax-free order
     * does not say which category applies.
     *
     * @param string $cause why the order is none of those two, as a clause
     */
    public static function taxFreeOrder(string $order, string $cause): self
    {
        return new self(sprintf(
            'Shopware marked order %s as tax free, and %s, so the plugin cannot tell which VAT category applies and generates no e-invoice for the order.',
            $order,
            $cause,
        ));
    }

    /**
     * @param string $destination where the order ships, as a phrase after "ships"
     * @param string $setting the label of the setting that states the category
     */
    public static function taxFreeCategoryNotSet(string $order, string $destination, string $setting): self
    {
        return new self(sprintf(
            'Shopware marked order %s as tax free, and it ships %s. Choose the VAT category for such orders in "%s", then generate the invoice again.',
            $order,
            $destination,
            $setting,
        ));
    }

    /**
     * An invoice in category K needs the actual delivery date (BT-72) or an
     * invoicing period (BR-IC-11). The plugin reads the date the delivery was
     * set to shipped and maps no invoicing period, so without that date there
     * is no invoice.
     */
    public static function intraCommunityNotShipped(string $order): self
    {
        return new self(sprintf(
            'Order %s is in VAT category K, which needs the actual delivery date (BT-72, BR-IC-11), and a delivery of the order was never set to shipped. Set it to shipped, then generate the invoice again.',
            $order,
        ));
    }

    public static function intraCommunitySeveralShippedDates(string $order): self
    {
        return new self(sprintf(
            'Order %s is in VAT category K, which needs one actual delivery date (BT-72, BR-IC-11), and its deliveries were set to shipped on more than one day, so the plugin cannot tell which date applies.',
            $order,
        ));
    }

    public static function outOfScopeSellerId(string $order): self
    {
        return new self(sprintf(
            'Order %s is in VAT category O, so the invoice carries no VAT ID (BR-O-02) and names the seller by its registration number (BT-30, BR-CO-26). Set it in the plugin settings, then generate the invoice again.',
            $order,
        ));
    }

    public static function exemptionReason(string $order, string $category, string $rule): self
    {
        return new self(sprintf(
            'Order %s has lines in VAT category %s, which needs a VAT exemption reason code (BT-121) or text (BT-120) (%s). Set the exemption reason for category %s in the plugin settings, then generate the invoice again.',
            $order,
            $category,
            $rule,
            $category,
        ));
    }

    /**
     * @param list<string> $names
     */
    public static function severalShippingMethods(string $order, array $names): self
    {
        return new self(sprintf(
            'Order %s has deliveries with different shipping methods, so its shipping costs have no one name for the shipping line\'s item name (BT-153): %s',
            $order,
            implode(', ', $names),
        ));
    }
}
