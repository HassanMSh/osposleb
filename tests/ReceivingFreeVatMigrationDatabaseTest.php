<?php

namespace Tests;

use App\Database\Migrations\Migration_receivings_free_vat_currency;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212000000_receivings_free_vat_currency.php';

/**
 * Covers the receiving free quantity, VAT, currency, and setting migration rollback.
 *
 * @internal
 */
final class ReceivingFreeVatMigrationDatabaseTest extends CIUnitTestCase
{
    /**
     * Drops the receiving additions and reapplies them, leaving the shared test schema migrated.
     */
    public function testMigrationCanRollbackAndReapply(): void
    {
        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $migration = new Migration_receivings_free_vat_currency(Database::forge('tests'));

        try {
            $migration->down();
            $database->resetDataCache();
            $this->assertFalse($database->fieldExists('currency', 'receivings'));
            $this->assertFalse($database->fieldExists('free_quantity', 'receivings_items'));
            $this->assertFalse($database->fieldExists('vat_rate', 'receivings_items'));
            $this->assertFalse($database->fieldExists('vat_amount', 'receivings_items'));
            $this->assertSame(0, $database->table('app_config')->where('key', 'receiving_cost_includes_vat')->countAllResults());
        } finally {
            $migration->up();
        }

        $database->resetDataCache();
        $this->assertTrue($database->fieldExists('currency', 'receivings'));
        $this->assertTrue($database->fieldExists('free_quantity', 'receivings_items'));
        $this->assertTrue($database->fieldExists('vat_rate', 'receivings_items'));
        $this->assertTrue($database->fieldExists('vat_amount', 'receivings_items'));
        $this->assertSame(1, $database->table('app_config')->where('key', 'receiving_cost_includes_vat')->countAllResults());
        $this->assertSame('0', $database->table('app_config')->select('value')->where('key', 'receiving_cost_includes_vat')->get()->getRow()->value);
    }
}
