<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;

/**
 * @internal
 */
final class NumberFormatSettingsTest extends CIUnitTestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $savedSettings;

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        $this->savedSettings = config(OSPOS::class)->settings;
    }

    protected function tearDown(): void
    {
        config(OSPOS::class)->settings = $this->savedSettings;
        parent::tearDown();
    }

    /**
     * Each amount follows the settings at the time it is shown, also when they change between two amounts.
     */
    public function testAmountsFollowChangedSettings(): void
    {
        $settings = ['number_locale' => 'en_US', 'currency_symbol' => '$', 'currency_decimals' => 2, 'quantity_decimals' => 0, 'tax_decimals' => 3, 'tax_included' => false, 'thousands_separator' => 1];

        $this->useSettings($settings);
        $this->assertSame('$1,234.50', to_currency('1234.5'));
        $this->assertSame('-$1,234.50', to_currency('-1234.5'));
        $this->assertSame('1,235', to_quantity_decimals('1234.6'));
        $this->assertSame('1,234.50', to_currency_no_money('1234.5'));
        $this->assertSame('1,234.500', to_tax_decimals('1234.5'));
        $this->assertSame('', to_currency(null));

        $this->useSettings(['currency_symbol' => '€'] + $settings);
        $this->assertSame('€1,234.50', to_currency('1234.5'));

        $this->useSettings(['currency_decimals' => 0] + $settings);
        $this->assertSame('$1,235', to_currency('1234.6'));

        $this->useSettings(['number_locale' => 'de_DE'] + $settings);
        $this->assertSame('1.234,50', to_currency_no_money('1234.5'));

        $this->useSettings($settings);
        $this->assertSame('$1,234.50', to_currency('1234.5'));
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function useSettings(array $settings): void
    {
        config(OSPOS::class)->settings = $settings + $this->savedSettings;
    }
}
