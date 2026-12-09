<?php declare(strict_types=1);

namespace Beliq\Shopware\Tests;

use Beliq\Shopware\Document\IssuedInvoiceNumbers;
use Beliq\Shopware\Migration\Migration1795392000BeliqInvoiceNumber;
use Beliq\Shopware\Migration\Migration1796774400BeliqInvoiceNumberStatus;
use Beliq\Shopware\Tests\Support\NumberDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The issued invoice numbers, against a real (SQLite) table: which numbers a new
 * document on an order has to count, of any order.
 */
final class IssuedInvoiceNumbersTest extends TestCase
{
    public function testNumbersInTheOrderNumbersFormsCountFromEveryOrderReservedOrIssued(): void
    {
        $database = NumberDatabase::connect();
        $numbers = new IssuedInvoiceNumbers($database);
        NumberDatabase::issued($database, Uuid::randomHex(), '10000');
        $numbers->reserve(Uuid::randomHex(), '10000-2');
        // Order A-1 issued A-1-2; order A-1-2 has to count it for its own first number.
        NumberDatabase::issued($database, Uuid::randomHex(), 'A-1-2');
        NumberDatabase::issued($database, Uuid::randomHex(), '100000');
        NumberDatabase::issued($database, Uuid::randomHex(), '1000-5');

        self::assertSame(['10000', '10000-2'], self::sorted($numbers->inOrderNumberForm('10000')));
        self::assertSame(['A-1-2'], $numbers->inOrderNumberForm('A-1-2'));
        self::assertSame(['1000-5'], $numbers->inOrderNumberForm('1000'));
        self::assertSame([], $numbers->inOrderNumberForm('100'));
    }

    public function testTheNumbersOfAnOrderAreThoseIssuedForItAndNotReserved(): void
    {
        $database = NumberDatabase::connect();
        $numbers = new IssuedInvoiceNumbers($database);
        $orderA1 = Uuid::randomHex();
        $orderA12 = Uuid::randomHex();
        NumberDatabase::issued($database, $orderA1, 'A-1');
        // Order A-1's second invoice has order A-1-2's first form.
        NumberDatabase::issued($database, $orderA1, 'A-1-2');
        $numbers->reserve($orderA1, 'A-1-3');
        NumberDatabase::issued($database, $orderA12, 'A-1-2-2');
        $numbers->reserve($orderA12, 'A-1-2-3');

        self::assertSame(['A-1', 'A-1-2'], $numbers->ofOrder($orderA1, 'A-1'));
        self::assertSame(['A-1-2-2'], $numbers->ofOrder($orderA12, 'A-1-2'));
        self::assertSame([], $numbers->ofOrder(Uuid::randomHex(), 'A-1'));
        self::assertSame(['A-1-3'], $numbers->reservedOfOrder($orderA1, 'A-1'));
        self::assertSame(['A-1-2-3'], $numbers->reservedOfOrder($orderA12, 'A-1-2'));
        self::assertSame([], $numbers->reservedOfOrder(Uuid::randomHex(), 'A-1'));
    }

    public function testLikeWildcardsInTheOrderNumberMatchLiterally(): void
    {
        $numbers = new IssuedInvoiceNumbers(NumberDatabase::connect());
        $order = Uuid::randomHex();
        $numbers->reserve($order, 'SWx1-2');
        $numbers->reserve(Uuid::randomHex(), 'SW%1-2');
        $numbers->reserve(Uuid::randomHex(), 'SW!1-2');

        self::assertSame([], $numbers->inOrderNumberForm('SW_1'));
        self::assertSame(['SW%1-2'], $numbers->inOrderNumberForm('SW%1'));
        self::assertSame(['SW!1-2'], $numbers->inOrderNumberForm('SW!1'));
        self::assertSame([], $numbers->reservedOfOrder($order, 'SW_1'));
        self::assertSame(['SWx1-2'], $numbers->reservedOfOrder($order, 'SWx1'));
    }

    public function testNumbersCompareWithoutRegardToCase(): void
    {
        $numbers = new IssuedInvoiceNumbers(NumberDatabase::connect());
        $numbers->reserve(Uuid::randomHex(), 'sw-1-2');

        self::assertSame(['sw-1-2'], $numbers->inOrderNumberForm('SW-1'));
        $this->expectException(UniqueConstraintViolationException::class);
        $numbers->reserve(Uuid::randomHex(), 'SW-1-2');
    }

    public function testAReleaseDeletesOnlyTheOrdersReservedNumber(): void
    {
        $database = NumberDatabase::connect();
        $numbers = new IssuedInvoiceNumbers($database);
        $order = Uuid::randomHex();
        $numbers->reserve($order, '10000-2');
        NumberDatabase::issued($database, $order, '10000');
        $numbers->reserve(Uuid::randomHex(), '10000-3');

        $numbers->release($order, '10000-2');
        $numbers->release($order, '10000');
        $numbers->release($order, '10000-3');

        self::assertSame(['10000', '10000-3'], self::sorted($numbers->inOrderNumberForm('10000')));
    }

    public function testMarkingIssuedChangesOnlyTheOrdersReservedNumber(): void
    {
        $numbers = new IssuedInvoiceNumbers(NumberDatabase::connect());
        $order = Uuid::randomHex();
        $numbers->reserve($order, '10000');
        $numbers->reserve(Uuid::randomHex(), '10000-2');

        $numbers->markIssued($order, '10000');
        $numbers->markIssued($order, '10000-2');

        self::assertSame(['10000'], $numbers->ofOrder($order, '10000'));
        self::assertSame([], $numbers->reservedOfOrder($order, '10000'));
        self::assertSame(['10000', '10000-2'], self::sorted($numbers->inOrderNumberForm('10000')));
    }

    /** The SQLite table the tests use must have the migrations' columns and key. */
    public function testTheTestDatabaseHasTheMigrationsColumns(): void
    {
        $create = $this->statements(new Migration1795392000BeliqInvoiceNumber())[0];
        $addStatus = $this->statements(new Migration1796774400BeliqInvoiceNumberStatus())[0];

        preg_match_all('/^\s+`(\w+)`\s+[A-Z]/m', $create, $match);
        preg_match_all('/ADD COLUMN `(\w+)`/', $addStatus, $added);
        $columns = array_column(NumberDatabase::connect()->fetchAllAssociative('PRAGMA table_info(' . IssuedInvoiceNumbers::TABLE . ')'), 'name');

        self::assertSame([...$match[1], ...$added[1]], $columns);
        self::assertStringContainsString('PRIMARY KEY (`number`)', $create);
        self::assertStringContainsString('COLLATE=utf8mb4_unicode_ci', $create);
        self::assertStringNotContainsString('FOREIGN KEY', $create);
        self::assertStringContainsString("CHECK (`status` IN ('reserved', 'issued'))", $addStatus);
    }

    public function testTheTestDatabaseRefusesAnUnknownStatus(): void
    {
        $this->expectException(\Doctrine\DBAL\Exception::class);
        NumberDatabase::connect()->insert(IssuedInvoiceNumbers::TABLE, ['number' => '10000', 'order_id' => Uuid::randomBytes(), 'status' => 'sent']);
    }

    /**
     * The statements a migration runs, against a table without the status column.
     *
     * @return list<string>
     */
    private function statements(MigrationStep $migration): array
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $statement) use (&$statements): int {
            $statements[] = $statement;

            return 0;
        });
        $migration->update($connection);

        return $statements;
    }

    /**
     * @param list<string> $numbers
     *
     * @return list<string>
     */
    private static function sorted(array $numbers): array
    {
        sort($numbers);

        return $numbers;
    }
}
