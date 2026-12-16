<?php

namespace Tests;

use App\Libraries\Backup_warning;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Covers the stale-backup warning shown to admin on the home page (#381), without a database.
 *
 * @internal
 */
final class BackupWarningTest extends CIUnitTestCase
{
    // 2026-12-15 21:00:30 UTC is 23:00:30 in Beirut; the warning is due 2026-12-16 09:30 Beirut.
    private const SAVED      = 1797368430;
    private const WARN_AFTER = 1797406200;

    private function settings(array $overrides = []): array
    {
        return $overrides + [
            'backup_last_saved' => (string) self::SAVED,
            'backup_warn_after' => (string) self::WARN_AFTER,
            'timezone'          => 'Asia/Beirut',
            'dateformat'        => 'd/m/Y',
            'timeformat'        => 'H:i:s',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        service('request')->setLocale('en');
        service('language')->setLocale('en');
    }

    public function testAdminSeesTheWarningOnceTheDeadlinePassed(): void
    {
        $this->assertSame(
            'No backup saved since 15/12/2026 23:00. Call support.',
            Backup_warning::message($this->settings(), 'admin', self::WARN_AFTER),
        );
    }

    public function testNothingShowsBeforeTheDeadline(): void
    {
        $this->assertNull(Backup_warning::message($this->settings(), 'admin', self::WARN_AFTER - 1));
    }

    public function testOtherEmployeesNeverSeeIt(): void
    {
        $this->assertNull(Backup_warning::message($this->settings(), 'cashier', self::WARN_AFTER + 86400));
        $this->assertNull(Backup_warning::message($this->settings(), null, self::WARN_AFTER + 86400));
    }

    public function testAShopWithoutRecordedBackupTimesShowsNothing(): void
    {
        $settings = $this->settings();
        unset($settings['backup_last_saved'], $settings['backup_warn_after']);

        $this->assertNull(Backup_warning::message($settings, 'admin', self::WARN_AFTER + 86400));
        $this->assertNull(Backup_warning::message($this->settings(['backup_warn_after' => 'x']), 'admin', self::WARN_AFTER + 86400));
    }

    public function testTheTimeFollowsTheShopTimeZoneAndFallsBackWhenItIsInvalid(): void
    {
        $this->assertStringContainsString('15/12/2026 21:00', Backup_warning::message($this->settings(['timezone' => 'UTC']), 'admin', self::WARN_AFTER));
        $this->assertNotNull(Backup_warning::message($this->settings(['timezone' => 'Not/AZone']), 'admin', self::WARN_AFTER));
    }

    public function testArabicHasItsOwnText(): void
    {
        service('language')->setLocale('ar-LB');

        $this->assertSame(
            'لم تُحفظ أي نسخة احتياطية منذ 15/12/2026 23:00. اتصل بالدعم.',
            Backup_warning::message($this->settings(), 'admin', self::WARN_AFTER),
        );
    }
}
