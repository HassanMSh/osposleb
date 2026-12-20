<?php

namespace Tests;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use ReflectionClass;

/**
 * Covers the Merchants page button that opens one merchant's receivings (#412).
 *
 * @internal
 */
final class SupplierReceivingsLinkTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['url', 'tabular']);
    }

    protected function tearDown(): void
    {
        Factories::reset('config');
        parent::tearDown();
    }

    public function testLinkOpensTheReportForOneMerchantOverTheLastYearNewestFirst(): void
    {
        $this->useSettings(['date_or_time_format' => '']);

        $link  = supplier_receivings_link(103);
        $end   = date('Y-m-d');
        $start = date('Y-m-d', strtotime('-1 year'));

        $this->assertStringContainsString("reports/detailed_receivings/{$start}/{$end}/all/all/103?order=newest", $link);
        $this->assertStringContainsString('supplier-receivings-link', $link);
        $this->assertStringContainsString(lang('Suppliers.receivings'), $link);
    }

    public function testLinkCoversAllOfTodayWhenTimesAreShown(): void
    {
        $this->useSettings(['date_or_time_format' => 'date_or_time_format']);

        $link  = supplier_receivings_link(103);
        $end   = date('Y-m-d') . '%2023:59:59';
        $start = date('Y-m-d', strtotime('-1 year')) . '%2000:00:00';

        $this->assertStringContainsString("reports/detailed_receivings/{$start}/{$end}/all/all/103?order=newest", $link);
    }

    private function useSettings(array $settings): void
    {
        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = $settings;
        Factories::injectMock('config', OSPOS::class, $ospos);
    }
}
