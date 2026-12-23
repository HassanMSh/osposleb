<?php

namespace Tests;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Cookie;

/**
 * Covers secure cookies for direct HTTPS requests.
 *
 * @internal
 */
final class CookieHttpsTest extends CIUnitTestCase
{
    private array $server;
    private array $environment;

    /**
     * Saves request globals before setting up an isolated app configuration.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->server      = $_SERVER;
        $this->environment = $_ENV;
        Factories::reset('config');
        $_SERVER['HTTP_HOST']   = 'shop.example.invalid';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        unset($_ENV['FORCE_HTTPS']);
    }

    /**
     * Restores request globals and the shared config factory.
     */
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_ENV    = $this->environment;
        Factories::reset('config');

        parent::tearDown();
    }

    /**
     * Marks cookies secure and uses an HTTPS base URL for direct HTTPS requests.
     */
    public function testDirectHttpsRequestUsesSecureCookiesAndHttpsBaseUrl(): void
    {
        $_SERVER['HTTPS'] = 'on';

        $app    = config(App::class);
        $cookie = new Cookie();

        $this->assertTrue($cookie->secure);
        $this->assertSame('https', parse_url($app->baseURL, PHP_URL_SCHEME));
    }

    /**
     * Ignores a spoofed forwarded protocol on plain HTTP requests.
     */
    public function testForwardedProtocolDoesNotSecurePlainHttpCookies(): void
    {
        $_SERVER['HTTPS']                  = 'off';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

        $app    = config(App::class);
        $cookie = new Cookie();

        $this->assertFalse($cookie->secure);
        $this->assertSame('http', parse_url($app->baseURL, PHP_URL_SCHEME));
    }
}
