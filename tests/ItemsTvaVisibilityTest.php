<?php

namespace Tests;

use App\Controllers\Items;
use App\Models\Attribute;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_box;
use App\Models\Item_offer;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Session\Session;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use ReflectionClass;
use ReflectionProperty;

/**
 * Covers the global TVA details passed to and shown by the item form.
 *
 * @internal
 */
final class ItemsTvaVisibilityTest extends CIUnitTestCase
{
    /**
     * Clears model test doubles before this test class runs.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Factories::reset('models');
    }

    /**
     * Removes injected model test doubles after each test.
     */
    protected function tearDown(): void
    {
        Factories::reset('models');

        parent::tearDown();
    }

    /**
     * Shows the configured global TVA rate when loading both item form variants.
     */
    public function testItemFormReceivesGlobalTvaForNewAndExistingItems(): void
    {
        $this->injectSettings();
        $controller = $this->makeItemsController();

        ob_start();

        try {
            $controller->getView(NEW_ENTRY);
            $new_item_form = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        ob_start();

        try {
            $controller->getView(1);
            $existing_item_form = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString('TVA 11%', $new_item_form);
        $this->assertStringContainsString('TVA 11%', $existing_item_form);
    }

    /**
     * Explains that an inheriting item is untaxed when no global rate exists.
     */
    public function testItemFormExplainsAnUnsetGlobalTva(): void
    {
        $this->injectSettings();
        $controller = $this->makeItemsController('');

        ob_start();

        try {
            $controller->getView(NEW_ENTRY);
            $item_form = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString(lang('Items.tax_mode_inherit_none'), $item_form);
    }

    /**
     * Shows VAT handling as one dropdown with the three saved values, the default selected (#365).
     */
    public function testItemFormShowsVatHandlingAsOneDropdown(): void
    {
        $this->injectSettings();
        $controller = $this->makeItemsController();

        ob_start();

        try {
            $controller->getView(NEW_ENTRY);
            $item_form = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->assertMatchesRegularExpression('/<select name="tax_mode"[^>]*id="tax_mode"/', $item_form);
        $this->assertMatchesRegularExpression('/<option value="inherit" selected="selected">[^<]*TVA 11%/', $item_form);
        $this->assertStringContainsString('<option value="own">' . lang('Items.tax_mode_own') . '</option>', $item_form);
        $this->assertStringContainsString('<option value="none">' . lang('Items.tax_mode_none') . '</option>', $item_form);
        $this->assertStringNotContainsString('type="radio" name="tax_mode"', $item_form);
    }

    /**
     * Renders existing receiving items without preplacing the unknown barcode in the main field or a box.
     */
    public function testExistingReceivingBarcodeNeedsAChoiceForEveryMainBarcodeState(): void
    {
        $this->injectSettings('shop');
        $scanned_barcode = (new Item())->generate_item_number(123456789);
        $both_boxes      = [
            ['offer_id' => 10, 'box_kind' => 'olba', 'quantity' => '6', 'box_cost' => '1.00', 'price' => null, 'offer_number' => 'BOX-ONE-1234'],
            ['offer_id' => 11, 'box_kind' => 'box', 'quantity' => '24', 'box_cost' => '4.00', 'price' => null, 'offer_number' => 'BOX-TWO-1234'],
        ];

        foreach ([
            'main'      => 'MAIN-12345678',
            'generated' => '2000000000128',
            'empty'     => '',
        ] as $state => $main_barcode) {
            $form = $this->renderReceivingItemForm($state, $main_barcode, [], $scanned_barcode);
            $this->assertStringContainsString('id="receiving_barcode_choice"', $form, $state);
            $this->assertStringContainsString(esc($scanned_barcode), $form, $state);
            $this->assertStringContainsString(esc(lang('Items.extra_barcode_receiving_piece')), $form, $state);
            $this->assertStringContainsString(esc(lang('Items.extra_barcode_receiving_box')), $form, $state);
            $this->assertStringContainsString(json_encode(lang('Items.extra_barcode_receiving_choose'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), $form, $state);
            $this->assertStringContainsString('name="receiving_scanned_barcode"', $form, $state);
            $this->assertMatchesRegularExpression('/<input(?=[^>]*id="item_number")(?=[^>]*value="' . preg_quote(esc($main_barcode, 'attr'), '/') . '")[^>]*>/', $form, $state);
            $this->assertStringContainsString('id="receiving_box_full_message" hidden>', $form, $state);
            $this->assertStringNotContainsString('value="' . esc($scanned_barcode, 'attr') . '" data-box-barcode', $form, $state);
        }

        $full_form = $this->renderReceivingItemForm('both boxes', 'MAIN-12345678', $both_boxes, $scanned_barcode);
        $this->assertStringContainsString('id="receiving_barcode_box" disabled', $full_form);
        $this->assertStringContainsString('id="receiving_box_full_message">', $full_form);
        $this->assertStringContainsString(esc(lang('Receivings.item_missing_boxes_full')), $full_form);
        $this->assertStringNotContainsString('value="' . esc($scanned_barcode, 'attr') . '" data-box-barcode', $full_form);
    }

    /**
     * Uses form-only labels and shows one editable VAT rate for a new item.
     */
    public function testItemFormUsesClearLabelsAndConditionalItemTypes(): void
    {
        $this->injectSettings();
        $item_form = $this->renderNewItemForm($this->makeItemsController());
        $view      = (string) file_get_contents(APPPATH . 'Views/items/form.php');

        foreach ([
            'Items.form_stock_type',
            'Items.form_stock_yes',
            'Items.form_stock_no',
            'Items.form_stock_help',
            'Items.form_item_type_standard',
            'Items.form_item_type_kit',
            'Items.form_item_type_temp',
            'Items.form_item_type_help',
            'Items.form_reorder_level',
            'Items.form_reorder_level_help',
        ] as $key) {
            $this->assertStringContainsString("lang('{$key}')", $view);
        }

        $this->assertStringContainsString(esc(lang('Items.form_stock_type')), $item_form);
        $this->assertStringContainsString(esc(lang('Items.form_stock_help')), $item_form);
        $this->assertStringContainsString(esc(lang('Items.form_reorder_level')), $item_form);
        $this->assertStringContainsString(esc(lang('Items.form_reorder_level_help')), $item_form);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*id="reorder_level")(?=[^>]*aria-describedby="form_reorder_level_help")[^>]*>/', $item_form);
        $this->assertStringContainsString(esc(lang('Items.form_item_type_help')), $item_form);
        $this->assertStringContainsString(esc(lang('Items.tax_own_rate')), $item_form);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="item_type")(?=[^>]*value="1")[^>]*>/', $item_form);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="item_type")(?=[^>]*value="3")[^>]*>/', $item_form);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*name="tax_names\[\]")(?=[^>]*id="tax_name_1")(?=[^>]*type="hidden")[^>]*>/', $item_form);

        preg_match('/<input[^>]*id="tax_percent_name_1"[^>]*>/', $item_form, $percent_input);
        $this->assertNotEmpty($percent_input);
        $this->assertStringNotContainsString('type="hidden"', $percent_input[0]);
        $this->assertStringNotContainsString('id="tax_percent_name_2"', $item_form);

        $this->assertStringContainsString('if ($item_kit_disabled)', $view);
        $this->assertStringContainsString("if (\$config['derive_sale_quantity'] === '1')", $view);
        $this->assertStringContainsString('if ($allow_temp_item === 1)', $view);
        $this->assertStringContainsString("'Items.tax_own_rate'", $view);
        $this->assertMatchesRegularExpression('/\$has_second_tax\s+= isset\(\$item_tax_info\[1\]\);/', $view);
        $this->assertStringContainsString('if ($has_second_tax) {', $view);
    }

    /**
     * Keeps the item fields in the requested order and hides shop-only fields and offers in the restaurant layout.
     */
    public function testItemFormFieldOrderAndRestaurantVisibility(): void
    {
        $this->injectSettings('shop');
        $shop_form = $this->renderNewItemForm($this->makeItemsController(layout: 'shop'));

        $markers = [
            'id="cost_price"',
            'id="unit_price"',
            'id="tax_mode"',
            'id="add_offer_row"',
            'id="stock_type"',
            'id="quantity_1"',
            'id="reorder_level"',
            'id="receiving_quantity"',
            'name="supplier_id"',
            'id="creation_date"',
            'name="item_type"',
            'id="description"',
            'id="attributes"',
            'name="items_image"',
            'id="allow_alt_description"',
            'id="is_serialized"',
            'id="is_deleted"',
        ];
        $positions = array_map(static fn (string $marker): false|int => strpos($shop_form, $marker), $markers);

        foreach ($positions as $index => $position) {
            $this->assertNotFalse($position, 'Missing item form marker: ' . $markers[$index]);
            if ($index > 0) {
                $this->assertLessThan($position, $positions[$index - 1], $markers[$index - 1] . ' must appear before ' . $markers[$index]);
            }
        }

        $this->injectSettings('restaurant');
        $restaurant_form = $this->renderNewItemForm($this->makeItemsController(layout: 'restaurant'));

        $this->assertStringNotContainsString('id="creation_date"', $restaurant_form);
        $this->assertStringNotContainsString('name="show_in_quick_categories"', $restaurant_form);
        $this->assertStringNotContainsString('id="add_offer_row"', $restaurant_form);
    }

    /**
     * An existing item with one own rate keeps its tax name hidden; one with two taxes shows both rows and names.
     */
    public function testExistingItemKeepsASecondTaxVisible(): void
    {
        $this->injectSettings();

        $one_tax = $this->renderItemForm($this->makeItemsController(itemTaxes: [
            ['item_id' => 1, 'name' => 'Local', 'percent' => '2.000'],
        ]), 1);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*type="hidden")(?=[^>]*name="tax_names\[\]")(?=[^>]*value="Local")[^>]*>/', $one_tax);
        $this->assertStringContainsString(esc(lang('Items.tax_own_rate')), $one_tax);
        $this->assertStringNotContainsString('id="tax_percent_name_2"', $one_tax);

        $two_taxes = $this->renderItemForm($this->makeItemsController(itemTaxes: [
            ['item_id' => 1, 'name' => 'Local', 'percent' => '2.000'],
            ['item_id' => 1, 'name' => 'TVA', 'percent' => '5.000'],
        ]), 1);
        $this->assertDoesNotMatchRegularExpression('/<input(?=[^>]*type="hidden")(?=[^>]*name="tax_names\[\]")[^>]*>/', $two_taxes);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*id="tax_name_1")(?=[^>]*value="Local")[^>]*>/', $two_taxes);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*id="tax_name_2")(?=[^>]*value="TVA")[^>]*>/', $two_taxes);
        $this->assertMatchesRegularExpression('/<input(?=[^>]*id="tax_percent_name_2")(?=[^>]*value="5\.00")[^>]*>/', $two_taxes);
        $this->assertStringContainsString(esc(lang('Items.tax_1')), $two_taxes);
        $this->assertStringContainsString(esc(lang('Items.tax_2')), $two_taxes);
    }

    /**
     * Prefills only an existing active supplier on the new-item form.
     */
    public function testNewItemFormPrefillsOnlyAnExistingActiveSupplier(): void
    {
        $this->injectSettings();

        $valid_form = $this->renderNewItemForm($this->makeItemsController('11', 42, 42));
        $this->assertMatchesRegularExpression('/<option value="42" selected="selected">Test Merchant 42<\/option>/', $valid_form);

        $invalid_form = $this->renderNewItemForm($this->makeItemsController('11', 999));
        $this->assertDoesNotMatchRegularExpression('/<option value="999" selected="selected">/', $invalid_form);

        $deleted_form = $this->renderNewItemForm($this->makeItemsController('11', 43, 43, true));
        $this->assertDoesNotMatchRegularExpression('/<option value="43" selected="selected">/', $deleted_form);
    }

    /**
     * Keeps the merchant an item has now chosen in the form, also when the merchant is deleted or a cost merchant (#536).
     */
    public function testItemFormKeepsTheMerchantTheItemHasNow(): void
    {
        $this->injectSettings();

        foreach ([[true, 'Test Merchant 42 (' . lang('Reports.deleted') . ')'], [false, 'Test Merchant 42']] as [$deleted, $label]) {
            $controller             = $this->makeItemsController('11', null, 42, $deleted);
            $item_info              = $this->itemInfo(1);
            $item_info->supplier_id = '42';
            $item                   = $this->createMock(Item::class);
            $item->method('get_info')->willReturn($item_info);
            $this->setProperty($controller, 'item', $item);
            // A cost merchant is missing from the list of goods merchants, like a deleted one.
            $no_goods_merchants = $this->createMock(ResultInterface::class);
            $no_goods_merchants->method('getResultArray')->willReturn([]);
            $supplier = $this->createMock(Supplier::class);
            $supplier->method('get_all')->willReturn($no_goods_merchants);
            $supplier->method('exists')->willReturn(true);
            $supplier->method('get_info')->willReturn((object) ['person_id' => 42, 'company_name' => 'Test Merchant 42', 'deleted' => $deleted ? 1 : 0]);
            $this->setProperty($controller, 'supplier', $supplier);

            $form = $this->renderItemForm($controller, 1);

            $this->assertStringContainsString('<option value="42" selected="selected">' . $label . '</option>', $form);
            $this->assertStringContainsString('<option value="">' . lang('Items.none') . '</option>', $form);
        }
    }

    /**
     * Renders an item form while capturing its HTML output.
     */
    private function renderItemForm(Items $controller, int $item_id): string
    {
        ob_start();

        try {
            $controller->getView($item_id);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Renders a new-item form while capturing its HTML output.
     */
    private function renderNewItemForm(Items $controller): string
    {
        ob_start();

        try {
            $controller->getView(NEW_ENTRY);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Builds an item controller with the minimum collaborators needed by getView().
     *
     * @param string $globalRate Global TVA rate shown by the inherit option.
     */
    private function makeItemsController(
        string $globalRate = '11',
        int|string|null $requestedSupplier = null,
        ?int $supplierInfoId = null,
        bool $supplierDeleted = false,
        array $itemTaxes = [],
        string $layout = 'shop',
        ?string $mainBarcode = null,
        array $boxRows = [],
        array $extraBarcodes = [],
    ): Items {
        $stock_result = $this->createMock(ResultInterface::class);
        $stock_result->method('getResultArray')->willReturn([
            ['location_id' => 1, 'location_name' => 'Main'],
        ]);

        $supplier_result = $this->createMock(ResultInterface::class);
        $supplier_result->method('getResultArray')->willReturn(
            $supplierInfoId === null || $supplierDeleted ? [] : [[
                'person_id'    => $supplierInfoId,
                'company_name' => 'Test Merchant ' . $supplierInfoId,
            ]],
        );

        $session = $this->createMock(Session::class);
        $session->method('get')->willReturn(0);

        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1]);

        $attribute = $this->createMock(Attribute::class);
        $attribute->method('get_attributes_by_item')->willReturn([]);
        $attribute->method('get_definition_names')->willReturn([]);

        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturnCallback(
            fn (int $item_id): object => $this->itemInfo($item_id, $mainBarcode ?? ''),
        );

        $item_taxes = $this->createMock(Item_taxes::class);
        $item_taxes->method('get_info')->willReturn($itemTaxes);

        $item_offer = $this->createMock(Item_offer::class);
        $item_offer->method('get_for_item')->willReturn([]);
        Factories::injectMock('models', Item_offer::class, $item_offer);
        $item_box = $this->createMock(Item_box::class);
        $item_box->method('get_for_item')->willReturn($boxRows);
        $item_box->method('get_version')->willReturn('receiving-form-test');
        Factories::injectMock('models', Item_box::class, $item_box);
        $item_barcode = $this->createMock(Item_barcode::class);
        $item_barcode->method('get_for_item')->willReturn($extraBarcodes);
        Factories::injectMock('models', Item_barcode::class, $item_barcode);

        $item_quantity = $this->createMock(Item_quantity::class);
        $item_quantity->method('get_item_quantity')->willReturn((object) ['quantity' => 0]);

        $stock_location = $this->createMock(Stock_location::class);
        $stock_location->method('get_undeleted_all')->willReturn($stock_result);

        $supplier = $this->createMock(Supplier::class);
        $supplier->method('get_all')->willReturn($supplier_result);
        $supplier->method('exists')->willReturnCallback(
            static fn (int $person_id): bool => $supplierInfoId !== null && $person_id === $supplierInfoId,
        );
        $supplier->method('get_info')->willReturnCallback(
            static fn (?int $person_id): object => (object) [
                'person_id'    => $person_id,
                'company_name' => 'Test Merchant ' . $person_id,
                'deleted'      => $supplierDeleted ? 1 : 0,
            ],
        );

        $controller = (new ReflectionClass(Items::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'session', $session);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'attribute', $attribute);
        $this->setProperty($controller, 'item', $item);
        $this->setProperty($controller, 'item_quantity', $item_quantity);
        $this->setProperty($controller, 'item_taxes', $item_taxes);
        $this->setProperty($controller, 'stock_location', $stock_location);
        $this->setProperty($controller, 'supplier', $supplier);
        if ($requestedSupplier !== null) {
            $request = new IncomingRequest(new App(), new URI('/items/view?supplier_id=' . rawurlencode((string) $requestedSupplier)), null, new UserAgent());
            $request->setGlobal('get', ['supplier_id' => (string) $requestedSupplier]);
            $this->setProperty($controller, 'request', $request);
        }
        $this->setProperty($controller, 'config', [
            'category_dropdown'         => '0',
            'currency_symbol'           => '$',
            'dateformat'                => 'Y-m-d',
            'default_tax_1_name'        => 'TVA',
            'default_tax_1_rate'        => $globalRate,
            'default_tax_2_name'        => '',
            'default_tax_2_rate'        => '',
            'derive_sale_quantity'      => '0',
            'include_hsn'               => '0',
            'multi_pack_enabled'        => '0',
            'till_layout'               => $layout,
            'timeformat'                => 'H:i:s',
            'use_destination_based_tax' => '0',
        ]);

        return $controller;
    }

    /**
     * Returns an item record with the fields required by the item form.
     */
    private function itemInfo(int $item_id, string $mainBarcode = ''): object
    {
        return (object) [
            'allow_alt_description' => 0,
            'category'              => '',
            'cost_price'            => 0,
            'deleted'               => 0,
            'description'           => '',
            'hsn_code'              => '',
            'is_serialized'         => 0,
            'item_id'               => $item_id,
            'item_number'           => $mainBarcode,
            'item_type'             => ITEM,
            'low_sell_item_id'      => $item_id,
            'name'                  => 'Coffee',
            'pack_name'             => 'Each',
            'pic_filename'          => null,
            'qty_per_pack'          => 1,
            'receiving_quantity'    => 1,
            'reorder_level'         => 1,
            'stock_type'            => HAS_STOCK,
            'supplier_id'           => '',
            'tax_category_id'       => null,
            'tax_exemption_reason'  => 'exempt',
            'taxable'               => 1,
            'unit_price'            => 100,
        ];
    }

    /**
     * Renders one existing item form with a receiving scan and the requested saved box state.
     *
     * @param list<array<string, mixed>> $boxRows
     */
    private function renderReceivingItemForm(string $state, string $mainBarcode, array $boxRows, string $scannedBarcode): string
    {
        $this->injectSettings('shop');
        $controller = $this->makeItemsController(layout: 'shop', mainBarcode: $mainBarcode, boxRows: $boxRows);
        $request    = new IncomingRequest(new App(), new URI('/items/view/1?receiving_scan=' . rawurlencode($scannedBarcode)), null, new UserAgent());
        $request->setGlobal('get', ['receiving_scan' => $scannedBarcode]);
        $this->setProperty($controller, 'request', $request);

        ob_start();

        try {
            $controller->getView(1);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Injects the application settings used by the item form helpers.
     */
    private function injectSettings(string $layout = 'shop'): void
    {
        $ospos    = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $settings = [
            'currency_decimals'    => '2',
            'currency_symbol'      => '$',
            'dateformat'           => 'Y-m-d',
            'category_dropdown'    => '0',
            'default_tax_1_name'   => 'TVA',
            'default_tax_2_name'   => '',
            'derive_sale_quantity' => '0',
            'language_code'        => 'en',
            'multi_pack_enabled'   => '0',
            'number_locale'        => 'en_US',
            'quantity_decimals'    => '0',
            'tax_decimals'         => '2',
            'tax_included'         => '1',
            'till_layout'          => $layout,
            'timeformat'           => 'H:i:s',
            'thousands_separator'  => '1',
        ];
        $ospos->settings = $settings;
        Factories::injectMock('config', OSPOS::class, $ospos);
        view('viewData', [
            'config'          => $settings,
            'controller_name' => 'items',
        ]);
    }

    /**
     * Sets a private or protected property for a controller test double.
     */
    private function setProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionProperty($object, $property);
        $reflection->setValue($object, $value);
    }
}
