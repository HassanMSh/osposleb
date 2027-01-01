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
            $this->database = null;
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->original_cache = Services::cache();
        $this->original_value = $this->database->table('app_config')->where('key', self::SETTING)->get()->getRowArray();
        $this->saveDatabaseValue('database value');

        $this->cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ospos-settings-cache-' . uniqid('', true);
        mkdir($this->cache_directory, 0777, true);

        $cache_config                    = new Cache();
        $cache_config->file['storePath'] = $this->cache_directory;
        $cache_config->prefix            = '';
        $this->cache                     = new SettingsCacheFileHandler($cache_config);
        Services::injectMock('cache', $this->cache);
    }

    protected function tearDown(): void
    {
        if ($this->original_cache !== null) {
            Services::injectMock('cache', $this->original_cache);
        }

        if ($this->cache_directory !== null && is_dir($this->cache_directory)) {
            foreach (glob($this->cache_directory . DIRECTORY_SEPARATOR . '*') as $file) {
                unlink($file);
            }
            rmdir($this->cache_directory);
        }

        if ($this->database !== null) {
            $this->database->table('app_config')->where('key', self::SETTING)->delete();
            if ($this->original_value !== null) {
                $this->database->table('app_config')->insert($this->original_value);
            }
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Loads the database value when the cache file is missing, empty, half-written, expired, or disappears during a read.
     */
    public function testCacheReadFailuresLoadSettingsFromDatabase(): void
    {
        $complete = serialize(['time' => time(), 'ttl' => 60, 'data' => encode_array([self::SETTING => 'stale value'])]);
        $expired  = serialize(['time' => 1, 'ttl' => 1, 'data' => encode_array([self::SETTING => 'stale value'])]);
        $files    = [
            'missing'             => null,
            'empty'               => '',
            'half-written'        => substr($complete, 0, -10),
            'expired'             => $expired,
            'deleted-during-read' => $complete,
        ];

        foreach ($files as $case => $contents) {
            $this->saveDatabaseValue('database value ' . $case);
            $this->cache->clean();
            if ($contents !== null) {
                $this->cache->writeRaw($contents);
            }
            $this->cache->throw_on_get = $case === 'deleted-during-read';

            $settings = new OSPOS();

            $this->cache->throw_on_get = false;
            $this->assertSame('database value ' . $case, $settings->settings[self::SETTING], 'Cache case: ' . $case);
            $this->assertSame('database value ' . $case, $this->cachedValue(), 'Cache case: ' . $case);
            $this->assertSame(60, $this->cache->readRaw()['ttl'], 'Cache case: ' . $case);
        }
    }

    /**
     * Answers with the database value when a half-written file cannot be replaced because the disk is full.
     */
    public function testFailedCacheWriteStillLoadsSettings(): void
    {
        $this->cache->writeRaw('a:3:{s:4:"time";');
        $this->cache->throw_on_save = true;

        $settings = new OSPOS();

        $this->assertSame('database value', $settings->settings[self::SETTING]);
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
     * Loads and caches the new database value when another request removes the file before this request deletes it.
     */
    public function testSettingsRefreshSurvivesCacheDeleteError(): void
    {
        $settings = new OSPOS();
        $this->saveDatabaseValue('new value');
        $this->cache->throw_on_delete = true;

        $settings->update_settings();

        $this->assertSame('new value', $settings->settings[self::SETTING]);
        $this->assertSame('new value', $this->cachedValue());
    }

    /**
     * Reports the error when the old file can be neither deleted nor replaced.
     */
    public function testSettingsRefreshReportsCopyThatStaysInTheCache(): void
    {
        $settings = new OSPOS();
        $this->assertSame('database value', $this->cachedValue());
        $this->cache->throw_on_delete = true;
        $this->cache->throw_on_save   = true;

        $this->expectException(ErrorException::class);

        $settings->update_settings();
    }

    /**
     * Deletes the old file, so the next request reads the new value even when the new file cannot be written.
     */
    public function testSettingsRefreshDeletesOldCopy(): void
    {
        $settings = new OSPOS();
        $this->assertSame('database value', $this->cachedValue());
        $this->saveDatabaseValue('new value');
        $this->cache->throw_on_save = true;

        $settings->update_settings();

        $this->assertNull($this->cache->get('settings'));
        $this->assertSame('new value', (new OSPOS())->settings[self::SETTING]);
    }

    /**
     * Uses the database value even if another request writes an old value right after the delete.
     */
    public function testSettingsRefreshDoesNotReadCacheAfterDelete(): void
    {
        $settings = new OSPOS();
        $this->saveDatabaseValue('new value');
        $this->cache->write_after_delete = encode_array([self::SETTING => 'stale value']);

        $settings->update_settings();

        $this->assertSame('new value', $settings->settings[self::SETTING]);
        $this->assertSame('new value', $this->cachedValue());
    }

    /**
     * Returns the value another request would read from the cache.
     */
    private function cachedValue(): string
    {
        return decode_array($this->cache->get('settings'))[self::SETTING];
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
 * Stores the cache in a temporary directory and reproduces what other requests do to the file.
 *
 * @internal
 */
final class SettingsCacheFileHandler extends FileHandler
{
    public bool $throw_on_get         = false;
    public bool $throw_on_delete      = false;
    public bool $throw_on_save        = false;
    public ?array $write_after_delete = null;

    public function get(string $key): mixed
    {
        if ($this->throw_on_get) {
            throw new TypeError('Cache file disappeared during the read.');
        }

        return parent::get($key);
    }

    public function save(string $key, mixed $value, int $ttl = 60): bool
    {
        if ($this->throw_on_save) {
            throw new ErrorException('No space left on device.');
        }

        return parent::save($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        if ($this->throw_on_delete) {
            throw new ErrorException('Cache file was already removed.');
        }

        $deleted = parent::delete($key);
        if ($this->write_after_delete !== null) {
            $this->save($key, $this->write_after_delete);
        }

        return $deleted;
    }

    /**
     * Reads the stored entry with its lifetime.
     */
    public function readRaw(): array
    {
        return unserialize(file_get_contents($this->path . $this->prefix . 'settings'));
    }

    /**
     * Puts exact file contents in place of the cached settings.
     */
    public function writeRaw(string $contents): void
    {
        file_put_contents($this->path . $this->prefix . 'settings', $contents);
    }
}
