<?php

namespace Tests;

use App\Models\Tax;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Throwable;

/**
 * Covers tax rate searches and sorting against saved tax records.
 *
 * @internal
 */
final class TaxRatesSearchDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private string $prefix            = '';
    private int $category_id          = 0;
    private int $jurisdiction_id      = 0;

    /**
     * Opens a database transaction for isolated tax fixtures.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->assertTrue($this->database->transBegin());
        $this->prefix = 'Tax rates search ' . bin2hex(random_bytes(5));
        $this->database->table('tax_categories')->insert([
            'tax_category'       => $this->prefix,
            'tax_group_sequence' => 1,
        ]);
        $this->category_id = (int) $this->database->insertID();
        $this->database->table('tax_jurisdictions')->insert([
            'jurisdiction_name'   => $this->prefix,
            'tax_group'           => $this->prefix,
            'tax_type'            => 0,
            'reporting_authority' => $this->prefix,
            'tax_group_sequence'  => 1,
            'cascade_sequence'    => 1,
            'deleted'             => 0,
        ]);
        $this->jurisdiction_id = (int) $this->database->insertID();
    }

    /**
     * Rolls back the tax fixtures.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Finds typed code and name fragments while preserving LIKE special characters.
     */
    public function testSearchFindsTaxCodesAndNamesAndEscapesTypedCharacters(): void
    {
        $ids = $this->createRates();

        foreach ([
            'ON-'             => [$ids['special']],
            'Lebanon'         => [$ids['vat']],
            'no-match'        => [],
            "O'Neil"          => [$ids['special']],
            '50%'             => [$ids['special']],
            'a_b'             => [$ids['special']],
            '50x'             => [$ids['other']],
            '0'               => [$ids['other'], $ids['special']],
            'wow!'            => [$ids['vat']],
            ':tax_code_name:' => [],
        ] as $search => $expected) {
            $this->assertSame($expected, $this->resultIds($search), $search . ' results');
            $this->assertSame(count($expected), $this->tax()->get_found_rows($search), $search . ' count');
        }
    }

    /**
     * Sorts the displayed rounding field by its stored code and keeps code sorting intact.
     */
    public function testSortsRoundingCodeAndTaxCodeInBothDirections(): void
    {
        $ids = $this->createRates();

        $this->assertSame([$ids['other'], $ids['vat'], $ids['special']], $this->resultIds('', 'rounding_code_name', 'asc'));
        $this->assertSame([$ids['special'], $ids['vat'], $ids['other']], $this->resultIds('', 'rounding_code_name', 'desc'));
        $this->assertSame([$ids['other'], $ids['special'], $ids['vat']], $this->resultIds('', 'tax_code', 'asc'));
        $this->assertSame([$ids['vat'], $ids['special'], $ids['other']], $this->resultIds('', 'tax_code', 'desc'));
    }

    /**
     * Saves three tax codes with distinct names and rounding codes.
     */
    private function createRates(): array
    {
        $codes = [
            'special' => ['ON-50%', "O'Neil 50% a_b", 2],
            'other'   => ['AXB-50x', 'Axb 50x', 0],
            'vat'     => ['VAT-LOCAL', 'Lebanon VAT wow!', 1],
        ];
        $ids = [];

        foreach ($codes as $key => [$code, $name, $rounding_code]) {
            $this->database->table('tax_codes')->insert([
                'tax_code'      => $code,
                'tax_code_name' => $name,
                'city'          => '',
                'state'         => '',
                'deleted'       => 0,
            ]);
            $tax_code_id = (int) $this->database->insertID();
            $this->database->table('tax_rates')->insert([
                'rate_tax_code_id'     => $tax_code_id,
                'rate_tax_category_id' => $this->category_id,
                'rate_jurisdiction_id' => $this->jurisdiction_id,
                'tax_rate'             => '5.0000',
                'tax_rounding_code'    => $rounding_code,
            ]);
            $ids[$key] = (int) $this->database->insertID();
        }

        return $ids;
    }

    /**
     * Returns the searched tax rate IDs in result order.
     */
    private function resultIds(string $search, string $sort = 'tax_code', string $order = 'asc'): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['tax_rate_id'],
            $this->tax()->search($search, 0, 0, $sort, $order)->getResultArray(),
        );
    }

    /**
     * Creates a tax model for the test database connection.
     */
    private function tax(): Tax
    {
        return new Tax();
    }
}
