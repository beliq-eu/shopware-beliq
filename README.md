# shopware-beliq

A Shopware 6 plugin that turns store orders into EN 16931 e-invoices
(XRechnung, ZUGFeRD, Factur-X, Peppol BIS) through the [beliq](https://beliq.eu)
API. beliq does five things with an e-invoice: generate, validate, parse,
convert and deliver (in development). This plugin runs the first two. Until
delivery through beliq is available, transmission, archiving, and
tax-authority reporting stay with your access point.

## Status

Version 0.2.16 is on Packagist as
[`beliq/shopware-beliq`](https://packagist.org/packages/beliq/shopware-beliq),
built from the tag `v0.2.16`. It is not in the Shopware Store.

Built and unit tested:

- The framework-agnostic core: the order-to-EN 16931 mapper (VAT category
  derivation, tax breakdown and totals from the order's own figures) and the
  beliq API client.
- The Shopware runtime wiring. An order-state subscriber listens for payment
  paid and order completed. On the one the merchant picked, it asks Shopware's
  `DocumentGenerator` for a `beliq_invoice` document. That document type's
  renderer reloads the order, applies the business-only gate, maps the order,
  calls the beliq API, and hands back the bytes, which Shopware stores as an
  order document.

Every pull request and push to `main` runs the PHPUnit suite on PHP 8.2, 8.3
and 8.4, plus the Shopware Store check
(`shopware-cli extension validate --store-compliance`). The Store check also
runs weekly. It includes PHPStan, which `phpstan.neon` sets to level 8 over the
plugin code outside `tests/`, on top of shopware-cli's own Shopware deprecation
and disallowed-call rules.

Verified end to end on a local Shopware 6.7 (Dockware) instance talking to a
local beliq API and engine. A business order's
paid transition fired the subscriber and produced a `beliq_invoice` document
with its file on disk, for both XML and hybrid-PDF output. Generating again
from the admin produced a second document with its own number. Separately,
XRechnung and German Peppol BIS invoices built by the plugin's mapper and client
validated with zero errors against the same local API and engine
(`LiveGenerateSmokeTest`, which runs only when `BELIQ_API_KEY` is set). On
2026-11-05 the same test passed 3 of 3 against the production API, a Peppol BIS
invoice from a non-German order included. On 2026-11-21 the Dockware smoke in
`smoke/` passed 36 of 36 checks against the production API: XRechnung, Peppol
BIS and ZUGFeRD documents stored on paid orders, each validated green.

## What it does

- Reads a completed order and builds an EN 16931 invoice from its lines,
  shipping, taxes, parties, and totals. Shipping becomes its own line, split per
  VAT rate when the shipping method spreads its tax across the cart's rates.
  The line takes the shipping method's name in the order's language, as
  Shopware's own invoice does. It reads the method's current name, so a method
  renamed after the order gives the new name on a later attempt or a
  regenerate. An order whose deliveries that carry the shipping costs name no
  shipping method, or name different ones, gets no invoice: the failure on the
  order names the missing value. The business-only setting decides first, so an
  order it skips is never failed for this.
- Sends it to beliq to generate the document in the format you choose. beliq
  checks the generated document against the rule packs and schemas of its
  format, each pinned by version and hash.
- Stores the resulting document on the order.

The plugin generates; it does not transmit. Delivery through beliq is in
development; until it is available, Peppol delivery, e-mail, and filing
remain with the merchant.

## What the invoice carries

Every amount on the invoice is one the order holds:

- On a net order each line's price is the unit price Shopware stored, and its
  net the line total Shopware made from it. On a gross order Shopware stores no
  net unit price, so each line's price is its net for the whole quantity (the
  stored line total less the stored line tax), with the quantity as the price
  base quantity (BT-149). The plugin divides no unit price out.
- A line Shopware priced at several VAT rates becomes one line per rate, each
  with that rate's share, as shipping does.
- The VAT at each rate is the order's stored tax. The totals are exact sums of
  the lines and the VAT. Where the order's total differs from them by a
  rounding, because
  the sales channel computes tax on the order's totals (the vertical tax
  calculation) or rounds the total to a cash interval, the difference is the
  rounding amount (BT-114).
- The buyer reference (BT-10) is the value in the order's custom field
  `beliq_buyer_reference`, and nothing else.

The plugin rounds nothing and computes no tax. An order it cannot state this
way gets no invoice, and the failure on the order says why:

- the profile Extended, which the plugin no longer offers: Factur-X's
  Extended rules need a due date (BT-9) or payment terms (BT-20) when an
  amount is due (BR-CO-25), and the plugin sends neither;
- no company and no first or last name for the buyer;
- XRechnung or Peppol BIS with no `beliq_buyer_reference`;
- a line below zero, such as a promotion (an invoice line cannot have a
  negative price, EN 16931 BR-27);
- a line that holds no calculated price, so no tax and no VAT rate;
- a VAT rate on its lines with no tax of the order at that rate, or the
  reverse;
- an order loaded without the item and total rounding settings it was priced
  under;
- a total that differs from the lines and the VAT by more than rounding
  makes: half a minor unit (half a cent at 2 decimals) for each line and each
  VAT rate, plus half the interval the sales channel rounds the total to.

beliq itself refuses an amount with more than two decimals, and a rounding
amount on the Basic WL profile, which has no field for one. The business-only
setting is applied first, so a consumer order it skips is never refused.

## Scope of generation

By default the plugin generates a structured invoice for business orders (the
buyer carries a VAT ID, has a business account, or gives a company). This
matches where a structured e-invoice is legally meaningful. A merchant can widen
generation to all orders.

Lines taxed at a standard rate are mapped to VAT category `S`. A zero-rated line
takes a merchant-configured category: `Z` zero rated (the default), `E` exempt
from VAT, or `G` export outside the EU. Reverse charge and intra-community
supply are not auto-detected: a wrong guess in a compliance tool is worse than
none.

EN 16931 requires a VAT exemption reason, a code from the VATEX code list
(BT-121) or a text (BT-120), for category `E` (BR-E-10) and `G` (BR-G-10), and
forbids one for `Z` (BR-Z-10) and `S` (BR-S-10). For 0% lines the settings
hold one reason for `E` and one for `G` (the reasons for tax-free orders are
under Tax-free orders), and the plugin sends it as you enter it on the VAT
breakdown of that category. An order with lines in `E` or `G` and no reason
set for that category gets no invoice: the failure on the order names the
category and the rule, and no beliq call is made. The category and its reason
apply to every 0% line of an order that Shopware does not mark tax free.

### Tax-free orders

Shopware marks an order tax free from the settings of the country it ships to
(tax free for every customer, or for companies). It records that it charged no
VAT, not why, and the VAT category depends on why. So you state the category,
for two kinds of order, decided by the country of the order's shipping address:

| Setting | The order ships | Categories offered |
|---|---|---|
| Tax-free orders to businesses in other EU countries | to an EU country other than the seller's, to a buyer with a VAT ID | `AE` reverse charge, `K` intra-community supply |
| Tax-free orders outside the EU | to a country Shopware does not mark as an EU member | `G` export outside the EU, `O` not subject to VAT |

Both settings default to no e-invoice. Every line and the shipping of the order
take the category you choose, at 0%. Each category needs its exemption reason
(BR-AE-10, BR-IC-10, BR-G-10, BR-O-10): `AE`, `K` and `O` have their own reason
settings, and `G` uses the reason for `G` above. An invoice in category `O` carries no VAT ID,
neither the seller's nor the buyer's (BR-O-02), so it names the seller by the
company registration number (BT-30, BR-CO-26), which you then need to set.

An invoice in category `K` carries the deliver-to country (BT-80, BR-IC-12),
the country of the order's shipping address, and the actual delivery date
(BT-72, BR-IC-11). Shopware records no delivery date, so the plugin takes the
day the order's delivery was set to "Shipped", from Shopware's state history,
in the sales channel's business time zone (see "Invoice dates and time zones"
below). An order whose delivery was never set to shipped when the
invoice is created gets no invoice: under the trigger "Payment is marked
paid", an order paid before it ships stops at payment, and you create the
document by hand once it has shipped. A delivery set to shipped and later
cancelled or returned still counts as shipped on that day. A delivery set to
shipped again after a cancel counts on the later day. Deliveries set to
shipped on different days give no one date, and the order gets no invoice
either.

Any other tax-free order gets no invoice: one shipped within the seller's
country, to an EU buyer without a VAT ID, or to several countries, and one with
no delivery at all. Shopware creates no delivery for a cart of digital
products only, so such an order names no shipping country. The failure
on the order says why, and no beliq call is made.

## Install

In the root of your Shopware 6.7 project:

```bash
composer require beliq/shopware-beliq
bin/console plugin:refresh
bin/console plugin:install --activate BeliqShopware
bin/console cache:clear
```

`BeliqShopware` is the plugin's name in Shopware, taken from its plugin class.
Then configure it as described under Setup.

## Setup

In the plugin settings (Extensions -> beliq e-invoicing -> Configure):

- Enter your beliq API key.
- Fill in the seller legal details (name, VAT ID, address). EN 16931 requires
  them, so the seller block is the merchant's to complete.
- Pick the document format (ZUGFeRD / Factur-X hybrid PDF by default), profile,
  and whether to output a hybrid PDF or XML only.
- Choose when to generate: on payment paid (default) or on order completed.
- If you pick `E` or `G` for 0% lines, enter the exemption reason for that
  category (see Scope of generation).
- If your shop has tax-free orders, choose their category in the two settings
  for tax-free orders, and enter the exemption reason for it. Category `O`
  also needs the company registration number, and category `K` a delivery set
  to shipped before the invoice is created (see Tax-free orders).
- For XRechnung or Peppol BIS, set each order's buyer reference, such as the
  buyer's Leitweg-ID, in its custom field `beliq_buyer_reference` before the
  invoice is created. An order without one gets no invoice.
- Turn on `Generate invoices automatically`. Generation is off until you do.

The generated document is stored as a beliq e-invoice document on the order (its
Documents tab), with its file kept as private media. It is downloadable there as
XML or a hybrid PDF, depending on the format you chose.

The first beliq document on an order takes the order number. Creating the
document again from the Documents tab adds one numbered `<order number>-<n>`,
with n one more than the highest such number held by a beliq document of any
order or issued before on any order, compared without regard to case. That
document is a new invoice, not a copy: its invoice number (BT-1) is its
document number, and its lines show the order as it is when you create it. It
names the order's latest earlier beliq invoice as the invoice it replaces
(BT-25), also when you deleted that invoice's document, with that invoice's
issue date (BT-26) when its document recorded one. Each document records its
issue date from version 0.2.14 on. The invoice type (BT-3) stays 380, so the
buyer then holds two invoices for one order: cancel the earlier one yourself.
With a bank account set, the payment reference stays the order number.

The issue date (BT-2) of each beliq document is the day it is created: the
document date of the create dialog, or the day of the automatic create, in a
time zone you set (see "Invoice dates and time zones" below). It is not the
order date.

The plugin records each number it issues in its own table, so a number stays
used on every order after you delete its document: the buyer may hold that
invoice. An update from version 0.2.11 or earlier records the numbers of the
beliq documents stored then; a number whose document was deleted before the
update is not recorded. A create reserves its number in that table before it
asks beliq for the document, so two orders never send the same number, also
when one order's number is the other's with a suffix (`10042` and an order
renumbered `10042-2`). A create stopped while beliq makes its document, because
its process was killed, leaves the number reserved for its order, and the
order's next create sends that number again. Two creates for one order at once
take two numbers: the second waits until the first has its number. The wait
uses Shopware's lock store (`LOCK_DSN`); the default, `flock`, holds on one
server only, so a shop that runs on several servers needs a shared store there.

The Preview button of that dialog shows a short notice instead of the document:
each document beliq generates counts toward the documents per month of your
beliq plan, and a preview would be one.

### Invoice dates and time zones

EN 16931 sets no time zone for an invoice date, so the plugin reads each day in
a zone you set in Shopware's Administration. It has no time zone setting of its
own.

- A date you pick in the create dialog is read in your admin user's profile
  time zone, because the dialog's date picker works in that zone.
- The day of an automatic create, a document date that an integration sends
  through the Admin API, and the actual delivery date (BT-72) are read in the
  "Business timezone" of the order's sales channel. While that field is empty,
  they are UTC days.

Set the sales channel's business time zone, and keep each admin's profile time
zone equal to it. Shopware's own invoice prints its dates in the business time
zone, so with two different zones a date you pick can differ by one day
between the two invoices. A time zone that PHP does not know stops the create
before the plugin calls beliq, and the failure names the field and its value.

## When beliq is unavailable

The order's state change always goes through. When the automatic invoice's
first attempt fails, the plugin records the failure on the order (Orders, the
order's Details tab, Custom fields, "beliq e-invoice": when it failed, the beliq
error code with the HTTP status and beliq's message, and for an invoice beliq
rejected (422 `INVALID_INVOICE`) the rules it failed, cut to 255 characters, or
the connection failure, and when the next attempt is due) and,
for a failure a wait can help, tries again later. What is retried, and when
(`src/Retry/RetrySchedule.php`), follows the beliq SDKs (`@beliq/sdk` 0.7.4,
`beliq` 0.7.2) with two departures: the first attempt's own timeout is retried
as a request that may have run (the SDKs never retry their own timeout, but the
order request's 30 s can be shorter than beliq's own deadlines), and a TLS
failure is never retried (the Node SDK retries it by count):

- An outage a wait can outlast is tried at about 2, 5, 10, 14, 30 and 60
  minutes after the first attempt, or later when beliq's `Retry-After` asks for
  longer: a 503 `DATABASE_UNAVAILABLE`, a 502 or 503 without a beliq error code,
  and a connection that could not be opened.
- A failure that may have run at beliq is tried at most 3 times, and only within
  the first 15 minutes, however late the task runs: `ENGINE_UNAVAILABLE` or
  another coded 502 or 503, a 429 other than `QUOTA_EXCEEDED` and
  `DOCUMENT_CEILING_REACHED`, a connection lost after the request was sent, and
  the first attempt's own timeout. beliq does not charge a repeat of a request
  it charged in the last 15 minutes, with a key of the same mode, up to 10
  repeats
  ([Repeated requests](https://docs.beliq.eu/api-reference/errors/#repeated-requests-are-not-charged-again));
  a later repeat of a request whose answer was lost would be charged again.
- The first attempt runs inside the state change with a 30 s timeout; the later
  attempts have the 90 s of the SDKs. A later attempt's own timeout is final,
  since beliq may still be working on the document.
- An outage failure after one that may have run (a lost connection, then a
  refused one, say) still gets the 30 and 60-minute slots. If the earlier
  request was charged and its answer lost, an attempt past 15 minutes that
  succeeds is charged again: one more unit, for an invoice that would otherwise
  not be made.
- A slot that passed while beliq asked for a longer wait, or while no task ran,
  is skipped rather than run straight after. A `Retry-After` that would push an
  attempt past the 60-minute slot ends the retries.
- Nothing else is retried: a 429 `QUOTA_EXCEEDED` or `DOCUMENT_CEILING_REACHED`
  lasts until the billing window turns or the account raises its cap or its
  plan, any other 4xx would send the same order data to the same answer, and a
  TLS failure or a malformed base URL is not fixed by waiting. The failure stays
  in the order's custom fields, and a beliq e-invoice can be created by hand
  from the order's Documents tab.

The later attempts are rows in the plugin's `beliq_invoice_retry` table, worked
through by the scheduled task `beliq.invoice_retry` every minute. A shop that
runs no scheduled-task runner and no message consumer runs it only while
someone is logged into the Administration (Shopware's admin worker), so run
`bin/console scheduled-task:run` and `bin/console messenger:consume async` in
production, as Shopware's own documentation recommends. Each attempt advances
its row before it calls beliq, so a process killed mid-call leaves the next
attempt in place, and a claim is a conditional update, so two task runs never
attempt one order at once. A later attempt that stores the invoice clears the
failure. An invoice created by hand while an attempt is pending ends it: that
attempt finds the invoice, makes none (automatic generation never overwrites)
and clears the failure. An invoice created by hand after the last attempt
leaves the record of the last automatic failure. A deleted order takes its row
with it. The slots and timeouts are beliq's choice, sized from its own outages;
no standard sets them.

Uninstalling the plugin without keeping its data drops the retry table, the
table of issued invoice numbers and the custom field set.

## Requirements

- Shopware 6.7.13 or a later 6.7 release. 6.7.13 is the first with a business
  time zone on the sales channel. 6.6 is not supported: the document renderer targets the 6.7
  `RenderedDocument` constructor, which dropped a leading parameter 6.6 still has.
- PHP 8.2 or newer with the `curl` and `json` extensions.
- A beliq account and API key. The free tier is enough to evaluate the plugin.

## Development

```bash
composer install
composer test          # PHPUnit
shopware-cli extension validate . --store-compliance   # Store check, PHPStan at level 8
```

The mapper and client tests run without a Shopware install. The retry tests use
a real database (SQLite through DBAL) and, for the HTTP layer, a real local
server (PHP's built-in one). A live smoke against
`/v1/generate` and `/v1/validate` is gated on a `BELIQ_API_KEY` environment
variable.

`smoke/` runs the plugin inside a real Shopware 6.7 store (Dockware) and needs
Docker. See [smoke/README.md](smoke/README.md).

## License

MIT. See [LICENSE](LICENSE).
