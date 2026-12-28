<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Config\PluginConfigProvider;
use Beliq\Shopware\Document\BeliqInvoiceRenderer;
use Beliq\Shopware\Document\DeliveryShippedDates;
use Beliq\Shopware\Document\InvoiceDayZones;
use Beliq\Shopware\Document\InvoiceDocumentLookup;
use Beliq\Shopware\Document\IssuedInvoiceNumbers;
use Beliq\Shopware\Exception\BeliqApiException;
use Beliq\Shopware\Exception\MissingOrderDataException;
use Beliq\Shopware\Service\InvoiceMapper;
use Beliq\Shopware\Service\OrderAdapter;
use Beliq\Shopware\Tests\Support\FakeHttpClient;
use Beliq\Shopware\Tests\Support\NumberDatabase;
use Beliq\Shopware\Tests\Support\OrderPrice;
use Beliq\Shopware\Tests\Support\TestClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Document\DocumentCollection;
use Shopware\Core\Checkout\Document\DocumentEntity;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The renderer is the single place that turns an order into a beliq document: it
 * reloads the order with the associations the adapter needs, applies the
 * business-only gate, maps the order onto a beliq generate body, calls the beliq
 * API, and returns the bytes as a RenderedDocument that DocumentGenerator persists
 * as media. These tests exercise that behaviour against a fake HTTP client, so no
 * network is touched and the assertions are on observable output, not mocks.
 */
final class BeliqInvoiceRendererTest extends TestCase
{
    /** 2026-11-26 23:30 UTC, the clock of every test that sets none. */
    private const NOW = 1795735800;

    public function testBusinessOrderProducesAnXmlDocumentFromTheApiBytes(): void
    {
        $bytes = '<?xml version="1.0"?><Invoice>beliq</Invoice>';
        $http = new FakeHttpClient(['status' => 200, 'body' => $bytes, 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc, 'a business order must yield a document');
        self::assertNull($result->getOrderError($order->getId()));
        self::assertSame($bytes, $doc->getContent());
        self::assertSame('xml', $doc->getFileExtension());
        self::assertSame('application/xml', $doc->getContentType());
        self::assertSame('SW10042', $doc->getNumber());
        self::assertSame('invoice-SW10042', $doc->getName());
        self::assertSame('SW10042', $doc->getConfig()['documentNumber'] ?? null);

        // The mapped generate request reached the API.
        $call = $http->lastCall();
        self::assertSame('POST', $call['method']);
        self::assertStringEndsWith('/v1/generate', $call['url']);
        self::assertIsString($call['body']);
        $sent = json_decode($call['body'], true);
        self::assertSame('zugferd', $sent['standard']);
        self::assertSame('SW10042', $sent['invoice']['number']);
        // The order's first beliq document replaces no invoice.
        self::assertArrayNotHasKey('precedingInvoiceReference', $sent['invoice']);
    }

    public function testADocumentDateNoAdminSentIsTheDayInTheSalesChannelsZone(): void
    {
        $order = $this->businessOrder('SW10042');
        $sent = [];
        // With no business time zone on the sales channel, the day is the UTC day.
        // Shopware's storage format has no offset and is UTC. An offset is
        // converted: 00:30 at +01:00 is still the 26th in UTC. A plain day is
        // that day.
        foreach (['2026-11-25T08:15:00.000Z', '2026-11-24 10:00:00.000', '2026-11-27T00:30:00+01:00', '2026-11-23'] as $documentDate) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
                ->render([$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => $documentDate])], Context::createDefaultContext(), new DocumentRendererConfig());
            $sent[] = [
                json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate'],
                $result->getOrderSuccess($order->getId())?->getConfig()[BeliqInvoiceRenderer::ISSUE_DATE_CONFIG] ?? null,
            ];
        }

        // Not the order date (2026-06-30), and not the clock's day.
        self::assertSame([['2026-11-25', '2026-11-25'], ['2026-11-24', '2026-11-24'], ['2026-11-26', '2026-11-26'], ['2026-11-23', '2026-11-23']], $sent);
    }

    public function testADocumentDateAnIntegrationSendsIsTheDayInTheBusinessTimeZone(): void
    {
        $sent = [];
        foreach (['Europe/Berlin', null] as $businessZone) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $order = $this->businessOrder('SW10042');
            $order->getSalesChannel()?->setBusinessTimeZone($businessZone);
            $this->renderer($order, $this->config('zugferd', 'xml'), $http)
                ->render(
                    [$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => '2026-12-19T23:30:00.000Z'])],
                    new Context(new AdminApiSource(null, Uuid::randomHex())),
                    new DocumentRendererConfig(),
                );
            $sent[] = json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate'];
        }

        self::assertSame(['2026-12-20', '2026-12-19'], $sent);
    }

    public function testADatePickedByAnAdminIsTheDayInTheAdminsProfileZone(): void
    {
        // The create dialog's date picker works in the admin user's profile zone.
        // 20 December picked in Zurich arrives as 2026-12-19T23:30:00.000Z.
        $userId = Uuid::randomHex();
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, userZones: [$userId => 'Europe/Zurich'])
            ->render(
                [$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => '2026-12-19T23:30:00.000Z'])],
                new Context(new AdminApiSource($userId)),
                new DocumentRendererConfig(),
            );

        self::assertSame('2026-12-20', json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate']);
        self::assertSame('2026-12-20', $result->getOrderSuccess($order->getId())?->getConfig()[BeliqInvoiceRenderer::ISSUE_DATE_CONFIG] ?? null);
    }

    public function testADatePickedByAnAdminIsReadInTheProfileZoneNotTheBusinessTimeZone(): void
    {
        $sent = [];
        foreach ([
            // West of UTC: 19 December picked in Los Angeles.
            ['America/Los_Angeles', '2026-12-20T06:30:00.000Z'],
            // The storage format's time is UTC, read in the profile zone.
            ['Europe/Zurich', '2026-12-19 23:30:00.000'],
            // A plain day names the day in any zone.
            ['America/Los_Angeles', '2026-12-20'],
        ] as [$profileZone, $documentDate]) {
            $userId = Uuid::randomHex();
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $order = $this->businessOrder('SW10042');
            $order->getSalesChannel()?->setBusinessTimeZone('Pacific/Honolulu');
            $this->renderer($order, $this->config('zugferd', 'xml'), $http, userZones: [$userId => $profileZone])
                ->render(
                    [$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => $documentDate])],
                    new Context(new AdminApiSource($userId)),
                    new DocumentRendererConfig(),
                );
            $sent[] = json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate'];
        }

        self::assertSame(['2026-12-19', '2026-12-20', '2026-12-20'], $sent);
    }

    public function testWithoutADocumentDateTheIssueDateIsTheUtcDayOfTheCreate(): void
    {
        // The automatic create sends no document date, and the sales channel has
        // no business time zone. A clock in another time zone still gives the UTC
        // day.
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-11-27 00:30:00', new \DateTimeZone('Europe/Berlin'));
            }
        };
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, clock: $clock)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('2026-11-26', json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate']);
        self::assertSame('2026-11-26', $result->getOrderSuccess($order->getId())?->getConfig()[BeliqInvoiceRenderer::ISSUE_DATE_CONFIG] ?? null);
    }

    public function testWithoutADocumentDateTheIssueDateIsTheDayInTheBusinessTimeZone(): void
    {
        // An admin who sets the order to paid starts the automatic create under
        // their own source. With no document date, their profile zone plays no
        // part.
        $userId = Uuid::randomHex();
        $sent = [];
        foreach (['Europe/Berlin', null] as $businessZone) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $order = $this->businessOrder('SW10042');
            $order->getSalesChannel()?->setBusinessTimeZone($businessZone);
            $result = $this->renderer(
                $order,
                $this->config('zugferd', 'xml'),
                $http,
                clock: new TestClock((new \DateTimeImmutable('2026-11-30T23:30:00Z'))->getTimestamp()),
                userZones: [$userId => 'Asia/Tokyo'],
            )->render([$order->getId() => $this->operation($order->getId(), 'xml')], new Context(new AdminApiSource($userId)), new DocumentRendererConfig());
            $sent[] = [
                json_decode((string) $http->lastCall()['body'], true)['invoice']['issueDate'],
                $result->getOrderSuccess($order->getId())?->getConfig()[BeliqInvoiceRenderer::ISSUE_DATE_CONFIG] ?? null,
            ];
        }

        self::assertSame([['2026-12-01', '2026-12-01'], ['2026-11-30', '2026-11-30']], $sent);
    }

    public function testAZonePhpCannotOpenFailsBeforeTheGenerate(): void
    {
        $userId = Uuid::randomHex();
        $failures = [];
        foreach ([
            ['Mars/Olympus', 'UTC', null],
            ['UTC', 'Mars/Olympus', '2026-12-19T23:30:00.000Z'],
        ] as [$businessZone, $profileZone, $documentDate]) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $order = $this->businessOrder('SW10042');
            $order->getSalesChannel()?->setBusinessTimeZone($businessZone);
            $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, userZones: [$userId => $profileZone])
                ->render(
                    [$order->getId() => $this->operation($order->getId(), 'xml', $documentDate === null ? [] : ['documentDate' => $documentDate])],
                    new Context(new AdminApiSource($userId)),
                    new DocumentRendererConfig(),
                );

            self::assertSame([], $http->calls, 'no billed generate');
            $failures[] = $result->getOrderError($order->getId())?->getMessage();
        }

        self::assertStringStartsWith('The business time zone of sales channel "Storefront" is "Mars/Olympus"', (string) $failures[0]);
        self::assertStringStartsWith('The time zone in the profile of admin user "admin-' . substr($userId, 0, 6) . '" is "Mars/Olympus"', (string) $failures[1]);
    }

    public function testAnAdminUserWhoIsNotFoundFailsBeforeTheGenerate(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render(
                [$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => '2026-12-19T23:30:00.000Z'])],
                new Context(new AdminApiSource(Uuid::randomHex())),
                new DocumentRendererConfig(),
            );

        self::assertNotNull($result->getOrderError($order->getId()));
        self::assertSame([], $http->calls);
    }

    public function testADocumentDateThatIsNoDateFailsBeforeTheGenerate(): void
    {
        $order = $this->businessOrder('SW10042');
        // PHP rolls 2026-11-31 over to 1 December and works out `tomorrow`.
        foreach (['2026-11-31', '2026-11-30T24:30:00Z', 'tomorrow', '31.11.2026', 1795735800, ''] as $documentDate) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
                ->render([$order->getId() => $this->operation($order->getId(), 'xml', ['documentDate' => $documentDate])], Context::createDefaultContext(), new DocumentRendererConfig());

            self::assertNotNull($result->getOrderError($order->getId()), var_export($documentDate, true));
            self::assertSame([], $http->calls, 'no billed generate for ' . var_export($documentDate, true));
        }
    }

    public function testARegenerateNamesTheInvoiceItReplacesWithThatInvoicesIssueDate(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $result = $this->renderer(
            $order,
            $this->config('zugferd', 'xml'),
            $http,
            existingNumbers: ['SW10042-2', 'SW10042'],
            issueDates: ['SW10042' => '2026-11-20', 'SW10042-2' => '2026-11-24'],
        )->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-3', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame(['id' => 'SW10042-2', 'issueDate' => '2026-11-24'], $sent['invoice']['precedingInvoiceReference'] ?? null);
        self::assertSame('2026-11-26', $sent['invoice']['issueDate']);
    }

    public function testAnInvoiceThatRecordedNoIssueDateIsNamedWithoutOne(): void
    {
        // A document made by 0.2.13 or earlier recorded no issue date, and its
        // BT-2 was the order date, not the day it was made.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        $this->renderer($order, $this->config('zugferd', 'xml'), $http, existingNumbers: ['SW10042'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame(['id' => 'SW10042'], $sent['invoice']['precedingInvoiceReference'] ?? null);
    }

    public function testAnInvoiceWhoseDocumentWasDeletedIsNamedWithoutItsIssueDate(): void
    {
        // SW10042-2 was issued and its document deleted: the buyer may hold it, so
        // the next invoice replaces it. Its date went with the document.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        NumberDatabase::issued($numbers, $order->getId(), 'SW10042');
        NumberDatabase::issued($numbers, $order->getId(), 'SW10042-2');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, existingNumbers: ['SW10042'], numbers: $numbers, issueDates: ['SW10042' => '2026-11-20'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-3', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame(['id' => 'SW10042-2'], $sent['invoice']['precedingInvoiceReference'] ?? null);
    }

    public function testAnotherOrdersNumberInThisOrdersFormIsNotNamedAsTheInvoiceReplaced(): void
    {
        // Order A-1 issued A-1-2 for its second document and holds a document
        // under it. Order A-1-2's first document takes A-1-2-2 and replaces nothing.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('A-1-2');
        $numbers = NumberDatabase::connect();
        NumberDatabase::issued($numbers, Uuid::randomHex(), 'A-1-2');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers, otherOrders: ['A-1', 'A-1-2'], issueDates: ['A-1-2' => '2026-11-20'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('A-1-2-2', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertArrayNotHasKey('precedingInvoiceReference', $sent['invoice']);
    }

    public function testPdfContentTypeYieldsAPdfDocument(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '%PDF-1.3 fake', 'headers' => ['content-type' => 'application/pdf']]);
        $order = $this->businessOrder('SW10043');

        $result = $this->renderer($order, $this->config('zugferd', 'pdf'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'pdf')], Context::createDefaultContext(), new DocumentRendererConfig());

        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc);
        self::assertSame('pdf', $doc->getFileExtension());
        self::assertSame('application/pdf', $doc->getContentType());
    }

    public function testRegenerateUsesADistinctDocumentNumberWhenOneAlreadyExists(): void
    {
        $bytes = '<?xml version="1.0"?><Invoice>beliq</Invoice>';
        $http = new FakeHttpClient(['status' => 200, 'body' => $bytes, 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        // One beliq invoice already exists for the order. A regenerate must not reuse
        // SW10042 (Shopware rejects a duplicate document number), so it takes the next
        // distinct number instead of failing.
        $config = $this->config('zugferd', 'xml', extra: ['sellerIban' => 'DE02120300000000202051']);
        $result = $this->renderer($order, $config, $http, existingNumbers: ['SW10042'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc);
        self::assertSame('SW10042-2', $doc->getNumber());
        self::assertSame('invoice-SW10042-2', $doc->getName());
        self::assertSame('SW10042-2', $doc->getConfig()['documentNumber'] ?? null);

        // A regenerate is a new invoice, so the e-invoice carries the document's
        // number as its invoice number (BT-1). The order number stays the payment
        // reference (BT-83).
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame('SW10042-2', $sent['invoice']['number']);
        self::assertSame('SW10042', $sent['invoice']['paymentMeans']['paymentReference'] ?? null);
    }

    public function testRegenerateAfterADeletedDocumentTakesANumberNoDocumentHolds(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');

        // SW10042, SW10042-2 and SW10042-3 were created, then SW10042-2 was
        // deleted. Two documents remain, so counting them gives SW10042-3, which
        // Shopware rejects as a duplicate.
        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, existingNumbers: ['SW10042', 'SW10042-3'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderError($order->getId()));
        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc);
        self::assertSame('SW10042-4', $doc->getNumber());
        self::assertSame('SW10042-4', $doc->getConfig()['documentNumber'] ?? null);
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame('SW10042-4', $sent['invoice']['number']);
    }

    public function testANumberIssuedBeforeEveryDocumentWasDeletedIsNotIssuedAgain(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        // SW10042 was issued, then its document was deleted. The buyer may hold it.
        $numbers = NumberDatabase::connect();
        NumberDatabase::issued($numbers, $order->getId(), 'SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-2', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame('SW10042-2', $sent['invoice']['number']);
        self::assertSame(
            [['number' => 'SW10042', 'order_id' => $order->getId()], ['number' => 'SW10042-2', 'order_id' => $order->getId()]],
            self::issuedRows($numbers),
        );
    }

    public function testANumberAnotherOrderIssuedIsNotIssuedAgain(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('A-1-2');
        // Order A-1 issued A-1-2 for its second document, which was deleted since.
        $numbers = NumberDatabase::connect();
        NumberDatabase::issued($numbers, Uuid::randomHex(), 'A-1-2');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('A-1-2-2', $result->getOrderSuccess($order->getId())?->getNumber());
    }

    public function testACreateBeforeTheLastDocumentIsStoredTakesTheNextNumber(): void
    {
        // Shopware stores a document after the renderer returns. A second create
        // that gets the lock in between finds no document yet, only the number
        // the first one recorded.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $renderer = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers);

        $created = [];
        foreach ([1, 2] as $create) {
            $result = $renderer->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());
            $created[] = $result->getOrderSuccess($order->getId())?->getNumber();
        }

        self::assertSame(['SW10042', 'SW10042-2'], $created);
        self::assertSame(['SW10042', 'SW10042-2'], array_column(self::issuedRows($numbers), 'number'));
        // The first document is not stored yet, so its issue date is not known.
        $references = array_map(
            static fn (array $call): mixed => json_decode((string) $call['body'], true)['invoice']['precedingInvoiceReference'] ?? null,
            $http->calls,
        );
        self::assertSame([null, ['id' => 'SW10042']], $references);
    }

    public function testTwoOrdersCreatingAtOnceTakeDifferentNumbers(): void
    {
        // Order A-1 creates its second document while order A-1-2 creates its
        // first: A-1's generate call runs A-1-2's create. Each order has its own
        // lock, and both orders' next number is in A-1-2's form.
        $numbers = NumberDatabase::connect();
        $locks = new LockFactory(new InMemoryStore());
        $ok = ['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']];
        $first = $this->businessOrder('A-1');
        $second = $this->businessOrder('A-1-2');

        $secondHttp = new FakeHttpClient($ok);
        $secondRenderer = $this->renderer($second, $this->config('zugferd', 'xml'), $secondHttp, locks: $locks, numbers: $numbers, otherOrders: ['A-1']);
        $secondResult = null;
        $firstHttp = new FakeHttpClient($ok, function () use ($secondRenderer, $second, &$secondResult): void {
            $secondResult = $secondRenderer->render([$second->getId() => $this->operation($second->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());
        });
        $firstResult = $this->renderer($first, $this->config('zugferd', 'xml'), $firstHttp, existingNumbers: ['A-1'], locks: $locks, numbers: $numbers)
            ->render([$first->getId() => $this->operation($first->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $sent = static fn (FakeHttpClient $http): array => array_map(
            static fn (array $call): mixed => json_decode((string) $call['body'], true)['invoice']['number'],
            $http->calls,
        );
        self::assertSame(
            ['A-1-2', 'A-1-2-2'],
            [$firstResult->getOrderSuccess($first->getId())?->getNumber(), $secondResult?->getOrderSuccess($second->getId())?->getNumber()],
        );
        self::assertSame([['A-1-2'], ['A-1-2-2']], [$sent($firstHttp), $sent($secondHttp)]);
        self::assertSame(
            [['number' => 'A-1-2', 'order_id' => $first->getId()], ['number' => 'A-1-2-2', 'order_id' => $second->getId()]],
            self::issuedRows($numbers),
        );
    }

    public function testTheOrdersNumberLockIsHeldThroughTheGenerateCall(): void
    {
        $order = $this->businessOrder('SW10042');
        $locks = new LockFactory(new InMemoryStore());
        $other = $locks->createLock(BeliqInvoiceRenderer::NUMBER_LOCK . $order->getId());
        $otherOrder = $locks->createLock(BeliqInvoiceRenderer::NUMBER_LOCK . Uuid::randomHex());
        $heldDuringGenerate = null;
        $http = new FakeHttpClient(
            ['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']],
            static function () use ($other, $otherOrder, &$heldDuringGenerate): void {
                $heldDuringGenerate = !$other->acquire(false);
                // Another order's create is not held up.
                self::assertTrue($otherOrder->acquire(false));
                $otherOrder->release();
            },
        );

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, locks: $locks)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNotNull($result->getOrderSuccess($order->getId()));
        self::assertTrue($heldDuringGenerate);
        self::assertTrue($other->acquire(false), 'released after the create');
    }

    public function testAFailedGenerateRecordsNoNumberAndReleasesTheLock(): void
    {
        $http = new FakeHttpClient(['status' => 422, 'body' => '{"error":{"code":"VALIDATION","message":"bad"}}', 'headers' => ['content-type' => 'application/json']]);
        $order = $this->businessOrder('SW10042');
        $locks = new LockFactory(new InMemoryStore());
        $numbers = NumberDatabase::connect();

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, locks: $locks, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNotNull($result->getOrderError($order->getId()));
        // No document holds SW10042, so the next create still takes it.
        self::assertSame([], self::issuedRows($numbers));
        self::assertTrue($locks->createLock(BeliqInvoiceRenderer::NUMBER_LOCK . $order->getId())->acquire(false));
    }

    public function testANumberTheTableRefusesEndsTheCreateBeforeTheGenerateCall(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $numbers->executeStatement("CREATE TRIGGER refuse BEFORE INSERT ON beliq_invoice_number BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $locks = new LockFactory(new InMemoryStore());

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, locks: $locks, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNotNull($result->getOrderError($order->getId()));
        self::assertSame([], $http->calls);
        self::assertTrue($locks->createLock(BeliqInvoiceRenderer::NUMBER_LOCK . $order->getId())->acquire(false));
    }

    public function testAFailedReleaseKeepsTheGeneratesError(): void
    {
        $http = new FakeHttpClient(['status' => 422, 'body' => '{"error":{"code":"VALIDATION","message":"bad"}}', 'headers' => ['content-type' => 'application/json']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $numbers->executeStatement("CREATE TRIGGER refuse BEFORE DELETE ON beliq_invoice_number BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $logger = self::recordingLogger();

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers, logger: $logger)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $error = $result->getOrderError($order->getId());
        self::assertInstanceOf(BeliqApiException::class, $error);
        self::assertSame('VALIDATION', $error->apiCode);
        self::assertSame(['beliq invoice number not released'], $logger->messages);
        self::assertSame(['SW10042' => IssuedInvoiceNumbers::RESERVED], self::statuses($numbers));
    }

    public function testAFailedMarkKeepsTheBilledDocument(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $numbers->executeStatement("CREATE TRIGGER refuse BEFORE UPDATE ON beliq_invoice_number BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $logger = self::recordingLogger();

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers, logger: $logger)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderError($order->getId()));
        self::assertSame('SW10042', $result->getOrderSuccess($order->getId())?->getNumber());
        self::assertSame(['beliq invoice number not marked issued'], $logger->messages);
        self::assertSame(['SW10042' => IssuedInvoiceNumbers::RESERVED], self::statuses($numbers));
    }

    public function testAFailedGenerateUnderAReusedNumberKeepsItsRow(): void
    {
        // With a lock store per server, the reserved row can belong to a call
        // still under way on another server.
        $http = new FakeHttpClient(['status' => 422, 'body' => '{"error":{"code":"VALIDATION","message":"bad"}}', 'headers' => ['content-type' => 'application/json']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        (new IssuedInvoiceNumbers($numbers))->reserve($order->getId(), 'SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNotNull($result->getOrderError($order->getId()));
        self::assertSame('SW10042', json_decode((string) $http->lastCall()['body'], true)['invoice']['number']);
        self::assertSame(['SW10042' => IssuedInvoiceNumbers::RESERVED], self::statuses($numbers));
    }

    public function testAnotherOrderReservingThePickedNumberFirstMakesTheCreateTakeTheNext(): void
    {
        // Between this create's read of the numbers and its reservation, another
        // order's create reserves the number it picked.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $planted = self::planting($numbers, ['SW10042']);

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers, duringNumberSearch: $planted)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-2', $result->getOrderSuccess($order->getId())?->getNumber());
        self::assertCount(1, $http->calls);
        self::assertSame('SW10042-2', json_decode((string) $http->lastCall()['body'], true)['invoice']['number']);
        self::assertSame(
            ['number' => 'SW10042-2', 'order_id' => $order->getId()],
            array_values(array_filter(self::issuedRows($numbers), static fn (array $row): bool => $row['order_id'] === $order->getId()))[0] ?? null,
        );
    }

    public function testThreeNumbersLostToOtherOrdersEndTheCreateWithoutAGenerateCall(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $planted = self::planting($numbers, ['SW10042', 'SW10042-2', 'SW10042-3', 'SW10042-4']);

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers, duringNumberSearch: $planted)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        self::assertNotNull($result->getOrderError($order->getId()));
        self::assertSame([], $http->calls);
        self::assertSame(['SW10042', 'SW10042-2', 'SW10042-3'], array_column(self::issuedRows($numbers), 'number'));
    }

    public function testARetryAfterAGenerateWhoseProcessWasKilledSendsTheSameRequest(): void
    {
        // The order holds SW10042. A create reserves SW10042-2, and its process is
        // killed during the generate call: the table stays as it was then.
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        $atKill = null;
        $killed = new FakeHttpClient(
            ['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']],
            static function () use ($numbers, &$atKill): void {
                $atKill = $numbers->fetchAllAssociative('SELECT * FROM ' . IssuedInvoiceNumbers::TABLE);
            },
        );
        $this->renderer($order, $this->config('zugferd', 'xml'), $killed, existingNumbers: ['SW10042'], numbers: $numbers, issueDates: ['SW10042' => '2026-11-20'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $afterKill = NumberDatabase::connect();
        foreach ($atKill ?? [] as $row) {
            $afterKill->insert(IssuedInvoiceNumbers::TABLE, $row);
        }
        self::assertSame(['SW10042-2' => IssuedInvoiceNumbers::RESERVED], self::statuses($afterKill));
        $retry = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $retry, existingNumbers: ['SW10042'], numbers: $afterKill, issueDates: ['SW10042' => '2026-11-20'])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-2', $result->getOrderSuccess($order->getId())?->getNumber());
        self::assertSame(['SW10042-2' => IssuedInvoiceNumbers::ISSUED], self::statuses($afterKill));
        self::assertSame($killed->lastCall()['body'], $retry->lastCall()['body']);
        $sent = json_decode((string) $retry->lastCall()['body'], true);
        self::assertSame('SW10042-2', $sent['invoice']['number']);
        self::assertSame(['id' => 'SW10042', 'issueDate' => '2026-11-20'], $sent['invoice']['precedingInvoiceReference'] ?? null);
    }

    public function testARetryOfAKilledFirstCreateNamesNoPrecedingInvoice(): void
    {
        // The order's first create reserved SW10042, and its process was killed
        // during the generate call.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        (new IssuedInvoiceNumbers($numbers))->reserve($order->getId(), 'SW10042');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame('SW10042', $sent['invoice']['number']);
        self::assertArrayNotHasKey('precedingInvoiceReference', $sent['invoice']);
        self::assertSame(['SW10042' => IssuedInvoiceNumbers::ISSUED], self::statuses($numbers));
    }

    public function testAnOwnReservedNumberADocumentHoldsIsNotSentAgain(): void
    {
        // SW10042-2's generate call returned and its document was stored, but
        // its row was not marked issued.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $numbers = NumberDatabase::connect();
        NumberDatabase::issued($numbers, $order->getId(), 'SW10042');
        (new IssuedInvoiceNumbers($numbers))->reserve($order->getId(), 'SW10042-2');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, existingNumbers: ['SW10042', 'SW10042-2'], numbers: $numbers)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('SW10042-3', $result->getOrderSuccess($order->getId())?->getNumber());
        $sent = json_decode((string) $http->lastCall()['body'], true);
        self::assertSame(['id' => 'SW10042-2'], $sent['invoice']['precedingInvoiceReference'] ?? null);
    }

    public function testAFailedLockReleaseKeepsTheBilledDocument(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10042');
        $store = new class implements PersistingStoreInterface {
            private InMemoryStore $inner;

            public function __construct()
            {
                $this->inner = new InMemoryStore();
            }

            public function save(Key $key): void
            {
                $this->inner->save($key);
            }

            public function delete(Key $key): void
            {
                throw new \RuntimeException('lock store unreachable');
            }

            public function exists(Key $key): bool
            {
                return $this->inner->exists($key);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->inner->putOffExpiration($key, $ttl);
            }
        };
        $logger = self::recordingLogger();

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, locks: new LockFactory($store), logger: $logger)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderError($order->getId()));
        self::assertSame('SW10042', $result->getOrderSuccess($order->getId())?->getNumber());
        self::assertSame(['beliq invoice number lock not released'], $logger->messages);
    }

    public function testThePreviewIsALocalNoticeAndMakesNoBeliqCall(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10051');

        // What DocumentController::previewDocument sends for the Preview button of
        // the admin's create-document dialog.
        $operation = new DocumentGenerateOperation($order->getId(), 'pdf', [], null, false, true);

        $result = $this->renderer($order, $this->config('xrechnung', 'xml'), $http)
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame([], $http->calls, 'a preview must not bill a beliq generate');
        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc, 'without a result Shopware shows the merchant a generation error');
        self::assertSame(BeliqInvoiceRenderer::PREVIEW_NOTICE, $doc->getContent());
        self::assertSame('text/plain; charset=utf-8', $doc->getContentType());
    }

    public function testThePreviewOfAnOrderTheCreateWouldSkipIsNoNotice(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->privateOrder('SW10052');
        $operation = new DocumentGenerateOperation($order->getId(), 'pdf', [], null, false, true);

        // A notice would ask the merchant to create a document that the
        // business-only setting then skips.
        $result = $this->renderer($order, $this->config('zugferd', 'xml', businessOnly: true), $http)
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        self::assertSame([], $http->calls);
    }

    public function testThePreviewOfAnOrderMissingDataShowsTheMissingValue(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->businessOrder('SW10053');
        $order->setShippingCosts(new CalculatedPrice(
            4.95,
            4.95,
            new CalculatedTaxCollection([new CalculatedTax(0.79, 19.0, 4.95)]),
            new TaxRuleCollection(),
        ));
        $order->setPrice(OrderPrice::of($order));
        $operation = new DocumentGenerateOperation($order->getId(), 'pdf', [], null, false, true);

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        $error = $result->getOrderError($order->getId());
        self::assertNotNull($error, 'the create would fail, so the preview says why');
        self::assertStringContainsString('no delivery that carries them', $error->getMessage());
        self::assertSame([], $http->calls);
    }

    public function testAStoredDocumentIsNotRenderedAgainForAnotherFileType(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10048');

        // What DocumentGenerator::readDocument sends when an XML beliq invoice is
        // read as pdf, the default of the Admin API download.
        $operation = $this->operation($order->getId(), 'pdf');
        $operation->setDocumentId('0196f4b2c1a07d3e9b5a8c2f4e6d1b02');

        $result = $this->renderer($order, $this->config('xrechnung', 'xml'), $http, existingNumbers: ['SW10048'])
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()), 'a stored document must not be replaced');
        self::assertNull($result->getOrderError($order->getId()), 'declining the re-render is not an error');
        self::assertSame([], $http->calls, 'no second beliq generate for a document that exists');
    }

    public function testXrechnungOmitsTheProfileInTheGenerateBody(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10044');

        $this->renderer($order, $this->config('xrechnung', 'xml'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $sent = json_decode($http->lastCall()['body'], true);
        self::assertSame('xrechnung', $sent['standard']);
        self::assertArrayNotHasKey('profile', $sent, 'profile must be omitted for xrechnung');
    }

    public function testXrechnungWithThePdfSettingStillRequestsXml(): void
    {
        // The Output setting defaults to PDF and XRechnung has no hybrid PDF, so
        // this pairing is the plugin's most likely misconfiguration. Sending it as
        // asked is a 400 on every order; the setting's own label ("PDF (hybrid,
        // where the format supports it)") says XML is what it means here.
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $order = $this->businessOrder('SW10046');

        $result = $this->renderer($order, $this->config('xrechnung', 'pdf'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        $sent = json_decode($http->lastCall()['body'], true);
        self::assertSame('xrechnung', $sent['standard']);
        self::assertSame('xml', $sent['output'], 'xrechnung has no hybrid PDF, so pdf must resolve to xml');

        $doc = $result->getOrderSuccess($order->getId());
        self::assertNotNull($doc);
        self::assertSame('xml', $doc->getFileExtension());
    }

    public function testZugferdWithThePdfSettingStillRequestsPdf(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '%PDF-1.3 fake', 'headers' => ['content-type' => 'application/pdf']]);
        $order = $this->businessOrder('SW10047');

        $this->renderer($order, $this->config('zugferd', 'pdf'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'pdf')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertSame('pdf', json_decode($http->lastCall()['body'], true)['output']);
    }

    public function testPrivateOrderUnderBusinessOnlyIsSkippedWithoutCallingTheApi(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->privateOrder('SW10045');

        $result = $this->renderer($order, $this->config('zugferd', 'xml', businessOnly: true), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()), 'a private order must be skipped under business-only');
        self::assertNull($result->getOrderError($order->getId()), 'skipping is a no-op, not an error');
        self::assertSame([], $http->calls, 'no beliq call may be made for a skipped order');
    }

    public function testApiFailureBecomesARenderError(): void
    {
        $http = new FakeHttpClient(['status' => 422, 'body' => '{"error":{"code":"VALIDATION","message":"bad"}}', 'headers' => ['content-type' => 'application/json']]);
        $order = $this->businessOrder('SW10046');

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        self::assertNotNull($result->getOrderError($order->getId()));
    }

    /**
     * The shipping line takes the name of the order's shipping method in the
     * order's language, as Shopware's own invoice does. The fake repository
     * resolves a translated field along the Context's language chain the way the
     * DAL does, so the name only comes out German when the order is loaded with
     * the order's language first in that chain.
     */
    public function testShippingLineTakesTheMethodNameInTheOrdersLanguage(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        $german = Uuid::randomHex();
        $order = $this->businessOrder('SW10048');
        $order->setLanguageId($german);
        $order->setShippingCosts(new CalculatedPrice(
            4.95,
            4.95,
            new CalculatedTaxCollection([new CalculatedTax(0.79, 19.0, 4.95)]),
            new TaxRuleCollection(),
        ));
        $order->setPrice(OrderPrice::of($order));
        $repository = $this->translatingRepository($order, [
            Defaults::LANGUAGE_SYSTEM => 'Standard shipping',
            $german => 'Standardversand',
        ]);

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http, orderRepository: $repository)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderError($order->getId()));
        $lines = json_decode($http->lastCall()['body'], true)['invoice']['lines'];
        self::assertSame('Standardversand', $lines[1]['description']);
    }

    /**
     * An order whose shipping method name cannot be read gets no invoice: the
     * line's name (BT-153) has no value the shop holds, and none is made up.
     */
    public function testShippingWithoutAMethodNameIsARenderErrorWithoutCallingTheApi(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->businessOrder('SW10049');
        $order->setShippingCosts(new CalculatedPrice(
            4.95,
            4.95,
            new CalculatedTaxCollection([new CalculatedTax(0.79, 19.0, 4.95)]),
            new TaxRuleCollection(),
        ));
        $order->setPrice(OrderPrice::of($order));

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        $error = $result->getOrderError($order->getId());
        self::assertNotNull($error);
        self::assertStringContainsString('no delivery that carries them', $error->getMessage());
        self::assertSame([], $http->calls);
    }

    /**
     * The business-only setting decides before the conversion, so a consumer
     * order it skips is not failed for a value only its invoice would need.
     */
    public function testPrivateOrderUnderBusinessOnlyIsSkippedBeforeShippingIsChecked(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->privateOrder('SW10050');
        $order->setShippingCosts(new CalculatedPrice(
            4.95,
            4.95,
            new CalculatedTaxCollection([new CalculatedTax(0.79, 19.0, 4.95)]),
            new TaxRuleCollection(),
        ));
        $order->setPrice(OrderPrice::of($order));

        $result = $this->renderer($order, $this->config('zugferd', 'xml', businessOnly: true), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        self::assertNull($result->getOrderError($order->getId()), 'skipping is a no-op, not an error');
        self::assertSame([], $http->calls);
    }

    /**
     * Shopware records that no VAT was charged, not why, so a tax-free order
     * whose shipping country the plugin cannot read gets no invoice and beliq
     * is not called.
     */
    public function testATaxFreeOrderIsARenderErrorWithoutCallingTheApi(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->businessOrder('SW10051');
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setPrice(OrderPrice::of($order));

        $result = $this->renderer($order, $this->config('zugferd', 'xml'), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        $error = $result->getOrderError($order->getId());
        self::assertInstanceOf(MissingOrderDataException::class, $error);
        self::assertStringContainsString('Shopware marked order SW10051 as tax free', $error->getMessage());
        self::assertSame([], $http->calls);
    }

    /**
     * An order in category K sends, as its actual delivery date, the day the
     * state machine history records its delivery was set to shipped.
     */
    public function testACategoryKOrderSendsTheDayItsDeliveryWasSetToShipped(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
        [$order, $deliveryId] = $this->intraCommunityOrder('SW10053');

        $result = $this->renderer($order, $this->intraCommunityConfig(), $http, shipped: [[$deliveryId, '2026-07-02T08:00:00+00:00']])
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderError($order->getId()));
        self::assertIsString($http->lastCall()['body']);
        $sent = json_decode($http->lastCall()['body'], true);
        self::assertSame(['date' => '2026-07-02', 'address' => ['countryCode' => 'AT']], $sent['invoice']['delivery']);
        self::assertSame('K', $sent['invoice']['taxSummary'][0]['vatCategoryCode']);
    }

    public function testTheDayADeliveryWasSetToShippedIsTheDayInTheBusinessTimeZone(): void
    {
        $sent = [];
        foreach (['Europe/Berlin', null] as $businessZone) {
            $http = new FakeHttpClient(['status' => 200, 'body' => '<x/>', 'headers' => ['content-type' => 'application/xml']]);
            [$order, $deliveryId] = $this->intraCommunityOrder('SW10053');
            $order->getSalesChannel()?->setBusinessTimeZone($businessZone);
            $this->renderer(
                $order,
                $this->intraCommunityConfig(),
                $http,
                shipped: [[$deliveryId, '2026-11-30T23:30:00+00:00']],
                clock: new TestClock((new \DateTimeImmutable('2026-11-30T23:30:00Z'))->getTimestamp()),
            )->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());
            $invoice = json_decode((string) $http->lastCall()['body'], true)['invoice'];
            $sent[] = [$invoice['issueDate'], $invoice['delivery']['date']];
        }

        self::assertSame([['2026-12-01', '2026-12-01'], ['2026-11-30', '2026-11-30']], $sent);
    }

    public function testATaxFreeOrderTheBusinessOnlySettingSkipsRecordsNoError(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => 'unused', 'headers' => []]);
        $order = $this->privateOrder('SW10052');
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setPrice(OrderPrice::of($order));

        $result = $this->renderer($order, $this->config('zugferd', 'xml', businessOnly: true), $http)
            ->render([$order->getId() => $this->operation($order->getId(), 'xml')], Context::createDefaultContext(), new DocumentRendererConfig());

        self::assertNull($result->getOrderSuccess($order->getId()));
        self::assertNull($result->getOrderError($order->getId()), 'skipping is a no-op, not an error');
        self::assertSame([], $http->calls);
    }

    public function testSupportsIsTheBeliqDocumentType(): void
    {
        $http = new FakeHttpClient(['status' => 200, 'body' => '', 'headers' => []]);
        $order = $this->businessOrder('SW1');

        self::assertSame(BeliqInvoiceRenderer::TYPE, $this->renderer($order, $this->config('zugferd', 'xml'), $http)->supports());
    }

    /**
     * A tax-free order to a business in Austria with one delivery, which the
     * intra-community setting puts in category K.
     *
     * @return array{0: OrderEntity, 1: string} the order and its delivery's id
     */
    private function intraCommunityOrder(string $number): array
    {
        $order = $this->businessOrder($number);
        $order->setTaxStatus(CartPrice::TAX_STATE_FREE);
        $order->setPrice(OrderPrice::of($order));
        $order->getOrderCustomer()?->setVatIds(['ATU12345678']);
        $country = new CountryEntity();
        $country->setUniqueIdentifier(Uuid::randomHex());
        $country->setId(Uuid::randomHex());
        $country->setIso('AT');
        $country->setIsEu(true);
        $shipTo = $this->address('Ring 1', '1010', 'Wien', 'AT', 'Kaeufer GmbH');
        $shipTo->setCountry($country);
        $delivery = new OrderDeliveryEntity();
        $delivery->setId(Uuid::randomHex());
        $delivery->setUniqueIdentifier($delivery->getId());
        $delivery->setShippingCosts($order->getShippingCosts());
        $delivery->setShippingOrderAddress($shipTo);
        $order->setDeliveries(new OrderDeliveryCollection([$delivery]));

        return [$order, $delivery->getId()];
    }

    private function intraCommunityConfig(): PluginConfigProvider
    {
        return $this->config('xrechnung', 'xml', extra: [
            'taxFreeEuBusiness' => 'K',
            'intraCommunityReasonCode' => 'VATEX-EU-IC',
        ]);
    }

    /**
     * @param list<string> $existingNumbers numbers of the beliq documents already on the order
     * @param EntityRepository<OrderCollection>|null $orderRepository
     * @param list<array{0: string, 1: string}> $shipped delivery id and time of each move from open to shipped
     * @param array<string, string> $issueDates by number, the issue date a beliq document recorded
     * @param list<string> $otherOrders numbers of beliq documents on other orders
     * @param array<string, string> $userZones by admin user id, the time zone in the user's profile
     */
    private function renderer(
        OrderEntity $order,
        PluginConfigProvider $configProvider,
        FakeHttpClient $http,
        array $existingNumbers = [],
        ?EntityRepository $orderRepository = null,
        array $shipped = [],
        ?LockFactory $locks = null,
        ?Connection $numbers = null,
        ?LoggerInterface $logger = null,
        array $issueDates = [],
        array $otherOrders = [],
        ?ClockInterface $clock = null,
        array $userZones = [],
        ?\Closure $duringNumberSearch = null,
    ): BeliqInvoiceRenderer {
        if ($orderRepository === null) {
            $orderRepository = $this->createMock(EntityRepository::class);
            $orderRepository->method('search')->willReturnCallback(
                fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                    'order',
                    1,
                    new OrderCollection([$order]),
                    null,
                    $criteria,
                    $context,
                ),
            );
        }

        return new BeliqInvoiceRenderer(
            $orderRepository,
            $configProvider,
            new OrderAdapter(),
            new InvoiceMapper(),
            $this->lookup($order->getId(), $existingNumbers, $issueDates, $otherOrders, $duringNumberSearch),
            $this->shippedDates($shipped),
            new InvoiceDayZones($this->users($userZones)),
            new IssuedInvoiceNumbers($numbers ?? NumberDatabase::connect()),
            $locks ?? new LockFactory(new InMemoryStore()),
            $logger ?? new NullLogger(),
            $clock ?? new TestClock(self::NOW),
            $http,
        );
    }

    /**
     * @param list<array{0: string, 1: string}> $shipped
     */
    private function shippedDates(array $shipped): DeliveryShippedDates
    {
        $state = static function (string $technicalName): StateMachineStateEntity {
            $state = new StateMachineStateEntity();
            $state->setId(Uuid::randomHex());
            $state->setUniqueIdentifier($state->getId());
            $state->setTechnicalName($technicalName);

            return $state;
        };
        $entries = [];
        foreach ($shipped as [$deliveryId, $at]) {
            $entry = new StateMachineHistoryEntity();
            $entry->setId(Uuid::randomHex());
            $entry->setUniqueIdentifier($entry->getId());
            $entry->setReferencedId($deliveryId);
            $entry->setFromStateMachineState($state('open'));
            $entry->setToStateMachineState($state('shipped'));
            $entry->setCreatedAt(new \DateTimeImmutable($at));
            $entries[] = $entry;
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'state_machine_history',
                count($entries),
                new StateMachineHistoryCollection($entries),
                null,
                $criteria,
                $context,
            ),
        );

        return new DeliveryShippedDates($repository);
    }

    /**
     * @param array<string, string> $zones by admin user id, the time zone in the user's profile
     *
     * @return EntityRepository<UserCollection>
     */
    private function users(array $zones): EntityRepository
    {
        $users = [];
        foreach ($zones as $id => $zone) {
            $user = new UserEntity();
            $user->setId($id);
            $user->setUniqueIdentifier($id);
            $user->setUsername('admin-' . substr($id, 0, 6));
            $user->setTimeZone($zone);
            $users[] = $user;
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($users): EntitySearchResult {
                $found = array_values(array_filter(
                    $users,
                    static fn (UserEntity $user): bool => in_array($user->getId(), $criteria->getIds(), true),
                ));

                return new EntitySearchResult('user', count($found), new UserCollection($found), null, $criteria, $context);
            },
        );

        return $repository;
    }

    /**
     * An order repository that loads the order's delivery and its shipping method
     * only when the Criteria asks for `deliveries.shippingMethod`, and fills the
     * method's name the way the DAL's EntityHydrator does: `translated` holds the
     * first value along the Context's language chain, and the plain field holds
     * the value of the chain's first language or null.
     *
     * @param array<string, string> $nameByLanguage
     *
     * @return EntityRepository<OrderCollection>
     */
    private function translatingRepository(OrderEntity $order, array $nameByLanguage): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($order, $nameByLanguage): EntitySearchResult {
                $loaded = clone $order;
                $deliveries = $criteria->hasAssociation('deliveries')
                    ? $criteria->getAssociation('deliveries')
                    : null;
                if ($deliveries !== null && $deliveries->hasAssociation('shippingMethod')) {
                    $chain = $context->getLanguageIdChain();
                    $translated = null;
                    foreach ($chain as $languageId) {
                        if (isset($nameByLanguage[$languageId])) {
                            $translated = $nameByLanguage[$languageId];
                            break;
                        }
                    }

                    $method = new ShippingMethodEntity();
                    $method->setUniqueIdentifier(Uuid::randomHex());
                    $method->setId(Uuid::randomHex());
                    $method->setName($nameByLanguage[$chain[0]] ?? null);
                    $method->setTranslated(['name' => $translated]);

                    $delivery = new OrderDeliveryEntity();
                    $delivery->setUniqueIdentifier(Uuid::randomHex());
                    $delivery->setId(Uuid::randomHex());
                    $delivery->setShippingMethodId($method->getId());
                    $delivery->setShippingMethod($method);
                    $delivery->setShippingCosts($order->getShippingCosts());
                    $loaded->setDeliveries(new OrderDeliveryCollection([$delivery]));
                }

                return new EntitySearchResult('order', 1, new OrderCollection([$loaded]), null, $criteria, $context);
            },
        );

        return $repository;
    }

    /**
     * beliq documents, read as the DAL reads them for the order filter only. The
     * number filters are left to InvoiceDocumentLookupTest.
     *
     * @param list<string> $numbers beliq documents on the order
     * @param array<string, string> $issueDates by number, the issue date a document recorded
     * @param list<string> $otherOrders beliq documents on another order
     */
    private function lookup(string $orderId, array $numbers, array $issueDates = [], array $otherOrders = [], ?\Closure $duringNumberSearch = null): InvoiceDocumentLookup
    {
        $documents = [];
        foreach ([[$numbers, $orderId], [$otherOrders, Uuid::randomHex()]] as [$list, $documentOrderId]) {
            foreach ($list as $number) {
                $document = new DocumentEntity();
                $document->setId(Uuid::randomHex());
                $document->setUniqueIdentifier($document->getId());
                $document->setOrderId($documentOrderId);
                $document->setDocumentNumber($number);
                $config = ['documentNumber' => $number];
                if (isset($issueDates[$number])) {
                    $config[BeliqInvoiceRenderer::ISSUE_DATE_CONFIG] = $issueDates[$number];
                }
                $document->setConfig($config);
                $documents[] = $document;
            }
        }

        $filtered = static function (Criteria $criteria) use ($documents): array {
            foreach ($criteria->getFilters() as $filter) {
                if ($filter instanceof EqualsFilter && $filter->getField() === 'orderId') {
                    $documents = array_filter($documents, static fn (DocumentEntity $document): bool => $document->getOrderId() === $filter->getValue());
                }
                if ($filter instanceof EqualsFilter && $filter->getField() === 'documentNumber') {
                    $documents = array_filter($documents, static fn (DocumentEntity $document): bool => strcasecmp((string) $document->getDocumentNumber(), (string) $filter->getValue()) === 0);
                }
            }

            return array_values($documents);
        };

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($filtered, $duringNumberSearch): EntitySearchResult {
                if ($duringNumberSearch !== null && array_filter($criteria->getFilters(), static fn ($filter): bool => $filter instanceof OrFilter) !== []) {
                    $duringNumberSearch();
                }
                $found = $filtered($criteria);

                return new EntitySearchResult('document', count($found), new DocumentCollection($found), null, $criteria, $context);
            },
        );
        $documentRepository->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($filtered): IdSearchResult {
                $rows = array_map(static fn (DocumentEntity $document): array => ['primaryKey' => $document->getId(), 'data' => []], $filtered($criteria));

                return new IdSearchResult(count($rows), $rows, $criteria, $context);
            },
        );

        return new InvoiceDocumentLookup($documentRepository);
    }

    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }

    /**
     * @return list<array{number: string, order_id: string}>
     */
    private static function issuedRows(Connection $numbers): array
    {
        return array_map(
            static fn (array $row): array => ['number' => $row['number'], 'order_id' => Uuid::fromBytesToHex($row['order_id'])],
            $numbers->fetchAllAssociative('SELECT number, order_id FROM ' . IssuedInvoiceNumbers::TABLE . ' ORDER BY number'),
        );
    }

    /**
     * @return array<string, string> the status of each number
     */
    private static function statuses(Connection $numbers): array
    {
        /** @var array<string, string> */
        return $numbers->fetchAllKeyValue('SELECT number, status FROM ' . IssuedInvoiceNumbers::TABLE . ' ORDER BY number');
    }

    /**
     * Reserves the next of the numbers for another order on each number search,
     * as another order's create would between this create's read and its
     * reservation.
     *
     * @param list<string> $planted
     */
    private static function planting(Connection $numbers, array $planted): \Closure
    {
        return static function () use ($numbers, &$planted): void {
            $number = array_shift($planted);
            if ($number !== null) {
                (new IssuedInvoiceNumbers($numbers))->reserve(Uuid::randomHex(), $number);
            }
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    private function operation(string $orderId, string $fileType, array $config = []): DocumentGenerateOperation
    {
        return new DocumentGenerateOperation($orderId, $fileType, $config);
    }

    /**
     * A real PluginConfigProvider over a mocked SystemConfigService, so the config
     * resolution the renderer depends on is exercised for real rather than doubled.
     */
    /**
     * @param array<string, mixed> $extra
     */
    private function config(string $standard, string $output, bool $businessOnly = true, array $extra = []): PluginConfigProvider
    {
        $values = [
            'enabled' => true,
            'apiKey' => 'blq_test',
            'baseUrl' => 'https://api.beliq.eu',
            'standard' => $standard,
            'profile' => 'en16931',
            'output' => $output,
            'businessOnly' => $businessOnly,
            'triggerEvent' => 'state_enter.order_transaction.state.paid',
            'zeroRateCategory' => 'Z',
            'sellerName' => 'Seller GmbH',
            'sellerVatId' => 'DE999999999',
            'sellerCity' => 'Berlin',
            'sellerPostalCode' => '10115',
            'sellerCountryCode' => 'DE',
        ] + $extra;

        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key): mixed => $values[substr($key, strlen(PluginConfigProvider::DOMAIN))] ?? null,
        );

        return new PluginConfigProvider($systemConfig);
    }

    private function businessOrder(string $number): OrderEntity
    {
        return $this->order(
            $number,
            $this->customer('buyer@acme.test', 'Ada', 'Byte', 'ACME GmbH', ['DE123456789'], CustomerEntity::ACCOUNT_TYPE_BUSINESS),
            $this->address('Hauptstrasse 1', '10115', 'Berlin', 'DE', 'ACME GmbH'),
        );
    }

    private function privateOrder(string $number): OrderEntity
    {
        return $this->order(
            $number,
            $this->customer('jane@home.test', 'Jane', 'Roe', null, [], CustomerEntity::ACCOUNT_TYPE_PRIVATE),
            $this->address('Wohnweg 4', '20095', 'Hamburg', 'DE', null),
        );
    }

    private function order(string $number, OrderCustomerEntity $customer, OrderAddressEntity $billing): OrderEntity
    {
        $taxes = new CalculatedTaxCollection([new CalculatedTax(38.0, 19.0, 238.0)]);
        $item = new OrderLineItemEntity();
        $item->setUniqueIdentifier(Uuid::randomHex());
        $item->setId(Uuid::randomHex());
        $item->setLabel('Widget');
        $item->setQuantity(2);
        $item->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $item->setUnitPrice(119.0);
        $item->setTotalPrice(238.0);
        $item->setPayload(['productNumber' => 'SW-1']);
        $item->setPrice(new CalculatedPrice(119.0, 238.0, $taxes, new TaxRuleCollection(), 2));

        $currency = new CurrencyEntity();
        $currency->setUniqueIdentifier(Uuid::randomHex());
        $currency->setId(Uuid::randomHex());
        $currency->setIsoCode('EUR');

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $salesChannel->setUniqueIdentifier($salesChannel->getId());
        $salesChannel->setName('Storefront');

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setUniqueIdentifier(Uuid::randomHex());
        $order->setSalesChannelId($salesChannel->getId());
        $order->setSalesChannel($salesChannel);
        $order->setOrderNumber($number);
        $order->setLanguageId(Defaults::LANGUAGE_SYSTEM);
        $order->setOrderDateTime(new \DateTimeImmutable('2026-06-30T10:00:00+00:00'));
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);
        $order->setCurrency($currency);
        $order->setLineItems(new OrderLineItemCollection([$item]));
        $order->setOrderCustomer($customer);
        $order->setBillingAddress($billing);
        $order->setShippingCosts(new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        // The buyer reference XRechnung and Peppol BIS need.
        $order->setCustomFields(['beliq_buyer_reference' => '04011000-12345-67']);
        $order->setItemRounding(new CashRoundingConfig(2, 0.01, true));
        $order->setTotalRounding(new CashRoundingConfig(2, 0.01, true));
        $order->setPrice(OrderPrice::of($order));

        return $order;
    }

    /**
     * @param list<string> $vatIds
     */
    private function customer(string $email, string $firstName, string $lastName, ?string $company, array $vatIds, string $accountType): OrderCustomerEntity
    {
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
        $orderCustomer->setCustomer($customer);

        return $orderCustomer;
    }

    private function address(string $street, string $zipcode, string $city, string $countryIso, ?string $company): OrderAddressEntity
    {
        $country = new CountryEntity();
        $country->setUniqueIdentifier(Uuid::randomHex());
        $country->setId(Uuid::randomHex());
        $country->setIso($countryIso);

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
}
