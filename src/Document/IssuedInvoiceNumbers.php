<?php declare(strict_types=1);

namespace Beliq\Shopware\Document;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The invoice numbers beliq documents were issued under, in the plugin's own
 * table, one row per number with the order it was issued for. A merchant can
 * delete a document while the buyer still holds the invoice, so the next number
 * is worked out from these as well as from the documents that remain. The table
 * is the plugin's and not an order custom field, because saving an order in the
 * Administration writes the order's custom fields back as they were when it was
 * opened. A deleted order leaves its numbers in the table.
 *
 * A number is reserved before its generate call, so the table's key gives it
 * to one order only, whichever server the create runs on. The row is marked
 * issued once the call has returned, before the order's lock is released. So
 * a row the order's next create finds still reserved is a call that never
 * answered, because its process was killed, and no buyer holds that invoice.
 * With several servers and a lock store each, it can also be a call still
 * under way on another server.
 */
final class IssuedInvoiceNumbers
{
    public const TABLE = 'beliq_invoice_number';

    public const RESERVED = 'reserved';

    public const ISSUED = 'issued';

    private const FORM_CONDITION = '(`number` = :number OR `number` LIKE :prefix ESCAPE \'!\')';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * The numbers of any order, reserved or issued, that equal the order number
     * or start with `<order number>-`: the numbers InvoiceDocumentLookup::nextNumber
     * counts. Read on each call, because another order's create may have reserved
     * a number since the last read. The column's collation compares without
     * regard to case, as Shopware's duplicate check does.
     *
     * @return list<string>
     */
    public function inOrderNumberForm(string $orderNumber): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT `number` FROM `' . self::TABLE . '` WHERE ' . self::FORM_CONDITION,
            self::formParameters($orderNumber),
        );
    }

    /**
     * The numbers of inOrderNumberForm that were issued for this order and are
     * not reserved: InvoiceDocumentLookup::precedingInvoice picks the latest of
     * them. The form condition keeps the read on the primary key's index. A
     * number issued before the order was renumbered (the Admin API allows it)
     * has the old form and is not read.
     *
     * @return list<string>
     */
    public function ofOrder(string $orderId, string $orderNumber): array
    {
        return $this->numbersOfOrder($orderId, $orderNumber, reserved: false);
    }

    /**
     * The order's own reserved numbers in its forms, ordered by number.
     *
     * @return list<string>
     */
    public function reservedOfOrder(string $orderId, string $orderNumber): array
    {
        return $this->numbersOfOrder($orderId, $orderNumber, reserved: true);
    }

    /**
     * @throws UniqueConstraintViolationException when any order holds the number
     */
    public function reserve(string $orderId, string $number): void
    {
        $this->connection->insert(self::TABLE, [
            'number' => $number,
            'order_id' => Uuid::fromHexToBytes($orderId),
            'status' => self::RESERVED,
        ]);
    }

    public function release(string $orderId, string $number): void
    {
        $this->connection->delete(self::TABLE, [
            'number' => $number,
            'order_id' => Uuid::fromHexToBytes($orderId),
            'status' => self::RESERVED,
        ]);
    }

    public function markIssued(string $orderId, string $number): void
    {
        $this->connection->update(
            self::TABLE,
            ['status' => self::ISSUED],
            ['number' => $number, 'order_id' => Uuid::fromHexToBytes($orderId), 'status' => self::RESERVED],
        );
    }

    /**
     * @return list<string>
     */
    private function numbersOfOrder(string $orderId, string $orderNumber, bool $reserved): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT `number` FROM `' . self::TABLE . '` WHERE ' . self::FORM_CONDITION
            . ' AND `order_id` = :orderId AND `status` ' . ($reserved ? '=' : '<>') . ' :reserved ORDER BY `number`',
            self::formParameters($orderNumber) + ['orderId' => Uuid::fromHexToBytes($orderId), 'reserved' => self::RESERVED],
        );
    }

    /**
     * @return array{number: string, prefix: string}
     */
    private static function formParameters(string $orderNumber): array
    {
        return ['number' => $orderNumber, 'prefix' => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $orderNumber) . '-%'];
    }
}
