<?php

namespace Tests;

use App\Controllers\Reports as ReportsController;
use App\Libraries\Audit_log_format;
use App\Models\Expense;
use App\Models\Receiving;
use App\Models\Reports\Summary_payments;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionClass;

/**
 * Covers fixed payment storage and legacy labels counting as one payment type (#371, #425).
 *
 * Historical rows keep the cashier's old language label; new sales use the fixed English value.
 *
 * @internal
 */
final class PaymentTypeLanguageTest extends CIUnitTestCase
{
    private string $savedLocale;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $this->savedLocale = service('language')->getLocale();
    }

    protected function tearDown(): void
    {
        $this->useLocale($this->savedLocale);
        parent::tearDown();
    }

    /**
     * Shows cash and the cash adjustment in the viewer's language whatever language saved them.
     */
    public function testSavedCashWordsBecomeTheViewersWord(): void
    {
        $this->useLocale('en');
        $this->assertSame('Cash', localize_payment_type('نقدي'));
        $this->assertSame('Cash', localize_payment_type('Cash'));
        $this->assertSame('Cash', localize_payment_type(' نقدي '));
        $this->assertSame('Cash Adjustment', localize_payment_type('تعديل الصندوق'));

        $this->useLocale('ar-LB');
        $this->assertSame('نقدي', localize_payment_type('Cash'));
        $this->assertSame('نقدي', localize_payment_type('نقدي'));
        $this->assertSame('تعديل الصندوق', localize_payment_type('Cash Adjustment'));
        $this->assertSame('مستحق', localize_payment_type('Due'));
    }

    /**
     * Leaves values that are not a fixed payment type as they were saved.
     */
    public function testOtherValuesStayAsSaved(): void
    {
        $this->useLocale('en');
        $this->assertSame('Gift Card:12', localize_payment_type('Gift Card:12'));
        $this->assertSame('', localize_payment_type(''));
        $this->assertSame('Something else', localize_payment_type('Something else'));
    }

    /**
     * Maps each English and Arabic label back to its own payment type, so no two types are merged by mistake.
     *
     * Some unused languages reuse a word (nl-BE calls a cash deposit "Cash"); the first type in the list wins.
     */
    public function testEnglishAndArabicLabelsMapToTheirOwnType(): void
    {
        foreach (['en', 'ar-LB', 'ar-EG'] as $savedIn) {
            foreach (get_payment_type_lines() as $line) {
                $saved = lang($line, [], $savedIn);

                foreach (['en', 'ar-LB', 'ar-EG'] as $viewer) {
                    $this->useLocale($viewer);
                    $this->assertSame(lang($line), localize_payment_type($saved), "{$line} saved in {$savedIn}, viewed in {$viewer}");
                }
            }
        }
    }

    /**
     * Stores every standard payment in its fixed English value, regardless of the cashier's language.
     */
    public function testStoredPaymentTypesUseFixedEnglishValues(): void
    {
        $fixed_values = [
            'Sales.cash'            => 'Cash',
            'Sales.cash_adjustment' => 'Cash Adjustment',
            'Sales.cash_deposit'    => 'Cash Deposit',
            'Sales.credit_deposit'  => 'Credit Deposit',
            'Sales.due'             => 'Due',
            'Sales.debit'           => 'Debit Card',
            'Sales.credit'          => 'Credit Card',
            'Sales.check'           => 'Check',
            'Sales.rewards'         => 'Reward Points',
            'Sales.external'        => 'External',
        ];

        foreach ($fixed_values as $line => $fixed_value) {
            $this->assertSame($fixed_value, lang($line, [], 'en'), "English label for {$line}");

            foreach (['en', 'ar-LB', 'ar-EG'] as $savedIn) {
                $this->assertSame($fixed_value, stored_payment_type(lang($line, [], $savedIn)), "{$line} saved in {$savedIn}");
            }
        }

        $this->assertSame(' Gift Card:12 ', stored_payment_type(' Gift Card:12 '));
        $this->assertSame('Something else', stored_payment_type('Something else'));
    }

    /**
     * Offers Cash first and External second for expenses, with fixed English submitted values.
     */
    public function testExpensePaymentOptionsIncludeExternalAfterCash(): void
    {
        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            $this->useLocale($locale);
            $options = (new Expense())->get_payment_options();

            $this->assertSame([
                'Cash'     => lang('Sales.cash'),
                'External' => lang('Expenses.external'),
            ], $options);
            $this->assertSame('Cash', stored_payment_type(lang('Sales.cash'), FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame('Cash', stored_payment_type(lang('Expenses.cash'), FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame('External', stored_payment_type(lang('Sales.external'), FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame('External', stored_payment_type(lang('Expenses.external'), FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame(lang('Sales.cash'), localize_payment_type('Cash', FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame(lang('Expenses.external'), localize_payment_type('External', FIXED_EXPENSE_PAYMENT_TYPES));
            $this->assertSame(lang('Sales.due'), localize_payment_type('Due', FIXED_EXPENSE_PAYMENT_TYPES));
        }

        $this->useLocale('en');
        $this->assertSame('Cash', localize_payment_type('نقدي', FIXED_EXPENSE_PAYMENT_TYPES));
        $this->assertSame('Cash', localize_payment_type('نقدا', FIXED_EXPENSE_PAYMENT_TYPES));

        $this->useLocale('ar-LB');
        $this->assertSame('نقدي', localize_payment_type('نقدا', FIXED_EXPENSE_PAYMENT_TYPES));
        $this->assertSame('نقدي', localize_payment_type('نقدي', FIXED_EXPENSE_PAYMENT_TYPES));
    }

    /**
     * Preselects cash for every legacy/current row value in the expense edit dropdown, including NULL.
     */
    public function testExpenseEditDropdownPreselectsCashAndExternalForEachLanguage(): void
    {
        helper('form');

        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            $this->useLocale($locale);
            $options = (new Expense())->get_payment_options();

            foreach (['نقدي', 'نقدا', 'Cash', null] as $storedType) {
                $selected = stored_payment_type((string) ($storedType ?: 'Cash'), FIXED_EXPENSE_PAYMENT_TYPES);
                $html     = form_dropdown('payment_type', $options, $selected);

                $this->assertArrayHasKey($selected, $options, 'Expense edit selection for ' . var_export($storedType, true) . " in {$locale}");
                $this->assertStringContainsString('<option value="Cash" selected="selected">', $html, 'Expense dropdown for ' . var_export($storedType, true) . " in {$locale}");
            }

            $externalHtml = form_dropdown('payment_type', $options, 'External');
            $this->assertStringContainsString('<option value="External" selected="selected">' . lang('Expenses.external') . '</option>', $externalHtml, "External expense option in {$locale}");
        }
    }

    /**
     * Receiving options submit fixed English values, and their audit display follows the viewer's language.
     */
    public function testReceivingOptionsAndAuditPaymentDisplayUseCurrentLanguage(): void
    {
        foreach (['en', 'ar-LB', 'ar-EG'] as $locale) {
            $this->useLocale($locale);
            $options = (new Receiving())->get_payment_options();

            $this->assertSame(['Cash', 'Check', 'Debit Card', 'Credit Card', 'Due', 'External'], array_keys($options));
            $this->assertSame(lang('Sales.cash'), $options['Cash']);
            $this->assertSame(lang('Sales.external'), $options['External']);
            $this->assertSame(
                ['payment_type: ' . lang('Sales.cash')],
                Audit_log_format::describe(null, ['payment_type' => 'Cash']),
            );
        }
    }

    /**
     * Localizes labels in report strings that include amounts.
     */
    public function testPaymentTypeSummariesShowTheCurrentLanguage(): void
    {
        $this->useLocale('ar-LB');
        $this->assertSame('نقدي 10.00, مستحق 2.00, Gift Card:12 1.00', localize_payment_type_summary('Cash 10.00, Due 2.00, Gift Card:12 1.00'));
        $this->assertSame('نقدي', localize_payment_type_summary('Cash'));
        $this->assertSame('نقدي, Gift Card:12', localize_payment_type_summary('نقدى, Gift Card:12'));
    }

    /**
     * Keeps External distinct from every other payment label in installed languages.
     */
    public function testExternalLabelsDoNotMatchOtherPaymentTypes(): void
    {
        $this->assertSame('External', lang('Sales.external', [], 'en'));
        $this->assertSame('خارجي', lang('Sales.external', [], 'ar-LB'));
        $this->assertSame('خارجي', lang('Sales.external', [], 'ar-EG'));

        foreach (glob(APPPATH . 'Language/*/Sales.php') ?: [] as $languagePath) {
            $locale = basename(dirname($languagePath));

            foreach (FIXED_SALE_PAYMENT_TYPES as $line => $fixedValue) {
                if ($fixedValue === 'External') {
                    continue;
                }

                $label = lang($line, [], $locale);
                $this->assertNotSame('External', $label, "{$line} has the External label in {$locale}");
                $this->assertNotSame('خارجي', $label, "{$line} has the خارجي label in {$locale}");
            }
        }

        foreach (glob(APPPATH . 'Language/*/Expenses.php') ?: [] as $languagePath) {
            $locale = basename(dirname($languagePath));

            foreach (FIXED_EXPENSE_PAYMENT_TYPES as $line => $fixedValue) {
                if ($fixedValue === 'External') {
                    continue;
                }

                $label = lang($line, [], $locale);
                $this->assertNotSame('External', $label, "{$line} has the External label in {$locale}");
                $this->assertNotSame('خارجي', $label, "{$line} has the خارجي label in {$locale}");
            }
        }
    }

    /**
     * Keeps External out of sale and customer-report payment choices.
     */
    public function testExternalIsNotACustomerReportPaymentOption(): void
    {
        $reports = (new ReflectionClass(ReportsController::class))->newInstanceWithoutConstructor();
        $options = $reports->get_payment_type();

        $this->assertArrayNotHasKey('external', $options);
        $this->assertNotContains('External', $options);
        $this->assertNotContains('خارجي', $options);
    }

    /**
     * Keeps the "contains" match of the payment filters, now in every language.
     */
    public function testContainsMatchesEveryLanguage(): void
    {
        $this->useLocale('en');
        $this->assertTrue(payment_type_contains('نقدي', 'Sales.cash'));
        $this->assertTrue(payment_type_contains('Cash', 'Sales.cash'));
        $this->assertFalse(payment_type_contains('Due', 'Sales.cash'));
        $this->assertTrue(payment_type_contains('مستحق', 'Sales.due'));
    }

    /**
     * Shows one cash row in the Payments report, holding both words' amounts, for each viewer language.
     */
    public function testPaymentsReportShowsOneCashRow(): void
    {
        $rows = [
            $this->reportRow('Cash', 3, 36.73, 40.00, 3.27),
            $this->reportRow('نقدي', 4, 31.90, 35.00, 3.10),
            $this->reportRow('تعديل الصندوق', 1, 0.05, 0.05, 0.00),
        ];
        $method = (new ReflectionClass(Summary_payments::class))->getMethod('mergePaymentTypeLanguages');
        $report = (new ReflectionClass(Summary_payments::class))->newInstanceWithoutConstructor();

        foreach (['en' => ['Cash', 'Cash Adjustment'], 'ar-LB' => ['نقدي', 'تعديل الصندوق']] as $locale => [$cash, $adjustment]) {
            $this->useLocale($locale);
            $merged = $method->invoke($report, $rows);

            $this->assertSame([$cash, $adjustment], array_column($merged, 'trans_type'));
            $this->assertSame(7, $merged[0]['trans_sales']);
            $this->assertEqualsWithDelta(68.63, $merged[0]['trans_amount'], 0.0001);
            $this->assertEqualsWithDelta(75.00, $merged[0]['trans_payments'], 0.0001);
            $this->assertEqualsWithDelta(6.37, $merged[0]['trans_refunded'], 0.0001);
            $this->assertSame(1, $merged[1]['trans_sales']);
        }
    }

    /**
     * Keeps a sale with no payment row as it was (the report joins payments with a left join).
     */
    public function testPaymentsReportKeepsARowWithoutType(): void
    {
        $this->useLocale('en');
        $method = (new ReflectionClass(Summary_payments::class))->getMethod('mergePaymentTypeLanguages');
        $report = (new ReflectionClass(Summary_payments::class))->newInstanceWithoutConstructor();
        $merged = $method->invoke($report, [$this->reportRow(null, 1, 0, 0, 0)]);

        $this->assertNull($merged[0]['trans_type']);
    }

    /**
     * Shows one cash line in the Daily Sales footer for each viewer language.
     */
    public function testDailySalesFooterShowsOneCashLine(): void
    {
        $rows = [
            ['payment_type' => 'Cash', 'count' => 3, 'payment_amount' => '36.73'],
            ['payment_type' => 'نقدي', 'count' => 4, 'payment_amount' => '31.90'],
        ];
        $method = (new ReflectionClass(Sale::class))->getMethod('mergePaymentTypeLanguages');
        $sale   = (new ReflectionClass(Sale::class))->newInstanceWithoutConstructor();

        foreach (['en' => 'Cash', 'ar-LB' => 'نقدي'] as $locale => $cash) {
            $this->useLocale($locale);
            $merged = $method->invoke($sale, $rows);

            $this->assertCount(1, $merged);
            $this->assertSame($cash, $merged[0]['payment_type']);
            $this->assertSame(7, $merged[0]['count']);
            $this->assertEqualsWithDelta(68.63, $merged[0]['payment_amount'], 0.0001);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function reportRow(?string $type, int $sales, float $amount, float $payments, float $refunded): array
    {
        return [
            'trans_group'    => lang('Reports.trans_payments'),
            'trans_type'     => $type,
            'trans_sales'    => $sales,
            'trans_amount'   => $amount,
            'trans_payments' => $payments,
            'trans_refunded' => $refunded,
            'trans_due'      => 0,
        ];
    }

    private function useLocale(string $locale): void
    {
        service('request')->setLocale($locale);
        service('language')->setLocale($locale);
    }
}
