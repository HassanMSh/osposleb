<?php

namespace Tests;

use App\Database\Migrations\Migration_sessions_medium_data;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Session\Handlers\Database\MySQLiHandler;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Session;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261230000000_sessions_medium_data.php';

/**
 * Checks that a long open sale or delivery is kept whole in the sessions table.
 *
 * @internal
 */
final class LongCartSessionDatabaseTest extends CIUnitTestCase
{
    private const OLD_PREFIX = 'longcart_';

    private ?BaseConnection $database = null;
    private array $session_ids        = [];

    /**
     * Connects to the test database, or skips the test without one.
     */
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
    }

    /**
     * Removes the test session and the separate test table.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach ($this->session_ids as $session_id) {
                $this->database->table('sessions')->like('id', $session_id, 'before')->delete();
            }
            $this->database->query('DROP TABLE IF EXISTS `' . self::OLD_PREFIX . 'sessions`');
        }

        parent::tearDown();
    }

    /**
     * Writes a 500-line cart through the app's session handler and reads the same cart back.
     */
    public function testLongCartIsReadBackWhole(): void
    {
        $session_id = bin2hex(random_bytes(16));
        $cart       = $this->cart(500);
        $this->assertGreaterThan(500000, strlen($cart));

        $this->write_session($session_id, $cart);

        $this->assertSame($cart, $this->read_session($session_id));
    }

    /**
     * Widens the old column twice on a separate table, keeps its rows, and never narrows it again.
     */
    public function testMigrationKeepsOpenCartsAndCanRunAgain(): void
    {
        $table = self::OLD_PREFIX . 'sessions';
        $this->database->query('DROP TABLE IF EXISTS `' . $table . '`');
        $this->database->query('CREATE TABLE `' . $table . '` LIKE `' . $this->database->prefixTable('sessions') . '`');
        $this->database->query('ALTER TABLE `' . $table . '` MODIFY `data` BLOB NOT NULL');
        $old             = config(Database::class)->tests;
        $old['DBPrefix'] = self::OLD_PREFIX;
        $connection      = Database::connect($old, false);
        $connection->query('INSERT INTO `' . $table . '` (`id`, `ip_address`, `timestamp`, `data`) VALUES (?, ?, ?, ?)', ['open', '127.0.0.1', '2026-12-29 10:00:00', $this->cart(30)]);
        $before = $connection->table('sessions')->get()->getResultArray();
        $this->assertSame('blob', $this->column_type($connection));

        $migration = new Migration_sessions_medium_data(Database::forge($connection));
        $migration->up();
        $migration->up();

        $this->assertSame('mediumblob', $this->column_type($connection));
        $this->assertSame($before, $connection->table('sessions')->get()->getResultArray());

        $long_cart = $this->cart(500);
        $connection->table('sessions')->where('id', 'open')->update(['data' => $long_cart]);
        $migration->down();

        $this->assertSame($long_cart, $connection->table('sessions')->get()->getRow()->data);
        $connection->close();
    }

    /**
     * Builds session text with the given number of cart lines of about the size the app stores.
     */
    private function cart(int $lines): string
    {
        $cart = [];

        for ($line = 1; $line <= $lines; $line++) {
            $cart[$line] = ['line' => $line, 'name' => 'صنف ' . $line, 'details' => str_repeat('x', 1100)];
        }

        return 'recv_cart|' . serialize($cart);
    }

    /**
     * Saves session text the way a page request does.
     */
    private function write_session(string $session_id, string $data): void
    {
        $this->session_ids[] = $session_id;
        $handler             = $this->handler();
        $handler->open('', '');
        $handler->read($session_id);
        $handler->write($session_id, $data);
        $handler->close();
    }

    /**
     * Reads session text the way the next page request does.
     */
    private function read_session(string $session_id): string
    {
        $handler = $this->handler();
        $handler->open('', '');
        $data = (string) $handler->read($session_id);
        $handler->close();

        return $data;
    }

    /**
     * Creates the app's session handler on the test database.
     */
    private function handler(): MySQLiHandler
    {
        $config          = clone config(Session::class);
        $config->DBGroup = 'tests';

        return new MySQLiHandler($config, '127.0.0.1');
    }

    /**
     * Returns the current type of the session data column.
     */
    private function column_type(BaseConnection $connection): string
    {
        return strtolower($connection->query('SHOW COLUMNS FROM `' . $connection->prefixTable('sessions') . "` LIKE 'data'")->getRowArray()['Type']);
    }
}
