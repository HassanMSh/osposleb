<?php

namespace Tests;

use App\Libraries\Receiving_lib;
use App\Models\Item;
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
            'line'                  => 1, 'quantity' => 1, 'receiving_quantity' => 1, 'price' => '1.00',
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
