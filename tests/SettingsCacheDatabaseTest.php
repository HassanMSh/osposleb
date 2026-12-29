<?php

namespace Tests;

use CodeIgniter\Cache\Handlers\FileHandler;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Cache;
use Config\Database;
use Config\OSPOS;
use Config\Services;
use ErrorException;
use Throwable;
use TypeError;

/**
 * Checks that settings cache failures fall back to the database and settings saves refresh the cache.
 *
 * @internal
 */
final class SettingsCacheDatabaseTest extends CIUnitTestCase
{
    private const SETTING = 'settings_cache_test_value';

    private ?BaseConnection $database = null;
    private ?array $original_value    = null;
    private $original_cache;
    private ?SettingsCacheFileHandler $cache = null;
    private ?string $cache_directory         = null;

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

        $this->original_cache = Services::cache();
        $this->original_value = $this->database->table('app_config')->where('key', self::SETTING)->get()->getRowArray();
        $this->saveDatabaseValue('database value');

        $this->cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ospos-settings-cache-' . uniqid('', true);
        mkdir($this->cache_directory, 0777, true);

        $cache_config                    = new Cache();
        $cache_config->file['storePath'] = $this->cache_directory;
        $this->cache                     = new SettingsCacheFileHandler($cache_config);
        Services::injectMock('cache', $this->cache);
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->table('app_config')->where('key', self::SETTING)->delete();
            if ($this->original_value !== null) {
                $this->database->table('app_config')->insert($this->original_value);
            }
        }

        if ($this->original_cache !== null) {
            Services::injectMock('cache', $this->original_cache);
        }

        if ($this->cache_directory !== null && is_dir($this->cache_directory)) {
            foreach (glob($this->cache_directory . DIRECTORY_SEPARATOR . '*') as $file) {
                unlink($file);
            }
            rmdir($this->cache_directory);
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Loads database settings when the cache file is missing, empty, incomplete, expired, or disappears during a read.
     */
    public function testCacheReadFailuresLoadSettingsFromDatabase(): void
    {
        foreach (['missing', 'empty', 'half-written', 'expired', 'deleted-during-read'] as $case) {
            $this->saveDatabaseValue('database value');
            $this->cache->throw_type_error_on_get = $case === 'deleted-during-read';

            if ($case === 'empty') {
                $this->cache->writeRaw('');
            } elseif ($case === 'half-written') {
                $this->cache->writeRaw('a:3:{s:4:"time";');
            } elseif ($case === 'expired') {
                $this->cache->writeRaw(serialize([
                    'time' => 1,
                    'ttl'  => 1,
                    'data' => encode_array([self::SETTING => 'stale value']),
                ]));
            }

            $settings = new OSPOS();

            $this->assertSame('database value', $settings->settings[self::SETTING], 'Cache case: ' . $case);
            $this->cache->throw_type_error_on_get = false;
        }
    }

    /**
     * Uses a valid cached value without replacing it with the database value.
     */
    public function testValidCacheIsUsedWithoutReadingDatabaseAgain(): void
    {
        $this->cache->save('settings', encode_array([self::SETTING => 'cache marker']));

        $settings = new OSPOS();

        $this->assertSame('cache marker', $settings->settings[self::SETTING]);
    }

    /**
     * Loads database settings when another request removes the cache before this request deletes it.
     */
    public function testSettingsRefreshSurvivesCacheDeleteError(): void
    {
        $this->saveDatabaseValue('database value');
        $settings                                     = new OSPOS();
        $this->cache->throw_error_exception_on_delete = true;

        $settings->update_settings();

        $this->assertSame('database value', $settings->settings[self::SETTING]);
    }

    /**
     * Returns the database value even if another request writes stale settings after the cache is deleted.
     */
    public function testSettingsRefreshDoesNotReadCacheAfterDelete(): void
    {
        $this->saveDatabaseValue('database value');
        $settings                                  = new OSPOS();
        $this->cache->write_old_value_after_delete = true;

        $settings->update_settings();

        $this->assertSame('database value', $settings->settings[self::SETTING]);
        $this->assertSame('database value', decode_array($this->cache->get('settings'))[self::SETTING]);
    }

    /**
     * Writes the setting as a database row.
     */
    private function saveDatabaseValue(string $value): void
    {
        $this->database->table('app_config')->where('key', self::SETTING)->delete();
        $this->database->table('app_config')->insert(['key' => self::SETTING, 'value' => $value]);
    }
}

/**
 * Uses a temporary directory and can reproduce cache races in settings tests.
 *
 * @internal
 */
final class SettingsCacheFileHandler extends FileHandler
{
    private const SETTING = 'settings_cache_test_value';

    public bool $throw_type_error_on_get         = false;
    public bool $throw_error_exception_on_delete = false;
    public bool $write_old_value_after_delete    = false;

    public function get(string $key)
    {
        if ($this->throw_type_error_on_get) {
            throw new TypeError('Cache file disappeared during the read.');
        }

        return parent::get($key);
    }

    public function delete(string $key)
    {
        if ($this->throw_error_exception_on_delete) {
            throw new ErrorException('Cache file was already removed.');
        }

        $deleted = parent::delete($key);
        if ($this->write_old_value_after_delete) {
            $this->write_old_value_after_delete = false;
            $this->save($key, encode_array([self::SETTING => 'stale value']));
        }

        return $deleted;
    }

    public function writeRaw(string $contents): void
    {
        file_put_contents($this->path . 'settings', $contents);
    }
}
