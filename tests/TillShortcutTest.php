<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the register's F12 sale shortcut and its help entry.
 *
 * @internal
 */
final class TillShortcutTest extends CIUnitTestCase
{
    /**
     * Requires F12 to save a pending line first and keeps its shortcut help entry current.
     */
    public function testF12SavesPendingLinesBeforeCompletingSale(): void
    {
        $registerSource = file_get_contents(APPPATH . 'Views/sales/register.php');
        $saveScript     = file_get_contents(APPPATH . 'Views/sales/cart_line_save_script.php');
        $helpSource     = file_get_contents(APPPATH . 'Views/sales/help.php');

        $this->assertIsString($registerSource);
        $this->assertIsString($saveScript);
        $this->assertIsString($helpSource);

        $handlerStart = strpos($saveScript, 'const handleF12Shortcut = function(event)');
        $this->assertNotFalse($handlerStart);

        $handlerEnd = strpos($saveScript, "document.addEventListener('keydown'", $handlerStart);
        $this->assertNotFalse($handlerEnd);

        $handlerSource   = substr($saveScript, $handlerStart, $handlerEnd - $handlerStart);
        $keydownListener = "document.addEventListener('keydown', handleF12Shortcut);";

        $this->assertStringContainsString($keydownListener, $saveScript);
        $this->assertStringContainsString("view('sales/cart_line_save_script'", $registerSource);
        $this->assertStringContainsString("event.key !== 'F12'", $handlerSource);
        $this->assertStringContainsString('event.keyCode !== 123', $handlerSource);
        $this->assertStringContainsString('event.preventDefault();', $handlerSource);
        $this->assertStringContainsString('addItemInFlight', $handlerSource);
        $this->assertStringContainsString('pendingItemScans.length', $handlerSource);
        $this->assertStringContainsString('event.repeat', $handlerSource);
        $this->assertStringContainsString('requestPendingLineSave(dirtyForm)', $handlerSource);
        $this->assertStringContainsString('f12ShortcutEnabled', $handlerSource);
        $this->assertStringContainsString("$('.modal:visible').length", $handlerSource);
        $this->assertStringContainsString('wholeSaleDiscountIsPending()', $handlerSource);
        $this->assertStringContainsString("document.getElementById('suspend_sale_button')?.click()", $registerSource);
        $this->assertStringContainsString('const f12ShortcutEnabled = <?= $pos_mode ? \'true\' : \'false\' ?>;', $registerSource);
        $this->assertStringNotContainsString('f12ShortcutTriggered', $registerSource);
        $this->assertStringNotContainsString('case 55', $registerSource);
        $this->assertStringNotContainsString('Alt + 7', $registerSource);
        $this->assertStringContainsString("addEventListener('focusout'", $saveScript);
        $this->assertStringContainsString("document.addEventListener('click'", $saveScript);
        $this->assertStringContainsString('<code>F12</code>', $helpSource);
        $this->assertStringNotContainsString('ALT + 7', $helpSource);
    }
}
