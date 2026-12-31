<?php

namespace Tests;

use App\Controllers\Customers as CustomersController;
use App\Controllers\Item_kits as ItemKitsController;
use App\Libraries\Mailchimp_lib;
use App\Models\Customer;
use App\Models\Item_kit;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use ReflectionClass;

/**
 * Covers percent-only customer, item-kit and global discount preferences.
 *
 * @internal
 */
final class PercentDiscountPreferenceTest extends CIUnitTestCase
{
    public function testCustomerSaveAndCsvImportAlwaysStorePercent(): void
    {
        $saved_customer_data = [];
        $customer            = $this->createMock(Customer::class);
        $customer->expects($this->once())->method('save_customer')->willReturnCallback(
            static function (array &$person_data, array &$customer_data, int $customer_id) use (&$saved_customer_data): bool {
                $saved_customer_data = $customer_data;

                return true;
            },
        );
        $mailchimp = $this->createMock(Mailchimp_lib::class);
        $mailchimp->expects($this->once())->method('addOrUpdateMember');

        $controller = (new ReflectionClass(CustomersController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/customers/save/42'), null, new UserAgent());
        $request->setGlobal('post', [
            'first_name'        => 'Ada',
            'last_name'         => 'Lovelace',
            'email'             => 'ada@example.test',
            'date'              => date('Y-m-d H:i:s'),
            'discount'          => '25',
            'discount_type'     => (string) FIXED,
            'account_number'    => '',
            'company_name'      => '',
            'package_id'        => '',
            'employee_id'       => '1',
            'sales_tax_code_id' => '',
        ]);
        $request->setGlobal('request', $request->getPost());
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'config', ['dateformat' => 'Y-m-d', 'timeformat' => 'H:i:s']);
        $this->setControllerProperty($controller, 'customer', $customer);
        $this->setControllerProperty($controller, 'mailchimp_lib', $mailchimp);
        $this->setControllerProperty($controller, '_list_id', '');

        $this->withSettingsCache(static fn () => $controller->postSave(42));

        $this->assertSame(PERCENT, $saved_customer_data['discount_type']);

        $source = file_get_contents(APPPATH . 'Controllers/Customers.php');
        $this->assertIsString($source);
        preg_match_all("/'discount_type'\\s*=>\\s*PERCENT/", $source, $matches);
        $this->assertCount(2, $matches[0]);
    }

    public function testItemKitSaveAlwaysStoresPercent(): void
    {
        $saved_item_kit = [];
        $item_kit       = $this->createMock(Item_kit::class);
        $item_kit->expects($this->once())->method('save_value')->willReturnCallback(
            static function (array &$item_kit_data, int $item_kit_id) use (&$saved_item_kit): bool {
                $saved_item_kit = $item_kit_data;

                return true;
            },
        );

        $controller = (new ReflectionClass(ItemKitsController::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/item_kits/save/42'), null, new UserAgent());
        $request->setGlobal('post', [
            'name'              => 'Test kit',
            'item_kit_number'   => 'KIT-42',
            'kit_item_id'       => '',
            'kit_discount'      => '25',
            'kit_discount_type' => (string) FIXED,
        ]);
        $request->setGlobal('request', $request->getPost());
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'item_kit', $item_kit);

        $this->withSettingsCache(static fn () => $controller->postSave(42));

        $this->assertSame(PERCENT, $saved_item_kit['kit_discount_type']);
    }

    public function testPreferenceFormsHideOldFixedValuesAndSubmitPercent(): void
    {
        $customer_form = file_get_contents(APPPATH . 'Views/customers/form.php');
        $kit_form      = file_get_contents(APPPATH . 'Views/item_kits/form.php');
        $general_form  = file_get_contents(APPPATH . 'Views/configs/general_config.php');

        $this->assertIsString($customer_form);
        $this->assertIsString($kit_form);
        $this->assertIsString($general_form);
        $this->assertStringContainsString("form_hidden('discount_type', (string) PERCENT)", $customer_form);
        $this->assertStringContainsString("\$person_info->discount_type === FIXED ? ''", $customer_form);
        $this->assertStringContainsString("form_hidden('kit_discount_type', (string) PERCENT)", $kit_form);
        $this->assertStringContainsString("\$item_kit_info->kit_discount_type === FIXED ? ''", $kit_form);
        $this->assertStringContainsString('<span class="input-group-addon">%</span>', $general_form);
        $this->assertStringNotContainsString('name="default_sales_discount_type"', $general_form);
    }

    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass($controller))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }

    private function withSettingsCache(callable $callback): void
    {
        $settings_cache    = cache();
        $previous_settings = $settings_cache->get('settings');
        $settings_cache->save('settings', encode_array([
            'number_locale'       => 'en-US',
            'quantity_decimals'   => 3,
            'currency_decimals'   => 2,
            'thousands_separator' => ',',
        ]));

        ob_start();

        try {
            $callback();
        } finally {
            ob_end_clean();
            if ($previous_settings === false) {
                $settings_cache->delete('settings');
            } else {
                $settings_cache->save('settings', $previous_settings);
            }
        }
    }
}
