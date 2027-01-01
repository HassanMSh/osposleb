<?php

namespace Tests;

use App\Controllers\Taxes;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionClass;

/**
 * Covers tax rates sort columns.
 *
 * @internal
 */
final class TaxRatesSortTest extends CIUnitTestCase
{
    /**
     * Uses the tax rates columns and defaults an unknown sort value.
     */
    public function testTaxRatesSortUsesListedColumnsAndDefault(): void
    {
        helper('tax_helper');
        $headers = tax_rates_headers();
        $taxes   = (new ReflectionClass(Taxes::class))->newInstanceWithoutConstructor();

        $this->assertSame([
            'tax_code',
            'tax_code_name',
            'jurisdiction_name',
            'tax_category',
            'tax_rate',
            'rounding_code_name',
        ], array_map('array_key_first', $headers));
        $this->assertSame('tax_rate_id', $taxes->sanitizeSortColumn($headers, 'not_a_column', 'tax_rate_id'));
        $this->assertSame('tax_rate', $taxes->sanitizeSortColumn($headers, 'tax_rate', 'tax_rate_id'));
    }
}
