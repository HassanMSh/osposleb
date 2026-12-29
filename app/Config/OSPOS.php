<?php

namespace Config;

use App\Models\Appconfig;
use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\Config\BaseConfig;
use Throwable;

/**
 * This class holds the configuration options stored from the database so that on launch those settings can be cached
 * once in memory.  The settings are referenced frequently, so there is a significant performance hit to not storing
 * them.
 */
class OSPOS extends BaseConfig
{
    public array $settings;
    public string $commit_sha1 = 'dev';    // TODO: Travis scripts need to be updated to replace this with the commit hash on build
    private CacheInterface $cache;

    public function __construct()
    {
        parent::__construct();
        $this->cache = Services::cache();
        $this->set_settings();
    }

    /**
     * Loads the settings from the cache, or from the database when nothing usable is cached.
     */
    public function set_settings(): void
    {
        $cache = null;

        try {
            $cache = $this->cache->get('settings');
        } catch (Throwable $exception) {
            // Another request can remove the file during the read, which counts as nothing cached.
        }

        if ($cache) {
            $this->settings = decode_array($cache);
        } else {
            $this->load_from_database();
        }
    }

    /**
     * Reloads the settings from the database and replaces the cached copy.
     *
     * @throws Throwable When the old copy can be neither deleted nor replaced, so other requests would keep using it.
     */
    public function update_settings(): void
    {
        $delete_error = null;

        try {
            $this->cache->delete('settings');
        } catch (Throwable $exception) {
            // Another request can remove the file first, which leaves nothing to delete.
            $delete_error = $exception;
        }

        if (! $this->load_from_database() && $delete_error !== null) {
            throw $delete_error;
        }
    }

    /**
     * Reads the settings from the database and caches them.
     *
     * @return bool Whether the cached copy was written.
     */
    private function load_from_database(): bool
    {
        $appconfig = model(Appconfig::class);

        foreach ($appconfig->get_all()->getResult() as $app_config) {
            $this->settings[$app_config->key] = $app_config->value;
        }

        $encoded_settings = encode_array($this->settings);

        try {
            return $this->cache->save('settings', $encoded_settings);
        } catch (Throwable $exception) {
            // A full disk stops the write, but this request already has its settings.
            return false;
        }
    }
}
