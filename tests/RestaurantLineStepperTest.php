<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the restaurant quantity and percentage discount step controls.
 *
 * @internal
 */
final class RestaurantLineStepperTest extends CIUnitTestCase
{
    /**
     * Renders the quantity step targets and keeps the minimum quantity at one.
     */
    public function testQuantityTargetsAndMinimum(): void
    {
        $html = $this->renderCell('sales/restaurant_quantity_cell', ['quantity' => '3']);

        $this->assertStringContainsString('data-step-value="2"', $html);
        $this->assertStringContainsString('data-step-value="4"', $html);
        $this->assertStringContainsString('aria-label="' . esc(lang('Sales.quantity_decrease_step')) . '"', $html);

        $minimum_html = $this->renderCell('sales/restaurant_quantity_cell', ['quantity' => '1']);
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-step-target="quantity")(?=[^>]*data-step-value="1")(?=[^>]*disabled)[^>]*>−<\/button>/',
            $minimum_html,
        );
    }

    /**
     * Keeps a linked return between what is left on the receipt and one piece.
     */
    public function testLinkedReturnStepperStaysWithinWhatIsLeftOnTheReceipt(): void
    {
        $line = ['quantity' => '-2', 'return_sale_id' => 7, 'return_line' => 1, 'return_quantity_limit' => '3'];
        $html = $this->renderCell('sales/restaurant_quantity_cell', $line);
        $this->assertStringContainsString('data-step-value="' . to_quantity_decimals('-3') . '"', $html);
        $this->assertStringContainsString('data-step-value="' . to_quantity_decimals('-1') . '"', $html);
        $this->assertStringNotContainsString(' disabled', $html);

        $this->assertSame(1, substr_count($this->renderCell('sales/restaurant_quantity_cell', ['quantity' => '-3'] + $line), ' disabled'));
        $this->assertSame(1, substr_count($this->renderCell('sales/restaurant_quantity_cell', ['quantity' => '-1'] + $line), ' disabled'));
    }

    /**
     * Renders percent discount steps with limits at zero and one hundred.
     */
    public function testPercentDiscountTargetsAndLimits(): void
    {
        $html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '10', 'discount_type' => PERCENT]);

        $this->assertStringContainsString('data-step-value="5.00"', $html);
        $this->assertStringContainsString('data-step-value="15.00"', $html);
        $this->assertStringContainsString('aria-label="' . esc(lang('Sales.discount_increase_step')) . '"', $html);

        $zero_html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '0', 'discount_type' => PERCENT]);
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-step-target="discount")(?=[^>]*data-step-value="0\.00")(?=[^>]*disabled)[^>]*>−<\/button>/',
            $zero_html,
        );

        $full_html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '100', 'discount_type' => PERCENT]);
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-step-target="discount")(?=[^>]*data-step-value="100\.00")(?=[^>]*disabled)[^>]*>\+<\/button>/',
            $full_html,
        );

        $near_full_html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '97', 'discount_type' => PERCENT]);
        $this->assertStringContainsString('data-step-value="100.00"', $near_full_html);
    }

    public function testConfiguredLimitCapsAndDisablesTheIncreaseStep(): void
    {
        $below_limit = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '5', 'discount_type' => PERCENT], '10.00');
        $this->assertStringContainsString('data-step-value="10.00"', $below_limit);

        $at_limit = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '10', 'discount_type' => PERCENT], '10.00');
        $this->assertMatchesRegularExpression(
            '/<button\b(?=[^>]*data-step-target="discount")(?=[^>]*data-step-value="10\.00")(?=[^>]*disabled)[^>]*>\+<\/button>/',
            $at_limit,
        );

        $exempt = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '10', 'discount_type' => PERCENT], '10.00', true);
        $this->assertStringContainsString('data-step-value="15.00"', $exempt);
        $this->assertDoesNotMatchRegularExpression('/data-step-value="15\.00"[^>]*disabled/', $exempt);
    }

    /**
     * Renders a percent-only discount cell with no switch to an LL amount.
     */
    public function testDiscountHasNoLbpSwitch(): void
    {
        $html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '10', 'discount_type' => PERCENT]);

        $this->assertStringNotContainsString('discount_toggle', $html);
        $this->assertStringNotContainsString('data-toggle', $html);
        $this->assertMatchesRegularExpression('/name="discount_type"[^>]*value="0"|value="0"[^>]*name="discount_type"/', $html);
    }

    /**
     * Editable restaurant controls always post a percentage discount.
     */
    public function testEditableCellPostsPercentEvenWhenGivenLegacyFixedData(): void
    {
        $html = $this->renderCell('sales/restaurant_discount_cell', ['discount' => '10', 'discount_type' => FIXED]);

        $this->assertStringContainsString('restaurant-line-step', $html);
        $this->assertStringNotContainsString('discount_toggle', $html);
        $this->assertStringContainsString('name="discount"', $html);
        $this->assertMatchesRegularExpression('/name="discount_type"[^>]*value="0"|value="0"[^>]*name="discount_type"/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="discount_type"[^>]*value="1"|value="1"[^>]*name="discount_type"/', $html);
    }

    /**
     * Renders a restaurant cell with stable locale settings and restores the prior settings.
     *
     * @param array<string, mixed> $item
     */
    private function renderCell(string $view_name, array $item, ?string $discount_limit = null, bool $discount_limit_exempt = false): string
    {
        $settings_cache    = cache();
        $previous_settings = $settings_cache->get('settings');
        $settings_cache->save('settings', encode_array([
            'number_locale'       => 'en-US',
            'quantity_decimals'   => 0,
            'thousands_separator' => ',',
            'currency_symbol'     => '$',
        ]));

        try {
            return view($view_name, [
                'config'                => ['till_layout' => 'restaurant', 'lbp_exchange_rate' => 89_500],
                'item'                  => $item,
                'line'                  => 1,
                'tabindex'              => 1,
                'give_discount'         => true,
                'discount_limit'        => $discount_limit,
                'discount_limit_exempt' => $discount_limit_exempt,
            ]);
        } finally {
            if ($previous_settings === false) {
                $settings_cache->delete('settings');
            } else {
                $settings_cache->save('settings', $previous_settings);
            }
        }
    }
}
