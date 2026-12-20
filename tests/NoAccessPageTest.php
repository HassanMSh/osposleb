<?php

namespace Tests;

use App\Controllers\No_access;
use App\Models\Employee;
use App\Models\Module;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Throwable;

/** @internal */
final class NoAccessPageTest extends CIUnitTestCase
{
    private string $savedLocale = '';

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $this->savedLocale = service('language')->getLocale();

        // Settings without the database, so the page tests also run in the no-database suite.
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = ['till_layout' => 'shop'];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    protected function tearDown(): void
    {
        service('request')->setLocale($this->savedLocale);
        service('language')->setLocale($this->savedLocale);
        session()->remove('person_id');
        Factories::reset();
        parent::tearDown();
    }

    /**
     * Uses the menu translation for the module id, matching the label used in the navigation.
     */
    public function testSalesModuleNameUsesMenuTranslation(): void
    {
        try {
            $database = Database::connect('tests');
            $database->initialize();
            $database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $module   = (new ReflectionClass(Module::class))->newInstanceWithoutConstructor();
        $property = (new ReflectionClass(Module::class))->getProperty('db');
        $property->setAccessible(true);
        $property->setValue($module, $database);

        service('language')->setLocale('ar-LB');
        service('request')->setLocale('ar-LB');
        $this->assertSame(lang('Module.sales'), $module->get_module_name('sales'));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function tillLayouts(): array
    {
        return [
            'shop Arabic'        => ['shop', 'ar-LB', 'rtl'],
            'restaurant Arabic'  => ['restaurant', 'ar-LB', 'rtl'],
            'shop English'       => ['shop', 'en', 'ltr'],
            'restaurant English' => ['restaurant', 'en', 'ltr'],
        ];
    }

    /**
     * Redirects an unauthenticated request before loading the protected page.
     */
    public function testUnauthenticatedRequestReturnsToLogin(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->method('is_logged_in')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        $module = $this->createMock(Module::class);
        Factories::injectMock('models', Module::class, $module);

        $response = (new No_access())->getIndex('sales', 'reports_sales');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/login', $response->getHeaderLine('Location'));
    }

    /**
     * Shows a till-only cashier the translated module name and a back-to-till link in either layout.
     */
    #[DataProvider('tillLayouts')]
    public function testTillCashierGetsTranslatedPageAndSalesBackLink(string $layout, string $locale, string $direction): void
    {
        config(OSPOS::class)->settings = [
            'company'                    => 'Test shop',
            'dateformat'                 => 'Y-m-d',
            'theme'                      => 'flatly',
            'timeformat'                 => 'H:i:s',
            'notify_horizontal_position' => 'right',
            'notify_vertical_position'   => 'top',
            'till_layout'                => $layout,
        ];
        service('language')->setLocale($locale);
        service('request')->setLocale($locale);

        $employee = $this->createMock(Employee::class);
        $employee->method('is_logged_in')->willReturn(true);
        $employee->method('get_logged_in_employee_info')->willReturn((object) [
            'person_id'     => 1000,
            'first_name'    => 'Test',
            'last_name'     => 'Cashier',
            'language_code' => $locale,
        ]);
        $employee->method('has_module_grant')->with('sales', 1000)->willReturn(true);
        Factories::injectMock('models', Employee::class, $employee);

        $home_modules = $this->createMock(ResultInterface::class);
        $home_modules->method('getResult')->willReturn([]);
        $module = $this->createMock(Module::class);
        $module->method('get_allowed_home_modules')->with(1000)->willReturn($home_modules);
        $module->method('get_module_name')->with('sales')->willReturn(lang('Module.sales'));
        Factories::injectMock('models', Module::class, $module);
        session()->set('person_id', 1000);

        $level = ob_get_level();
        ob_start();

        try {
            (new No_access())->getIndex('sales', 'reports_sales');
            $html = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $this->assertStringContainsString(lang('Error.no_permission_module') . ' ' . lang('Module.sales'), $html);
        $this->assertStringContainsString('href="' . site_url('sales') . '"', $html);
        $this->assertStringContainsString(lang('Error.back_to_till'), $html);
        $this->assertStringNotContainsString('module_sales', $html);
        $this->assertStringNotContainsString('reports_sales', $html);
        $this->assertStringContainsString('dir="' . $direction . '"', $html);
    }
}
