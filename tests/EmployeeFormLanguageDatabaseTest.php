<?php

namespace Tests;

use App\Models\Employee;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use Throwable;

/**
 * Checks that employee forms preserve the edited employee's saved language.
 *
 * @internal
 */
final class EmployeeFormLanguageDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private int $signedInId           = 0;
    private int $targetId             = 0;
    private array $originalSession    = [];
    private array $originalSettings   = [];

    /**
     * Adds two employees inside a transaction that tearDown() takes back.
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

        $this->originalSession  = session()->get();
        $this->originalSettings = config(OSPOS::class)->settings;
        $this->database->transBegin();
        $this->signedInId = $this->addEmployee('language-signed-in');
        $this->targetId   = $this->addEmployee('language-target');
    }

    /**
     * Takes the added employees back and restores the session and settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->transRollback();
        }

        session()->remove('person_id');
        session()->set($this->originalSession);
        if ($this->originalSettings !== []) {
            config(OSPOS::class)->settings = $this->originalSettings;
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Selects only the edited employee's exact saved locale across user and system combinations.
     */
    public function testEmployeeFormSelectsTheExactSavedLanguageOrSystemLanguage(): void
    {
        $signedInId = $this->signedInId;
        $targetId   = $this->targetId;
        $cases      = [
            ['system' => 'ar-LB:arabic', 'signed' => null, 'target' => 'en:english', 'expected' => 'en:english'],
            ['system' => 'ar-LB:arabic', 'signed' => 'en:english', 'target' => 'ar-LB:arabic', 'expected' => 'ar-LB:arabic'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => null, 'expected' => ':'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => ':', 'expected' => ':'],
            ['system' => 'fr:french', 'signed' => 'en-GB:english', 'target' => 'en:english', 'expected' => 'en:english'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => 'en-GB:english', 'expected' => 'en-GB:english'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => 'ar-EG:arabic', 'expected' => 'ar-EG:arabic'],
            ['system' => 'ar-LB:arabic', 'signed' => 'ar-LB:arabic', 'target' => 'ar-LB:arabic', 'expected' => 'ar-LB:arabic', 'own' => true],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => 'en-US:english', 'expected' => 'en-US:english', 'label' => 'en-US'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => 'en:', 'expected' => 'en:', 'label' => 'en'],
            ['system' => 'fr:french', 'signed' => 'en:english', 'target' => 'x"<b>:y', 'expected' => 'x"<b>:y', 'label' => 'x&quot;&lt;b&gt;'],
        ];

        foreach ($cases as $case) {
            $this->setSystemLanguage($case['system']);
            $this->setEmployeeLanguage($signedInId, $case['signed']);
            $this->setEmployeeLanguage($targetId, $case['target']);
            $employeeId = ! empty($case['own']) ? $signedInId : $targetId;
            session()->set('person_id', $signedInId);

            $html = $this->renderEmployeeForm($employeeId);

            $this->assertSame($case['expected'], $this->selectedLanguage($html));
            if (isset($case['label'])) {
                $this->assertStringContainsString('>' . $case['label'] . '</option>', $html);
            }
        }

        $this->setSystemLanguage('ar-LB:arabic');
        $this->setEmployeeLanguage($signedInId, 'en:english');
        session()->set('person_id', $signedInId);
        $this->assertSame(':', $this->selectedLanguage($this->renderEmployeeForm(NEW_ENTRY)));
    }

    /**
     * Adds an employee without a language and returns the person ID.
     */
    private function addEmployee(string $username): int
    {
        $this->database->table('people')->insert([
            'first_name' => 'Language', 'last_name' => 'Test', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city'       => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $personId = (int) $this->database->insertID();
        $this->database->table('employees')->insert(['username' => $username, 'password' => 'unused', 'person_id' => $personId, 'hash_version' => 2]);

        return $personId;
    }

    /**
     * Updates one employee language fixture while keeping the rest of its row unchanged.
     */
    private function setEmployeeLanguage(int $personId, ?string $language): void
    {
        [$languageCode, $languageName] = $language === null ? [null, null] : explode(':', $language, 2);
        $this->database->table('employees')->where('person_id', $personId)->update([
            'language_code' => $languageCode,
            'language'      => $languageName,
        ]);
    }

    /**
     * Sets both configured system locale values from a language option key.
     */
    private function setSystemLanguage(string $language): void
    {
        [$languageCode, $languageName]                  = explode(':', $language, 2);
        config(OSPOS::class)->settings['language_code'] = $languageCode;
        config(OSPOS::class)->settings['language']      = $languageName;
    }

    /**
     * Renders the employee form with the person record and controller-provided view data.
     */
    private function renderEmployeeForm(int $employeeId): string
    {
        $personInfo = (new Employee())->get_info($employeeId);

        return view('employees/form', [
            'config'             => config(OSPOS::class)->settings,
            'controller_name'    => 'employees',
            'person_info'        => $personInfo,
            'all_modules'        => [],
            'all_subpermissions' => [],
            'employee_id'        => $employeeId,
            'keeps_employees'    => false,
        ]);
    }

    /**
     * Reads the value of the selected language option in rendered form HTML.
     */
    private function selectedLanguage(string $html): string
    {
        preg_match_all('/<option\b([^>]*)>(.*?)<\/option>/s', $html, $options, PREG_SET_ORDER);

        foreach ($options as $option) {
            if (! preg_match('/\bselected(?:="selected")?/', $option[1])) {
                continue;
            }

            preg_match('/\bvalue="([^"]*)"/', $option[1], $value);

            return html_entity_decode($value[1] ?? '', ENT_QUOTES | ENT_HTML5);
        }

        return '';
    }
}
