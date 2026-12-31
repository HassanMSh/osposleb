<?php

namespace Tests;

use App\Database\Migrations\Migration_receivings_items_price_includes_vat;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261229100000_receivings_items_price_includes_vat.php';

/**
 * Checks the saved receiving VAT-price flag migration and its default for existing lines.
 *
 * @internal
 */
final class ReceivingPriceIncludesVatMigrationDatabaseTest extends CIUnitTestCase
{
    /**
     * Repeats the migration and gives one test line the default while restoring existing line flags.
     */
    public function testMigrationIsIdempotentAndOwnOldLineDefaultsToExcludedVat(): void
    {
        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $migration = new Migration_receivings_items_price_includes_vat(Database::forge('tests'));
        $migration->up();
        $database->resetDataCache();
        $old_flags = $database->table('receivings_items')
            ->select('receiving_id, item_id, line, price_includes_vat')
            ->get()
            ->getResultArray();
        $employee = $database->table('employees')->select('person_id')->orderBy('person_id')->get()->getRow();
        $location = $database->table('stock_locations')->select('location_id')->orderBy('location_id')->get()->getRow();

        $this->assertNotNull($employee);
        $this->assertNotNull($location);

        $database->table('items')->insert([
            'name'          => 'VAT migration test',
            'category'      => 'Test',
            'description'   => '',
            'cost_price'    => '1.00',
            'unit_price'    => '1.00',
            'reorder_level' => 0,
        ]);
        $item_id   = (int) $database->insertID();
        $reference = 'vat-migration-' . bin2hex(random_bytes(5));
        $database->table('receivings')->insert([
            'employee_id' => (int) $employee->person_id,
            'comment'     => 'VAT migration test',
            'reference'   => $reference,
        ]);
        $receiving_id = (int) $database->insertID();
        $database->table('receivings_items')->insert([
            'receiving_id'       => $receiving_id,
            'item_id'            => $item_id,
            'description'        => 'VAT migration test',
            'serialnumber'       => '',
            'line'               => 1,
            'quantity_purchased' => 1,
            'item_cost_price'    => '1.00',
            'item_unit_price'    => '1.00',
            'discount'           => 0,
            'discount_type'      => FIXED,
            'item_location'      => (int) $location->location_id,
            'receiving_quantity' => 1,
            'free_quantity'      => 0,
            'vat_rate'           => 0,
            'vat_amount'         => '0.00',
            'price_includes_vat' => 1,
        ]);

        try {
            $migration->down();
            $migration->down();
            $database->resetDataCache();
            $this->assertFalse($database->fieldExists('price_includes_vat', 'receivings_items'));

            $migration->up();
            $migration->up();
            $database->resetDataCache();
            $this->assertTrue($database->fieldExists('price_includes_vat', 'receivings_items'));
            $this->assertSame('0', (string) $database->table('receivings_items')
                ->select('price_includes_vat')
                ->where('receiving_id', $receiving_id)
                ->where('item_id', $item_id)
                ->where('line', 1)
                ->get()
                ->getRow()->price_includes_vat);
            $column = $database->query('SHOW COLUMNS FROM `' . $database->prefixTable('receivings_items') . '` LIKE ?', ['price_includes_vat'])->getRowArray();
            $this->assertNotNull($column);
            $this->assertSame('tinyint(1)', strtolower((string) $column['Type']));
            $this->assertSame('NO', $column['Null']);
            $this->assertSame('0', (string) $column['Default']);
        } finally {
            $migration->up();
            $database->resetDataCache();

            foreach ($old_flags as $old_flag) {
                $database->table('receivings_items')
                    ->where('receiving_id', $old_flag['receiving_id'])
                    ->where('item_id', $old_flag['item_id'])
                    ->where('line', $old_flag['line'])
                    ->update(['price_includes_vat' => $old_flag['price_includes_vat']]);
            }

            $database->table('receivings_items')->where('receiving_id', $receiving_id)->delete();
            $database->table('receivings')->where('receiving_id', $receiving_id)->delete();
            $database->table('items')->where('item_id', $item_id)->delete();
        }
    }
}
