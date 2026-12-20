<?php

namespace Tests;

use App\Controllers\Expenses as ExpensesController;
use App\Models\Employee;
use App\Models\Expense;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\OSPOS;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Saves expenses through the controller with a forged employee and checks who is recorded (#430).
 *
 * @internal
 */
final class ExpensesMadeByDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $person_ids         = [];
    private array $expense_ids        = [];
    private int $category_id          = 0;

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

        $suffix = bin2hex(random_bytes(4));

        foreach (['Signed', 'Other'] as $name) {
            $this->database->table('people')->insert([
                'first_name'   => $name,
                'last_name'    => 'Expense ' . $suffix,
                'phone_number' => '',
                'email'        => '',
                'address_1'    => '',
                'address_2'    => '',
                'city'         => '',
                'state'        => '',
                'zip'          => '',
                'country'      => '',
                'comments'     => '',
            ]);
            $person_id          = (int) $this->database->insertID();
            $this->person_ids[] = $person_id;
            $this->database->table('employees')->insert([
                'username'     => 'expense-test-' . strtolower($name) . '-' . $suffix,
                'password'     => 'unused',
                'person_id'    => $person_id,
                'deleted'      => 0,
                'hash_version' => 2,
            ]);
        }

        $this->database->table('expense_categories')->insert([
            'category_name'        => 'Made by test ' . $suffix,
            'category_description' => '',
            'deleted'              => 0,
        ]);
        $this->category_id = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->expense_ids !== []) {
                $this->database->table('expenses')->whereIn('expense_id', $this->expense_ids)->delete();
            }
            if ($this->category_id > 0) {
                $this->database->table('expense_categories')->where('expense_category_id', $this->category_id)->delete();
            }
            if ($this->person_ids !== []) {
                $this->database->table('employees')->whereIn('person_id', $this->person_ids)->delete();
                $this->database->table('people')->whereIn('person_id', $this->person_ids)->delete();
            }
        }

        parent::tearDown();
    }

    /**
     * A new expense records the signed-in employee, and an edit keeps it, whatever employee_id is posted.
     */
    public function testPostedEmployeeIsIgnoredOnNewAndEditedExpenses(): void
    {
        [$signed_in_id, $other_id] = $this->person_ids;

        $created = $this->save(NEW_ENTRY, $signed_in_id, ['employee_id' => (string) $other_id, 'amount' => '10']);
        $this->assertTrue($created['success'], $created['message'] ?? '');
        $expense_id          = (int) $created['id'];
        $this->expense_ids[] = $expense_id;
        $this->assertSame($signed_in_id, $this->storedEmployee($expense_id));

        $updated = $this->save($expense_id, $other_id, ['employee_id' => (string) $other_id, 'amount' => '12']);
        $this->assertTrue($updated['success'], $updated['message'] ?? '');
        $this->assertSame($signed_in_id, $this->storedEmployee($expense_id));
        $this->assertEqualsWithDelta(12.0, (float) $this->database->table('expenses')->where('expense_id', $expense_id)->get()->getRow()->amount, 0.001);
    }

    private function storedEmployee(int $expense_id): int
    {
        return (int) $this->database->table('expenses')->select('employee_id')->where('expense_id', $expense_id)->get()->getRow()->employee_id;
    }

    /**
     * @return array{success: bool, message?: string, id?: int|string}
     */
    private function save(int $expense_id, int $signed_in_id, array $fields): array
    {
        $settings = config(OSPOS::class)->settings;
        $post     = array_merge([
            'date'                => date($settings['dateformat'] . ' ' . $settings['timeformat']),
            'supplier_id'         => '',
            'supplier_tax_code'   => '',
            'amount'              => '0',
            'tax_amount'          => '0',
            'payment_type'        => 'Cash',
            'expense_category_id' => (string) $this->category_id,
            'description'         => 'Made by test',
        ], $fields);
        $request = new IncomingRequest(new App(), new URI('/expenses/save/' . $expense_id), null, new UserAgent());
        $request->setGlobal('post', $post);
        $request->setGlobal('request', $post);
        $employee = $this->createMock(Employee::class);
        $employee->method('get_logged_in_employee_info')->willReturn((object) ['person_id' => $signed_in_id]);
        $controller = (new ReflectionClass(ExpensesController::class))->newInstanceWithoutConstructor();
        $this->setProperty($controller, 'request', $request);
        $this->setProperty($controller, 'employee', $employee);
        $this->setProperty($controller, 'expense', new Expense());

        ob_start();

        try {
            $controller->postSave($expense_id);
            $response = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return json_decode($response, true) ?? ['success' => false, 'message' => $response];
    }

    private function setProperty(object $object, string $property, mixed $value): void
    {
        $reflection = new ReflectionClass($object);

        do {
            if ($reflection->hasProperty($property)) {
                $reflection->getProperty($property)->setValue($object, $value);

                return;
            }
            $reflection = $reflection->getParentClass();
        } while ($reflection !== false);

        throw new RuntimeException('The controller property ' . $property . ' was not found.');
    }
}
