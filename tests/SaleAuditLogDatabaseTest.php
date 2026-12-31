<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Libraries\Audit_log_format;
use App\Libraries\Sale_lib;
use App\Libraries\Tax_lib;
use App\Models\Audit_log_search;
use App\Models\Employee;
use App\Models\Item;
use App\Models\Sale;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';

/**
 * Covers the audit lines for sale edits, deletes and cancelled held sales (#389), till voids (#391),
 * and the reads behind the Audit Log screen and the voids list.
 *
 * @internal
 */
final class SaleAuditLogDatabaseTest extends CIUnitTestCase
{
    private const RELOAD = 'till page reloaded';

    private ?BaseConnection $database = null;
    private int $employee_id          = 0;
    private int $item_id              = 0;
    private array $sale_ids           = [];
    private int $last_audit_id        = 0;
    private string $audit_table       = '';
    private string $audit_backup      = '';
    private bool $audit_renamed       = false;
    private int $saved_bcscale        = 0;
    private string $saved_locale      = '';
    private mixed $saved_till_layout  = null;

    /**
     * Connects to the test database, applies the audit migrations and creates one stocked item.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
        helper(['cart_validation', 'locale', 'sale']);
        $this->saved_locale      = service('language')->getLocale();
        $this->saved_till_layout = config(OSPOS::class)->settings['till_layout'] ?? null;
        // The app sets this when it starts (Load_config); line totals depend on it.
        $this->saved_bcscale = bcscale();
        bcscale(8);

        $administrator = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }
        $this->employee_id = (int) $administrator->person_id;

        $this->database->table('items')->insert([
            'name'          => 'Audit Whisky', 'category' => 'Audit', 'item_number' => 'audit-' . bin2hex(random_bytes(4)), 'description' => '',
            'cost_price'    => 30, 'unit_price' => 50, 'reorder_level' => 0, 'receiving_quantity' => 1, 'allow_alt_description' => 0,
            'is_serialized' => 0, 'deleted' => 0, 'stock_type' => HAS_STOCK, 'item_type' => ITEM, 'tax_exemption_reason' => '',
            'qty_per_pack'  => 1, 'hsn_code' => '',
        ]);
        $this->item_id = (int) $this->database->insertID();
        $this->database->table('item_quantities')->insert(['item_id' => $this->item_id, 'location_id' => 1, 'quantity' => 10]);

        $this->audit_table   = $this->database->prefixTable('audit_log');
        $this->audit_backup  = $this->database->prefixTable('audit_log_backup_' . bin2hex(random_bytes(3)));
        $this->last_audit_id = (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0);
        session()->set('person_id', $this->employee_id);
    }

    /**
     * Puts the audit table back and removes the rows this test created.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            while ($this->database->transDepth > 0 && $this->database->transRollback()) {
            }
            $this->database->resetTransStatus();

            if ($this->audit_renamed) {
                $this->database->query('DROP TABLE IF EXISTS `' . $this->audit_table . '`');
                $this->database->query('RENAME TABLE `' . $this->audit_backup . '` TO `' . $this->audit_table . '`');
            }

            $this->database->table('audit_log')->where('audit_id >', $this->last_audit_id)->delete();

            foreach ($this->sale_ids as $sale_id) {
                foreach (['sales_payments', 'sales_items_taxes', 'sales_taxes', 'sales_items', 'sales'] as $table) {
                    $this->database->table($table)->where('sale_id', $sale_id)->delete();
                }
                $this->database->table('inventory')->where('trans_comment', 'POS ' . $sale_id)->delete();
                $this->database->table('inventory')->where('trans_comment', 'Deleting sale ' . $sale_id)->delete();
            }
            $this->database->table('item_quantities')->where('item_id', $this->item_id)->delete();
            $this->database->table('items')->where('item_id', $this->item_id)->delete();
            session()->remove('person_id');
            session()->remove(['sales_cart', 'sale_id', 'sales_restaurant_target_line']);
        }

        bcscale($this->saved_bcscale);
        service('request')->setLocale($this->saved_locale);
        service('language')->setLocale($this->saved_locale);
        config(OSPOS::class)->settings['till_layout'] = $this->saved_till_layout;
        $this->database                               = null;
        parent::tearDown();
    }

    /**
     * An edit writes one line with the old and new date, employee, comment and payments, and moves the stock line.
     */
    public function testEditWritesOldAndNewValues(): void
    {
        $sale_id = $this->createSale(COMPLETED);

        $this->assertTrue(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-15 09:00:00', 'moved', '0.50'), $this->employee_id));

        $lines = $this->newLines();
        $this->assertCount(1, $lines);
        $this->assertSame(['edit', 'sale', $sale_id], [$lines[0]['action'], $lines[0]['record_type'], (int) $lines[0]['record_id']]);
        $old = json_decode($lines[0]['old_values'], true);
        $new = json_decode($lines[0]['new_values'], true);
        $this->assertSame('2026-12-16 09:00:00', $old['sale_time']);
        $this->assertSame('2026-12-15 09:00:00', $new['sale_time']);
        $this->assertSame('', $old['comment']);
        $this->assertSame('moved', $new['comment']);
        $this->assertSame(0, bccomp('55.50', $old['payments'][0]['payment_amount'], 2));
        $this->assertSame(0, bccomp('0.50', $new['payments'][0]['payment_amount'], 2));
        $this->assertArrayNotHasKey('items', $new);
        $this->assertSame('2026-12-15 09:00:00', $this->database->table('inventory')->where('trans_comment', 'POS ' . $sale_id)->get()->getRow()->trans_date);
    }

    /**
     * Saving the edit form without a change writes no line.
     */
    public function testUnchangedEditWritesNothing(): void
    {
        $sale_id = $this->createSale(COMPLETED);

        $this->assertTrue(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-16 09:00:00', '', '55.50'), $this->employee_id));
        $this->assertSame([], $this->newLines());
    }

    /**
     * Editing only the comment from English keeps a legacy Arabic payment untouched and logs no payment change.
     */
    #[DataProvider('tillLayouts')]
    public function testEnglishEditPreservesLegacyArabicPayment(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $sale_id    = $this->createSale(COMPLETED);
        $payment_id = (int) $this->database->table('sales_payments')->where('sale_id', $sale_id)->get()->getRow()->payment_id;
        $this->useLocale('en');

        $this->assertTrue(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-16 09:00:00', 'comment only', '55.50'), $this->employee_id));
        $this->assertSame('نقدي', $this->database->table('sales_payments')->where('payment_id', $payment_id)->get()->getRow()->payment_type);

        $line = $this->newLines()[0];
        $this->assertStringNotContainsString('Payments:', implode(' ', Audit_log_format::describe(
            json_decode($line['old_values'], true),
            json_decode($line['new_values'], true),
        )));
    }

    /**
     * Editing only the comment from Arabic keeps a fixed English payment untouched.
     */
    #[DataProvider('tillLayouts')]
    public function testArabicEditPreservesFixedCashPayment(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('en');
        $sale_id    = $this->createSale(COMPLETED);
        $payment_id = (int) $this->database->table('sales_payments')->where('sale_id', $sale_id)->get()->getRow()->payment_id;
        $this->useLocale('ar-LB');

        $this->assertTrue(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-16 09:00:00', 'تعليق فقط', '55.50'), $this->employee_id));
        $this->assertSame('Cash', $this->database->table('sales_payments')->where('payment_id', $payment_id)->get()->getRow()->payment_type);

        $line = $this->newLines()[0];
        $this->assertStringNotContainsString('الدفعات:', implode(' ', Audit_log_format::describe(
            json_decode($line['old_values'], true),
            json_decode($line['new_values'], true),
        )));
    }

    /**
     * A real amount change writes the fixed payment value and is still shown as a payment change.
     */
    #[DataProvider('tillLayouts')]
    public function testChangedPaymentAmountStoresFixedTypeAndLogsChange(string $layout): void
    {
        config(OSPOS::class)->settings['till_layout'] = $layout;
        $this->useLocale('ar-LB');
        $sale_id = $this->createSale(COMPLETED);
        $this->useLocale('en');

        $this->assertTrue(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-16 09:00:00', '', '54.50'), $this->employee_id));
        $payment = $this->database->table('sales_payments')->where('sale_id', $sale_id)->get()->getRow();
        $this->assertSame('Cash', $payment->payment_type);
        $this->assertSame(0, bccomp('54.50', (string) $payment->payment_amount, 2));

        $line      = $this->newLines()[0];
        $formatted = Audit_log_format::describe(json_decode($line['old_values'], true), json_decode($line['new_values'], true));
        $this->assertStringContainsString('Payments: Cash 55.50 → Cash 54.50', implode(' ', $formatted));
    }

    /**
     * When the audit line cannot be written, the edit is not saved and the stock line keeps its date.
     */
    public function testEditIsRolledBackWithoutAnAuditLine(): void
    {
        $sale_id = $this->createSale(COMPLETED);
        $this->hideAuditTable();

        $this->assertFalse(model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-15 09:00:00', 'moved', '0.50'), $this->employee_id));

        $sale = $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow();
        $this->assertSame('2026-12-16 09:00:00', $sale->sale_time);
        $this->assertSame('', $sale->comment);
        $this->assertSame(0, bccomp('55.50', (string) $this->database->table('sales_payments')->where('sale_id', $sale_id)->get()->getRow()->payment_amount, 2));
        $this->assertSame('2026-12-16 09:00:00', $this->database->table('inventory')->where('trans_comment', 'POS ' . $sale_id)->get()->getRow()->trans_date);
    }

    /**
     * A delete writes one line with the whole sale, its items and payments, and who deleted it.
     */
    public function testDeleteWritesTheDeletedSale(): void
    {
        $sale_id = $this->createSale(COMPLETED);

        $this->assertTrue(model(Sale::class)->delete_list([$sale_id], $this->employee_id));

        $lines = $this->newLines();
        $this->assertCount(1, $lines);
        $this->assertSame('delete', $lines[0]['action']);
        $old = json_decode($lines[0]['old_values'], true);
        $this->assertSame(COMPLETED, $old['sale_status']);
        $this->assertSame('Audit Whisky', $old['items'][0]['name']);
        $this->assertSame(0, bccomp('1', $old['items'][0]['quantity'], 3));
        $this->assertSame(['sale_status' => CANCELED], json_decode($lines[0]['new_values'], true));
    }

    /**
     * Deleting a sale that is already cancelled changes nothing and writes no second line; restoring it writes one line.
     */
    public function testRepeatDeleteAndRestore(): void
    {
        $sale_id = $this->createSale(COMPLETED);
        $this->assertTrue(model(Sale::class)->delete_list([$sale_id], $this->employee_id));
        $this->assertTrue(model(Sale::class)->delete_list([$sale_id], $this->employee_id));
        $this->assertSame(['delete'], array_column($this->newLines(), 'action'));

        $this->assertTrue(model(Sale::class)->restore_list([$sale_id], $this->employee_id));
        $lines = $this->newLines();
        $this->assertSame(['delete', 'restore'], array_column($lines, 'action'));
        $this->assertSame(['sale_status' => SUSPENDED], json_decode($lines[1]['new_values'], true));
        $this->assertSame(SUSPENDED, (int) $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow()->sale_status);
    }

    /**
     * A sale is not restored when its audit line cannot be written.
     */
    public function testRestoreIsRolledBackWithoutAnAuditLine(): void
    {
        $sale_id = $this->createSale(CANCELED);
        $this->hideAuditTable();

        $this->assertFalse(model(Sale::class)->restore_list([$sale_id], $this->employee_id));
        $this->assertSame(CANCELED, (int) $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow()->sale_status);
    }

    /**
     * When the audit line cannot be written, the sale stays completed and its stock is not put back.
     */
    public function testDeleteIsRolledBackWithoutAnAuditLine(): void
    {
        $sale_id = $this->createSale(COMPLETED);
        $this->hideAuditTable();

        $this->assertFalse(model(Sale::class)->delete_list([$sale_id], $this->employee_id));

        $this->assertSame(COMPLETED, (int) $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow()->sale_status);
        $this->assertSame(0, bccomp('10', (string) $this->database->table('item_quantities')->where('item_id', $this->item_id)->get()->getRow()->quantity, 3));
    }

    /**
     * Cancelling a held sale writes one line with the held items; without an employee no line is written.
     */
    public function testCancelledHeldSaleWritesItsItems(): void
    {
        $sale_id = $this->createSale(SUSPENDED);

        $this->assertSame(0, model(Sale::class)->delete_suspended_sale($sale_id, null, null, $this->employee_id));

        $lines = $this->newLines();
        $this->assertCount(1, $lines);
        $this->assertSame('cancel_held', $lines[0]['action']);
        $this->assertSame(SUSPENDED, json_decode($lines[0]['old_values'], true)['sale_status']);
        $this->assertSame('Audit Whisky', json_decode($lines[0]['old_values'], true)['items'][0]['name']);
        $this->assertSame(CANCELED, (int) $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow()->sale_status);

        $other = $this->createSale(SUSPENDED);
        $this->assertSame(0, model(Sale::class)->delete_suspended_sale($other));
        $this->assertCount(1, $this->newLines());
    }

    /**
     * A held sale is not cancelled when its audit line cannot be written.
     */
    public function testHeldSaleStaysHeldWithoutAnAuditLine(): void
    {
        $sale_id = $this->createSale(SUSPENDED);
        $this->hideAuditTable();

        $this->assertSame(-1, model(Sale::class)->delete_suspended_sale($sale_id, null, null, $this->employee_id));
        $this->assertSame(SUSPENDED, (int) $this->database->table('sales')->where('sale_id', $sale_id)->get()->getRow()->sale_status);
    }

    /**
     * A till void keeps the removed lines with their totals, the removed amount and the total to pay.
     */
    public function testVoidKeepsRemovedLinesAndAmounts(): void
    {
        $cart = [
            1 => ['item_id' => $this->item_id, 'name' => 'Audit Whisky', 'quantity' => '3', 'price' => '50.00', 'discount' => '0', 'discount_type' => PERCENT],
            2 => ['item_id' => $this->item_id, 'name' => 'Gum &amp; Co', 'quantity' => '1', 'price' => '1.00', 'discount' => '0', 'discount_type' => PERCENT],
        ];
        $removed             = $cart[1];
        $removed['quantity'] = '2';

        $controller = $this->makeSalesController('166.50');
        $this->assertTrue($this->invoke($controller, 'recordVoid', ['void_qty', [1 => $removed], $cart]));
        $this->assertTrue($this->invoke($controller, 'recordVoid', ['void_line', [2 => $cart[2]], $cart]));

        $lines = $this->newLines();
        $this->assertSame(['void_qty', 'void_line'], array_column($lines, 'action'));
        $this->assertSame(['cart', 'cart'], array_column($lines, 'record_type'));
        $qty = json_decode($lines[0]['old_values'], true);
        $this->assertSame('100.00', $qty['amount']);
        $this->assertSame('166.50', $qty['cart_total']);
        $this->assertSame(2, $qty['cart_lines']);
        $this->assertSame('2', $qty['lines'][0]['quantity']);
        $this->assertSame('Gum & Co', json_decode($lines[1]['old_values'], true)['lines'][0]['name']);

        $summary = (new Audit_log_search($this->database))->void_summary(date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59', strtotime('+1 day')));
        $mine    = array_values(array_filter($summary, fn (array $row): bool => $row['employee_id'] === $this->employee_id));
        $this->assertSame(2, $mine[0]['count'] - $this->voidsBefore());
    }

    /**
     * Deleting a line on the till logs it; on the restaurant till a main line is logged with the add-ons deleted with it.
     */
    #[DataProvider('tillLayouts')]
    public function testDeleteLineLogsEveryRemovedLine(string $layout): void
    {
        [$controller, $sale_lib] = $this->makeTillController($layout, [
            1 => $this->cartLine(1, 'Burger', '1', '5.00', 'Food'),
            2 => $this->cartLine(2, 'Cheese', '1', '1.50', 'Add-ons'),
            3 => $this->cartLine(3, 'Cola', '1', '1.00', 'Drinks'),
        ]);

        $this->runUntilReload(static fn () => $controller->getDeleteItem(1));

        $lines = $this->newLines();
        $this->assertSame(['void_line'], array_column($lines, 'action'));
        $logged = json_decode($lines[0]['old_values'], true);
        $this->assertSame($layout === 'restaurant' ? ['Burger', 'Cheese'] : ['Burger'], array_column($logged['lines'], 'name'));
        $this->assertSame($layout === 'restaurant' ? '6.50' : '5.00', $logged['amount']);
        $this->assertSame($layout === 'restaurant' ? ['Cola'] : ['Cheese', 'Cola'], array_values(array_column($sale_lib->get_cart(), 'name')));
    }

    /**
     * Lowering a line's quantity logs the pieces taken off; turning it negative (a return) logs nothing.
     */
    #[DataProvider('tillLayouts')]
    public function testLoweredQuantityLogsTheRemovedPieces(string $layout): void
    {
        [$controller] = $this->makeTillController($layout, [1 => $this->cartLine(1, 'Whisky', '3', '50.00', 'Drinks')], [
            'location' => '1', 'price' => '50.00', 'quantity' => '1', 'discount' => '0', 'discount_type' => (string) PERCENT, 'description' => '', 'serialnumber' => '',
        ]);

        $this->runUntilReload(static fn () => $controller->postEditItem('1'));

        $lines = $this->newLines();
        $this->assertSame(['void_qty'], array_column($lines, 'action'));
        $this->assertSame('100.00', json_decode($lines[0]['old_values'], true)['amount']);
    }

    #[DataProvider('tillLayouts')]
    public function testLoweringAWeightedQuantityLogsTheRoundedRemovedAmount(string $layout): void
    {
        [$controller, $sale_lib] = $this->makeTillController($layout, [
            1 => $this->cartLine(1, 'Audit Whisky', '0.500', '25.00', 'Drinks'),
        ], [
            'location'     => '1',
            'price'        => '2250000',
            'quantity'     => '0.2402',
            'description'  => '',
            'serialnumber' => '',
        ], ['lbp_exchange_rate' => '90000', 'currency_decimals' => 2]);

        $this->runUntilReload(static fn () => $controller->postEditItem('1'));

        $this->assertSame('0.240', $sale_lib->get_cart()[1]['quantity'], $layout);
        $lines = $this->newLines();
        $this->assertSame(['void_qty'], array_column($lines, 'action'), $layout);
        $logged = json_decode($lines[0]['old_values'], true);
        $this->assertSame('0.26000000', $logged['lines'][0]['quantity'], $layout);
        $this->assertSame('6.50', $logged['amount'], $layout);
    }

    /**
     * Cancelling a new cart logs its sale lines but not its return lines, so returns do not cancel voids out.
     */
    #[DataProvider('tillLayouts')]
    public function testCancelledCartLeavesReturnLinesOut(string $layout): void
    {
        [$controller, $sale_lib] = $this->makeTillController($layout, [
            1 => $this->cartLine(1, 'Whisky', '1', '50.00', 'Drinks'),
            2 => $this->cartLine(2, 'Cola', '-1', '1.00', 'Drinks'),
        ]);

        $this->runUntilReload(static fn () => $controller->postCancel());

        $lines = $this->newLines();
        $this->assertSame(['void'], array_column($lines, 'action'));
        $this->assertSame(['Whisky'], array_column(json_decode($lines[0]['old_values'], true)['lines'], 'name'));
        $this->assertSame([], $sale_lib->get_cart());

        [$controller] = $this->makeTillController($layout, [1 => $this->cartLine(1, 'Cola', '-1', '1.00', 'Drinks')]);
        $this->runUntilReload(static fn () => $controller->postCancel());
        $this->assertCount(1, $this->newLines());
    }

    /**
     * Resuming a held sale over a new cart logs that cart as a void; over a resumed held sale it does not.
     */
    #[DataProvider('tillLayouts')]
    public function testResumingAHeldSaleLogsTheDroppedCart(string $layout): void
    {
        [$controller, $sale_lib] = $this->makeTillController($layout, [1 => $this->cartLine(1, 'Whisky', '1', '50.00', 'Drinks')], ['suspended_sale_id' => '999999']);

        $this->runUntilReload(static fn () => $controller->postUnsuspend());

        $this->assertSame(['void'], array_column($this->newLines(), 'action'));
        $this->assertSame([], $sale_lib->get_cart());

        [$controller, $sale_lib] = $this->makeTillController($layout, [1 => $this->cartLine(1, 'Whisky', '1', '50.00', 'Drinks')], ['suspended_sale_id' => '999999']);
        session()->set('sale_id', 999998);
        $this->runUntilReload(static fn () => $controller->postUnsuspend());
        $this->assertCount(1, $this->newLines());
    }

    /**
     * When the void cannot be logged, the till keeps the cart.
     */
    #[DataProvider('tillLayouts')]
    public function testCartIsKeptWhenTheVoidCannotBeLogged(string $layout): void
    {
        [$controller, $sale_lib] = $this->makeTillController($layout, [1 => $this->cartLine(1, 'Whisky', '1', '50.00', 'Drinks')]);
        $this->hideAuditTable();

        $this->runUntilReload(static fn () => $controller->postCancel());
        $this->runUntilReload(static fn () => $controller->getDeleteItem(1));

        $this->assertSame([1], array_keys($sale_lib->get_cart()));
    }

    /**
     * Both till versions.
     *
     * @return array<string, array{string}>
     */
    public static function tillLayouts(): array
    {
        return ['shop' => ['shop'], 'restaurant' => ['restaurant']];
    }

    /**
     * The Audit Log search filters by date, employee and kind of record, newest first.
     */
    public function testSearchFiltersLines(): void
    {
        $sale_id = $this->createSale(COMPLETED);
        model(Sale::class)->update_with_audit($sale_id, $this->editData('2026-12-15 09:00:00', 'moved', '55.50'), $this->employee_id);
        model(Sale::class)->delete_list([$sale_id], $this->employee_id);

        $search  = new Audit_log_search($this->database);
        $filters = ['start' => date('Y-m-d'), 'end' => date('Y-m-d'), 'employee_id' => $this->employee_id, 'record_type' => 'sale'];
        $rows    = array_values(array_filter($search->search($filters, 50, 0), static fn (array $row): bool => (int) $row['record_id'] === $sale_id));
        $this->assertSame(['delete', 'edit'], array_column($rows, 'action'));
        $this->assertIsArray($rows[0]['old_values']);

        $this->assertSame([], array_filter(
            $search->search(['start' => date('Y-m-d'), 'end' => date('Y-m-d'), 'record_type' => 'cart'], 500, 0),
            static fn (array $row): bool => (int) $row['record_id'] === $sale_id,
        ));
        $this->assertSame(0, $search->count(['start' => '2000-01-01', 'end' => '2000-01-02']));
    }

    /**
     * Item history includes item and stock lines across all dates and ignores the general filters.
     */
    public function testItemHistorySearchIncludesItemAndStockAcrossAllDates(): void
    {
        foreach ([
            ['created_at' => '2001-01-01 08:00:00', 'record_type' => 'item', 'record_id' => $this->item_id, 'action' => 'create'],
            ['created_at' => '2026-12-16 08:00:00', 'record_type' => 'stock', 'record_id' => $this->item_id, 'action' => 'adjust'],
            ['created_at' => '2026-12-16 09:00:00', 'record_type' => 'sale', 'record_id' => $this->item_id, 'action' => 'finish'],
            ['created_at' => '2026-12-16 10:00:00', 'record_type' => 'item', 'record_id' => $this->item_id + 1000, 'action' => 'edit'],
        ] as $line) {
            $this->database->table('audit_log')->insert(array_replace([
                'employee_id'   => $this->employee_id,
                'employee_name' => 'Audit test employee',
            ], $line));
        }

        $search  = new Audit_log_search($this->database);
        $filters = [
            'item_id'     => $this->item_id,
            'start'       => '2099-01-01',
            'end'         => '2099-01-02',
            'employee_id' => $this->employee_id + 1000,
            'record_type' => 'sale',
            'action'      => 'delete',
        ];
        $rows = $search->search($filters, 50, 0);

        $this->assertSame(['stock', 'item'], array_column($rows, 'record_type'));
        $this->assertSame(2, $search->count($filters));
    }

    /**
     * Saves one sale with one Whisky line, a $55.50 cash payment and its stock line.
     */
    private function createSale(int $status): int
    {
        $this->database->table('sales')->insert([
            'sale_time' => '2026-12-16 09:00:00', 'employee_id' => $this->employee_id, 'comment' => '', 'sale_status' => $status, 'sale_type' => SALE_TYPE_POS,
        ]);
        $sale_id          = (int) $this->database->insertID();
        $this->sale_ids[] = $sale_id;
        $this->database->table('sales_items')->insert([
            'sale_id'         => $sale_id, 'item_id' => $this->item_id, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 1,
            'item_cost_price' => 30, 'item_unit_price' => 50, 'discount' => 0, 'discount_type' => PERCENT, 'item_location' => 1, 'print_option' => 0,
        ]);
        $this->database->table('sales_payments')->insert([
            'sale_id' => $sale_id, 'payment_type' => lang('Sales.cash'), 'payment_amount' => '55.50', 'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => $this->employee_id,
        ]);
        $this->database->table('inventory')->insert([
            'trans_items'    => $this->item_id, 'trans_user' => $this->employee_id, 'trans_date' => '2026-12-16 09:00:00', 'trans_comment' => 'POS ' . $sale_id,
            'trans_location' => 1, 'trans_inventory' => -1,
        ]);
        $this->database->table('item_quantities')->where('item_id', $this->item_id)->update(['quantity' => 10]);

        return $sale_id;
    }

    /**
     * Returns edit form data for the test sale with one cash payment.
     */
    private function editData(string $sale_time, string $comment, string $amount): array
    {
        $payment_id = (int) $this->database->table('sales_payments')->where('sale_id', end($this->sale_ids))->get()->getRow()->payment_id;

        return [
            'sale_time'      => $sale_time,
            'customer_id'    => null,
            'employee_id'    => $this->employee_id,
            'comment'        => $comment,
            'invoice_number' => null,
            'payments'       => [[
                'payment_id'  => $payment_id, 'payment_type' => lang('Sales.cash'), 'payment_amount' => $amount,
                'cash_refund' => 0, 'cash_adjustment' => 0, 'employee_id' => $this->employee_id,
            ]],
        ];
    }

    /**
     * Moves the audit table away, so every audit insert fails.
     */
    private function hideAuditTable(): void
    {
        $this->database->query('RENAME TABLE `' . $this->audit_table . '` TO `' . $this->audit_backup . '`');
        $this->audit_renamed = true;
    }

    /**
     * Returns the audit lines written by this test, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function newLines(): array
    {
        return $this->database->table('audit_log')->where('audit_id >', $this->last_audit_id)->orderBy('audit_id', 'asc')->get()->getResultArray();
    }

    /**
     * Counts the voids of this employee written today before this test.
     */
    private function voidsBefore(): int
    {
        return $this->database->table('audit_log')
            ->where('audit_id <=', $this->last_audit_id)
            ->where('employee_id', $this->employee_id)
            ->where('record_type', 'cart')
            ->whereIn('action', Audit_log_search::VOID_ACTIONS)
            ->where('created_at >=', date('Y-m-d 00:00:00'))
            ->countAllResults();
    }

    private function useLocale(string $locale): void
    {
        service('request')->setLocale($locale);
        service('language')->setLocale($locale);
    }

    /**
     * Builds a Sales controller whose till library works out line totals and reports the given total to pay.
     */
    private function makeSalesController(string $total): SalesController
    {
        $sale_lib = $this->getMockBuilder(Sale_lib::class)->disableOriginalConstructor()->onlyMethods(['get_totals', 'get_mode'])->getMock();
        $sale_lib->method('get_totals')->willReturn(['total' => $total]);
        $sale_lib->method('get_mode')->willReturn('sale');
        $tax_lib = $this->getMockBuilder(Tax_lib::class)->disableOriginalConstructor()->onlyMethods(['get_taxes'])->getMock();
        $tax_lib->method('get_taxes')->willReturn([[], []]);

        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($controller, 'session', session());
        $this->setPrivateProperty($controller, 'sale_lib', $sale_lib);
        $this->setPrivateProperty($controller, 'tax_lib', $tax_lib);

        return $controller;
    }

    /**
     * Builds a Sales controller on a real till cart in the given layout. The page reload stops the action.
     *
     * @return array{SalesController, Sale_lib}
     */
    private function makeTillController(string $layout, array $cart, array $post = [], array $configOverrides = []): array
    {
        $config                        = array_replace(config(OSPOS::class)->settings, $configOverrides);
        $config['till_layout']         = $layout;
        $config['till_addon_category'] = 'Add-ons';

        $sale_lib = $this->getMockBuilder(Sale_lib::class)->onlyMethods(['reset_cash_rounding', 'out_of_stock'])->getMock();
        $sale_lib->method('reset_cash_rounding')->willThrowException(new RuntimeException(self::RELOAD));
        $sale_lib->method('out_of_stock')->willReturn('');
        (new ReflectionProperty(Sale_lib::class, 'config'))->setValue($sale_lib, $config);
        $sale_lib->clear_all();
        $sale_lib->set_cart($cart);

        $tax_lib = $this->getMockBuilder(Tax_lib::class)->disableOriginalConstructor()->onlyMethods(['get_taxes'])->getMock();
        $tax_lib->method('get_taxes')->willReturn([[], []]);
        $employee = $this->createMock(Employee::class);
        $employee->method('has_grant')->willReturn(true);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['username' => 'admin', 'person_id' => $this->employee_id]);
        $sale = $this->createMock(Sale::class);
        $sale->method('check_held_sale')->willReturn(1);

        $request = new IncomingRequest(new App(), new URI('/sales'), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);

        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();

        foreach (['session' => session(), 'request' => $request, 'sale_lib' => $sale_lib, 'tax_lib' => $tax_lib, 'config' => $config, 'employee' => $employee, 'sale' => $sale, 'item' => $this->createMock(Item::class)] as $property => $value) {
            $this->setPrivateProperty($controller, $property, $value);
        }

        return [$controller, $sale_lib];
    }

    /**
     * Returns one cart line of the test item.
     */
    private function cartLine(int $line, string $name, string $quantity, string $price, string $category): array
    {
        return [
            'item_id'               => $this->item_id, 'item_location' => 1, 'stock_name' => '', 'line' => $line, 'name' => $name, 'category' => $category,
            'item_number'           => '', 'attribute_values' => '', 'attribute_dtvalues' => '', 'description' => '', 'serialnumber' => '',
            'allow_alt_description' => 0, 'is_serialized' => 0, 'quantity' => $quantity, 'discount' => '0', 'discount_type' => PERCENT,
            'in_stock'              => '10', 'price' => $price, 'cost_price' => '0', 'total' => bcmul($quantity, $price, 2), 'discounted_total' => bcmul($quantity, $price, 2),
            'print_option'          => 0, 'stock_type' => HAS_STOCK, 'item_type' => ITEM, 'hsn_code' => '', 'tax_category_id' => null,
        ];
    }

    /**
     * Runs a till action until it reloads the till page.
     */
    private function runUntilReload(callable $action): void
    {
        try {
            $action();
        } catch (RuntimeException $exception) {
            $this->assertSame(self::RELOAD, $exception->getMessage(), $exception->getTraceAsString());

            return;
        }
        $this->fail('The till action did not reload the till page.');
    }

    /**
     * Calls a protected controller method.
     */
    private function invoke(object $object, string $method, array $arguments): mixed
    {
        return (new ReflectionClass($object))->getMethod($method)->invokeArgs($object, $arguments);
    }
}
