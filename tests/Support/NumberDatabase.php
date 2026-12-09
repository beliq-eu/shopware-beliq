<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests\Support;

use Beliq\Shopware\Document\IssuedInvoiceNumbers;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * A real database for the issued invoice numbers: SQLite in memory, with the
 * columns of the plugin's migrations in SQLite's types. NOCASE stands in for the
 * migration's case-insensitive MySQL collation; the migrations themselves ran on
 * Dockware.
 */
final class NumberDatabase
{
    public const CREATE = 'CREATE TABLE ' . IssuedInvoiceNumbers::TABLE . ' (
        number TEXT COLLATE NOCASE PRIMARY KEY NOT NULL,
        order_id BLOB NOT NULL,
        status TEXT NOT NULL CHECK (status IN (\'' . IssuedInvoiceNumbers::RESERVED . '\', \'' . IssuedInvoiceNumbers::ISSUED . '\'))
    )';

    public static function connect(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(self::CREATE);

        return $connection;
    }

    /**
     * A number whose generate call returned, as the plugin leaves it.
     */
    public static function issued(Connection $connection, string $orderId, string $number): void
    {
        $numbers = new IssuedInvoiceNumbers($connection);
        $numbers->reserve($orderId, $number);
        $numbers->markIssued($orderId, $number);
    }
}
