<?php declare(strict_types=1);

namespace Beliq\Shopware\Migration;

use Beliq\Shopware\Document\IssuedInvoiceNumbers;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;

/**
 * Adds the status of an invoice number: reserved before its generate call,
 * issued once the call has returned. Every row from before this migration was
 * recorded after its generate call, so it becomes issued. The column then has
 * no default, so an insert has to name the status.
 */
class Migration1796774400BeliqInvoiceNumberStatus extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1796774400;
    }

    public function update(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, IssuedInvoiceNumbers::TABLE, 'status')) {
            $connection->executeStatement('
                ALTER TABLE `' . IssuedInvoiceNumbers::TABLE . '`
                ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT \'' . IssuedInvoiceNumbers::ISSUED . '\'
                    CHECK (`status` IN (\'' . IssuedInvoiceNumbers::RESERVED . '\', \'' . IssuedInvoiceNumbers::ISSUED . '\'))
            ');
        }

        $connection->executeStatement('ALTER TABLE `' . IssuedInvoiceNumbers::TABLE . '` ALTER COLUMN `status` DROP DEFAULT');
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
