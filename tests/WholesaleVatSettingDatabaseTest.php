<?php

namespace Tests;

use App\Models\Appconfig;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use DOMDocument;
use DOMElement;
use Throwable;

/**
 * Checks that the General settings page shows the saved "Wholesale prices include VAT" value and keeps it on an untouched save.
 *
 * @internal
 */
final class WholesaleVatSettingDatabaseTest extends CIUnitTestCase
{
    private const SETTING = 'receiving_cost_includes_vat';

    private ?BaseConnection $database = null;
    private ?array $original_value    = null;
    private array $original_settings  = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->database = Database::connect('tests');
            $this->database->initialize();
            $this->database->query('SELECT 1');
        } catch (Throwable $exception) {
            $this->markTestSkipped('The test database is unavailable: ' . $exception->getMessage());
        }

        $this->original_value    = $this->database->table('app_config')->where('key', self::SETTING)->get()->getRowArray();
        $this->original_settings = config(OSPOS::class)->settings;
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            $this->database->table('app_config')->where('key', self::SETTING)->delete();
            if ($this->original_value !== null) {
                $this->database->table('app_config')->insert($this->original_value);
            }
            config(OSPOS::class)->update_settings();
            config(OSPOS::class)->settings = $this->original_settings;
        }

        $this->database = null;
        parent::tearDown();
    }

    /**
     * Shows a clear box for a saved 0, an empty value, or a missing setting, and a ticked box for a saved 1.
     */
    public function testBoxShowsTheSavedValue(): void
    {
        foreach (['0' => false, '' => false, '1' => true] as $saved => $ticked) {
            $this->saveSettingRow((string) $saved);
            $this->assertSame($ticked, $this->boxIsTicked(), 'Saved value: "' . $saved . '"');
        }

        unset(config(OSPOS::class)->settings[self::SETTING]);
        $this->assertFalse($this->boxIsTicked(), 'Missing setting');
    }

    /**
     * Keeps the setting off or on when the page is saved twice without touching the box.
     */
    public function testSaveWithoutTouchingTheBoxKeepsTheValue(): void
    {
        foreach (['0' => false, '1' => true] as $saved => $enabled) {
            $this->saveSettingRow((string) $saved);

            for ($save = 1; $save <= 2; $save++) {
                // A browser posts a checkbox only when it is ticked, and postSaveGeneral() saves whether it was posted.
                $this->assertTrue(model(Appconfig::class)->batch_save([self::SETTING => $this->boxIsTicked()]));
                config(OSPOS::class)->update_settings();
                $this->assertSame($enabled, ! empty(config(OSPOS::class)->settings[self::SETTING]), 'Saved value: ' . $saved . ', save ' . $save);
            }
        }
    }

    /**
     * Writes the setting as a database row and reloads the settings.
     */
    private function saveSettingRow(string $value): void
    {
        $this->database->table('app_config')->where('key', self::SETTING)->delete();
        $this->database->table('app_config')->insert(['key' => self::SETTING, 'value' => $value]);
        config(OSPOS::class)->update_settings();
    }

    /**
     * Renders the General settings page with the current settings and reads the box.
     */
    private function boxIsTicked(): bool
    {
        helper(['form', 'locale']);
        $html = view('configs/general_config', [
            'config'                       => config(OSPOS::class)->settings,
            'controller_name'              => 'config',
            'themes'                       => ['flatly' => 'Flatly'],
            'show_office_group'            => 0,
            'image_allowed_types'          => ['png' => 'png'],
            'selected_image_allowed_types' => ['png'],
        ]);

        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $box = $document->getElementById(self::SETTING);
        $this->assertInstanceOf(DOMElement::class, $box);

        return $box->hasAttribute('checked');
    }
}
