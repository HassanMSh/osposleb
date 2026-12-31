<?php

namespace Tests;

use App\Controllers\Audit_logs;
use App\Controllers\Secure_Controller;
use App\Models\Audit_log;
use App\Models\Audit_log_search;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use ReflectionClass;
use ReflectionMethod;

/**
 * Covers the Audit Log screen: who may open it, its filters, and that nothing in the app can change a line (#389).
 *
 * @internal
 */
final class AuditLogsControllerTest extends CIUnitTestCase
{
    /**
     * The screen needs the Settings grant, the administrator capability, and the Reports page links to it only for that grant, at the top of the page.
     */
    public function testOnlyTheAdministratorOpensTheScreen(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Controllers/Audit_logs.php');
        $this->assertStringContainsString("parent::__construct('config')", $source);

        $listing = (string) file_get_contents(APPPATH . 'Views/reports/listing.php');
        $this->assertMatchesRegularExpression("/in_array\\('config', \\\$permission_ids, true\\)\\) \\{ \\?>\\s*<div class=\"row\" id=\"audit_log_row\">\\s*<div class=\"col-xs-12\">\\s*<div class=\"panel panel-primary\">\\s*<div class=\"panel-heading\">\\s*<h3 class=\"panel-title\"><span class=\"glyphicon glyphicon-eye-open\">/", $listing);

        // The administrator finds it at the top of Reports, above the sales overview (#429).
        $audit_position    = strpos($listing, 'id="audit_log_row"');
        $overview_position = strpos($listing, "view('reports/overview'");
        $this->assertNotFalse($audit_position);
        $this->assertNotFalse($overview_position);
        $this->assertLessThan($overview_position, $audit_position);
    }

    /**
     * A missing or wrong date falls back to the last seven days, swapped dates are put in order, and unknown records are ignored.
     */
    public function testFiltersFallBackToSafeValues(): void
    {
        $this->assertSame(
            ['start' => date('Y-m-d', strtotime('-6 days')), 'end' => date('Y-m-d'), 'employee_id' => null, 'record_type' => null],
            $this->filters(['start_date' => '2026-02-30', 'end_date' => '', 'employee_id' => 'x', 'record_type' => 'people']),
        );
        $this->assertSame(
            ['start' => '2026-12-01', 'end' => '2026-12-16', 'employee_id' => 5, 'record_type' => 'cart'],
            $this->filters(['start_date' => '2026-12-16', 'end_date' => '2026-12-01', 'employee_id' => '5', 'record_type' => 'cart']),
        );
    }

    /**
     * Neither the audit writer nor the audit reader has a public way to change or remove a line.
     */
    public function testNoClassCanChangeALine(): void
    {
        foreach ([Audit_log::class, Audit_log_search::class, Audit_logs::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() === $class) {
                    $this->assertDoesNotMatchRegularExpression('/update|delete|remove|truncate|clear|edit|save|post/i', $method->getName(), "{$class}::{$method->getName()}");
                }
            }
        }

        // The screen inherits the base controller's empty save and delete, which do nothing.
        foreach (['postSave', 'postDelete'] as $method) {
            $this->assertSame(Secure_Controller::class, (new ReflectionMethod(Audit_logs::class, $method))->getDeclaringClass()->getName());
        }
    }

    /**
     * Runs the controller's filter reader on the given address values.
     */
    private function filters(array $get): array
    {
        $request = new IncomingRequest(new App(), new URI('/audit_logs'), null, new UserAgent());
        $request->setGlobal('get', $get);
        $controller = (new ReflectionClass(Audit_logs::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($controller, 'request', $request);

        return (new ReflectionClass(Audit_logs::class))->getMethod('filters')->invoke($controller);
    }
}
