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
     * Loads the settings from the cache, or from the database when nothing usable is cached, and then caches them.
     *
     * @param bool $refresh Reads the database even when settings are cached.
     */
    public function set_settings(bool $refresh = false): void
    {
        $cache = null;

        if (! $refresh) {
            try {
                $cache = $this->cache->get('settings');
            } catch (Throwable $exception) {
                // Another request can remove the file during the read, which counts as nothing cached.
            }
        }

        if ($cache) {
            $this->settings = decode_array($cache);
        } else {
            $appconfig = model(Appconfig::class);
            foreach ($appconfig->get_all()->getResult() as $app_config) {
                $this->settings[$app_config->key] = $app_config->value;
            }

            $encoded_settings = encode_array($this->settings);

            try {
                $this->cache->save('settings', $encoded_settings);
            } catch (Throwable $exception) {
                // The database settings are available for this request even when the cache cannot be written.
            }
        }
    }

    /**
     * Reloads settings from the database and refreshes the cache.
     */
    public function update_settings(): void
    {
        try {
            $this->cache->delete('settings');
        } catch (Throwable $exception) {
            // The settings refresh still reads from the database when the cache cannot be deleted.
        }

        $this->set_settings(true);
    }
}
