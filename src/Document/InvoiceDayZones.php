<?php declare(strict_types=1);

namespace Beliq\Shopware\Document;

use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;

/**
 * The time zone in which an instant becomes an invoice day: the issue date
 * (BT-2) and the actual delivery date (BT-72). EN 16931 sets no zone for
 * either, so both zones come from fields the merchant sets in Shopware's
 * Administration, and the plugin has no zone setting of its own.
 */
final class InvoiceDayZones
{
    /**
     * Shopware stores its dates in UTC, and prints the dates of a sales
     * channel's documents in UTC while the channel has no business time zone.
     */
    private const STORAGE_ZONE = 'UTC';

    /**
     * @param EntityRepository<UserCollection> $userRepository
     */
    public function __construct(private readonly EntityRepository $userRepository)
    {
    }

    /**
     * The zone of a day read from the clock or from the state machine history:
     * the business time zone of the order's sales channel, in which Shopware
     * prints the dates of that channel's documents.
     */
    public function ofSalesChannel(OrderEntity $order): \DateTimeZone
    {
        $salesChannel = $order->getSalesChannel()
            ?? throw new \LogicException('The order was loaded without its sales channel.');
        $zone = $salesChannel->getBusinessTimeZone();
        if ($zone === null) {
            return new \DateTimeZone(self::STORAGE_ZONE);
        }

        return self::open($zone, \sprintf('The business time zone of sales channel "%s"', $salesChannel->getName() ?? $salesChannel->getId()));
    }

    /**
     * The zone of a documentDate. The create dialog's date picker works in the
     * creating admin user's profile zone. A documentDate that no admin user
     * sent, such as one from an integration, is read in the sales channel's
     * zone.
     */
    public function ofDocumentDate(OrderEntity $order, Context $context): \DateTimeZone
    {
        $source = $context->getSource();
        $userId = $source instanceof AdminApiSource ? $source->getUserId() : null;
        if ($userId === null) {
            return $this->ofSalesChannel($order);
        }

        $user = $this->userRepository->search(new Criteria([$userId]), $context)->getEntities()->first();
        if (!$user instanceof UserEntity) {
            throw new \RuntimeException('The admin user who created the beliq document was not found.');
        }

        return self::open($user->getTimeZone(), \sprintf('The time zone in the profile of admin user "%s"', $user->getUsername()));
    }

    /**
     * Shopware's validator accepts a zone name from PHP's list or from Intl's, so
     * a stored zone may be one PHP cannot open. Such a zone stops the create: no
     * zone is put in its place.
     */
    private static function open(string $zone, string $field): \DateTimeZone
    {
        try {
            return new \DateTimeZone($zone);
        } catch (\Exception) {
            throw new \UnexpectedValueException(\sprintf(
                '%s is "%s", which PHP does not know as a time zone, so the plugin cannot tell the invoice\'s day. Choose another zone there, then generate the invoice again.',
                $field,
                $zone,
            ));
        }
    }
}
