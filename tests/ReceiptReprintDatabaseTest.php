<?php

namespace Tests;

use App\Controllers\Sales as SalesController;
use App\Models\Audit_log;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use ReflectionClass;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261212030001_audit_log.php';
require_once APPPATH . 'Database/Migrations/20261216100000_audit_log_ip_address.php';

/**
 * Covers the audit line written for each reprinted receipt, and the PC address kept on audit lines (#390).
 *
 * @internal
 */
final class ReceiptReprintDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private int $employee_id          = 0;
    private int $sale_id              = 0;
    private int $last_audit_id        = 0;

    /**
     * Connects to the test database, applies both audit migrations and saves one completed sale.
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

        $this->migrate();

        $administrator = $this->database->table('employees')
            ->select('employees.person_id')
            ->join('grants', 'grants.person_id = employees.person_id')
            ->where('employees.deleted', 0)
            ->where('grants.permission_id', 'config')
            ->orderBy('employees.person_id', 'asc')
            ->get()
            ->getRow();
        if ($administrator === null) {
            throw new RuntimeException('The test database has no active administrator.');
        }
        $this->employee_id = (int) $administrator->person_id;

        $this->database->table('sales')->insert([
            'sale_time'   => '2026-12-15 09:30:00',
            'employee_id' => $this->employee_id,
            'comment'     => 'reprint test',
            'sale_status' => COMPLETED,
        ]);
        $this->sale_id = (int) $this->database->insertID();

        $this->last_audit_id = (int) ($this->database->table('audit_log')->selectMax('audit_id')->get()->getRow()->audit_id ?? 0);
        session()->set('person_id', $this->employee_id);
    }

    /**
     * Removes the test sale and the audit lines this test wrote.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->migrate();
            $this->database->table('audit_log')->where('audit_id >', $this->last_audit_id)->delete();
            $this->database->table('sales')->where('sale_id', $this->sale_id)->delete();
            session()->remove('person_id');
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * The address column is added, removed with every other audit value kept, and added again without error.
     */
    public function testMigrationAddsAndRemovesTheAddress(): void
    {
        $migration = new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests'));

        $this->assertTrue($this->hasAddressColumn());
        $this->assertTrue($this->writeLine(['ip_address' => '192.168.1.21']));

        $migration->down();
        $this->assertFalse($this->hasAddressColumn());
        $this->assertSame(1, $this->database->table('audit_log')->where('audit_id >', $this->last_audit_id)->countAllResults());

        $migration->up();
        $migration->up();
        $this->assertTrue($this->hasAddressColumn());
    }

    /**
     * A given address is kept; a line written outside a web request, such as from the command line, has none.
     */
    public function testAuditLineKeepsTheAddress(): void
    {
        $this->assertTrue($this->writeLine(['ip_address' => '192.168.1.21']));
        $this->assertTrue($this->writeLine([]));

        $addresses = array_column($this->newLines(), 'ip_address');
        $this->assertSame(['192.168.1.21', null], $addresses);
    }

    /**
     * Each reprint writes one line: who printed it, which sale, which document, and the sale's own time and seller.
     */
    public function testReprintWritesOneAuditLineEachTime(): void
    {
        $controller = $this->makeController();

        $this->assertTrue($this->recordReprint($controller, $this->sale_id, 'receipt'));
        $this->assertTrue($this->recordReprint($controller, $this->sale_id, 'invoice'));

        $lines = $this->newLines();
        $this->assertCount(2, $lines);

        foreach ($lines as $index => $line) {
            $this->assertSame('reprint', $line['action']);
            $this->assertSame('sale', $line['record_type']);
            $this->assertSame($this->sale_id, (int) $line['record_id']);
            $this->assertSame($this->employee_id, (int) $line['employee_id']);
            $this->assertNull($line['old_values']);
            $this->assertSame([
                'document'         => $index === 0 ? 'receipt' : 'invoice',
                'sale_time'        => '2026-12-15 09:30:00',
                'sale_status'      => COMPLETED,
                'sale_employee_id' => $this->employee_id,
            ], json_decode($line['new_values'], true));
        }
    }

    /**
     * A sale that does not exist is not logged, and the copy is refused.
     */
    public function testUnknownSaleIsRefused(): void
    {
        $this->assertFalse($this->recordReprint($this->makeController(), $this->sale_id + 100000, 'receipt'));
        $this->assertSame([], $this->newLines());
    }

    /**
     * Reads the column list from the database, because the connection caches field names.
     */
    private function hasAddressColumn(): bool
    {
        return (int) $this->database->query(
            'SELECT COUNT(*) AS column_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->database->prefixTable('audit_log'), 'ip_address'],
        )->getRow()->column_count > 0;
    }

    /**
     * Applies the audit table and the address column.
     */
    private function migrate(): void
    {
        (new \App\Database\Migrations\Migration_audit_log(Database::forge('tests')))->up();
        (new \App\Database\Migrations\Migration_audit_log_ip_address(Database::forge('tests')))->up();
    }

    /**
     * Writes one plain audit line for the test sale.
     */
    private function writeLine(array $extra): bool
    {
        return (new Audit_log($this->database))->insert([
            'employee_id' => $this->employee_id,
            'action'      => 'test',
            'record_type' => 'sale',
            'record_id'   => $this->sale_id,
        ] + $extra);
    }

    /**
     * Returns the audit lines this test wrote, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function newLines(): array
    {
        return $this->database->table('audit_log')
            ->where('audit_id >', $this->last_audit_id)
            ->orderBy('audit_id', 'asc')
            ->get()
            ->getResultArray();
    }

    /**
     * Builds a Sales controller with only the session it needs to write a reprint line.
     */
    private function makeController(): SalesController
    {
        $controller = (new ReflectionClass(SalesController::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($controller, 'session', session());

        return $controller;
    }

    /**
     * Calls the controller's protected reprint logger.
     */
    private function recordReprint(SalesController $controller, int $sale_id, string $document): bool
    {
        return (new ReflectionClass(SalesController::class))->getMethod('recordReprint')->invoke($controller, $sale_id, $document);
    }
}
