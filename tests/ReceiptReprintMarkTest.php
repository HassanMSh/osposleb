<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the "COPY / نسخة" mark on receipts, invoices and kitchen tickets printed again from a saved sale (#390).
 *
 * @internal
 */
final class ReceiptReprintMarkTest extends CIUnitTestCase
{
    /**
     * A reprint shows the copy mark in English and Arabic, with the time it was printed again.
     */
    public function testReprintShowsCopyInBothLanguages(): void
    {
        $html = view('sales/receipt_reprint_mark', ['reprint_time' => '16/12/2026 18:05']);

        $this->assertStringContainsString('COPY', $html);
        $this->assertStringContainsString('نسخة', $html);
        $this->assertStringContainsString('16/12/2026 18:05', $html);
        $this->assertStringContainsString(lang('Sales.reprinted_at'), $html);
    }

    /**
     * The first print, right after the sale, has no reprint time and shows no mark.
     */
    public function testFirstPrintShowsNoMark(): void
    {
        $html = view('sales/receipt_reprint_mark', ['reprint_time' => null]);

        $this->assertSame('', trim((string) preg_replace('/<!-- DEBUG-VIEW [^>]*-->/', '', $html)));
    }

    /**
     * The mark takes the slip's own text colour and sets no colour or background, so it stays dark on white in every theme.
     */
    public function testMarkSetsNoColour(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Views/sales/receipt_reprint_mark.php');

        $this->assertStringContainsString('currentColor', $source);
        $this->assertDoesNotMatchRegularExpression('/(?<![-\w])(color|background(-color)?)\s*:/i', $source);
        $this->assertDoesNotMatchRegularExpression('/:\s*#[0-9a-f]{3,6}\b/i', $source);
    }

    /**
     * Every printed slip of a sale shows the mark: both receipt templates, both invoices and the kitchen ticket.
     */
    public function testEverySlipIncludesTheMark(): void
    {
        foreach (['receipt_default', 'receipt_short', 'invoice', 'tax_invoice', 'kitchen_ticket'] as $template) {
            $source = (string) file_get_contents(APPPATH . "Views/sales/{$template}.php");
            $this->assertStringContainsString("view('sales/receipt_reprint_mark', ['reprint_time' => \$reprint_time ?? null", $source, $template);
        }

        // A file name with "copy" in it is ignored by .gitignore, which once left this view out of the commit.
        $this->assertFileExists(APPPATH . 'Views/sales/receipt_reprint_mark.php');

        $receipt = (string) file_get_contents(APPPATH . 'Views/sales/receipt.php');
        $this->assertStringContainsString("'reprint_time'     => \$reprint_time ?? null", $receipt);
    }

    /**
     * Old receipts, Daily Sales batch prints and old invoices are logged and marked; the sale's own first print is not.
     */
    public function testOnlyTheReprintActionsSetTheReprintTime(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Controllers/Sales.php');

        foreach (['getReceipt', 'getInvoice', 'renderCustomerReceiptForPrint'] as $method) {
            $body = $this->methodBody($source, $method);
            $this->assertStringContainsString('recordReprint(', $body, $method);
            $this->assertStringContainsString("['reprint_time']", $body, $method);
            $this->assertLessThan(strpos($body, "['reprint_time']"), strpos($body, 'recordReprint('), $method);
        }

        $complete = $this->methodBody($source, 'postComplete');
        $this->assertStringNotContainsString('reprint_time', $complete);
        $this->assertStringNotContainsString('recordReprint(', $complete);
    }

    /**
     * Returns the source of one method of the Sales controller.
     */
    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "function {$method}(");
        $this->assertNotFalse($start, $method);
        $next = strpos($source, "\n    /**", $start);

        return substr($source, $start, $next === false ? null : $next - $start);
    }
}
