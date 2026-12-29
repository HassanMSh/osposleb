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
     * Removes the test sessions and leaves the column wide.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            foreach ($this->session_ids as $session_id) {
                $this->database->table('sessions')->like('id', $session_id, 'before')->delete();
            }
            (new Migration_sessions_medium_data(Database::forge('tests')))->up();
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
     * Widens the old column twice, keeps an open cart, and never narrows it again.
     */
    public function testMigrationKeepsOpenCartsAndCanRunAgain(): void
    {
        if ((int) $this->database->query('SELECT COUNT(*) AS n FROM `' . $this->database->prefixTable('sessions') . '` WHERE LENGTH(`data`) > 65535')->getRow()->n > 0) {
            $this->markTestSkipped('The test database holds a long session that the old column would cut.');
        }

        $session_id = bin2hex(random_bytes(16));
        $cart       = $this->cart(30);
        $this->database->query('ALTER TABLE `' . $this->database->prefixTable('sessions') . '` MODIFY `data` BLOB NOT NULL');
        $this->write_session($session_id, $cart);
        $before = $this->database->table('sessions')->like('id', $session_id, 'before')->get()->getRowArray();

        $migration = new Migration_sessions_medium_data(Database::forge('tests'));
        $migration->up();
        $migration->up();

        $this->assertSame('mediumblob', $this->column_type());
        $this->assertSame($before, $this->database->table('sessions')->like('id', $session_id, 'before')->get()->getRowArray());
        $this->assertSame($cart, $this->read_session($session_id));

        $long_cart = $this->cart(500);
        $this->write_session($session_id, $long_cart);
        $migration->down();

        $this->assertSame('mediumblob', $this->column_type());
        $this->assertSame($long_cart, $this->read_session($session_id));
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
    private function column_type(): string
    {
        return strtolower($this->database->query('SHOW COLUMNS FROM `' . $this->database->prefixTable('sessions') . "` LIKE 'data'")->getRowArray()['Type']);
    }
}
