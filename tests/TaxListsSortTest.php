<?php

namespace Tests;

use App\Controllers\Tax_categories;
use App\Controllers\Tax_codes;
use App\Controllers\Tax_jurisdictions;
use App\Controllers\Taxes;
use App\Models\Tax;
use App\Models\Tax_category;
use App\Models\Tax_code;
use App\Models\Tax_jurisdiction;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Covers the sort column of the four tax lists.
 *
 * @internal
 */
final class TaxListsSortTest extends CIUnitTestCase
{
    /**
     * Each list with its model, the property that holds the model, its columns, and the order it has without a chosen column.
     */
    public static function provideTaxLists(): iterable
    {
        yield 'tax rates' => [Taxes::class, Tax::class, 'tax', 'tax_rates_headers', ['tax_code', 'tax_code_name', 'jurisdiction_name', 'tax_category', 'tax_rate', 'rounding_code_name'], 'tax_code_name'];

        yield 'tax categories' => [Tax_categories::class, Tax_category::class, 'tax_category', 'tax_categories_headers', ['tax_category', 'tax_category_code', 'tax_group_sequence'], 'tax_category'];

        yield 'tax codes' => [Tax_codes::class, Tax_code::class, 'tax_code', 'tax_code_headers', ['tax_code', 'tax_code_name', 'city', 'state'], 'tax_code_name'];

        yield 'tax jurisdictions' => [Tax_jurisdictions::class, Tax_jurisdiction::class, 'tax_jurisdiction', 'tax_jurisdictions_headers', ['jurisdiction_id', 'jurisdiction_name', 'reporting_authority'], 'jurisdiction_name'];
    }

    /**
     * A listed column is used, and an unknown or missing one gives the normal order of the list.
     */
    #[DataProvider('provideTaxLists')]
    public function testListSortsByItsOwnColumnsOnly(string $controller_class, string $model_class, string $property, string $headers_function, array $columns, string $default): void
    {
        helper(['tabular', 'tax_helper']);
        $this->assertSame($columns, array_map('array_key_first', $headers_function()));

        $last_column = end($columns);

        foreach ([[$last_column, $last_column], ['no_such_column', $default], [null, $default]] as [$sent, $expected]) {
            $used   = null;
            $result = $this->createStub(ResultInterface::class);
            $result->method('getResult')->willReturn([]);
            $model = $this->createStub($model_class);
            $model->method('get_found_rows')->willReturn(0);
            $model->method('search')->willReturnCallback(static function (string $search, $rows, $limit_from, ?string $sort) use (&$used, $result) {
                $used = $sort;

                return $result;
            });

            $request = clone service('incomingrequest', null, false);
            $request->setGlobal('get', array_filter(['search' => '', 'limit' => '25', 'offset' => '0', 'sort' => $sent, 'order' => 'asc'], static fn ($value): bool => $value !== null));
            $controller = (new ReflectionClass($controller_class))->newInstanceWithoutConstructor();
            $this->setPrivateProperty($controller, $property, $model);
            $this->setPrivateProperty($controller, 'request', $request);

            ob_start();

            try {
                $controller->getSearch();
            } finally {
                $output = ob_get_clean();
            }

            $this->assertSame($expected, $used, 'sent: ' . ($sent ?? 'nothing'));
            $this->assertSame(['total' => 0, 'rows' => []], json_decode($output, true));
        }
    }
}
