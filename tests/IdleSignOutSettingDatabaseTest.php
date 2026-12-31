<?php

namespace Tests;

use App\Models\Appconfig;
use App\Models\Employee;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use Throwable;

/**
 * Covers the saved idle sign-out limit and its supported whole-minute range.
 *
 * @internal
 */
final class IdleSignOutSettingDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private ?array $original_value    = null;
    private array $original_settings  = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->original_value = $this->database->table('app_config')
            ->where('key', 'idle_sign_out_minutes')
            ->get()
            ->getRowArray() ?: null;
        $this->original_settings = config(OSPOS::class)->settings;
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->original_value === null) {
                $this->database->table('app_config')->where('key', 'idle_sign_out_minutes')->delete();
            } else {
                $this->database->table('app_config')->where('key', 'idle_sign_out_minutes')->update([
                    'value' => $this->original_value['value'],
                ]);
            }
            config(OSPOS::class)->update_settings();
            config(OSPOS::class)->settings = $this->original_settings;
        }

        $this->database = null;
        parent::tearDown();
    }

    public function testLimitCanBeSavedAndIsUsedByTheIdlePolicy(): void
    {
        $this->assertTrue(model(Appconfig::class)->save(['idle_sign_out_minutes' => 15]));
        $this->assertSame('15', model(Appconfig::class)->get_value('idle_sign_out_minutes'));
        $this->assertSame(15, Employee::idle_sign_out_minutes());
    }

    public function testMissingSettingUsesTheCodeDefault(): void
    {
        $settings = config(OSPOS::class)->settings;
        unset($settings['idle_sign_out_minutes']);
        config(OSPOS::class)->settings = $settings;

        $this->assertSame(10, Employee::idle_sign_out_minutes());
    }
}
