<?php

namespace Tests;

use App\Controllers\Audit_logs;
use App\Libraries\Audit_log_format;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers how the Audit Log screen shows saved old and new values (#389, #391).
 *
 * @internal
 */
final class AuditLogFormatTest extends CIUnitTestCase
{
    /**
     * An edit lists only what changed, with employee names and payments in short form.
     */
    public function testEditShowsOnlyChanges(): void
    {
        $old = ['sale_time' => '2026-12-16 10:00:00', 'employee_id' => 5, 'comment' => '', 'payments' => [['payment_type' => 'Cash', 'payment_amount' => '5.5500', 'cash_refund' => '0.00']]];
        $new = ['sale_time' => '2026-12-15 10:00:00', 'employee_id' => 2, 'comment' => '', 'payments' => [['payment_type' => 'Cash', 'payment_amount' => '0.50', 'cash_refund' => '0.00']]];

        $this->assertSame([
            lang('Audit_logs.field_sale_time') . ': 2026-12-16 10:00:00 → 2026-12-15 10:00:00',
            lang('Audit_logs.field_employee_id') . ': Manager (5) → Cashier (2)',
            lang('Audit_logs.field_payments') . ': ' . lang('Sales.cash') . ' 5.55 → ' . lang('Sales.cash') . ' 0.50',
        ], Audit_log_format::describe($old, $new, [5 => 'Manager', 2 => 'Cashier']));

        // In Arabic the arrow points left, from the old value on the right to the new one.
        $this->assertSame(
            lang('Audit_logs.field_employee_id') . ": \u{2068}Manager (5)\u{2069} ← \u{2068}Cashier (2)\u{2069}",
            Audit_log_format::describe(['employee_id' => 5], ['employee_id' => 2], [5 => 'Manager', 2 => 'Cashier'], true)[0],
        );
    }

    /**
     * A delete or a held-sale cancel shows the status change and then the sale as it was, with each item.
     */
    public function testDeleteListsTheDeletedSale(): void
    {
        $old = [
            'sale_status' => COMPLETED,
            'items'       => [['item_id' => 1, 'name' => 'Whisky', 'quantity' => '2.00000000', 'price' => '50.00', 'discount' => '10.00', 'discount_type' => PERCENT]],
            'payments'    => [['payment_type' => 'Cash', 'payment_amount' => '99.90', 'cash_refund' => '0.00']],
        ];

        $this->assertSame([
            lang('Audit_logs.field_sale_status') . ': ' . lang('Audit_logs.sale_status_0') . ' → ' . lang('Audit_logs.sale_status_2'),
            '2 × Whisky @ 50.00 −10%',
            lang('Audit_logs.field_payments') . ': ' . lang('Sales.cash') . ' 99.90',
        ], Audit_log_format::describe($old, ['sale_status' => CANCELED]));
    }

    /**
     * A till void lists each removed line with its total, then the amounts.
     */
    public function testVoidListsRemovedLines(): void
    {
        $lines = Audit_log_format::describe([
            'lines'      => [['line' => 1, 'item_id' => 1, 'name' => 'Whisky', 'quantity' => '2.00000000', 'price' => '50.00', 'discount' => '0', 'discount_type' => 0, 'total' => '100.0000']],
            'amount'     => '100.00',
            'cart_total' => '166.5000',
        ], null);

        $this->assertSame([
            '2 × Whisky @ 50.00 = 100.00',
            lang('Audit_logs.field_amount') . ': 100.00',
            lang('Audit_logs.field_cart_total') . ': 166.50',
        ], $lines);
    }

    /**
     * Unknown actions, records and fields show the saved word instead of a missing translation key.
     */
    public function testUnknownWordsShowAsSaved(): void
    {
        $this->assertSame('price_change', Audit_log_format::word('action', 'price_change'));
        $this->assertSame('barcode', Audit_log_format::label('barcode'));
        $this->assertSame(lang('Audit_logs.action_void_line'), Audit_log_format::word('action', 'void_line'));
    }

    /**
     * Shows stock adjustments as a readable item, location, quantity and comment, and exposes every new filter label.
     */
    public function testStockAdjustmentLabelsAndRecordFilter(): void
    {
        $this->assertContains('stock', Audit_logs::RECORD_TYPES);
        $this->assertSame(lang('Audit_logs.record_stock'), Audit_log_format::word('record', 'stock'));
        $this->assertSame(lang('Audit_logs.action_adjust'), Audit_log_format::word('action', 'adjust'));
        $this->assertSame([
            lang('Audit_logs.field_item_name') . ': Whisky',
            lang('Audit_logs.field_location') . ': stock',
            lang('Audit_logs.field_quantity_change') . ': -5',
            lang('Audit_logs.field_quantity') . ': 5 → 0',
            lang('Audit_logs.field_comment') . ': broken',
        ], Audit_log_format::describe(
            ['quantity'  => '5'],
            ['item_name' => 'Whisky', 'location' => 'stock', 'quantity_change' => '-5', 'quantity' => '0', 'comment' => 'broken'],
        ));
    }

    /**
     * A detail saved only with the change shows its value alone, without an empty before value.
     */
    public function testDetailWithoutBeforeValueShowsAlone(): void
    {
        $this->assertSame(
            [lang('Audit_logs.field_quantity') . ': 100 → 99', lang('Audit_logs.field_comment') . ': broken'],
            Audit_log_format::describe(['quantity' => '100'], ['quantity' => '99', 'comment' => 'broken']),
        );
    }

    /**
     * Shows item supplier changes by merchant name and id in the item history.
     */
    public function testSupplierChangesShowReadableMerchantNames(): void
    {
        $this->assertSame(
            [lang('Audit_logs.field_supplier') . ': Old merchant (#41) → New merchant (#42)'],
            Audit_log_format::describe(
                ['supplier' => ['id' => 41, 'name' => 'Old merchant']],
                ['supplier' => ['id' => 42, 'name' => 'New merchant']],
            ),
        );
    }

    /**
     * Grant lists read as words, and a password change shows only that it changed.
     */
    public function testGrantListsAndFlagsReadAsWords(): void
    {
        $this->assertSame(
            [lang('Audit_logs.field_grants_added') . ': reports, suppliers', lang('Audit_logs.field_password_changed') . ': ' . lang('Audit_logs.yes')],
            Audit_log_format::describe(null, ['grants_added' => ['reports', 'suppliers'], 'password_changed' => true]),
        );
    }
}
