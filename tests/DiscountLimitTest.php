<?php

namespace Tests;

use App\Libraries\Discount_limit;
use App\Libraries\Sale_lib;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers discount-limit parsing and decimal comparisons without a database.
 *
 * @internal
 */
final class DiscountLimitTest extends CIUnitTestCase
{
    #[DataProvider('validSettingProvider')]
    public function testValidSettings(string $setting): void
    {
        $this->assertTrue(Discount_limit::is_valid_setting($setting));
    }

    public static function validSettingProvider(): array
    {
        return [
            'blank'        => [''],
            'zero'         => ['0'],
            'integer'      => ['10'],
            'two decimals' => ['12.50'],
            '100'          => ['100'],
            'leading dot'  => ['.5'],
        ];
    }

    #[DataProvider('invalidSettingProvider')]
    public function testInvalidSettings(string $setting): void
    {
        $this->assertFalse(Discount_limit::is_valid_setting($setting));
    }

    public static function invalidSettingProvider(): array
    {
        return [
            'negative'        => ['-1'],
            'above 100'       => ['101'],
            'not a number'    => ['abc'],
            'too many places' => ['10.123'],
            'exponent'        => ['1e1'],
        ];
    }

    public function testBlankAndOneHundredMeanNoLimit(): void
    {
        $this->assertNull(Discount_limit::limit(['max_discount_percent' => '']));
        $this->assertNull(Discount_limit::limit(['max_discount_percent' => '100']));
        $this->assertSame('0.00', Discount_limit::limit(['max_discount_percent' => '0']));
        $this->assertSame('12.50', Discount_limit::limit(['max_discount_percent' => '12.5']));
    }

    public function testPercentLineUsesTypedPercentInsteadOfRoundedMoney(): void
    {
        $line     = ['quantity' => '1', 'price' => '0.25', 'discount' => '10', 'discount_type' => PERCENT];
        $sale_lib = $this->saleLibrary();

        $this->assertSame('10', Discount_limit::line_percent($line, $sale_lib));
    }

    public function testFixedLinePercentUsesAbsoluteCartTotalsForReturnQuantity(): void
    {
        $line     = ['quantity' => '-1', 'price' => '1.00', 'discount' => '0.20', 'discount_type' => FIXED];
        $sale_lib = $this->saleLibrary();
        $sale_lib->method('get_cart_item_total')->willReturnCallback(
            static fn (array $item, bool $include_discount = false): string => $include_discount ? '-0.80' : '-1.00',
        );

        $this->assertSame('20.00000000', Discount_limit::line_percent($line, $sale_lib));
    }

    public function testZeroFixedLineBaseSkipsTheCheck(): void
    {
        $sale_lib = $this->saleLibrary();
        $sale_lib->method('get_cart_item_total')->willReturn('0.00');

        $this->assertNull(Discount_limit::line_percent(['discount_type' => FIXED, 'discount' => '1'], $sale_lib));
    }

    public function testAdminAndUnlimitedPermissionAreExemptAndLimitComparisonIsDecimal(): void
    {
        $this->assertTrue(Discount_limit::is_exempt('admin', false));
        $this->assertTrue(Discount_limit::is_exempt('cashier', true));
        $this->assertFalse(Discount_limit::is_exempt('Admin', false));
        $this->assertTrue(Discount_limit::allows('10.00', '10.00000000'));
        $this->assertFalse(Discount_limit::allows('10.00', '10.00000001'));
        $this->assertSame('12.5', Discount_limit::format('12.50'));
        $this->assertSame('10', Discount_limit::format('10'));
    }

    private function saleLibrary(): Sale_lib
    {
        return $this->getMockBuilder(Sale_lib::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_cart_item_total'])
            ->getMock();
    }
}
