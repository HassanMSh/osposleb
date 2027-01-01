<?php

namespace Tests;

use App\Controllers\Items;
use CodeIgniter\Config\Factories;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/**
 * Covers the item name and price limits used by item saves and CSV imports.
 *
 * @internal
 */
final class ItemsEntryValidationTest extends CIUnitTestCase
{
    /**
     * Loads parsing helpers and configures the plain LBP input format used by item saves.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper(['currency', 'importfile_helper', 'locale']);

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'currency_decimals'   => '2',
            'number_locale'       => 'en_US',
            'quantity_decimals'   => '0',
            'thousands_separator' => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Rejects a negative wholesale cost.
     */
    public function testNegativeCostPriceIsRejected(): void
    {
        $this->assertSame(
            lang('Items.cost_price_non_negative'),
            Items::getItemEntryValidationError('Coffee', -1.0, 2.0),
        );
    }

    /**
     * Rejects a negative retail price.
     */
    public function testNegativeUnitPriceIsRejected(): void
    {
        $this->assertSame(
            lang('Items.unit_price_non_negative'),
            Items::getItemEntryValidationError('Coffee', 1.0, -1.0),
        );
    }

    /**
     * Allows zero for both item prices.
     */
    public function testZeroPricesAreAllowed(): void
    {
        $this->assertNull(Items::getItemEntryValidationError('Coffee', 0.0, 0.0));
    }

    /**
     * Reports a required-field error for an empty wholesale price.
     */
    public function testEmptyCostPriceIsRejectedAsRequired(): void
    {
        $this->assertSame(
            lang('Items.cost_price_required'),
            Items::getItemEntryValidationError('Coffee', '', 2.0),
        );
    }

    /**
     * Reports a required-field error for an empty retail price.
     */
    public function testEmptyUnitPriceIsRejectedAsRequired(): void
    {
        $this->assertSame(
            lang('Items.unit_price_required'),
            Items::getItemEntryValidationError('Coffee', 1.0, ''),
        );
    }

    /**
     * Rejects unparseable wholesale and retail prices.
     */
    public function testUnparseablePricesAreRejectedAsNumbers(): void
    {
        $this->assertSame(
            lang('Items.cost_price_number'),
            Items::getItemEntryValidationError('Coffee', false, 2.0),
        );
        $this->assertSame(
            lang('Items.cost_price_number'),
            Items::getItemEntryValidationError('Coffee', 'abc', 2.0),
        );
        $this->assertSame(
            lang('Items.unit_price_number'),
            Items::getItemEntryValidationError('Coffee', 1.0, false),
        );
    }

    /**
     * Allows an Arabic item name that is exactly 255 characters long.
     */
    public function testTwoHundredFiftyFiveCharacterArabicNameIsAllowed(): void
    {
        $name = str_repeat('أ', 255);

        $this->assertNull(Items::getItemEntryValidationError($name, 1.0, 2.0));
    }

    /**
     * Rejects an item name that is 256 characters long.
     */
    public function testTwoHundredFiftySixCharacterNameIsRejected(): void
    {
        $name = str_repeat('أ', 256);

        $this->assertSame(
            lang('Items.name_max_length'),
            Items::getItemEntryValidationError($name, 1.0, 2.0),
        );
    }

    /**
     * Rejects blank and whitespace-only item names.
     */
    public function testBlankItemNamesAreRejected(): void
    {
        foreach (['', '   ', "\t\n"] as $name) {
            $this->assertSame(lang('Items.name_required'), Items::getItemNameValidationError($name));
            $this->assertSame(lang('Items.name_required'), Items::getItemEntryValidationError($name, 1.0, 2.0));
        }
    }

    /**
     * Rejects a sanitized register name when its stored form exceeds the limit.
     */
    public function testSanitizedRegisterNameLengthIsChecked(): void
    {
        $name = filter_var(str_repeat('<', 64), FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $this->assertGreaterThan(255, mb_strlen($name, 'UTF-8'));
        $this->assertSame(lang('Items.name_max_length'), Items::getItemNameValidationError($name));
    }

    /**
     * Allows a CSV update row with a blank retail price, which keeps the item's current price.
     */
    public function testCsvUpdateRowAllowsBlankUnitPrice(): void
    {
        $row = ['name' => 'Coffee', 'cost_price' => '', 'unit_price' => ''];

        $this->assertNull(Items::getCsvRowValidationError($row, true));
    }

    /**
     * Requires a retail price on a CSV row that creates a new item.
     */
    public function testCsvNewRowRequiresUnitPrice(): void
    {
        $row = ['name' => 'Coffee', 'cost_price' => '1.00', 'unit_price' => ''];

        $this->assertSame(lang('Items.unit_price_required'), Items::getCsvRowValidationError($row, false));
    }

    /**
     * Rejects a negative price on a CSV update row.
     */
    public function testCsvUpdateRowRejectsNegativeUnitPrice(): void
    {
        $row = ['name' => 'Coffee', 'cost_price' => '', 'unit_price' => '-1'];

        $this->assertSame(lang('Items.unit_price_non_negative'), Items::getCsvRowValidationError($row, true));
    }

    /**
     * Accepts the supported stock type values after trimming spaces and ignoring letter case.
     */
    public function testCsvStockTypeValuesAreTrimmedAndCaseInsensitive(): void
    {
        $this->assertSame(
            ['stock_type' => HAS_STOCK],
            Items::getCsvStockAndTaxData(['Stock Type' => ' sToCk '], false),
        );
        $this->assertSame(
            ['stock_type' => HAS_NO_STOCK],
            Items::getCsvStockAndTaxData(['Stock Type' => ' nOn-StOcK '], false),
        );
    }

    /**
     * Accepts each supported tax mode after trimming spaces and ignoring letter case.
     */
    public function testCsvTaxModesAreTrimmedAndCaseInsensitive(): void
    {
        $this->assertSame(
            ['taxable' => 1, 'taxes' => []],
            Items::getCsvStockAndTaxData(['Tax Mode' => ' dEfAuLt '], false),
        );
        $this->assertSame(
            ['taxable' => 1, 'taxes' => [['name' => 'VAT', 'percent' => '5.5']]],
            Items::getCsvStockAndTaxData([
                'Tax Mode'      => ' oWn ',
                'Tax 1 Name'    => ' VAT ',
                'Tax 1 Percent' => ' 5.5 ',
                'Tax 2 Name'    => '',
                'Tax 2 Percent' => '',
            ], false),
        );
        $this->assertSame(
            ['taxable' => 0, 'tax_exemption_reason' => 'zero-rated', 'taxes' => []],
            Items::getCsvStockAndTaxData([
                'Tax Mode'             => ' nO tVa ',
                'Tax Exemption Reason' => ' ZeRo-RaTeD ',
            ], false),
        );
    }

    /**
     * Leaves all new fields out when the optional columns are absent or empty.
     */
    public function testEmptyOrMissingCsvStockAndTaxColumnsReturnNoFields(): void
    {
        $this->assertSame([], Items::getCsvStockAndTaxData([], false));
        $this->assertSame(
            [],
            Items::getCsvStockAndTaxData([
                'Stock Type'           => ' ',
                'Tax Mode'             => '',
                'Tax Exemption Reason' => '',
            ], false),
        );
        $this->assertSame([], Items::getCsvStockAndTaxData([], true));
    }

    /**
     * Reports invalid stock type and tax mode values.
     */
    public function testInvalidCsvStockTypeAndTaxModeAreRejected(): void
    {
        $this->assertSame(
            lang('Items.csv_import_stock_type_invalid'),
            Items::getCsvStockAndTaxData(['Stock Type' => 'Bulk'], false)['error'],
        );
        $this->assertSame(
            lang('Items.csv_import_tax_mode_invalid'),
            Items::getCsvStockAndTaxData(['Tax Mode' => 'Something'], false)['error'],
        );
    }

    /**
     * Provides the new CSV validation messages in English and both Arabic operator locales.
     */
    public function testCsvValidationMessagesExistForSupportedOperatorLocales(): void
    {
        $message_keys = [
            'csv_import_stock_type_invalid',
            'csv_import_tax_mode_invalid',
            'csv_import_own_tax_required',
            'csv_import_tax_columns_must_be_empty',
            'csv_import_tax_exemption_reason_invalid',
            'csv_import_no_tva_destination_based_tax',
        ];

        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            foreach ($message_keys as $message_key) {
                $this->assertNotSame('', lang('Items.' . $message_key, [], $locale), $locale . ': ' . $message_key);
            }
        }
    }

    /**
     * Requires at least one complete named tax rate when Tax Mode is Own.
     */
    public function testOwnCsvTaxModeRequiresAtLeastOneNamedNumericRate(): void
    {
        $message = lang('Items.csv_import_own_tax_required');

        $this->assertSame($message, Items::getCsvStockAndTaxData(['Tax Mode' => 'Own'], false)['error']);
        $this->assertSame(
            $message,
            Items::getCsvStockAndTaxData([
                'Tax Mode'      => 'Own',
                'Tax 1 Name'    => 'VAT',
                'Tax 1 Percent' => '',
            ], false)['error'],
        );
        $this->assertSame(
            $message,
            Items::getCsvStockAndTaxData([
                'Tax Mode'      => 'Own',
                'Tax 1 Name'    => '',
                'Tax 1 Percent' => '5',
            ], false)['error'],
        );
    }

    /**
     * Requires empty tax columns for Default and No TVA and reports incomplete Own rows.
     */
    public function testCsvTaxModesRejectConflictingOrIncompleteTaxColumns(): void
    {
        foreach (['Default', 'No TVA'] as $tax_mode) {
            $this->assertSame(
                lang('Items.csv_import_tax_columns_must_be_empty'),
                Items::getCsvStockAndTaxData([
                    'Tax Mode'      => $tax_mode,
                    'Tax 1 Name'    => 'VAT',
                    'Tax 1 Percent' => '5',
                ], false)['error'],
            );
        }

        $this->assertSame(
            lang('Items.csv_import_own_tax_required'),
            Items::getCsvStockAndTaxData([
                'Tax Mode'      => 'Own',
                'Tax 1 Name'    => 'VAT',
                'Tax 1 Percent' => '5',
                'Tax 2 Name'    => 'GST',
                'Tax 2 Percent' => 'not numeric',
            ], false)['error'],
        );
    }

    /**
     * Uses exempt by default and limits a filled exemption reason to valid No TVA rows.
     */
    public function testCsvTaxExemptionReasonRules(): void
    {
        $this->assertSame(
            ['taxable' => 0, 'tax_exemption_reason' => 'exempt', 'taxes' => []],
            Items::getCsvStockAndTaxData(['Tax Mode' => 'No TVA'], false),
        );
        $this->assertSame(
            lang('Items.csv_import_tax_exemption_reason_invalid'),
            Items::getCsvStockAndTaxData([
                'Tax Mode'             => 'Default',
                'Tax Exemption Reason' => 'exempt',
            ], false)['error'],
        );
        $this->assertSame(
            lang('Items.csv_import_tax_exemption_reason_invalid'),
            Items::getCsvStockAndTaxData([
                'Tax Mode'             => 'No TVA',
                'Tax Exemption Reason' => 'not-a-reason',
            ], false)['error'],
        );
        $this->assertSame(
            lang('Items.csv_import_tax_exemption_reason_invalid'),
            Items::getCsvStockAndTaxData(['Tax Exemption Reason' => 'zero-rated'], false)['error'],
        );
    }

    /**
     * Imports "No VAT", the name the app shows, the same as the older "No TVA" (#373).
     */
    public function testCsvAcceptsNoVatAndTheOlderNoTva(): void
    {
        foreach (['No VAT', 'no vat', 'No TVA'] as $tax_mode) {
            $this->assertSame(
                ['taxable' => 0, 'tax_exemption_reason' => 'zero-rated', 'taxes' => []],
                Items::getCsvStockAndTaxData(['Tax Mode' => $tax_mode, 'Tax Exemption Reason' => 'zero-rated'], false),
            );
        }

        $this->assertSame(
            lang('Items.csv_import_no_tva_destination_based_tax'),
            Items::getCsvStockAndTaxData(['Tax Mode' => 'No VAT'], true)['error'],
        );
    }

    /**
     * Blocks No TVA with destination-based tax and keeps other explicit tax modes taxable.
     */
    public function testDestinationBasedTaxRejectsNoTvaAndAllowsOtherModes(): void
    {
        $this->assertSame(
            lang('Items.csv_import_no_tva_destination_based_tax'),
            Items::getCsvStockAndTaxData(['Tax Mode' => 'No TVA'], true)['error'],
        );
        $this->assertSame(
            ['taxable' => 1, 'taxes' => []],
            Items::getCsvStockAndTaxData(['Tax Mode' => 'Default'], true),
        );
        $this->assertSame(
            ['taxable' => 1, 'taxes' => [['name' => 'VAT', 'percent' => '5']]],
            Items::getCsvStockAndTaxData([
                'Tax Mode'      => 'Own',
                'Tax 1 Name'    => 'VAT',
                'Tax 1 Percent' => '5',
            ], true),
        );
    }

    /**
     * Places the new stock and tax headers after HSN and before location columns in the template.
     */
    public function testCsvTemplateIncludesOptionalStockAndTaxHeaders(): void
    {
        $csv     = generate_import_items_csv(['Front'], ['Color']);
        $headers = str_getcsv(substr($csv, 3));

        $this->assertSame(
            ['HSN', 'Stock Type', 'Tax Mode', 'Tax Exemption Reason', 'location_Front', 'attribute_Color'],
            array_slice($headers, 16),
        );
    }

    /**
     * Keeps an empty CSV cost at zero before shared validation, as the importer did before.
     */
    public function testEmptyCsvCostRemainsZeroForValidation(): void
    {
        $this->assertNull(Items::getItemEntryValidationError('Coffee', (float) '', 2.0));
    }

    /**
     * Allows a valid CSV row with numeric price strings through shared validation.
     */
    public function testValidCsvPricesPassSharedValidation(): void
    {
        $this->assertNull(Items::getItemEntryValidationError('Coffee', '1.25', '2.50'));
    }

    /**
     * Allows a normal item name and positive prices.
     */
    public function testNormalItemValuesAreAllowed(): void
    {
        $this->assertNull(Items::getItemEntryValidationError('Coffee', 1.25, 2.50));
    }

    /**
     * Refuses an item save when its exchange rate is missing, invalid, or not positive.
     */
    #[DataProvider('invalidExchangeRateProvider')]
    public function testItemSaveRefusesAnInvalidExchangeRate(?string $rate): void
    {
        $controller = (new ReflectionClass(Items::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/items/save'), null, new UserAgent());
        $post       = [
            'name'               => 'Coffee',
            'cost_price'         => '100000',
            'unit_price'         => '110000',
            'receiving_quantity' => '1',
        ];
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        $this->setControllerProperty($controller, 'request', $request);
        $this->setControllerProperty($controller, 'config', $rate === null ? [] : ['lbp_exchange_rate' => $rate]);

        ob_start();

        try {
            $controller->postSave(NEW_ENTRY);
            $response = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
        }

        $this->assertFalse($response['success']);
        $this->assertSame(lang('Common.lbp_rate_missing'), $response['message']);
    }

    /**
     * Refuses a negative default pack size before any item data is saved.
     */
    public function testItemSaveRefusesNegativeReceivingPackSize(): void
    {
        $controller = (new ReflectionClass(Items::class))->newInstanceWithoutConstructor();
        $request    = new IncomingRequest(new App(), new URI('/items/save'), null, new UserAgent());
        $post       = [
            'name'               => 'Coffee',
            'cost_price'         => '100000',
            'unit_price'         => '110000',
            'receiving_quantity' => '-12',
        ];
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $this->setControllerProperty($controller, 'request', $request);

        ob_start();

        try {
            $controller->postSave(NEW_ENTRY);
            $response = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
        }

        $this->assertFalse($response['success']);
        $this->assertSame(lang('Items.pack_size_non_negative'), $response['message']);
    }

    /**
     * A refusal shows its message over the open form and allows another try there.
     */
    public function testRefusedSaveKeepsTheItemFormOpen(): void
    {
        $view = (string) file_get_contents(APPPATH . 'Views/items/form.php');
        $this->assertSame(1, preg_match('/if \(! response\.success\) \{(.*?return;)\s+\}/s', $view, $refused, PREG_OFFSET_CAPTURE));
        $this->assertSame(1, preg_match('/error: function\(xhr\) \{(.*?)\n\s+\},/s', $view, $lost));
        $this->assertSame(1, preg_match('/success: function\(response\) \{(.*?)\n\s+\},\n\s+error:/s', $view, $success));
        $this->assertLessThan(strpos($success[1], "handle_submit('items', response);"), strpos($success[1], 'if (! response.success) {'));

        foreach ([$refused[1][0], $lost[1]] as $handler) {
            $this->assertStringContainsString('z_index: 2000', $handler);
            $this->assertStringContainsString("\$form.removeData('saving')", $handler);
            $this->assertStringContainsString("\$form_dialog.find('#submit').prop('disabled', false)", $handler);
            $this->assertStringContainsString('if (document.contains(form))', $handler);
            $this->assertStringNotContainsString('hide()', $handler);
            $this->assertStringNotContainsString('load(', $handler);
        }
        $this->assertSame(2, substr_count($view, "removeData('saving')"), 'Only an app refusal or HTTP 4xx may allow another save.');
    }

    /**
     * A missing, invalid, or server-error answer keeps Save blocked and tells the user what to do.
     */
    public function testNoAnswerSaysWhatToDoAndKeepsSaveBlocked(): void
    {
        $view       = (string) file_get_contents(APPPATH . 'Views/items/form.php');
        $receivings = (string) file_get_contents(ROOTPATH . 'public/js/receivings.js');
        $this->assertSame(1, preg_match('/var show_no_answer_notice = function\(\) \{(.*?)\n\s+\};/s', $view, $noAnswer));
        $this->assertMatchesRegularExpression('/scan_again \? .*Items\.no_answer_scan_again.* : .*Items\.no_answer_check_item/', $noAnswer[1]);
        $this->assertStringNotContainsString("removeData('saving')", $noAnswer[1]);
        $this->assertStringNotContainsString("prop('disabled', false)", $noAnswer[1]);
        $this->assertStringContainsString('timeout: 30000,', $view);
        // A closed window shows nothing, unless the lost answer stopped a waiting Finish.
        $this->assertMatchesRegularExpression('/if \(! document\.contains\(form\)\) \{\s+if \(wait_stopped\) \{\s+\$\.notify\(message, .+?\}\);\s+\}\s+return;/', $noAnswer[1]);
        $this->assertStringContainsString("\$form_dialog.find('#submit').prop('disabled', true).css('opacity', 0.5);", $noAnswer[1]);
        $this->assertMatchesRegularExpression("/one\\('hidden\\.bs\\.modal', function\\(\\) \\{\\s+notice\\.close\\(\\);/", $noAnswer[1]);
        $this->assertStringContainsString('xhr.status < 400 || xhr.status >= 500', $view);
        $this->assertSame(1, preg_match('/success: function\(response\) \{(.*?)\n\s+\},\n\s+error:/s', $view, $successHandler));
        // An answer without a clear yes or no is no refusal. Both checks end before the form is freed.
        $this->assertMatchesRegularExpression('/^\s+if \(! response \|\| typeof response\.success !== \'boolean\'\) \{\s+show_no_answer_notice\(\);\s+return;\s+\}/', $successHandler[1]);
        $this->assertSame(1, preg_match('/error: function\(xhr\) \{(.*?)\n\s+\},/s', $view, $errorHandler));
        $this->assertMatchesRegularExpression('/^\s+\/\/[^\n]+\s+if \(xhr\.status < 400 \|\| xhr\.status >= 500\) \{\s+show_no_answer_notice\(\);\s+return;\s+\}/', $errorHandler[1]);
        $this->assertStringContainsString("return itemFormAction(itemId).type !== 'refresh';", $receivings);
        $this->assertSame('Server error. The item may already be saved. Close this window and scan the item again.', lang('Items.no_answer_scan_again', [], 'en'));
        $this->assertSame('خطأ من الخادم. ربما حُفظ الصنف بالفعل. أغلق هذه النافذة وامسح الصنف مرة أخرى.', lang('Items.no_answer_scan_again', [], 'ar-LB'));
        $this->assertSame('Server error. The change may already be saved. Close this window and check the item before you save it again.', lang('Items.no_answer_check_item', [], 'en'));
        $this->assertSame('خطأ من الخادم. ربما حُفظ التغيير بالفعل. أغلق هذه النافذة وتحقق من الصنف قبل حفظه مرة أخرى.', lang('Items.no_answer_check_item', [], 'ar-LB'));
    }

    /**
     * Finish in Receivings waits for an item save on its way, and every kind of answer ends that wait.
     */
    public function testFinishWaitsForAnItemSaveUntilItHasAnAnswer(): void
    {
        $view       = (string) file_get_contents(APPPATH . 'Views/items/form.php');
        $receivings = (string) file_get_contents(ROOTPATH . 'public/js/receivings.js');
        $this->assertMatchesRegularExpression('/var maybeFinish = function\(\) \{\s+if \([^{]*itemSavesWaiting > 0[^{]*\{\s+return;/', $receivings);
        $this->assertSame(1, preg_match('/table_support\.item_save_waiting = function\(barcode\) \{(.*?)\n        \};/s', $receivings, $waiting));
        $this->assertMatchesRegularExpression('/if \(!saved && \(finishRequested \|\| finishWasDropped\)\) \{\s+finishRequested = false;/', $waiting[1]);
        $this->assertStringContainsString('maybeFinish();', $waiting[1]);

        $this->assertLessThan(strpos($view, '$(form).ajaxSubmit({'), strpos($view, 'table_support.item_save_waiting(handle_submit.barcode)'));
        // The item is queued before the wait ends, so Finish also waits for its line.
        $this->assertMatchesRegularExpression("/handle_submit\\('items', response\\);\\s+end_wait\\(true\\);/", $view);
        // A lost answer, a refusal by the shop and a refused request.
        $this->assertMatchesRegularExpression('/show_no_answer_notice = function\(\) \{\s+const wait_stopped = end_wait\(false\);/', $view);
        $this->assertMatchesRegularExpression('/if \(! response\.success\) \{\s+end_wait\(false\);/', $view);
        $this->assertSame(3, substr_count($view, 'end_wait(false);'));
    }

    /**
     * Checks how item saves hold mode changes and scan retries.
     */
    public function testModeChangesAndScanRetriesWaitForItemSaves(): void
    {
        $view       = (string) file_get_contents(APPPATH . 'Views/items/form.php');
        $receivings = (string) file_get_contents(ROOTPATH . 'public/js/receivings.js');
        $this->assertMatchesRegularExpression('/if \(!form \|\| hasFailures\(\) \|\| queue\.length \|\| inFlight \|\| itemSavesWaiting > 0\)/', $receivings);
        $this->assertStringContainsString('if (!inFlight && queue.length === 0 && itemSavesWaiting === 0)', $receivings);
        $this->assertMatchesRegularExpression('/if \(modeSubmitRequested && queue\.length === 0\) \{\s+if \(itemSavesWaiting === 0\)/', $receivings);
        $this->assertStringContainsString('item_save_waiting(handle_submit.barcode)', $view);
        $this->assertStringContainsString('table_support.item_save_waiting = function(barcode)', $receivings);
        $this->assertStringContainsString('itemSaveBarcodes.push(barcode);', $receivings);
        $this->assertStringContainsString('itemSaveBarcodes.splice(itemSaveBarcodes.indexOf(barcode), 1);', $receivings);
        $this->assertStringContainsString('var modeChangeStopped = !saved && modeSubmitRequested;', $receivings);
        $this->assertMatchesRegularExpression('/if \(modeChangeStopped\) \{\s+modeSubmitRequested = false;\s+setModeValues\(lastModeValues\);/', $receivings);
        $this->assertMatchesRegularExpression('/if \(modeChangeStopped\) \{\s+return true;\s+\}/', $receivings);
        $this->assertStringContainsString('handler.barcode = action.barcode;', $receivings);
        $this->assertStringContainsString('if (saved && modeSubmitRequested && queue.length === 0 && !inFlight)', $receivings);

        $retryStart = strpos($receivings, "$(document).off('click.receivingretry')");
        $this->assertNotFalse($retryStart);
        $retryClick = substr($receivings, $retryStart);
        $this->assertStringContainsString("var itemSaving = kind === 'scan' && itemSaveBarcodes.indexOf(key) !== -1;", $retryClick);
        $this->assertMatchesRegularExpression('/if \(kind !== \'scan\' \|\| !failedScans\[key\] \|\| itemSaving\) \{\s+renderLineFailures\(\);\s+runQueue\(\);\s+return;\s+\}\s+\}\s+if \(itemSaving\) \{\s+return;/', $retryClick);
        $this->assertSame(1, preg_match('/else if \(kind === \'scan\' && failedScans\[key\]\) \{(.*?)\n\s+\} else if/s', $retryClick, $retryScan));
        $this->assertStringNotContainsString('noAnswer', $retryScan[1]);
    }

    /**
     * A late item answer uses its captured receiving action and does not operate on a newer dialog.
     */
    public function testLateItemSaveUsesItsHandlerAndLeavesOtherWindowsAlone(): void
    {
        $view       = (string) file_get_contents(APPPATH . 'Views/items/form.php');
        $receivings = (string) file_get_contents(ROOTPATH . 'public/js/receivings.js');
        $this->assertSame(1, preg_match('/submitHandler: function\(form, event\) \{(.*?)\n\s+\},\n\n\s+errorLabelContainer/s', $view, $submitHandler));
        // The window takes its handler while it opens, before the form can be saved.
        $this->assertLessThan(strpos($view, 'var init_validation = function()'), strpos($view, 'table_support.item_save_handler(<?= (int) $item_info->item_id ?>)'));
        $this->assertSame(1, substr_count($view, 'table_support.item_save_handler(<?= (int) $item_info->item_id ?>)'));
        $this->assertStringContainsString("table_support.handle_submit('items', response);", $view);
        $this->assertStringNotContainsString('dialog_support.hide()', $view);
        $this->assertSame(1, preg_match('/success: function\(response\) \{(.*?)\n\s+\},\n\s+error:/s', $submitHandler[1], $successCallback));
        $this->assertLessThan(strpos($successCallback[1], 'if (! document.contains(form))'), strpos($successCallback[1], "handle_submit('items', response);"));
        $this->assertLessThan(strpos($successCallback[1], 'if (stay_open)'), strpos($successCallback[1], 'if (! document.contains(form))'));
        $detachedGuardPosition = strpos($successCallback[1], 'if (! document.contains(form))');
        $this->assertLessThan($detachedGuardPosition, strpos($successCallback[1], 'response.barcode_notice'));

        foreach (["\$form_dialog.modal('hide')", '$form_container.load(', "prop('disabled', false)"] as $windowAction) {
            $this->assertGreaterThan($detachedGuardPosition, strrpos($successCallback[1], $windowAction));
        }
        $this->assertStringContainsString("\$form.closest('.bootstrap-dialog-message')", $submitHandler[1]);
        $this->assertStringNotContainsString("$('#item_form').closest('.bootstrap-dialog-message')", $submitHandler[1]);

        $this->assertSame(1, preg_match('/table_support\.item_save_handler = function\(itemId\) \{(.*?)\n\s+\};\s+\/\*\* Adds or refreshes/s', $receivings, $itemSaveHandler));
        $this->assertStringContainsString('var action = itemFormAction(itemId);', $itemSaveHandler[1]);
        $this->assertStringContainsString('var handler = function(resource, response)', $itemSaveHandler[1]);
        $this->assertStringContainsString('handler.barcode = action.barcode;', $itemSaveHandler[1]);
        $this->assertStringContainsString('return handler;', $itemSaveHandler[1]);
        $this->assertStringContainsString('if (pendingDialogAction === action)', $itemSaveHandler[1]);
        $this->assertSame(1, substr_count($itemSaveHandler[1], "pendingDialogAction = { type: 'add' };"));
        $this->assertStringContainsString("if (action.type === 'refresh')", $itemSaveHandler[1]);
        $this->assertStringContainsString("} else if (action.type === 'missingAdd')", $itemSaveHandler[1]);
        // A window uses the pending action only when it belongs to its own item.
        $this->assertSame(1, preg_match('/var itemFormAction = function\(itemId\) \{(.*?)\n        \};/s', $receivings, $formAction));
        $this->assertStringContainsString("if (String(pendingDialogAction.itemId || '') === formItem) {", $formAction[1]);
        $this->assertStringContainsString("return formItem ? { type: 'refresh', itemId: formItem } : { type: 'add' };", $formAction[1]);
        $this->assertSame(1, preg_match('/table_support\.handle_submit = function\(resource, response\) \{(.*?)\n\s+\};/s', $receivings, $handleSubmit));
        $this->assertStringContainsString('table_support.item_save_handler(pendingDialogAction.itemId)(resource, response);', $handleSubmit[1]);
    }

    /**
     * Supplies rate values that must stop item saves before any item data is written.
     */
    public static function invalidExchangeRateProvider(): array
    {
        return [
            'missing'      => [null],
            'not a number' => ['bad-rate'],
            'zero'         => ['0'],
            'negative'     => ['-1'],
        ];
    }

    /**
     * Sets a private or inherited controller property for a focused request test.
     */
    private function setControllerProperty(object $controller, string $name, mixed $value): void
    {
        $property = (new ReflectionClass($controller))->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
}
