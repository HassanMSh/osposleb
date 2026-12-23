<?php

namespace Tests;

use App\Controllers\Config as ConfigController;
use App\Models\Appconfig;
use App\Models\Attribute;
use App\Models\Item;
use App\Models\Module;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Covers server-side validation and saving of the maximum discount setting.
 *
 * @internal
 */
final class MaxDiscountConfigControllerTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        Factories::reset('models');
        parent::tearDown();
    }

    #[DataProvider('acceptedSettingProvider')]
    public function testAcceptedSettingIsSaved(string $setting, string $expected): void
    {
        $saved_data = [];
        $appconfig  = $this->createMock(Appconfig::class);
        $appconfig->expects($this->once())->method('batch_save')->willReturnCallback(
            static function (array $data) use (&$saved_data): bool {
                $saved_data = $data;

                return true;
            },
        );

        $response = $this->saveSetting($setting, $appconfig);
        $this->assertTrue($response['success']);
        $this->assertSame($expected, $saved_data['max_discount_percent']);
        $this->assertSame(PERCENT, $saved_data['default_sales_discount_type']);
    }

    public static function acceptedSettingProvider(): array
    {
        return [
            'empty'             => ['', ''],
            'zero'              => ['0', '0.00'],
            'ten'               => ['10', '10.00'],
            'twelve point five' => ['12.5', '12.50'],
            'one hundred'       => ['100', '100.00'],
        ];
    }

    #[DataProvider('rejectedSettingProvider')]
    public function testInvalidSettingIsRejectedBeforeSaving(string $setting): void
    {
        $appconfig = $this->createMock(Appconfig::class);
        $appconfig->expects($this->never())->method('batch_save');

        $response = $this->saveSetting($setting, $appconfig);

        $this->assertFalse($response['success']);
    }

    public static function rejectedSettingProvider(): array
    {
        return [
            'negative'       => ['-1'],
            'over 100'       => ['101'],
            'text'           => ['abc'],
            'three decimals' => ['10.123'],
        ];
    }

    /**
     * Runs the settings endpoint with the minimum related dependencies mocked.
     *
     * @return array<string, mixed>
     */
    private function saveSetting(string $setting, Appconfig $appconfig): array
    {
        helper(['currency', 'locale']);

        $controller = (new ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/config/saveGeneral'), null, new UserAgent());
        $request->setGlobal('post', [
            'max_discount_percent'        => $setting,
            'idle_sign_out_minutes'       => '10',
            'theme'                       => 'default',
            'login_form'                  => 'floating_labels',
            'default_sales_discount'      => '0',
            'default_sales_discount_type' => '1',
            'default_receivings_discount' => '0',
            'lines_per_page'              => '10',
            'image_max_width'             => '800',
            'image_max_height'            => '680',
            'image_max_size'              => '1024',
            'image_allowed_types'         => [],
            'till_layout'                 => 'shop',
            'till_category_order'         => '',
            'till_addon_category'         => '',
            'till_kitchen_stock_category' => '',
        ]);
        $request->setGlobal('request', $request->getPost());

        $attribute = $this->createMock(Attribute::class);
        $module    = $this->createMock(Module::class);
        $item      = $this->createMock(Item::class);
        $item->method('get_category_names')->willReturn([]);
        Factories::injectMock('models', Item::class, $item);

        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'appconfig', $appconfig);
        $this->setControllerProperty($controller, 'attribute', $attribute);
        $this->setControllerProperty($controller, 'module', $module);
        $this->setControllerProperty($controller, 'config', ['till_category_order' => '', 'till_addon_category' => '']);

        ob_start();
        $controller->postSaveGeneral();
        $output = ob_get_clean();

        return json_decode((string) $output, true) ?? [];
    }

    private function setControllerProperty(ConfigController $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass(ConfigController::class))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
