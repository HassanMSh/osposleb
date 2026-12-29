<?php

namespace Tests;

use App\Controllers\Receivings;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use ReflectionClass;

/**
 * Checks that the Receivings page gives its script an address for everything it saves in the background.
 *
 * @internal
 */
final class ReceivingBackgroundSaveAddressTest extends CIUnitTestCase
{
    /**
     * Loads the helpers and settings needed to render the Receivings page.
     */
    protected function setUp(): void
    {
        parent::setUp();

        helper(['currency', 'locale']);

        $ospos           = (new ReflectionClass(OSPOS::class))->newInstanceWithoutConstructor();
        $ospos->settings = [
            'currency_symbol'     => '$',
            'currency_decimals'   => '2',
            'lbp_exchange_rate'   => '89500',
            'number_locale'       => 'en_US',
            'quantity_decimals'   => '0',
            'thousands_separator' => '1',
        ];
        Factories::injectMock('config', OSPOS::class, $ospos);
    }

    /**
     * Fails when the script uses an address the page does not send, or a field's address has no action behind it.
     * The names come from the script, so a field added there later is checked too.
     */
    public function testEveryBackgroundSaveHasAnAddress(): void
    {
        $script = (string) file_get_contents(ROOTPATH . 'public/js/receivings.js');
        preg_match_all('/\bconfig\.urls\.(\w+)/', $script, $address_matches);
        preg_match_all('/\b(?:enqueueSmall|flushSmallField)\(\s*[\'"](\w+)[\'"]/', $script, $field_matches);
        $addresses = array_unique($address_matches[1]);
        $fields    = array_unique($field_matches[1]);

        $this->assertContains('add', $addresses, 'The addresses used by receivings.js were not found.');

        foreach (['reference', 'supplier', 'print', 'paymentType'] as $field) {
            $this->assertContains($field, $fields, "The background save of \"{$field}\" was not found in receivings.js.");
        }

        $urls = $this->renderedUrls();

        foreach (array_merge($addresses, $fields) as $name) {
            $this->assertNotEmpty($urls[$name] ?? '', "Receivings has no address for \"{$name}\".");
        }

        foreach ($fields as $field) {
            $action = 'post' . ucfirst(basename($urls[$field]));
            $this->assertTrue(method_exists(Receivings::class, $action), "\"{$field}\" is sent to {$action}, which does not exist.");
        }
    }

    /**
     * Renders an empty receiving and returns the addresses it hands to the script.
     *
     * @return array<string, string>
     */
    private function renderedUrls(): array
    {
        $html = view('receivings/register_content', [
            'controller_name'      => 'receivings',
            'modes'                => ['receive' => 'Receive'],
            'mode'                 => 'receive',
            'show_stock_locations' => false,
            'stock_locations'      => [],
            'cart'                 => [],
            'items_module_allowed' => false,
            'total'                => 0,
            'reference'            => '',
            'payment_options'      => [],
            'config'               => ['number_locale' => 'en_US'],
            'lbp_totals'           => ['lines' => [], 'subtotal' => 0, 'vat' => 0, 'total' => 0],
            'lbp_total'            => 0,
            'lbp_rate'             => 89500,
            'currency'             => 'USD',
            'supplier_id'          => null,
            'subtotal'             => 0,
            'vat_total'            => 0,
            'print_after_sale'     => false,
        ], ['saveData' => false]);

        $this->assertSame(1, preg_match('/\bdata-config="([^"]*)"/', $html, $match), 'The page has no data-config.');

        return json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR)['urls'];
    }
}
