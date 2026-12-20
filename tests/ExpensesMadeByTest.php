<?php

namespace Tests;

use App\Controllers\Expenses;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionMethod;

/**
 * Covers the read-only employee attribution on expense forms and saves.
 *
 * @internal
 */
final class ExpensesMadeByTest extends CIUnitTestCase
{
    /**
     * New expenses take the signed-in employee and never trust a posted employee_id.
     */
    public function testNewExpensesUseTheSignedInEmployee(): void
    {
        $post_save = $this->methodSource('postSave');

        $this->assertDoesNotMatchRegularExpression('/getPost\(\s*[\'\"]employee_id[\'\"]/', $post_save);
        $this->assertMatchesRegularExpression('/\$is_new_expense\s*=\s*\$expense_id == NEW_ENTRY \|\| ! \$this->expense->exists\(\$expense_id\);/', $post_save);
        $this->assertMatchesRegularExpression('/if \(\$is_new_expense\) \{\s*\$expense_data\[[\'\"]employee_id[\'\"]\]\s*=\s*\$this->employee->get_logged_in_employee_info\(\)->person_id;/s', $post_save);
    }

    /**
     * Existing expense updates do not put employee_id in their update data.
     */
    public function testExistingExpensesOmitEmployeeFromUpdateData(): void
    {
        $post_save = $this->methodSource('postSave');

        $this->assertDoesNotMatchRegularExpression('/\$expense_data\s*=\s*\[[^\]]*[\'\"]employee_id[\'\"]\s*=>/s', $post_save);
        $this->assertMatchesRegularExpression('/if \(\$is_new_expense\) \{\s*\$expense_data\[[\'\"]employee_id[\'\"]\]/s', $post_save);
    }

    /**
     * The form displays escaped employee text without an employee dropdown or hidden input.
     */
    public function testExpenseFormHasNoEmployeeIdInput(): void
    {
        $form = (string) file_get_contents(APPPATH . 'Views/expenses/form.php');

        $this->assertDoesNotMatchRegularExpression('/form_dropdown\(\s*[\'\"]employee_id[\'\"]/', $form);
        $this->assertDoesNotMatchRegularExpression('/name=[\'\"]employee_id[\'\"]/', $form);
        $this->assertStringContainsString('<p class="form-control-static" id="employee_name">', $form);
        $this->assertStringContainsString('<?= esc($employee_name) ?>', $form);
    }

    /**
     * The form receives only the saved or signed-in employee's display name.
     */
    public function testViewLoadsTheExpenseEmployeeName(): void
    {
        $get_view = $this->methodSource('getView');

        $this->assertDoesNotMatchRegularExpression('/\$this->employee->get_all\(\)/', $get_view);
        $this->assertMatchesRegularExpression('/\$this->employee->get_info\(\(int\) \$data\[[\'\"]expenses_info[\'\"]\]->employee_id\)/', $get_view);
        $this->assertStringContainsString("\$data['employee_name']", $get_view);
    }

    /**
     * Returns the source for one controller method for focused source-level assertions.
     */
    private function methodSource(string $method): string
    {
        $reflection = new ReflectionMethod(Expenses::class, $method);
        $lines      = file($reflection->getFileName());

        return implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }
}
