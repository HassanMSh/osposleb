<?php

namespace Tests;

use CodeIgniter\Router\Router;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers the addresses of controllers that have their own lines in Config/Routes.php.
 *
 * @internal
 */
final class RouteAddressTest extends CIUnitTestCase
{
    /**
     * Opens the named method with the given values for an address that the screens use.
     *
     * @param list<string> $params
     */
    #[DataProvider('provideAddressOpensItsControllerMethod')]
    public function testAddressOpensItsControllerMethod(string $address, string $controller, string $method, array $params): void
    {
        $request = service('incomingrequest', null, false)->withMethod('GET');
        $router  = new Router(service('routes')->loadRoutes(), $request);

        $this->assertSame('\App\Controllers\\' . $controller, '\\' . ltrim((string) $router->handle($address), '\\'));
        $this->assertSame($method, $router->methodName());
        $this->assertSame($params, $router->params());
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function provideAddressOpensItsControllerMethod(): iterable
    {
        yield 'Reports page' => ['reports', 'Reports', 'getIndex', []];

        yield 'changed sale row' => ['reports/get_detailed_sales_row/12', 'Reports', 'getGet_detailed_sales_row', ['12']];

        yield 'changed receiving row' => ['reports/get_detailed_receivings_row/12', 'Reports', 'getGet_detailed_receivings_row', ['12']];

        yield 'overview totals' => ['reports/overview/totals', 'Reports_overview', 'getTotals', []];

        yield 'no access' => ['no_access', 'No_access', 'getIndex', []];

        yield 'no access to a module' => ['no_access/expenses', 'No_access', 'getIndex', ['expenses']];

        yield 'no access to a part of a module' => ['no_access/sales/reports_sales', 'No_access', 'getIndex', ['sales', 'reports_sales']];

        yield 'shut down question' => ['shop_power/others', 'Shop_power', 'getOthers', []];

        yield 'till' => ['sales', 'Sales', 'getIndex', []];

        yield 'item form' => ['items/view/5', 'Items', 'getView', ['5']];
    }
}
