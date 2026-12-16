<?php

namespace Tests;

use App\Libraries\Item_expiry;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers shop item expiry and reminder notices.
 *
 * @internal
 */
final class ItemExpiryTest extends CIUnitTestCase
{
    /**
     * Shows reminders starting on their date and includes the formatted expiry date.
     */
    public function testReminderStartsOnItsDateAndContinuesUntilExpiry(): void
    {
        $item = [
            'name'          => 'Milk',
            'expiry_date'   => '2031-03-20',
            'reminder_date' => '2031-03-10',
        ];

        $this->assertNull(Item_expiry::message($item, '2031-03-09', 'd/m/Y'));
        $expected = lang('Sales.item_expiry_reminder', [isolate_direction('Milk'), '20/03/2031']);
        $this->assertSame($expected, Item_expiry::message($item, '2031-03-10', 'd/m/Y'));
        $this->assertSame($expected, Item_expiry::message($item, '2031-03-11', 'd/m/Y'));
    }

    /**
     * Treats the expiry date itself as valid and warns from the following day.
     */
    public function testExpiryDateIsNotExpiredButTheFollowingDayIs(): void
    {
        $item = ['name' => 'Yogurt', 'expiry_date' => '2031-03-10', 'reminder_date' => null];

        $this->assertNull(Item_expiry::message($item, '2031-03-10', 'd/m/Y'));
        $this->assertSame(lang('Sales.item_expired', [isolate_direction('Yogurt'), '10/03/2031']), Item_expiry::message($item, '2031-03-11', 'd/m/Y'));
    }

    /**
     * Lets expiry take priority over an older reminder date and returns nothing when no dates are set.
     */
    public function testExpiredNoticeWinsAndNoDatesHaveNoNotice(): void
    {
        $this->assertSame(
            lang('Sales.item_expired', [isolate_direction('Cheese'), '10/03/2031']),
            Item_expiry::message([
                'name'          => 'Cheese',
                'expiry_date'   => '2031-03-10',
                'reminder_date' => '2031-03-01',
            ], '2031-03-11', 'd/m/Y'),
        );
        $this->assertNull(Item_expiry::message(['name' => 'Water', 'expiry_date' => null, 'reminder_date' => null], '2031-03-11', 'd/m/Y'));
    }

    /**
     * Shows a reminder when no expiry date was entered and escapes names at the register output boundary.
     */
    public function testReminderWithoutExpiryDateAndHtmlName(): void
    {
        $message = Item_expiry::message([
            'name'          => '<img src=x onerror=alert(1)>',
            'expiry_date'   => null,
            'reminder_date' => '2031-03-10',
        ], '2031-03-10', 'd/m/Y');

        $this->assertSame(lang('Sales.item_reminder_no_expiry', [isolate_direction('<img src=x onerror=alert(1)>')]), $message);
        $this->assertStringContainsString('&lt;img', esc($message));
    }

    /**
     * Isolates a name that mixes Arabic and Latin so it keeps its order inside an English or Arabic notice (#372).
     */
    public function testMixedDirectionNameIsIsolatedInTheNotice(): void
    {
        $message = Item_expiry::message([
            'name'          => 'حليب طازج 1L',
            'expiry_date'   => '2031-03-20',
            'reminder_date' => '2031-03-10',
        ], '2031-03-10', 'd/m/Y');

        $this->assertIsString($message);
        $this->assertStringContainsString("\u{2068}حليب طازج 1L\u{2069}", $message);
        $this->assertStringContainsString("\u{2068}حليب طازج 1L\u{2069}", esc($message));
        $this->assertSame('', isolate_direction(''));
    }

    /**
     * Keeps the existing stock warning and adds notices for every changed kit or component line.
     */
    public function testChangedKitLinesAddExpiryNoticesBesideStockWarning(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $data      = ['warning' => 'Stock is below the reorder level.'];
        $after     = [
            ['line' => 1, 'item_id' => 10, 'quantity' => '1'],
            ['line' => 2, 'item_id' => 11, 'quantity' => '2'],
        ];

        Item_expiry::append_cart_warning($data, [], $after, static fn (int $id): array => [
            'name'          => $id === 10 ? 'Lunch kit' : 'Bread',
            'expiry_date'   => $yesterday,
            'reminder_date' => null,
        ], ['dateformat' => 'd/m/Y', 'till_layout' => 'shop']);

        $this->assertSame(2, substr_count($data['warning'], "\n"));
        $this->assertTrue($data['item_expired']);
        $this->assertStringContainsString('Stock is below the reorder level.', $data['warning']);
        $this->assertStringContainsString('Lunch kit', $data['warning']);
        $this->assertStringContainsString('Bread', $data['warning']);
    }

    /**
     * Warns about a different item that takes over a line with the same quantity, as a receipt return does.
     */
    public function testReplacedCartLineWithSameQuantityAddsNotice(): void
    {
        $data = [];
        Item_expiry::append_cart_warning(
            $data,
            [['line' => 1, 'item_id' => 10, 'quantity' => '1']],
            [['line' => 1, 'item_id' => 11, 'quantity' => '1']],
            static fn (int $id): array => ['name' => 'Item ' . $id, 'expiry_date' => '2000-01-01'],
            ['dateformat' => 'd/m/Y', 'till_layout' => 'shop'],
        );

        $this->assertStringContainsString('Item 11', $data['warning']);
    }

    /**
     * Leaves the warning untouched for failed additions and the restaurant till.
     */
    public function testFailedAndRestaurantAddsDoNotAddExpiryNotices(): void
    {
        $cart = [['line' => 1, 'item_id' => 10, 'quantity' => '1']];

        $failed = ['error' => 'Could not add item.', 'warning' => 'Stock warning'];
        Item_expiry::append_cart_warning($failed, [], $cart, static fn (int $id): array => [
            'name' => 'Expired item', 'expiry_date' => '2000-01-01',
        ], ['till_layout' => 'shop']);
        $this->assertSame('Stock warning', $failed['warning']);

        $restaurant = ['warning' => 'Stock warning'];
        Item_expiry::append_cart_warning($restaurant, [], $cart, static fn (int $id): array => [
            'name' => 'Expired item', 'expiry_date' => '2000-01-01',
        ], ['till_layout' => 'restaurant']);
        $this->assertSame(['warning' => 'Stock warning'], $restaurant);
    }

    /**
     * Builds an expiry notice from the whole cart before setting a permission refusal message.
     */
    public function testCartExpiryNoticeCanAppearAlongsidePermissionError(): void
    {
        $data = [];
        Item_expiry::append_cart_warning(
            $data,
            [],
            [1 => [
                'line'                => 1,
                'item_id'             => 7,
                'quantity'            => '1',
                'discounted_total'    => '10.00',
                'sale_discount_share' => '1.00',
                'sale_discount_value' => '10.00',
                'sale_discount_type'  => PERCENT,
            ]],
            static fn (int $id): array => ['name' => 'Milk', 'expiry_date' => '2000-01-01', 'reminder_date' => null],
            ['till_layout' => 'shop', 'dateformat' => 'd/m/Y'],
        );
        $data['error'] = lang('Sales.return_not_allowed');

        $this->assertSame(lang('Sales.return_not_allowed'), $data['error']);
        $this->assertSame(lang('Sales.item_expired', [isolate_direction('Milk'), '01/01/2000']), $data['warning']);

        $register = file_get_contents(APPPATH . 'Views/sales/register.php');
        $this->assertIsString($register);
        $this->assertStringContainsString('if (isset($error))', $register);
        $this->assertStringContainsString('if (! empty($warning))', $register);
    }
}
