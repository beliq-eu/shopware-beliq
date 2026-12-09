<?php declare(strict_types=1);

namespace Beliq\Shopware\Document;

use Beliq\Shopware\Config\PluginConfigProvider;
use Beliq\Shopware\Service\BeliqClient;
use Beliq\Shopware\Service\CurlHttpClient;
use Beliq\Shopware\Service\HttpClient;
use Beliq\Shopware\Service\InvoiceMapper;
use Beliq\Shopware\Service\OrderAdapter;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Document\Renderer\AbstractDocumentRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\RenderedDocument;
use Shopware\Core\Checkout\Document\Renderer\RendererResult;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Symfony\Component\Lock\LockFactory;

/**
 * Produces a beliq invoice as a first-class Shopware order document. This renderer
 * is the single place that turns an order into an e-invoice document: it reloads
 * the order with the associations the adapter needs, applies the business-only
 * gate, maps the order onto a beliq generate body, and calls the beliq API. The
 * returned bytes (XRechnung / ZUGFeRD / Factur-X / Peppol BIS, XML or hybrid PDF)
 * become the document's media file.
 *
 * Generating through DocumentGenerator (rather than writing media directly) is
 * what makes the file persist when the trigger fires inside the paid-transition
 * request: DocumentGenerator saves the media in Context::SYSTEM_SCOPE, which the
 * media subsystem requires for a write that happens inside that request.
 */
final class BeliqInvoiceRenderer extends AbstractDocumentRenderer
{
    /**
     * Technical name of the beliq document type (see the registering migration).
     */
    public const TYPE = 'beliq_invoice';

    public const PREVIEW_NAME = 'beliq-invoice-preview.txt';

    /**
     * The key of the lock an order's number is picked under, followed by the order id.
     */
    public const NUMBER_LOCK = 'beliq-invoice-number-';

    /**
     * The key in a beliq document's config that holds its issue date (BT-2), so a
     * later document can name it as the preceding invoice's date (BT-26).
     */
    public const ISSUE_DATE_CONFIG = 'beliqIssueDate';

    public const PREVIEW_NOTICE = "beliq invoice: no preview\n\n"
        . "The plugin does not generate a preview: each document beliq generates counts\n"
        . "toward the documents per month of your beliq plan. Create the document to see it.\n\n"
        . "beliq-Rechnung: keine Vorschau\n\n"
        . "Das Plugin erstellt keine Vorschau: Jedes von beliq erstellte Dokument wird auf\n"
        . "die monatliche Dokumentenanzahl Ihres beliq-Tarifs angerechnet. Erstellen Sie das\n"
        . "Dokument, um es anzuzeigen.\n";

    /**
     * How long the number lock lives in a store that expires locks (Redis, a
     * database). It spans one generate call, and the longest one gives up after
     * RetrySchedule::LATER_ATTEMPT_TIMEOUT_SECONDS (90 s).
     */
    private const NUMBER_LOCK_TTL_SECONDS = 300.0;

    /**
     * How many numbers a create tries to reserve. Each try is lost only to
     * another order's create that reserved the same number since the read.
     */
    private const RESERVE_ATTEMPTS = 3;

    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly PluginConfigProvider $configProvider,
        private readonly OrderAdapter $adapter,
        private readonly InvoiceMapper $mapper,
        private readonly InvoiceDocumentLookup $documents,
        private readonly DeliveryShippedDates $shippedDates,
        private readonly InvoiceDayZones $zones,
        private readonly IssuedInvoiceNumbers $issuedNumbers,
        private readonly LockFactory $locks,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly HttpClient $http = new CurlHttpClient(),
    ) {
    }

    public function supports(): string
    {
        return self::TYPE;
    }

    public function render(array $operations, Context $context, DocumentRendererConfig $rendererConfig): RendererResult
    {
        $result = new RendererResult();

        foreach ($operations as $orderId => $operation) {
            // A document id means Shopware is rendering a stored document again:
            // DocumentGenerator::readDocument does that when a reader asks for a
            // file type the document has no media for, and its default is pdf. The
            // stored document is what beliq returned for the order, so rendering it
            // again would bill a second generate and rewrite its number to the
            // regenerate form. Returning nothing gives that reader a 204. It also
            // means a stored document whose file was lost is never rebuilt under
            // its number: the buyer may hold the original, so a new document,
            // created by hand, takes the next number instead.
            if ($operation->getDocumentId() !== null) {
                continue;
            }

            try {
                $order = $this->loadOrder($operation->getOrderId(), $context);
                if (!$order instanceof OrderEntity) {
                    throw new \RuntimeException('Order not found for beliq document generation.');
                }

                $config = $this->configProvider->get($order->getSalesChannelId());

                // Business-only gate: skipping is a deliberate no-op, not an error.
                // It runs before the conversion, which stops on missing data.
                if (!$config->allowsOrder($this->adapter->toGateOrder($order, $config))) {
                    continue;
                }

                $source = $this->adapter->toSourceOrder(
                    $order,
                    $config,
                    fn (array $deliveryIds): array => $this->shippedDates->forDeliveries(
                        $deliveryIds,
                        $this->zones->ofSalesChannel($order),
                        $context,
                    ),
                );

                $body = $this->mapper->toGenerateBody(
                    $source,
                    $config->standard,
                    $config->effectiveOutput(),
                    $config->effectiveProfile(),
                );
                $issueDate = $this->issueDate($operation, $order, $context);

                // The admin's create-document dialog asks for a preview before the
                // merchant creates the document. A beliq generate counts toward the
                // plan's documents per month, so the preview stops here, after the
                // same local checks as a create, and gets a notice. Returning
                // nothing would show the merchant an error.
                if ($operation->isPreview()) {
                    $result->addSuccess($orderId, new RenderedDocument(
                        '',
                        self::PREVIEW_NAME,
                        'txt',
                        [],
                        'text/plain; charset=utf-8',
                        self::PREVIEW_NOTICE,
                    ));

                    continue;
                }

                // Two creates for one order at once would pick the same number.
                // The lock keeps them apart until this create's number is marked
                // issued; Shopware stores the document only after this method
                // returns. Creates of two orders take different numbers through
                // the reservation's key.
                // No release on destruction: after a failed release below, the
                // destructor would try again and throw outside this method's catch.
                $lock = $this->locks->createLock(self::NUMBER_LOCK . $order->getId(), self::NUMBER_LOCK_TTL_SECONDS, false);
                if (!$lock->acquire(true)) {
                    throw new \RuntimeException('The beliq invoice number lock for the order was not acquired.');
                }
                try {
                    $preceding = $this->documents->precedingInvoice(
                        $order->getId(),
                        $source->number,
                        $this->issuedNumbers->ofOrder($order->getId(), $source->number),
                        $context,
                    );
                    $reused = $this->unansweredNumber($order->getId(), $source->number, $context);
                    $documentNumber = $reused ?? $this->reserveNextNumber($order->getId(), $source->number, $context);

                    $client = new BeliqClient($config->apiKey, $config->baseUrl, $this->http);
                    try {
                        $generated = $client->generate(self::withDocumentFields($body, $documentNumber, $issueDate, $preceding));
                    } catch (\Throwable $e) {
                        // A reused row can belong to a call still under way on
                        // another server, so only this create's own row goes.
                        if ($reused === null) {
                            $this->releaseNumber($order->getId(), $documentNumber);
                        }

                        throw $e;
                    }
                    $this->markIssued($order->getId(), $documentNumber);
                } finally {
                    // A lock store that expires locks frees it after the TTL, so a
                    // failed release does not cost the merchant the document.
                    try {
                        $lock->release();
                    } catch (\Throwable $e) {
                        $this->logger->error('beliq invoice number lock not released', [
                            'orderId' => $order->getId(),
                            'exception' => $e->getMessage(),
                        ]);
                    }
                }

                $isPdf = str_contains($generated['contentType'], 'pdf');
                // The 6.7 signature. 6.6 has a leading `string $html` parameter, so
                // these positional arguments are a TypeError there; composer.json's
                // 6.7 floor rules 6.6 out.
                $result->addSuccess($orderId, new RenderedDocument(
                    $documentNumber,
                    'invoice-' . $documentNumber,
                    $isPdf ? 'pdf' : 'xml',
                    ['documentNumber' => $documentNumber, self::ISSUE_DATE_CONFIG => $issueDate],
                    $isPdf ? 'application/pdf' : 'application/xml',
                    $generated['bytes'],
                ));
            } catch (\Throwable $exception) {
                $result->addError($orderId, $exception);
            }
        }

        return $result;
    }

    public function getDecorated(): AbstractDocumentRenderer
    {
        throw new DecorationPatternException(self::class);
    }

    /**
     * The order's own reserved number whose generate call never answered,
     * because its process was killed. Sending it again makes the repeat the same
     * request, which beliq does not charge again inside 15 minutes
     * (RetrySchedule). A reserved number a document holds was issued without
     * being marked, so it is not sent again.
     */
    private function unansweredNumber(string $orderId, string $orderNumber, Context $context): ?string
    {
        foreach ($this->issuedNumbers->reservedOfOrder($orderId, $orderNumber) as $reserved) {
            if (!$this->documents->isStored($reserved, $context)) {
                return $reserved;
            }
        }

        return null;
    }

    /**
     * The next free number, reserved through the table's key. When another
     * order reserved it since the read, the numbers are read again. After
     * RESERVE_ATTEMPTS reads in all, the create fails before any generate call.
     */
    private function reserveNextNumber(string $orderId, string $orderNumber, Context $context): string
    {
        for ($attempt = 1; $attempt <= self::RESERVE_ATTEMPTS; ++$attempt) {
            $number = $this->documents->nextNumber($orderNumber, $this->issuedNumbers->inOrderNumberForm($orderNumber), $context);
            try {
                $this->issuedNumbers->reserve($orderId, $number);

                return $number;
            } catch (UniqueConstraintViolationException) {
            }
        }

        throw new \RuntimeException(\sprintf(
            'No beliq invoice number reserved for order %s: other orders reserved each of the %d numbers read.',
            $orderNumber,
            self::RESERVE_ATTEMPTS,
        ));
    }

    /**
     * A failed generate call frees its number, as no invoice was made under it.
     * A failed delete leaves the number used, and the generate's error stands.
     */
    private function releaseNumber(string $orderId, string $number): void
    {
        try {
            $this->issuedNumbers->release($orderId, $number);
        } catch (\Throwable $e) {
            $this->logger->error('beliq invoice number not released', [
                'orderId' => $orderId,
                'number' => $number,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The generate has counted toward the plan by now, so a failed update keeps
     * the document. Its row stays reserved, and a later create of the order
     * sends the number again unless a document holds it by then.
     */
    private function markIssued(string $orderId, string $number): void
    {
        try {
            $this->issuedNumbers->markIssued($orderId, $number);
        } catch (\Throwable $e) {
            $this->logger->error('beliq invoice number not marked issued', [
                'orderId' => $orderId,
                'number' => $number,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The issue date (BT-2) is the day the document is made, as on Shopware's own
     * invoice: the date the create dialog sends, else the clock's now. An instant
     * becomes a day in the zone InvoiceDayZones gives it: the creating admin
     * user's profile zone for the dialog's date, the sales channel's business
     * time zone for the clock.
     */
    private function issueDate(DocumentGenerateOperation $operation, OrderEntity $order, Context $context): string
    {
        $date = $operation->getConfig()['documentDate'] ?? null;
        if ($date === null) {
            return $this->clock->now()->setTimezone($this->zones->ofSalesChannel($order))->format('Y-m-d');
        }

        $documentDate = self::documentDate($date);
        if (is_string($documentDate)) {
            return $documentDate;
        }

        return $documentDate->setTimezone($this->zones->ofDocumentDate($order, $context))->format('Y-m-d');
    }

    /**
     * A documentDate in the shapes Shopware writes, which start with the day:
     * the date picker's ISO 8601 string and the storage format, whose time
     * without an offset is UTC. A plain day names the day in any zone, so it
     * is returned as it is. A day that does not exist (2026-11-31) and a
     * relative phrase (`tomorrow`) are refused, which \DateTimeImmutable alone
     * would roll over or work out.
     *
     * @return string|\DateTimeImmutable the plain day, or the instant
     */
    private static function documentDate(mixed $date): string|\DateTimeImmutable
    {
        if (is_string($date) && preg_match('/^(\d{4}-\d{2}-\d{2})((?:[T ][0-9:.]+(?:Z|[+-]\d{2}:?\d{2})?)?)$/D', $date, $match) === 1) {
            try {
                $at = new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
            } catch (\Exception) {
                $at = null;
            }
            if ($at !== null && $at->format('Y-m-d') === $match[1]) {
                return $match[2] === '' ? $match[1] : $at;
            }
        }

        throw new \InvalidArgumentException('The documentDate of the beliq document is not a date: ' . json_encode($date));
    }

    /**
     * A document created again is a new invoice, not a copy: the order can change
     * between two creates. So the invoice number (BT-1) is the document's own
     * number, which is the order number for the first document and
     * `<order>-<n>` for a later one, and the issue date (BT-2) is the document's
     * own. A later document carries the whole order again, so it corrects the
     * earlier invoice, which is the first use EN 16931-1 names for BG-3, the
     * preceding invoice reference: its number (BT-25), and its issue date
     * (BT-26) when that is known. The order number stays the payment reference
     * and the fallback buyer reference.
     *
     * @param array<string, mixed> $body
     * @param array{number: string, issueDate: ?string}|null $preceding
     *
     * @return array<string, mixed>
     */
    private static function withDocumentFields(array $body, string $number, string $issueDate, ?array $preceding): array
    {
        if (!is_array($body['invoice'] ?? null)) {
            throw new \LogicException('The generate body has no invoice.');
        }
        $body['invoice']['number'] = $number;
        $body['invoice']['issueDate'] = $issueDate;
        if ($preceding !== null) {
            $reference = ['id' => $preceding['number']];
            if ($preceding['issueDate'] !== null) {
                $reference['issueDate'] = $preceding['issueDate'];
            }
            $body['invoice']['precedingInvoiceReference'] = $reference;
        }

        return $body;
    }

    /**
     * The order carried on the state-change event has only a shallow association
     * set. The adapter reads the billing address (with its country), the line
     * items, the customer account type, the currency and the deliveries' shipping
     * method, and InvoiceDayZones reads the sales channel, so the order is
     * reloaded with those associations before mapping.
     *
     * The reload puts the order's language first in the Context's language chain,
     * as Shopware's own InvoiceRenderer does, so the shipping method's name comes
     * out in the language the order was placed in. The caller's Context is left
     * as it is.
     */
    private function loadOrder(string $orderId, Context $context): ?OrderEntity
    {
        $order = $this->orderRepository->search(new Criteria([$orderId]), $context)->getEntities()->first();
        if (!$order instanceof OrderEntity) {
            return null;
        }

        $orderContext = clone $context;
        $orderContext->assign([
            'languageIdChain' => array_values(array_unique(array_filter([
                $order->getLanguageId(),
                ...$context->getLanguageIdChain(),
            ]))),
        ]);

        $criteria = new Criteria([$orderId]);
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('billingAddress.country');
        $criteria->addAssociation('orderCustomer.customer');
        $criteria->addAssociation('currency');
        $criteria->addAssociation('deliveries.shippingMethod');
        $criteria->addAssociation('deliveries.shippingOrderAddress.country');
        $criteria->addAssociation('salesChannel');

        return $this->orderRepository->search($criteria, $orderContext)->getEntities()->first();
    }
}
