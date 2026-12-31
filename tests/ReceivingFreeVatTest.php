<?php

namespace Tests;

use App\Libraries\Receiving_lib;
use App\Models\Item;
use App\Models\Item_box;
use App\Models\Item_taxes;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use ReflectionClass;

/**
 * Covers free units, receiving VAT, discounts, and signed supplier returns.
 *
 * @internal
 */
final class ReceivingFreeVatTest extends CIUnitTestCase
{
    /**
     * Injects settings so these tests run without a database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = ['currency_decimals' => '2', 'lbp_exchange_rate' => '90000', 'quantity_decimals' => '0'];
        Factories::injectMock('config', OSPOS::class, $ospos);
        Factories::injectMock('models', Item_box::class, $this->createMock(Item_box::class));
    }

    /**
     * Calculates net, VAT, and total from paid units after free units.
     */
    public function testFreeUnitsAreDeductedBeforeVat(): void
    {
        $library = $this->makeReceivingLibrary();

        $amounts = $library->get_item_amounts(12, 10, 0, FIXED, 1, 2, 11);

        $this->assertSame('100.0000000000000000', $amounts['net']);
        $this->assertSame('11.00', $amounts['vat']);
        $this->assertSame('111.0000000000000000', $amounts['total']);
    }

    /**
     * Splits inclusive piece and box prices after free units and both discount types in either till layout.
     */
    public function testWholesalePriceWithVatUsesInclusivePieceBoxAndDiscountAmounts(): void
    {
        $library  = $this->makeReceivingLibrary();
        $settings = config(OSPOS::class)->settings;

        try {
            foreach (['shop', 'restaurant'] as $layout) {
                config(OSPOS::class)->settings['till_layout'] = $layout;

                $piece   = $library->get_item_amounts(1, 11.10, 0, FIXED, 1, 0, 11, null, true);
                $box     = $library->get_item_amounts(1, 11.10, 0, FIXED, 24, 0, 11, 266.40, true);
                $free    = $library->get_item_amounts(12, 11.10, 0, FIXED, 1, 2, 11, null, true);
                $percent = $library->get_item_amounts(10, 11.10, 10, PERCENT, 1, 0, 11, null, true);
                $fixed   = $library->get_item_amounts(10, 11.10, 11.10, FIXED, 1, 0, 11, null, true);
                $noVat   = $library->get_item_amounts(1, 11.10, 0, FIXED, 1, 0, 0, null, true);
                $return  = $library->get_item_amounts(-1, 11.10, 0, FIXED, 1, 0, 11, null, true);

                $this->assertSame(['10.0000000000000000', '1.10', '11.1000000000000000'], array_values($piece));
                $this->assertSame(['240.0000000000000000', '26.40', '266.4000000000000000'], array_values($box));
                $this->assertSame(['100.0000000000000000', '11.00', '111.0000000000000000'], array_values($free));
                $this->assertSame(['90.0000000000000000', '9.90', '99.9000000000000000'], array_values($percent));
                $this->assertSame($percent, $fixed);
                $this->assertSame('11.1000000000000000', $noVat['net']);
                $this->assertSame('0.00', $noVat['vat']);
                $this->assertSame('-11.1000000000000000', $return['total']);
                $this->assertSame('-1.10', $return['vat']);
                $this->assertSame('12.3200000000000000', $library->get_item_total(1, 11.10, 0, FIXED, 1, 0, 11, null));
                $this->assertSame('11.1000000000000000', $library->get_item_amounts(1, 11.10, 0, FIXED, 1, 0, 11)['net']);
            }
        } finally {
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Applies the current setting to unsaved lines and keeps the stored rule on saved deliveries.
     */
    public function testOpenCartLinesFollowSettingButSavedLinesKeepTheirRule(): void
    {
        $library  = $this->makeReceivingLibrary();
        $session  = session();
        $settings = config(OSPOS::class)->settings;
        $saved    = $session->has('recv_cart') ? ['present' => true, 'value' => $session->get('recv_cart')] : ['present' => false];
        $this->setLibraryProperty($library, 'session', $session);
        $library->set_cart([
            1 => ['line' => 1, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 11.10, 'discount' => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 11, 'saved_receiving' => false],
            2 => ['line' => 2, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 11.10, 'discount' => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 11, 'saved_receiving' => true],
            3 => ['line' => 3, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 11.10, 'discount' => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 11, 'price_includes_vat' => true, 'saved_receiving' => true],
        ]);

        try {
            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = true;
            $cart                                                         = $library->get_cart();
            $this->assertTrue($cart[1]['price_includes_vat']);
            $this->assertFalse($cart[2]['price_includes_vat']);
            $this->assertTrue($cart[3]['price_includes_vat']);
            $this->assertSame('11.1000000000000000', $cart[1]['total']);

            config(OSPOS::class)->settings['receiving_cost_includes_vat'] = false;
            $cart                                                         = $library->get_cart();
            $this->assertFalse($cart[1]['price_includes_vat']);
            $this->assertSame('12.3200000000000000', $cart[1]['total']);
            $this->assertSame('12.3200000000000000', $cart[2]['total']);
            $this->assertSame('11.1000000000000000', $cart[3]['total']);
        } finally {
            if ($saved['present']) {
                $session->set('recv_cart', $saved['value']);
            } else {
                $session->remove('recv_cart');
            }
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Applies percent and fixed discounts after free units, including negative return signs.
     */
    public function testDiscountsApplyAfterFreeUnitsAndReturnsReverseTheSign(): void
    {
        $library = $this->makeReceivingLibrary();

        $percent = $library->get_item_amounts(12, 10, 10, PERCENT, 1, 2, 11);
        $fixed   = $library->get_item_amounts(12, 10, 5, FIXED, 1, 2, 11);
        $return  = $library->get_item_amounts(-12, 10, -5, FIXED, 1, -2, 11);

        $this->assertSame('90.0000000000000000', $percent['net']);
        $this->assertSame('9.90', $percent['vat']);
        $this->assertSame('95.0000000000000000', $fixed['net']);
        $this->assertSame('10.45', $fixed['vat']);
        $this->assertSame('-95.0000000000000000', $return['net']);
        $this->assertSame('-10.45', $return['vat']);
        $this->assertSame('-105.4500000000000000', $return['total']);
    }

    /**
     * Uses each whole-pack price once while keeping the piece-price field at its rounded display value.
     */
    public function testPackPricesUseWholePacksAndFreePackCounts(): void
    {
        $library = $this->makeReceivingLibrary();

        $forty_four  = $library->get_item_amounts(1, 0.37, 0, FIXED, 120, 0, 0, 44);
        $three_boxes = $library->get_item_amounts(3, 0.55, 0, FIXED, 10, 0, 0, 5.50);
        $free_olbas  = $library->get_item_amounts(3, 0.50, 0, FIXED, 120, 1, 11, 60);
        $percent     = $library->get_item_amounts(2, 0.50, 10, PERCENT, 120, 0, 0, 60);
        $fixed       = $library->get_item_amounts(2, 0.50, 5, FIXED, 120, 0, 0, 60);

        $this->assertSame('44.0000000000000000', $forty_four['net']);
        $this->assertSame('16.5000000000000000', $three_boxes['net']);
        $this->assertSame('120.0000000000000000', $free_olbas['net']);
        $this->assertSame('13.20', $free_olbas['vat']);
        $this->assertSame('133.2000000000000000', $free_olbas['total']);
        $this->assertSame('108.0000000000000000', $percent['net']);
        $this->assertSame('115.0000000000000000', $fixed['net']);
    }

    /**
     * Uses saved discount precision and one whole-pound total rounding for inclusive LBP lines.
     */
    public function testLbpPercentDiscountUsesSavedPrecisionForInclusiveTotals(): void
    {
        helper('currency');
        $cart = [
            1 => [
                'quantity'           => 1, 'free_quantity' => 0, 'price' => 0.37, 'pack_price' => 100, 'pack_unit' => 'olba',
                'receiving_quantity' => 120, 'discount_type' => PERCENT, 'discount' => 12.345, 'vat_rate' => 0,
            ],
            2 => [
                'quantity'      => 1, 'free_quantity' => 0, 'price' => 100, 'receiving_quantity' => 1,
                'discount_type' => PERCENT, 'discount' => 12.345, 'vat_rate' => 0,
            ],
            3 => [
                'quantity'      => 1, 'free_quantity' => 0, 'price' => 11.10, 'receiving_quantity' => 1,
                'discount_type' => FIXED, 'discount' => 0, 'vat_rate' => 11, 'price_includes_vat' => true,
            ],
            4 => [
                'quantity'      => 1, 'free_quantity' => 0, 'price' => 100, 'receiving_quantity' => 1,
                'discount_type' => PERCENT, 'discount' => 12.345, 'vat_rate' => 11, 'price_includes_vat' => true,
            ],
            5 => [
                'quantity'      => 0.001, 'free_quantity' => 0, 'price' => 11.10, 'receiving_quantity' => 1,
                'discount_type' => PERCENT, 'discount' => 50, 'vat_rate' => 11, 'price_includes_vat' => true,
            ],
        ];

        $totals = get_receiving_lbp_totals($cart, 90_000, 'LBP');

        $this->assertSame(7_888_500, $totals['lines'][1]['total_lbp']);
        $this->assertSame(7_888_950, $totals['lines'][2]['total_lbp']);
        $this->assertSame(900_000, $totals['lines'][3]['subtotal_lbp']);
        $this->assertSame(99_000, $totals['lines'][3]['vat_lbp']);
        $this->assertSame(999_000, $totals['lines'][3]['total_lbp']);
        $this->assertSame(7_888_500, $totals['lines'][4]['total_lbp']);
        $this->assertSame(781_743, $totals['lines'][4]['vat_lbp']);
        $this->assertSame(500, $totals['lines'][5]['total_lbp']);
        $this->assertSame(50, $totals['lines'][5]['vat_lbp']);
    }

    /**
     * Keeps the total of a return saved before this change, whose fixed discount was stored as a positive amount.
     */
    public function testOldReturnWithPositiveFixedDiscountKeepsItsSavedTotal(): void
    {
        $old = $this->makeReceivingLibrary()->get_item_amounts(-12, 10, 5, FIXED, 1);

        $this->assertSame(-125.0, (float) $old['total']);
        $this->assertSame('0.00', $old['vat']);
    }

    /**
     * Uses the two decimals the database keeps for a percent discount, so the screen and report agree.
     */
    public function testPercentDiscountUsesTheSavedPrecision(): void
    {
        $library = $this->makeReceivingLibrary();

        $this->assertSame(
            $library->get_item_amounts(100, 100, 12.35, PERCENT, 1)['total'],
            $library->get_item_amounts(100, 100, 12.345, PERCENT, 1)['total'],
        );
    }

    /**
     * Forgets a returned delivery's exchange rate when its last line is removed.
     */
    public function testRemovingTheLastReturnedLineForgetsTheSavedRate(): void
    {
        $library = $this->makeReceivingLibrary();
        $session = session();
        $this->setLibraryProperty($library, 'session', $session);
        $library->set_cart([1 => ['line' => 1, 'quantity' => -1, 'price' => 1, 'receiving_quantity' => 1]]);
        $library->set_exchange_rate(50_000.0);

        try {
            $library->delete_item(1);
            $this->assertSame('89500', $library->get_exchange_rate('89500'));
        } finally {
            $session->remove('recv_cart');
            $session->remove('recv_exchange_rate');
        }
    }

    /**
     * Stores, clears, and removes the merchant choice with the other receiving session state.
     */
    public function testMerchantSelectionUsesReceivingSessionState(): void
    {
        $session = session();
        $keys    = ['recv_supplier_id', 'recv_cart', 'recv_mode', 'recv_comment', 'recv_reference', 'recv_currency', 'recv_exchange_rate'];
        $saved   = [];

        foreach ($keys as $key) {
            $saved[$key] = ['present' => $session->has($key), 'value' => $session->get($key)];
        }

        $library = $this->makeReceivingLibrary();
        $this->setLibraryProperty($library, 'session', $session);

        try {
            $library->set_supplier_id(42);
            $this->assertSame(42, $library->get_supplier_id());
            $library->clear_supplier_id();
            $this->assertNull($library->get_supplier_id());
            $library->set_supplier_id(42);
            $library->clear_all();
            $this->assertNull($library->get_supplier_id());
        } finally {
            foreach ($saved as $key => $state) {
                if ($state['present']) {
                    $session->set($key, $state['value']);
                } else {
                    $session->remove($key);
                }
            }
        }
    }

    /**
     * Marks the edit dialog after dialog_support.init(), which removes earlier click handlers from the buttons.
     * Marked too early, saving an edited item adds it to the receiving a second time.
     */
    public function testEditDialogIsMarkedAfterTheDialogButtonsAreSetUp(): void
    {
        $source = (string) file_get_contents(dirname(APPPATH) . '/public/js/receivings.js');
        $setup  = strpos($source, "dialog_support.init('a.modal-dlg, button.modal-dlg');");
        $mark   = strpos($source, "$('.receiving-item-edit').off('click.receivingdialog').on('click.receivingdialog'");

        $this->assertNotFalse($setup);
        $this->assertNotFalse($mark);
        $this->assertGreaterThan($setup, $mark);
    }

    /**
     * Keeps item Enter tied to the visible scan text and preserves keyboard focus in the missing-item picker.
     */
    public function testReceivingScanAndMissingItemKeyboardContracts(): void
    {
        $root      = dirname(APPPATH);
        $script    = (string) file_get_contents($root . '/public/js/receivings.js');
        $styles    = (string) file_get_contents($root . '/public/css/receivings.css');
        $itemStart = strpos($script, '$' . "('#item').off('keydown.receiving')");
        $itemEnd   = strpos($script, "}).off('dblclick.receiving')", $itemStart === false ? 0 : $itemStart);

        $this->assertNotFalse($itemStart);
        $this->assertNotFalse($itemEnd);
        $itemHandler = substr($script, $itemStart, $itemEnd - $itemStart);
        $this->assertStringContainsString('scanKeyState = null;', $itemHandler);
        $this->assertStringContainsString('enqueueScan($(this).val());', $itemHandler);
        $this->assertStringNotContainsString('scanKeyState.text', $itemHandler);
        $this->assertStringContainsString('dialogRef._receivingCloseWhenShown = true;', $script);
        $this->assertSame(2, substr_count($script, 'continueMissingDialog(dialog, endMissingDialog)'));
        $this->assertStringContainsString('missingNextStep !== null', $script);
        $this->assertStringContainsString('focus: function(event) {', $script);
        $this->assertStringContainsString('event.preventDefault();', $script);
        $this->assertStringContainsString("active[0].scrollIntoView({ block: 'nearest' });", $script);
        // Text left in the scan box ends Finish when it is pressed and when it waited, so it must be pressed again (#554).
        $this->assertMatchesRegularExpression("/finishRequested = false;\\s+\\$\\('\\.receiving-finish-error'\\)\\.text\\(message\\('finishScanPending'\\)\\);/", $script);
        $this->assertSame(2, substr_count($script, 'if (refuseFinishWithScanText()) {'));
        $this->assertStringContainsString('@media (min-width: 768px)', $styles);
        $this->assertStringContainsString('flex: 0 0 36px;', $styles);
        $this->assertStringContainsString('flex: 0 0 28px;', $styles);
        $this->assertStringContainsString('padding-inline: 4px;', $styles);
    }

    /**
     * Supports pack quantities, all-free lines, and half-cent VAT rounding.
     */
    public function testPackSizeAllFreeQuantityAndVatHalfCentRounding(): void
    {
        $library = $this->makeReceivingLibrary();

        $pack    = $library->get_item_amounts(4, 2, 0, FIXED, 3, 1, 10);
        $allFree = $library->get_item_amounts(3, 2, 0, FIXED, 1, 3, 11);
        $half    = $library->get_item_amounts(1, 0.05, 0, FIXED, 1, 0, 10);

        $this->assertSame('18.0000000000000000', $pack['net']);
        $this->assertSame('1.80', $pack['vat']);
        $this->assertSame('0.0000000000000000', $allFree['net']);
        $this->assertSame('0.00', $allFree['vat']);
        $this->assertSame('0.01', $half['vat']);
    }

    /**
     * Uses the saved whole-pack price for exact totals and keeps piece lines on their former calculation.
     */
    public function testWholePackAndPieceAmounts(): void
    {
        $library = $this->makeReceivingLibrary();

        $fortyFour = $library->get_item_amounts(1, 0.37, 0, FIXED, 120, 0, 0, 44);
        $threeBox  = $library->get_item_amounts(3, 0.55, 0, FIXED, 10, 0, 0, 5.50);
        $pieces    = $library->get_item_amounts(24, 0.60, 0, FIXED, 1);
        $returned  = $library->get_item_amounts(-1, 0.37, 0, FIXED, 120, 0, 0, 44);

        $this->assertSame('44.0000000000000000', $fortyFour['net']);
        $this->assertSame('44.0000000000000000', $fortyFour['total']);
        $this->assertSame('44.0000000000000000', $library->get_item_total(1, 0.37, 0, FIXED, 120, null, null, 44));
        $this->assertSame('16.5000000000000000', $threeBox['net']);
        $this->assertSame('14.4000000000000000', $pieces['net']);
        $this->assertSame('-44.0000000000000000', $returned['total']);
    }

    /**
     * Applies discounts and VAT to paid whole boxes, then rounds VAT to cents.
     */
    public function testWholePackFreeQuantityDiscountsAndVat(): void
    {
        $library = $this->makeReceivingLibrary();

        $freeVat = $library->get_item_amounts(3, 0.50, 0, FIXED, 120, 1, 11, 60);
        $percent = $library->get_item_amounts(2, 0.50, 10, PERCENT, 10, 0, 11, 10);
        $fixed   = $library->get_item_amounts(2, 0.50, 2, FIXED, 10, 0, 11, 10);

        $this->assertSame('120.0000000000000000', $freeVat['net']);
        $this->assertSame('13.20', $freeVat['vat']);
        $this->assertSame('133.2000000000000000', $freeVat['total']);
        $this->assertSame('18.0000000000000000', $percent['net']);
        $this->assertSame('1.98', $percent['vat']);
        $this->assertSame('18.0000000000000000', $fixed['net']);
        $this->assertSame('1.98', $fixed['vat']);
    }

    /**
     * Rounds the whole pack price to thousands before multiplying paid boxes in LBP mode.
     */
    public function testLbpPackPriceUsesWholeBoxes(): void
    {
        helper('currency');
        $totals = get_receiving_lbp_totals([
            1 => [
                'quantity'  => 3, 'receiving_quantity' => 120, 'price' => 0.05, 'pack_price' => 5.56,
                'pack_unit' => 'olba', 'free_quantity' => 1, 'discount' => 0, 'discount_type' => FIXED,
                'vat_rate'  => 0, 'net' => '11.12', 'total' => '11.12',
            ],
        ], 90_000, 'LBP');

        $this->assertSame(500_000, $totals['lines'][1]['price_lbp']);
        $this->assertSame(1_000_000, $totals['lines'][1]['total_lbp']);
    }

    /**
     * Drops an incomplete box to a piece line on Return and expands a known box for requisition.
     */
    public function testModeChangesConvertPackLinesAsRequired(): void
    {
        $library  = $this->makeReceivingLibrary();
        $session  = session();
        $old      = $session->get('recv_cart');
        $had      = $session->has('recv_cart');
        $oldMode  = $session->get('recv_mode');
        $hadMode  = $session->has('recv_mode');
        $settings = config(OSPOS::class)->settings;
        $this->setLibraryProperty($library, 'session', $session);

        try {
            config(OSPOS::class)->settings['till_layout'] = 'shop';
            $library->set_cart([1 => [
                'line'                    => 1, 'item_id' => 9, 'quantity' => 3, 'receiving_quantity' => 10, 'price' => 0.55,
                'discount'                => 0, 'discount_type' => FIXED, 'free_quantity' => 1, 'vat_rate' => 0,
                'pack_unit'               => 'box', 'pack_price' => 5.50, 'pack_price_manually_edited' => true,
                'piece_price_before_pack' => 0.60, 'saved_receiving' => true,
            ]]);
            $library->set_mode('requisition');
            $library->apply_mode_to_lines('receive');
            $line = $library->get_cart()[1];
            $this->assertSame(30.0, (float) $line['quantity']);
            $this->assertSame(1.0, (float) $line['receiving_quantity']);
            $this->assertNull($line['pack_unit']);
            $this->assertSame(0.0, (float) $line['free_quantity']);
            $this->assertSame(0.55, (float) $line['price']);

            $library->set_cart([1 => [
                'line'                    => 1, 'item_id' => 9, 'quantity' => 2, 'receiving_quantity' => 0, 'price' => 0.60,
                'discount'                => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 0,
                'pack_unit'               => 'box', 'pack_price' => null, 'pack_price_manually_edited' => false,
                'piece_price_before_pack' => 0.60, 'saved_receiving' => true,
            ]]);
            $library->set_mode('return');
            $library->apply_mode_to_lines('receive');
            $line = $library->get_cart()[1];
            $this->assertNull($line['pack_unit']);
            $this->assertSame(1.0, (float) $line['receiving_quantity']);
            $this->assertSame(-2.0, (float) $line['quantity']);
        } finally {
            if ($had) {
                $session->set('recv_cart', $old);
            } else {
                $session->remove('recv_cart');
            }
            if ($hadMode) {
                $session->set('recv_mode', $oldMode);
            } else {
                $session->remove('recv_mode');
            }
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Converts an edited whole-box line to a piece quantity and ignores a posted pack unit in restaurant layout.
     */
    public function testSwitchingBackToPiecesAndRestaurantPackInput(): void
    {
        $library = $this->makeReceivingLibrary();
        $session = session();
        $keys    = ['recv_cart', 'recv_mode'];
        $saved   = [];

        foreach ($keys as $key) {
            $saved[$key] = $session->has($key) ? ['present' => true, 'value' => $session->get($key)] : ['present' => false];
        }
        $settings = config(OSPOS::class)->settings;
        $this->setLibraryProperty($library, 'session', $session);

        try {
            config(OSPOS::class)->settings['till_layout'] = 'shop';
            $library->set_mode('receive');
            $library->set_cart([1 => [
                'line'                    => 1, 'item_id' => 9, 'quantity' => 1, 'receiving_quantity' => 120, 'price' => 0.37,
                'discount'                => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 0,
                'pack_unit'               => 'olba', 'pack_price' => 44, 'pack_price_manually_edited' => true,
                'piece_price_before_pack' => 0.40, 'saved_receiving' => false, 'price_manually_edited' => false,
            ]]);
            $library->edit_item(1, '', '', 1, 0, FIXED, 44, 1, 0, null, 44, false);
            $piece = $library->get_cart()[1];
            $this->assertSame(1.0, (float) $piece['quantity']);
            $this->assertSame(0.37, (float) $piece['price']);
            $this->assertSame(1.0, (float) $piece['receiving_quantity']);
            $this->assertNull($piece['pack_unit']);

            config(OSPOS::class)->settings['till_layout'] = 'restaurant';
            $library->set_cart([1 => [
                'line'      => 1, 'item_id' => 9, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 0.60,
                'discount'  => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 0,
                'pack_unit' => null, 'pack_price' => null, 'saved_receiving' => false,
            ]]);
            $library->edit_item(1, '', '', 1, 0, FIXED, 0.60, 1, 0, 'olba', 6, true);
            $restaurant = $library->get_cart()[1];
            $this->assertNull($restaurant['pack_unit']);
            $this->assertSame(0.60, (float) $restaurant['price']);
            $this->assertSame('0.6000000000000000', $restaurant['total']);
        } finally {
            foreach ($saved as $key => $state) {
                if ($state['present']) {
                    $session->set($key, $state['value']);
                } else {
                    $session->remove($key);
                }
            }
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Tracks the piece cost while a pack price is automatic and keeps a typed pack price until another box is chosen.
     */
    public function testAutomaticPackPriceTracksPiecesAndTypedPriceStays(): void
    {
        $library = $this->makeReceivingLibrary();
        $session = session();
        $keys    = ['recv_cart', 'recv_mode'];
        $saved   = [];

        foreach ($keys as $key) {
            $saved[$key] = $session->has($key) ? ['present' => true, 'value' => $session->get($key)] : ['present' => false];
        }
        $settings = config(OSPOS::class)->settings;
        $this->setLibraryProperty($library, 'session', $session);

        try {
            config(OSPOS::class)->settings['till_layout'] = 'shop';
            $library->set_mode('receive');
            $library->set_cart([1 => [
                'line'                       => 1, 'item_id' => 9, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => 0.60,
                'discount'                   => 0, 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 0,
                'pack_unit'                  => null, 'pack_price' => null, 'piece_price_before_pack' => 0.60,
                'pack_price_manually_edited' => false, 'saved_receiving' => false, 'price_manually_edited' => false,
            ]]);

            $library->edit_item(1, '', '', 1, 0, FIXED, 0.60, 10, 0, 'olba');
            $this->assertSame(6.0, (float) $library->get_cart()[1]['pack_price']);
            $this->assertSame(0.60, (float) $library->get_cart()[1]['price']);

            $library->edit_item(1, '', '', 1, 0, FIXED, 0.60, 20, 0, 'olba', 6, false);
            $this->assertSame(12.0, (float) $library->get_cart()[1]['pack_price']);

            $library->edit_item(1, '', '', 1, 0, FIXED, 7.50, 20, 0, 'olba', 7.50, true);
            $this->assertSame(7.50, (float) $library->get_cart()[1]['pack_price']);
            $this->assertTrue($library->get_cart()[1]['pack_price_manually_edited']);

            $library->edit_item(1, '', '', 1, 0, FIXED, 7.50, 25, 0, 'box', 7.50, false);
            $this->assertSame(15.0, (float) $library->get_cart()[1]['pack_price']);
            $this->assertSame(0.60, (float) $library->get_cart()[1]['price']);
        } finally {
            foreach ($saved as $key => $state) {
                if ($state['present']) {
                    $session->set($key, $state['value']);
                } else {
                    $session->remove($key);
                }
            }
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Uses item taxes before the default, suppresses exempt and destination based tax, and ignores tax inclusion.
     */
    public function testVatRateUsesTillTaxPriorityAndDestinationRules(): void
    {
        $settings                      = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($settings, [
            'default_tax_1_rate'        => '7.25',
            'tax_included'              => true,
            'use_destination_based_tax' => false,
        ]);

        $item = $this->createMock(Item::class);
        $item->method('get_info')->willReturnCallback(static fn (int $item_id): object => (object) ['taxable' => $item_id == 3 ? 0 : 1]);
        $taxes = $this->createMock(Item_taxes::class);
        $taxes->method('get_info')->willReturnCallback(static fn (int $item_id): array => $item_id == 1
            ? [['percent' => '5.000'], ['percent' => '6.000']]
            : []);
        $library = $this->makeReceivingLibrary();
        $this->setLibraryProperty($library, 'item', $item);
        $this->setLibraryProperty($library, 'item_taxes', $taxes);

        try {
            $this->assertSame(11.0, $library->get_item_vat_rate(1));
            $this->assertSame(7.25, $library->get_item_vat_rate(2));
            $this->assertSame(0.0, $library->get_item_vat_rate(3));

            config(OSPOS::class)->settings['use_destination_based_tax'] = true;
            $this->assertSame(0.0, $library->get_item_vat_rate(1));
        } finally {
            config(OSPOS::class)->settings = $settings;
        }
    }

    /**
     * Marks a receiving line as manually priced only when the stored price changes to a cent.
     */
    public function testPriceManualFlagTracksActualDollarPriceChanges(): void
    {
        $library    = $this->makeReceivingLibrary();
        $session    = session();
        $had_cart   = $session->has('recv_cart');
        $saved_cart = $session->get('recv_cart');
        $this->setLibraryProperty($library, 'session', $session);
        $library->set_cart([1 => [
            'line'                  => 1, 'item_id' => 9, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => '1.00',
            'discount'              => '0.00', 'discount_type' => FIXED, 'free_quantity' => 0, 'vat_rate' => 0,
            'price_manually_edited' => false,
        ]]);

        try {
            $library->edit_item(1, '', '', 1, 0, FIXED, 1.001, 1, 0);
            $this->assertFalse($library->get_cart()[1]['price_manually_edited']);

            $library->edit_item(1, '', '', 1, 0, FIXED, 1.25, 1, 0);
            $this->assertTrue($library->get_cart()[1]['price_manually_edited']);
        } finally {
            if ($had_cart) {
                $session->set('recv_cart', $saved_cart);
            } else {
                $session->remove('recv_cart');
            }
        }
    }

    /**
     * Builds the receiving library without its unrelated model dependencies.
     */
    private function makeReceivingLibrary(): Receiving_lib
    {
        return (new ReflectionClass(Receiving_lib::class))->newInstanceWithoutConstructor();
    }

    /**
     * Sets a receiving library model dependency for isolated tax-rate tests.
     */
    private function setLibraryProperty(Receiving_lib $library, string $name, object $value): void
    {
        $property = (new ReflectionClass(Receiving_lib::class))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($library, $value);
    }
}
