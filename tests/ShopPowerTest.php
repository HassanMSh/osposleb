<?php

namespace Tests;

use App\Controllers\BaseController;
use App\Controllers\Secure_Controller;
use App\Controllers\Shop_power;
use App\Filters\ActiveLoginFilter;
use App\Models\Employee;
use App\Models\Module;
use CodeIgniter\Config\Factories;
use CodeIgniter\Controller;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Checks the authenticated shutdown request and its visible page entry point without a database.
 *
 * @internal
 */
final class ShopPowerTest extends CIUnitTestCase
{
    private bool $originalHttps          = false;
    private array $originalSession       = [];
    private string $savedLocale          = '';
    private string $requestFile          = '';
    private bool $hadRequestFile         = false;
    private bool $requestPathIsDirectory = false;
    private ?string $savedRequest        = null;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $settings           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $settings->settings = ['language_code' => 'en', 'till_layout' => 'shop'];
        Factories::injectMock('config', OSPOS::class, $settings);
        $this->originalHttps    = config(App::class)->https_on;
        $this->originalSession  = session()->get();
        $this->savedLocale      = service('language')->getLocale();
        $this->requestFile      = WRITEPATH . 'cache/shop-request';
        $this->hadRequestFile   = is_file($this->requestFile);
        $this->savedRequest     = $this->hadRequestFile ? file_get_contents($this->requestFile) : null;
        if (is_dir($this->requestFile)) {
            $this->requestPathIsDirectory = true;
            $this->markTestSkipped('The shutdown request path is a directory.');
        }
        if ($this->hadRequestFile) {
            unlink($this->requestFile);
        }
    }

    protected function tearDown(): void
    {
        if ($this->requestPathIsDirectory) {
            // A pre-existing unexpected path is left as it was found.
        } elseif (is_dir($this->requestFile)) {
            rmdir($this->requestFile);
        } elseif ($this->hadRequestFile && $this->savedRequest !== null) {
            file_put_contents($this->requestFile, $this->savedRequest);
        } elseif (is_file($this->requestFile)) {
            unlink($this->requestFile);
        }

        service('request')->setLocale($this->savedLocale);
        service('language')->setLocale($this->savedLocale);
        session()->remove(array_keys(session()->get()));
        session()->set($this->originalSession);
        config(App::class)->https_on   = $this->originalHttps;
        Factories::reset();
        parent::tearDown();
    }

    public function testShutdownWritesOnlyTheServerTimestampToTheRequestFile(): void
    {
        config(App::class)->https_on = false;
        $response                    = $this->makeController()->postShutdown();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true], json_decode($response->getBody(), true));
        $this->assertMatchesRegularExpression('/^shutdown [0-9]{10,12}\n$/', (string) file_get_contents($this->requestFile));
        $this->assertStringNotContainsString('forged', (string) file_get_contents($this->requestFile));
    }

    public function testShutdownIgnoresPostedValues(): void
    {
        config(App::class)->https_on = false;
        $request                     = new IncomingRequest(config(App::class), new URI('/shop_power/shutdown'), null, new UserAgent());
        $request->setGlobal('post', ['shutdown' => 'shutdown 1', 'time' => '1']);
        $controller = $this->makeController();
        (new ReflectionClass(BaseController::class))->getProperty('request')->setValue($controller, $request);

        $response = $controller->postShutdown();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/^shutdown [0-9]{10,12}\n$/', (string) file_get_contents($this->requestFile));
    }

    public function testHttpsRefusesTheRequestWithoutWritingAFile(): void
    {
        config(App::class)->https_on = true;
        $response                    = $this->makeController()->postShutdown();

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['success' => false], json_decode($response->getBody(), true));
        $this->assertFileDoesNotExist($this->requestFile);
    }

    public function testForwardedProtocolHeadersCannotChangeTheServerHttpsDecision(): void
    {
        $savedForwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;

        try {
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            config(App::class)->https_on       = false;
            $plainResponse                     = $this->makeController()->postShutdown();
            $this->assertSame(200, $plainResponse->getStatusCode());

            if (is_file($this->requestFile)) {
                unlink($this->requestFile);
            }

            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
            config(App::class)->https_on       = true;
            $secureResponse                    = $this->makeController()->postShutdown();
            $this->assertSame(403, $secureResponse->getStatusCode());
            $this->assertFileDoesNotExist($this->requestFile);
        } finally {
            if ($savedForwardedProto === null) {
                unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
            } else {
                $_SERVER['HTTP_X_FORWARDED_PROTO'] = $savedForwardedProto;
            }
        }
    }

    public function testWriteFailureReturnsServerErrorAndNoSuccess(): void
    {
        config(App::class)->https_on = false;
        mkdir($this->requestFile);

        $response = $this->makeController()->postShutdown();

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['success' => false], json_decode($response->getBody(), true));
    }

    public function testOthersReturnsOnlyNamesMinutesAndTheRequestToken(): void
    {
        $employee = $this->createMock(Employee::class);
        $employee->expects($this->once())->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 42]);
        $employee->expects($this->once())
            ->method('get_other_active_logins')
            ->with(42)
            ->willReturn([['name' => 'Karim Haddad', 'minutes' => 2]]);

        $response = $this->makeController($employee)->getOthers();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['others' => [['name' => 'Karim Haddad', 'minutes' => 2]], 'token' => csrf_hash()], json_decode($response->getBody(), true));
    }

    public function testUnauthenticatedAjaxRequestIsUnauthorized(): void
    {
        session()->remove('person_id');
        $request = new IncomingRequest(config(App::class), new URI('/shop_power/others'), null, new UserAgent());
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');

        $response = (new ActiveLoginFilter())->before($request);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(['message' => 'login_required'], json_decode($response->getBody(), true));
    }

    public function testSalesOnlyEmployeeCanConstructThePowerPageWithoutChangingMenuGroup(): void
    {
        config(OSPOS::class)->settings = ['language_code' => 'en', 'till_layout' => 'shop'];
        session()->set('menu_group', 'home');
        $employee = $this->createMock(Employee::class);
        $employee->method('is_logged_in')->willReturn(true);
        $employee->method('get_logged_in_employee_info')->willReturn((object) [
            'person_id' => 42, 'first_name' => 'Test', 'last_name' => 'Cashier', 'language_code' => 'en',
        ]);
        $employee->expects($this->never())->method('has_module_grant');
        Factories::injectMock('models', Employee::class, $employee);
        $allowed = $this->createMock(ResultInterface::class);
        $allowed->method('getResult')->willReturn([]);
        $module = $this->createMock(Module::class);
        $module->method('get_allowed_home_modules')->with(42)->willReturn($allowed);
        Factories::injectMock('models', Module::class, $module);

        new Shop_power();

        $this->assertSame('home', session()->get('menu_group'));
    }

    public function testGetShutdownHasNoRouteOrControllerActionAndPostUsesCsrf(): void
    {
        $routes     = file_get_contents(APPPATH . 'Config/Routes.php');
        $controller = file_get_contents(APPPATH . 'Controllers/Shop_power.php');

        $this->assertIsString($routes);
        $this->assertIsString($controller);
        $this->assertStringContainsString('$routes->get(\'shop_power/others\', \'Shop_power::getOthers\');', $routes);
        $this->assertStringContainsString('$routes->post(\'shop_power/shutdown\', \'Shop_power::postShutdown\', [\'filter\' => \'csrf\']);', $routes);
        $this->assertFalse(method_exists(Shop_power::class, 'getShutdown'));
        $this->assertStringNotContainsString('getPost(', $controller);
    }

    #[DataProvider('buttonLocalesAndLayouts')]
    public function testButtonIsHiddenOnHttpAndAbsentOnHttps(string $layout, string $locale, string $direction): void
    {
        config(OSPOS::class)->settings = ['language_code' => $locale, 'till_layout' => $layout];
        service('request')->setLocale($locale);
        service('language')->setLocale($locale);
        $employee = $this->createMock(Employee::class);
        $employee->method('is_logged_in')->willReturn(false);
        Factories::injectMock('models', Employee::class, $employee);

        config(App::class)->https_on = false;
        $html                        = view('partial/shop_power');
        $this->assertStringContainsString('<button id="shop-power-button" type="button" hidden', $html);
        $this->assertStringContainsString(lang('Common.shop_power_title'), $html);
        $this->assertStringContainsString('language = "' . ($direction === 'rtl' ? 'ar' : 'en') . '"', $html);

        config(App::class)->https_on = true;
        $this->assertStringNotContainsString('shop-power-button', view('partial/shop_power'));
    }

    public static function buttonLocalesAndLayouts(): array
    {
        return [
            'shop Arabic'        => ['shop', 'ar-LB', 'rtl'],
            'restaurant Arabic'  => ['restaurant', 'ar-LB', 'rtl'],
            'shop English'       => ['shop', 'en', 'ltr'],
            'restaurant English' => ['restaurant', 'en', 'ltr'],
        ];
    }

    #[DataProvider('arabicMinuteCases')]
    public function testApprovedArabicMinuteFormsArePresent(int $minutes, string $key, string $expected, string $branch): void
    {
        service('language')->setLocale('ar-LB');
        $this->assertSame($expected, lang('Common.' . $key));
        $partial = file_get_contents(APPPATH . 'Views/partial/shop_power.php');
        $this->assertIsString($partial);
        $this->assertStringContainsString($branch, $partial);
    }

    public function testApprovedDialogTextExistsInEnglishAndLebaneseArabic(): void
    {
        $english = [
            'shop_power_title'        => 'Shut down the shop',
            'shop_power_message'      => 'Selling stops on <b>every PC</b>. Then the database closes cleanly and this PC turns off.',
            'shop_power_warning_one'  => 'Another employee is still signed in:',
            'shop_power_warning_many' => 'Other employees are still signed in:',
            'shop_power_saved_sales'  => 'Unfinished and held sales stay saved. The shop comes back when the PC is turned on tomorrow.',
            'shop_power_confirm'      => 'Shut down the shop and the PC',
            'shop_power_cancel'       => 'Cancel',
            'shop_power_error'        => 'The shop could not be shut down. Try again.',
        ];
        $arabic = [
            'shop_power_title'        => 'إغلاق المتجر',
            'shop_power_message'      => 'سيتوقف البيع على <b>كل الأجهزة</b>، ثم تُغلق قاعدة البيانات بشكل سليم ويُطفأ هذا الحاسوب.',
            'shop_power_warning_one'  => 'ما زال موظف آخر مسجلًا الدخول:',
            'shop_power_warning_many' => 'ما زال موظفون آخرون مسجلين الدخول:',
            'shop_power_saved_sales'  => 'المبيعات غير المكتملة والمعلّقة تبقى محفوظة. يعود المتجر إلى العمل بعد تشغيل الحاسوب غدًا.',
            'shop_power_confirm'      => 'إغلاق المتجر وإطفاء الحاسوب',
            'shop_power_cancel'       => 'إلغاء',
            'shop_power_error'        => 'تعذر إغلاق المتجر. حاولوا مرة أخرى.',
        ];

        foreach (['en' => $english, 'ar-LB' => $arabic] as $locale => $expected) {
            service('language')->setLocale($locale);

            foreach ($expected as $key => $value) {
                $this->assertSame($value, lang('Common.' . $key), $locale . ' ' . $key);
            }
        }
    }

    public static function arabicMinuteCases(): array
    {
        return [
            'zero'        => [0, 'shop_power_other_now', '{0}، آخر استخدام الآن', 'minutes === 0'],
            'one'         => [1, 'shop_power_other_one', '{0}، آخر استخدام قبل دقيقة', 'minutes === 1'],
            'two'         => [2, 'shop_power_other_two', '{0}، آخر استخدام قبل دقيقتين', 'minutes === 2'],
            'three'       => [3, 'shop_power_other_few', '{0}، آخر استخدام قبل {1} دقائق', 'minutes >= 3 && minutes <= 10'],
            'ten'         => [10, 'shop_power_other_few', '{0}، آخر استخدام قبل {1} دقائق', 'minutes >= 3 && minutes <= 10'],
            'eleven'      => [11, 'shop_power_other_many', '{0}، آخر استخدام قبل {1} دقيقة', 'language === \'ar\''],
            'one hundred' => [100, 'shop_power_other_many', '{0}، آخر استخدام قبل {1} دقيقة', 'language === \'ar\''],
        ];
    }

    private function makeController(?Employee $employee = null): Shop_power
    {
        $controller = (new ReflectionClass(Shop_power::class))->newInstanceWithoutConstructor();
        $employee ??= $this->createMock(Employee::class);
        (new ReflectionClass(Secure_Controller::class))->getProperty('employee')->setValue($controller, $employee);
        (new ReflectionClass(Controller::class))->getProperty('response')->setValue($controller, service('response'));
        service('response')->setStatusCode(200)->setBody('');

        return $controller;
    }
}
