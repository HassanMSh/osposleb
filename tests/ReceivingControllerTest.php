<?php

namespace Tests;

use App\Controllers\Receivings;
use App\Libraries\Receiving_lib;
use App\Models\Employee;
use App\Models\Item_box;
use App\Models\Receiving;
use App\Models\Stock_location;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;

/**
 * Covers receiving line validation and text saved by receiving actions.
 *
 * @internal
 */
final class ReceivingControllerTest extends CIUnitTestCase
{
    /**
     * Loads currency helpers and the exchange-rate settings used by the receiving edit action.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper(['currency', 'locale']);

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'currency_symbol'     => '$',
            'currency_decimals'   => '2',
            'lbp_exchange_rate'   => '89500',
            'number_locale'       => 'en_US',
            'quantity_decimals'   => '0',
            'thousands_separator' => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Clears injected models after each receiving controller test.
     */
    protected function tearDown(): void
    {
        Factories::reset('models');

        parent::tearDown();
    }

    /**
     * Keeps print-after-sale available for receive and return, but hides it for requisitions.
     */
    public function testRegisterShowsPrintAfterSaleExceptForRequisitions(): void
    {
        $line = [
            'item_id'            => 1,
            'name'               => 'Register test item',
            'attribute_values'   => '',
            'attribute_dtvalues' => '',
            'receiving_quantity' => 1,
            'discount_type'      => FIXED,
            'discount'           => 0,
            'price'              => 1,
            'total'              => 1,
            'vat'                => 0,
            'vat_rate'           => 0,
            'in_stock'           => 1,
            'item_number'        => '123',
            'item_location'      => 1,
            'quantity'           => 1,
            'free_quantity'      => 0,
            'description'        => '',
            'serialnumber'       => '',
        ];
        $lbp_line = ['price_lbp' => 90000, 'discount_lbp' => 0, 'subtotal_lbp' => 90000, 'vat_lbp' => 0, 'total_lbp' => 90000];
        $data     = [
            'controller_name'      => 'receivings',
            'modes'                => ['receive' => 'Receive', 'return' => 'Return', 'requisition' => 'Requisition'],
            'show_stock_locations' => false,
            'stock_locations'      => [],
            'cart'                 => [1 => $line],
            'items_module_allowed' => false,
            'total'                => 1,
            'reference'            => '',
            'payment_options'      => [lang('Sales.cash') => lang('Sales.cash')],
            'config'               => ['number_locale' => 'en_US'],
            'lbp_totals'           => ['lines' => [1 => $lbp_line], 'subtotal' => 90000, 'vat' => 0, 'total' => 90000],
            'lbp_total'            => 90000,
            'lbp_rate'             => 90000,
            'currency'             => 'USD',
            'supplier_id'          => null,
            'subtotal'             => 1,
            'vat_total'            => 0,
            'print_after_sale'     => true,
        ];

        $shows_print_after_sale = [];

        foreach (['receive', 'return', 'requisition'] as $mode) {
            $html                     = view('receivings/register_content', $data + ['mode' => $mode], ['saveData' => false]);
            $shows_print_after_sale[] = str_contains($html, 'id="recv_print_after_sale"');
        }

        $this->assertSame([true, true, false], $shows_print_after_sale);

        $pack_column_cases = [
            ['shop', 'receive', false, true],
            ['restaurant', 'receive', false, false],
            ['shop', 'requisition', false, false],
            ['shop', 'return', false, false],
            ['shop', 'return', true, true],
        ];

        foreach ($pack_column_cases as [$layout, $mode, $has_pack_line, $expected]) {
            $view_data                          = $data;
            $view_data['mode']                  = $mode;
            $view_data['config']['till_layout'] = $layout;
            if ($layout === 'restaurant' && $mode === 'receive') {
                $view_data['items_module_allowed'] = true;
            }
            $view_data['cart'] = [1 => array_replace($line, $has_pack_line ? [
                'pack_unit'          => 'box',
                'pack_price'         => 20,
                'receiving_quantity' => 10,
            ] : [])];
            $html = view('receivings/register_content', $view_data, ['saveData' => false]);

            $this->assertSame($expected, str_contains($html, 'receiving-pack-register'), $layout . ' ' . $mode);
            if ($expected) {
                $this->assertStringNotContainsString('data-live="qty-pack"', $html, $layout . ' ' . $mode);
            }
            if (! $has_pack_line) {
                $this->assertStringNotContainsString('data-live="pack-piece-price">=', $html, $layout . ' ' . $mode);
            }
            if (! $expected) {
                $this->assertStringNotContainsString('name="price_unit"', $html, $layout . ' ' . $mode);
                $this->assertStringNotContainsString('data-live="cost-label"', $html, $layout . ' ' . $mode);
                $this->assertStringNotContainsString('receiving-pack-piece-price', $html, $layout . ' ' . $mode);
                $this->assertStringNotContainsString('receiving-item-barcode', $html, $layout . ' ' . $mode);
                $this->assertStringContainsString('class="receiving-mobile-label">' . lang('Receivings.cost_per_piece') . '</span>', $html, $layout . ' ' . $mode);
                if ($layout === 'restaurant' && $mode === 'receive') {
                    $this->assertStringContainsString('aria-label="' . lang('Receivings.cost_per_piece') . ' - Register test item"', $html);
                }
            }
        }

        $box_prefill_data                          = $data;
        $box_prefill_data['mode']                  = 'receive';
        $box_prefill_data['config']['till_layout'] = 'shop';

        foreach ([[12.5, ''], [12.0, '12']] as [$box_size, $expected_pieces]) {
            $box_prefill_data['cart'] = [1 => array_replace($line, ['receiving_quantity' => (float) $box_size, 'pack_unit' => 'olba'])];
            $html                     = view('receivings/register_content', $box_prefill_data, ['saveData' => false]);
            $this->assertStringContainsString('data-box-pieces="' . $expected_pieces . '"', $html);
        }

        $box_prefill_data['cart'] = [1 => array_replace($line, [
            'receiving_quantity' => 12.0,
            'pack_unit'          => 'olba',
            'pack_price'         => 12,
            'unit_barcode'       => 'FULL-BOX-CODE-001',
        ])];
        $html = view('receivings/register_content', $box_prefill_data, ['saveData' => false]);
        $this->assertStringContainsString('data-live="unit-barcode"><bdi dir="ltr">FULL-BOX-CODE-001</bdi>', $html);
        $this->assertStringContainsString(lang('Receivings.piece'), $html);
        $this->assertSame(1, substr_count($html, 'data-live="cost-secondary"'));
    }

    /**
     * Keeps a stored payment choice selected in both shop and restaurant receiving layouts.
     */
    public function testRegisterSelectsStoredPaymentTypeForBothTillLayouts(): void
    {
        $selected_payment_type = 'Debit';
        $data                  = [
            'controller_name'      => 'receivings',
            'modes'                => ['receive' => 'Receive'],
            'mode'                 => 'receive',
            'show_stock_locations' => false,
            'stock_locations'      => [],
            'cart'                 => [1 => ['item_id' => 1, 'name' => 'Test', 'line' => 1, 'attribute_values' => '', 'attribute_dtvalues' => '', 'description' => '', 'serialnumber' => '', 'allow_alt_description' => 0, 'is_serialized' => 0, 'item_number' => '1', 'in_stock' => 0, 'stock_name' => '', 'receiving_quantity_choices' => [1 => '1'], 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 1, 'total' => 1, 'vat' => 0, 'discount' => 0, 'discount_type' => FIXED, 'item_location' => 1]],
            'items_module_allowed' => false,
            'total'                => 1,
            'reference'            => '',
            'payment_type'         => $selected_payment_type,
            'payment_options'      => ['Cash' => 'Cash', $selected_payment_type => $selected_payment_type],
            'config'               => ['number_locale' => 'en_US'],
            'lbp_totals'           => ['lines' => [], 'subtotal' => 1, 'vat' => 0, 'total' => 1],
            'lbp_total'            => 90000,
            'lbp_rate'             => 90000,
            'currency'             => 'USD',
            'supplier_id'          => null,
            'subtotal'             => 1,
            'vat_total'            => 0,
            'print_after_sale'     => false,
        ];

        foreach (['shop', 'restaurant'] as $layout) {
            $data['config']['till_layout'] = $layout;
            $html                          = view('receivings/register_content', $data, ['saveData' => false]);

            $this->assertMatchesRegularExpression('/<option value="Debit" selected="selected">Debit<\/option>/', $html, $layout);
        }
    }

    /**
     * Rejects every pack size representation except a plain whole number greater than one.
     */
    public function testPackPiecesRequirePlainWholeNumbersGreaterThanOne(): void
    {
        foreach (['12abc', '1.5', '1e2', '1,000', '1', '0'] as $pieces) {
            [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
                $this->validEditPost([
                    'currency'           => 'LBP',
                    'price'              => '425000',
                    'pack_unit'          => 'box',
                    'price_unit'         => 'piece',
                    'receiving_quantity' => $pieces,
                ]),
                line_item: ['pack_unit' => 'box', 'receiving_quantity' => 12],
            );
            $receiving_lib->expects($this->never())->method('edit_item');

            $this->runEditUntilReload($controller, $reload_exception);
        }
    }

    /**
     * Treats an explicitly entered small-box price as changed even when it matches the piece cost.
     */
    public function testBoxPriceEqualToPieceCostIsStillStoredAsBoxPrice(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost([
                'currency'           => 'USD',
                'price'              => '0.60',
                'pack_unit'          => 'box',
                'price_unit'         => 'box',
                'receiving_quantity' => '10',
            ]),
            readsBeforeReload: 2,
            currency: 'USD',
            line_item: ['price' => '0.60', 'pack_unit' => 'box', 'receiving_quantity' => 10, 'pack_price' => '0.60'],
        );
        $box_model = $this->createMock(Item_box::class);
        $box_model->method('get_for_item')->willReturn([[
            'box_kind' => 'box', 'quantity' => 10, 'box_cost' => '0.60', 'offer_number' => 'BOX-10',
        ]]);
        Factories::injectMock('models', Item_box::class, $box_model);
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(0.60, (float) $edit_arguments[6]);
        $this->assertSame('box', $edit_arguments[9]);
        $this->assertSame(0.60, (float) $edit_arguments[10]);
        $this->assertTrue($edit_arguments[11]);
    }

    /**
     * Loads a saved box's barcode, piece count, and saved cost when a receiving line changes from Piece.
     */
    public function testChoosingSavedBoxByHandFillsItsPiecesBarcodeAndCost(): void
    {
        config(OSPOS::class)->settings['till_layout']    = 'shop';
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost([
                'currency'           => 'USD',
                'price'              => '0.50',
                'price_unit'         => 'piece',
                'pack_unit'          => 'olba',
                'receiving_quantity' => '12',
            ]),
            readsBeforeReload: 2,
            currency: 'USD',
            line_item: ['item_id' => 7, 'price' => '0.50', 'pack_unit' => null, 'receiving_quantity' => 1],
        );
        $box_model = $this->createMock(Item_box::class);
        $box_model->method('get_for_item')->willReturn([[
            'box_kind' => 'olba', 'quantity' => 12, 'box_cost' => '1.34', 'offer_number' => 'BOX-12',
        ]]);
        Factories::injectMock('models', Item_box::class, $box_model);
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame('olba', $edit_arguments[9]);
        $this->assertSame(12.0, (float) $edit_arguments[7]);
        $this->assertSame(1.34, (float) $edit_arguments[10]);
        $this->assertSame('BOX-12', $edit_arguments[12]);
    }

    /**
     * Refuses a manually selected box name that the item has not saved.
     */
    public function testChoosingAnUnsavedBoxIsRefused(): void
    {
        config(OSPOS::class)->settings['till_layout']    = 'shop';
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['currency' => 'USD', 'pack_unit' => 'olba', 'receiving_quantity' => '12']),
            currency: 'USD',
            line_item: ['item_id' => 7, 'pack_unit' => null],
        );
        $box_model = $this->createMock(Item_box::class);
        $box_model->method('get_for_item')->willReturn([]);
        Factories::injectMock('models', Item_box::class, $box_model);
        $receiving_lib->expects($this->never())->method('edit_item');

        $this->runEditUntilReload($controller, $reload_exception);
    }

    /**
     * Accepts grouped LL digits when a receiving box price is typed.
     */
    public function testTypedBoxPriceAcceptsThousandsSeparators(): void
    {
        config(OSPOS::class)->settings['till_layout']    = 'shop';
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost([
                'currency'           => 'LBP',
                'price'              => '1,200,000',
                'price_unit'         => 'box',
                'pack_unit'          => 'box',
                'receiving_quantity' => '10',
            ]),
            readsBeforeReload: 2,
            line_item: ['item_id' => 7, 'pack_unit' => 'box', 'receiving_quantity' => 10, 'pack_price' => '500000'],
        );
        $box_model = $this->createMock(Item_box::class);
        $box_model->method('get_for_item')->willReturn([[
            'box_kind' => 'box', 'quantity' => 10, 'box_cost' => '5.00', 'offer_number' => 'BOX-10',
        ]]);
        Factories::injectMock('models', Item_box::class, $box_model);
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(13.41, (float) $edit_arguments[6]);
        $this->assertSame('box', $edit_arguments[9]);
        $this->assertSame(13.41, (float) $edit_arguments[10]);
        $this->assertTrue($edit_arguments[11]);
    }

    /**
     * Keeps the saved box labels in English and both supported Arabic locales.
     */
    public function testSavedBoxUnitNamesMatchTheThreeLanguageFiles(): void
    {
        $this->assertSame('Small box', lang('Receivings.unit_olba', [], 'en'));
        $this->assertSame('Big box', lang('Receivings.unit_box', [], 'en'));
        $this->assertSame('علبة', lang('Receivings.unit_olba', [], 'ar-LB'));
        $this->assertSame('صندوق', lang('Receivings.unit_box', [], 'ar-LB'));
        $this->assertSame('علبة', lang('Receivings.unit_olba', [], 'ar-EG'));
        $this->assertSame('صندوق', lang('Receivings.unit_box', [], 'ar-EG'));
    }

    /**
     * Allows a blank displayed pack price when changing back to Piece so the library can restore its stored piece cost.
     */
    public function testBlankPackPriceCanSwitchBackToStoredPiecePrice(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost([
                'currency'           => 'USD',
                'price'              => '',
                'pack_unit'          => '',
                'price_unit'         => 'none',
                'receiving_quantity' => '1',
            ]),
            readsBeforeReload: 2,
            currency: 'USD',
            line_item: [
                'price'                      => '0.37',
                'pack_unit'                  => 'olba',
                'pack_price'                 => '44.00',
                'pack_price_manually_edited' => true,
                'piece_price_before_pack'    => '0.37',
                'receiving_quantity'         => '120',
            ],
        );
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(0.37, (float) $edit_arguments[6]);
        $this->assertSame(1.0, (float) $edit_arguments[7]);
        $this->assertNull($edit_arguments[9]);
        $this->assertNull($edit_arguments[10]);
        $this->assertFalse($edit_arguments[11]);
    }

    /**
     * Converts a posted LL unit price to dollars and keeps description text unencoded.
     */
    public function testReceivingLineEditConvertsPoundPriceAndKeepsTextAsTyped(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['description' => ' A&B ', 'serialnumber' => ' S&1 ']),
            readsBeforeReload: 2,
        );
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame('A&B', $edit_arguments[1]);
        $this->assertSame('S&1', $edit_arguments[2]);
        $this->assertSame(4.75, (float) $edit_arguments[6]);
    }

    /**
     * Allows a zero unit price because receiving prices may be free.
     */
    public function testReceivingLineEditAllowsZeroPrice(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['price' => '0']),
            readsBeforeReload: 2,
        );
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(0.0, (float) $edit_arguments[6]);
    }

    /**
     * Stores USD prices and fixed discounts without converting them through Lebanese pounds.
     */
    public function testUsdReceivingLineEditKeepsTypedDollarValues(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost([
                'currency'      => 'USD',
                'price'         => '12.34',
                'discount'      => '1.23',
                'discount_type' => (string) FIXED,
            ]),
            readsBeforeReload: 2,
            currency: 'USD',
        );
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(12.34, (float) $edit_arguments[6]);
        $this->assertSame(1.23, (float) $edit_arguments[4]);
    }

    /**
     * Refuses a delayed line form that was rendered in a different currency.
     */
    public function testReceivingLineEditRefusesAStaleCurrencyForm(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['currency' => 'USD']),
            readsBeforeReload: 0,
        );
        $receiving_lib->expects($this->never())->method('edit_item');

        $this->runEditUntilReload($controller, $reload_exception);
    }

    /**
     * Refuses negative LL prices before editing the receiving line.
     */
    public function testReceivingLineEditRefusesNegativePrice(): void
    {
        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['price' => '-1']),
        );
        $receiving_lib->expects($this->never())->method('edit_item');

        $this->runEditUntilReload($controller, $reload_exception);
    }

    /**
     * Refuses quantities that round to zero while allowing valid negative return quantities.
     */
    public function testReceivingLineEditRefusesZeroAndKeepsNegativeReturnQuantities(): void
    {
        foreach (['0', '0.0004', '-0.0004'] as $quantity) {
            [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
                $this->validEditPost(['quantity' => $quantity]),
            );
            $receiving_lib->expects($this->never())->method('edit_item');

            $this->runEditUntilReload($controller, $reload_exception);
        }

        [$controller, $receiving_lib, $reload_exception] = $this->makeEditController(
            $this->validEditPost(['quantity' => '-1']),
            readsBeforeReload: 2,
            mode: 'return',
        );
        $edit_arguments = [];
        $receiving_lib->expects($this->once())
            ->method('edit_item')
            ->willReturnCallback(static function (...$arguments) use (&$edit_arguments): bool {
                $edit_arguments = $arguments;

                return true;
            });

        $this->runEditUntilReload($controller, $reload_exception);

        $this->assertSame(-1.0, (float) $edit_arguments[3]);
    }

    /**
     * Refuses missing and non-string line fields through the normal edit-error reload path.
     */
    public function testReceivingLineEditRefusesMissingOrNonStringFields(): void
    {
        foreach (['quantity', 'discount', 'receiving_quantity', 'description', 'serialnumber'] as $field) {
            $missing = $this->validEditPost();
            unset($missing[$field]);

            foreach ([$missing, $this->validEditPost([$field => ['bad']])] as $post) {
                [$controller, $receiving_lib, $reload_exception] = $this->makeEditController($post);
                $receiving_lib->expects($this->never())->method('edit_item');

                $this->runEditUntilReload($controller, $reload_exception);
            }
        }
    }

    /**
     * Stores receiving comments and references as typed, trimmed text.
     */
    public function testReceivingCommentAndReferenceAreStoredAsTyped(): void
    {
        $request = $this->makeRequest([
            'comment'        => '  Note A&B  ',
            'recv_reference' => '  A&B  ',
        ]);
        $receiving_lib = $this->createMock(Receiving_lib::class);
        $receiving_lib->expects($this->once())->method('set_comment')->with('Note A&B');
        $receiving_lib->expects($this->once())->method('set_reference')->with('A&B');

        $controller = (new ReflectionClass(Receivings::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'receiving_lib', $receiving_lib);

        $controller->postSetComment();
        $controller->postSetReference();
    }

    /**
     * Saves edited receiving comments and references as typed, trimmed text.
     */
    public function testReceivingEditSaveStoresCommentAndReferenceAsTyped(): void
    {
        $saved_data = [];
        $receiving  = $this->createMock(Receiving::class);
        $receiving->method('can_open_saved')->with(8)->willReturn(true);
        $receiving->expects($this->once())
            ->method('update_with_audit')
            ->with(8, $this->callback(static function (array $data) use (&$saved_data): bool {
                $saved_data = $data;

                return true;
            }), 12)
            ->willReturn(true);
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 12]);

        $controller = (new ReflectionClass(Receivings::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $this->makeRequest([
            'date'        => '2026-09-28 10:00',
            'comment'     => '  Note A&B  ',
            'reference'   => '  R&A  ',
            'employee_id' => '1',
        ]));
        $this->setControllerProperty($controller, 'receiving', $receiving);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'config', ['dateformat' => 'Y-m-d', 'timeformat' => 'H:i']);

        ob_start();
        $controller->postSave(8);
        ob_end_clean();

        $this->assertSame('Note A&B', $saved_data['comment']);
        $this->assertSame('R&A', $saved_data['reference']);
    }

    /**
     * Returns a receiving controller and throws when its edit action reaches the screen reload.
     *
     * @return array{0: Receivings, 1: \PHPUnit\Framework\MockObject\MockObject&Receiving_lib, 2: RuntimeException}
     */
    private function makeEditController(array $post, int $readsBeforeReload = 1, string $currency = 'LBP', string $mode = 'receive', array $line_item = []): array
    {
        $reload_exception = new RuntimeException('receiving reload reached');
        $cart             = [1 => array_replace([
            'item_id'            => 7,
            'price'              => '0.95',
            'discount'           => '0',
            'discount_type'      => PERCENT,
            'quantity'           => '5',
            'receiving_quantity' => 1,
            'item_location'      => 1,
        ], $line_item)];
        $cart_reads    = 0;
        $receiving_lib = $this->getMockBuilder(Receiving_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart', 'get_stock_source', 'get_stock_destination', 'get_currency', 'get_exchange_rate', 'get_mode', 'edit_item'])
            ->getMock();
        $receiving_lib->method('get_cart')->willReturnCallback(static function () use (&$cart_reads, $readsBeforeReload, $cart, $reload_exception): array {
            if ($cart_reads++ >= $readsBeforeReload) {
                throw $reload_exception;
            }

            return $cart;
        });
        $receiving_lib->method('get_stock_source')->willReturn(1);
        $receiving_lib->method('get_stock_destination')->willReturn('1');
        $receiving_lib->method('get_currency')->willReturn($currency);
        $receiving_lib->method('get_exchange_rate')->willReturn('89500');
        $receiving_lib->method('get_mode')->willReturn($mode);
        $stock_location = $this->getMockBuilder(Stock_location::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_allowed_locations', 'is_allowed_location'])
            ->getMock();
        $stock_location->method('get_allowed_locations')->willReturn([1 => 'Receiving test location']);
        $stock_location->method('is_allowed_location')->willReturn(true);
        $request    = $this->makeRequest($post);
        $controller = (new ReflectionClass(Receivings::class))->newInstanceWithoutConstructor();
        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'receiving_lib', $receiving_lib);
        $box_model = $this->createMock(Item_box::class);
        $box_model->method('get_for_item')->willReturn([]);
        Factories::injectMock('models', Item_box::class, $box_model);
        $this->setControllerProperty($controller, 'stock_location', $stock_location);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => 1]);
        $this->setControllerProperty($controller, 'employee', $employee);
        $this->setControllerProperty($controller, 'config', config(OSPOS::class)->settings);

        return [$controller, $receiving_lib, $reload_exception];
    }

    /**
     * Returns a valid receiving line edit request with optional changed fields.
     *
     * @return array<string, string>
     */
    private function validEditPost(array $changes = []): array
    {
        return array_replace([
            'price'              => '425000',
            'currency'           => 'LBP',
            'quantity'           => '5',
            'receiving_quantity' => '1',
            'discount'           => '0',
            'discount_type'      => (string) PERCENT,
            'description'        => '',
            'serialnumber'       => '',
        ], $changes);
    }

    /**
     * Calls the receiving edit action and confirms it reached the reload after processing.
     */
    private function runEditUntilReload(Receivings $controller, RuntimeException $reload_exception): void
    {
        try {
            $controller->postEditItem('1');
        } catch (RuntimeException $exception) {
            $this->assertSame($reload_exception, $exception);

            return;
        }

        $this->fail('The receiving edit did not reach its reload point.');
    }

    /**
     * Builds an incoming request with the posted values used by a receiving action.
     */
    private function makeRequest(array $post): IncomingRequest
    {
        $request = new IncomingRequest(new App(), new URI('/receivings/editItem/1'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        return $request;
    }

    /**
     * Sets a private or inherited controller property for a focused action test.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass($controller))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
