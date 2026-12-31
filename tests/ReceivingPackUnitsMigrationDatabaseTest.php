<?php

namespace Tests;

use App\Database\Migrations\Migration_receivings_pack_units;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261226000000_receivings_pack_units.php';

/**
 * Covers the reversible receiving pack fields migration.
 *
 * @internal
 */
final class ReceivingPackUnitsMigrationDatabaseTest extends CIUnitTestCase
{
    /**
     * Drops and reapplies the two nullable pack fields.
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

        $migration = new Migration_receivings_pack_units(Database::forge('tests'));

        try {
            $migration->down();
            $database->resetDataCache();
            $this->assertFalse($database->fieldExists('pack_price', 'receivings_items'));
            $this->assertFalse($database->fieldExists('pack_unit', 'receivings_items'));
        } finally {
            $migration->up();
        }

        $database->resetDataCache();
        $this->assertTrue($database->fieldExists('pack_price', 'receivings_items'));
        $this->assertTrue($database->fieldExists('pack_unit', 'receivings_items'));
    }
}
