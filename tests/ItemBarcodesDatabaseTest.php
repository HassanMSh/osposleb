<?php

namespace Tests;

use App\Database\Migrations\Migration_item_barcodes;
use App\Database\Migrations\Migration_item_boxes;
use App\Database\Migrations\Migration_item_offers;
use App\Database\Migrations\Migration_item_offers_show_in_quick;
use App\Libraries\Receiving_lib;
use App\Libraries\Sale_lib;
use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_box;
use App\Models\Item_kit;
use App\Models\Item_offer;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\OSPOS;
use RuntimeException;
use Throwable;

require_once APPPATH . 'Database/Migrations/20261229000000_item_barcodes.php';
require_once APPPATH . 'Database/Migrations/20261212050000_item_offers.php';
require_once APPPATH . 'Database/Migrations/20261220100000_item_offers_show_in_quick.php';
require_once APPPATH . 'Database/Migrations/20261228000000_item_boxes.php';

/**
 * Covers extra item barcode ownership, lookup, diff saves, and suggestion paths.
 *
 * @internal
 */
final class ItemBarcodesDatabaseTest extends CIUnitTestCase
{
    private ?BaseConnection $database = null;
    private array $item_ids           = [];
    private array $item_kit_ids       = [];
    private array $sale_ids           = [];
    private array $saved_settings     = [];
    private mixed $saved_person_id    = null;
    private int $employee_id          = 0;

    /**
     * Connects to the test database and prepares shop barcode behavior.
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

        $this->offersMigration()->up();
        $this->quickOffersMigration()->up();
        $this->boxesMigration()->up();
        $this->migration()->up();
        $this->saved_settings          = config(OSPOS::class)->settings;
        config(OSPOS::class)->settings = array_replace($this->saved_settings, [
            'barcode_generate_if_empty' => '0',
            'allow_duplicate_barcodes'  => false,
            'currency_decimals'         => 2,
            'lbp_exchange_rate'         => '89500',
            'quantity_decimals'         => 3,
            'till_layout'               => 'shop',
        ]);
        $this->saved_person_id = session()->get('person_id');
        $employee              = $this->database->table('employees')->select('person_id')->where('deleted', 0)->orderBy('person_id')->get()->getRow();
        if ($employee !== null) {
            $this->employee_id = (int) $employee->person_id;
            session()->set('person_id', $this->employee_id);
        }
    }

    /**
     * Removes fixture rows and restores the session and till settings.
     */
    protected function tearDown(): void
    {
        if ($this->database !== null) {
            if ($this->sale_ids !== []) {
                $this->database->table('sales_items_taxes')->whereIn('sale_id', $this->sale_ids)->delete();
                $this->database->table('sales_payments')->whereIn('sale_id', $this->sale_ids)->delete();
                $this->database->table('sales_items')->whereIn('sale_id', $this->sale_ids)->delete();
                $this->database->table('sales')->whereIn('sale_id', $this->sale_ids)->delete();
            }
            if ($this->item_ids !== []) {
                $this->database->table('audit_log')->where('record_type', 'item')->whereIn('record_id', $this->item_ids)->delete();
                $this->database->table('item_barcodes')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('item_offers')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('item_quantities')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('inventory')->whereIn('trans_items', $this->item_ids)->delete();
                $this->database->table('items_taxes')->whereIn('item_id', $this->item_ids)->delete();
                $this->database->table('items')->whereIn('item_id', $this->item_ids)->delete();
            }
            if ($this->item_kit_ids !== []) {
                $this->database->table('item_kits')->whereIn('item_kit_id', $this->item_kit_ids)->delete();
            }
        }

        config(OSPOS::class)->settings = $this->saved_settings;
        if ($this->saved_person_id === null) {
            session()->remove('person_id');
        } else {
            session()->set('person_id', $this->saved_person_id);
        }

        $this->database     = null;
        $this->item_ids     = [];
        $this->item_kit_ids = [];
        parent::tearDown();
    }

    /**
     * Uses the existing lookup first, finds an extra barcode only in the shop layout, and hides deleted items when asked.
     */
    public function testShopLookupFindsExtrasAfterExistingMatchesAndHonorsDeletedItems(): void
    {
        $item_id              = $this->createItem('MAIN-' . $this->suffix());
        $barcode              = 'EXTRA-' . $this->suffix();
        $leading_zero_barcode = '0012345678901';
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode, $leading_zero_barcode], []));

        $item = $this->items()->get_info_by_id_or_number($barcode, false);
        $this->assertIsObject($item);
        $this->assertSame($item_id, (int) $item->item_id);
        $this->assertSame($item_id, (int) $this->items()->get_info_by_id_or_number($leading_zero_barcode, false)->item_id);
        $this->assertSame($item_id, (int) $this->items()->get_info_by_id_or_number(strtolower($barcode), false)->item_id);
        $this->assertSame($item_id, (int) $this->items()->get_info_by_id_or_number((string) $item_id)->item_id);

        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $this->assertSame('', $this->items()->get_info_by_id_or_number($barcode, false));
        $restaurant_suggestions = $this->items()->get_search_suggestions($barcode, ['is_deleted' => false, 'search_custom' => false], true);
        $this->assertSame([], array_values(array_filter($restaurant_suggestions, static fn (array $suggestion): bool => (int) ($suggestion['value'] ?? 0) === $item_id)));
        config(OSPOS::class)->settings['till_layout'] = 'shop';

        $target_id = $this->createItem('TARGET-' . $this->suffix());
        $this->database->table('items')->where('item_id', $item_id)->update(['deleted' => 1]);
        $this->assertSame('', $this->items()->get_info_by_id_or_number($barcode, false));
        $this->assertSame(1, (int) $this->items()->get_info_by_id_or_number($barcode, true)->deleted);
        $new_owner = ['item_number' => $barcode];
        $this->assertFalse($this->items()->save_value($new_owner, $target_id, true));
    }

    /**
     * Applies independent stale-form diffs, keeps a competing barcode change, and rolls back a refused batch.
     */
    public function testBarcodeDiffsPreserveStaleAddsAndRollBackOnAnOwnerConflict(): void
    {
        $item_id       = $this->createItem('MAIN-' . $this->suffix());
        $owner_id      = $this->createItem('OWNER-' . $this->suffix());
        $first         = 'EXTRA-A-' . $this->suffix();
        $second        = 'EXTRA-B-' . $this->suffix();
        $owner_barcode = 'EXTRA-OWNED-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$first], []));
        $this->assertNull($this->barcodes()->save_changes_for_item($owner_id, [$owner_barcode], []));

        // These additions stand for two forms opened with the same original list.
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$second], []));
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, ['EXTRA-C-' . $this->suffix()], []));
        $before_conflict = $this->barcodes()->get_for_item($item_id);
        $error           = $this->barcodes()->save_changes_for_item($item_id, [$owner_barcode], [$first]);

        $this->assertNotNull($error);
        $this->assertStringContainsString($owner_barcode, $error);
        $owner_name = (string) $this->database->table('items')->select('name')->where('item_id', $owner_id)->get()->getRow('name');
        $this->assertStringContainsString($owner_name, $error);
        $this->assertSame($before_conflict, $this->barcodes()->get_for_item($item_id));

        // A stale removal only removes a code still belonging to this item.
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [], [$first, $owner_barcode]));
        $this->assertSame($owner_barcode, $this->barcodes()->get_for_item($owner_id)[0]);
        $this->assertNotContains($first, $this->barcodes()->get_for_item($item_id));
        $this->assertNull($this->barcodes()->save_changes_for_item($owner_id, [$first], []));
        $this->assertContains($first, $this->barcodes()->get_for_item($owner_id));
    }

    /**
     * Saves and returns two hundred barcodes newest first and includes them in the stable item audit snapshot.
     */
    public function testTwoHundredBarcodesSaveAndAppearInTheAuditSnapshot(): void
    {
        $item_id  = $this->createItem('MAIN-' . $this->suffix());
        $barcodes = [];

        for ($index = 1; $index <= 200; $index++) {
            $barcodes[] = 'BULK-' . $this->suffix() . '-' . str_pad((string) $index, 3, '0', STR_PAD_LEFT);
        }

        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, $barcodes, []));
        $saved = $this->barcodes()->get_for_item($item_id);
        $this->assertCount(200, $saved);
        $this->assertSame($barcodes[199], $saved[0]);
        $this->assertSame($barcodes[0], $saved[199]);

        $snapshot        = $this->items()->get_item_audit_snapshot($item_id);
        $sorted_barcodes = $barcodes;
        $sorted_snapshot = $snapshot['extra_barcodes'];
        sort($sorted_barcodes, SORT_STRING);
        sort($sorted_snapshot, SORT_STRING);
        $this->assertSame($sorted_barcodes, $sorted_snapshot);
        if ($this->employee_id > 0) {
            $this->assertTrue($this->items()->audit_item_change(null, $item_id, 'create', $this->employee_id));
            $audit = $this->database->table('audit_log')->where('record_type', 'item')->where('record_id', $item_id)->orderBy('audit_id', 'DESC')->get()->getRowArray();
            $this->assertIsArray($audit);
            $this->assertSame($snapshot['extra_barcodes'], json_decode((string) $audit['new_values'], true)['extra_barcodes']);
        }
    }

    /**
     * Records added and removed extra barcodes in separate item audit changes.
     */
    public function testAddingAndRemovingExtraBarcodesCreatesAuditChanges(): void
    {
        if ($this->employee_id < 1) {
            $this->markTestSkipped('The barcode audit test needs an active employee.');
        }

        $item_id = $this->createItem('MAIN-' . $this->suffix());
        $barcode = 'AUDIT-' . $this->suffix();
        $item    = $this->items();
        $before  = $item->get_item_audit_snapshot($item_id);

        $this->assertTrue($this->database->transBegin());
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $this->assertTrue($item->audit_item_change($before, $item_id, 'edit', $this->employee_id));
        $this->assertTrue($this->database->transComplete());

        $added = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->orderBy('audit_id', 'DESC')->get()->getRowArray();
        $this->assertSame([], json_decode((string) $added['old_values'], true)['extra_barcodes']);
        $this->assertSame([$barcode], json_decode((string) $added['new_values'], true)['extra_barcodes']);

        $before = $item->get_item_audit_snapshot($item_id);
        $this->assertTrue($this->database->transBegin());
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [], [$barcode]));
        $this->assertTrue($item->audit_item_change($before, $item_id, 'edit', $this->employee_id));
        $this->assertTrue($this->database->transComplete());

        $removed = $this->database->table('audit_log')->where(['record_type' => 'item', 'record_id' => $item_id])->orderBy('audit_id', 'DESC')->get()->getRowArray();
        $this->assertSame([$barcode], json_decode((string) $removed['old_values'], true)['extra_barcodes']);
        $this->assertSame([], json_decode((string) $removed['new_values'], true)['extra_barcodes']);
    }

    /**
     * Ignores blank diff entries, rejects malformed arrays and duplicate additions, and avoids extra barcodes when generating.
     */
    public function testBadDiffInputAndGeneratedBarcodeChecks(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix());
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [' ', ''], []));
        $this->assertSame([], $this->barcodes()->get_for_item($item_id));
        $this->assertNotNull($this->barcodes()->save_changes_for_item($item_id, [123], []));
        $this->assertNotNull($this->barcodes()->save_changes_for_item($item_id, ['1234567'], []));
        $this->assertNotNull($this->barcodes()->save_changes_for_item($item_id, ['contains space'], []));
        $this->assertSame([], $this->barcodes()->get_for_item($item_id));

        $item_candidate  = $this->offers()->generate_free_barcode('20', 0);
        $offer_candidate = $this->offers()->generate_free_barcode('22', 0);
        $this->assertNotNull($item_candidate);
        $this->assertNotNull($offer_candidate);
        $this->assertNotNull($this->barcodes()->save_changes_for_item($item_id, [$item_candidate, $offer_candidate, $item_candidate], []));
        $this->assertSame([], $this->barcodes()->get_for_item($item_id));

        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$item_candidate, $offer_candidate], []));
        $item_generated  = $this->offers()->generate_free_barcode('20', 0);
        $offer_generated = $this->offers()->generate_free_barcode('22', 0);
        $this->assertNotNull($item_generated);
        $this->assertNotNull($offer_generated);
        $this->assertNotSame($item_candidate, $item_generated);
        $this->assertNotSame($offer_candidate, $offer_generated);
        $this->assertNull($this->offers()->get_barcode_owner((string) $item_generated));
        $this->assertNull($this->offers()->get_barcode_owner((string) $offer_generated));
    }

    /**
     * Rejects shared ownership conflicts from main items, kits, offers, and boxes while naming the extra-barcode owner.
     */
    public function testExtraBarcodeBlocksTheOtherBarcodeOwners(): void
    {
        $owner_id   = $this->createItem('MAIN-' . $this->suffix());
        $other_id   = $this->createItem('OTHER-' . $this->suffix());
        $barcode    = 'SHARED-' . $this->suffix();
        $owner_name = (string) $this->database->table('items')->select('name')->where('item_id', $owner_id)->get()->getRow('name');
        $main_code  = (string) $this->database->table('items')->select('item_number')->where('item_id', $owner_id)->get()->getRow('item_number');
        $main_error = $this->barcodes()->save_changes_for_item($owner_id, [$main_code], []);
        $this->assertNotNull($main_error);
        $this->assertStringContainsString($main_code, $main_error);
        $this->assertNull($this->barcodes()->save_changes_for_item($owner_id, [$barcode], []));

        $owner = $this->offers()->get_barcode_owner($barcode);
        $this->assertSame('item_barcode', $owner['kind']);
        $this->assertSame($owner_name, $owner['name']);
        $other_data = ['item_number' => $barcode];
        $this->assertFalse($this->items()->save_value($other_data, $other_id, true));
        $this->assertNotNull($this->offers()->save_for_item($other_id, [[
            'quantity'     => '3',
            'price'        => '1.00',
            'offer_number' => $barcode,
        ]]));
        $this->assertNotNull((new Item_box())->save_for_item($other_id, [[
            'box_kind'     => 'box',
            'quantity'     => '12',
            'box_cost'     => '1.00',
            'price'        => null,
            'offer_number' => $barcode,
        ]], 89500));

        $kit_id   = $this->createKit();
        $kit_data = ['item_kit_number' => $barcode];
        $this->assertFalse((new Item_kit())->save_value($kit_data, $kit_id));
        $this->assertStringContainsString($owner_name, (string) $this->offers()->get_barcode_validation_error($barcode, [], false, null, true));
    }

    /**
     * Refuses to assign another item's main, ID, offer, box, or kit barcode as an extra barcode.
     */
    public function testExtraBarcodeCannotTakeAnyExistingOwner(): void
    {
        $main_owner_id  = $this->createItem('MAIN-OWNER-' . $this->suffix(), 'Main owner ' . $this->suffix());
        $offer_owner_id = $this->createItem('OFFER-OWNER-' . $this->suffix(), 'Offer owner ' . $this->suffix());
        $box_owner_id   = $this->createItem('BOX-OWNER-' . $this->suffix(), 'Box owner ' . $this->suffix());
        $target_id      = $this->createItem('EXTRA-TARGET-' . $this->suffix(), 'Extra target ' . $this->suffix());

        $offer_code = 'OFFER-CODE-' . $this->suffix();
        $this->assertNull($this->offers()->save_for_item($offer_owner_id, [[
            'quantity'     => '3',
            'price'        => '1.00',
            'offer_number' => $offer_code,
        ]]));

        $box_code = 'BOX-CODE-' . $this->suffix();
        $this->assertNull((new Item_box())->save_for_item($box_owner_id, [[
            'box_kind'     => 'box',
            'quantity'     => '12',
            'box_cost'     => '1.00',
            'price'        => null,
            'offer_number' => $box_code,
        ]], 89500));

        $kit_id   = $this->createKit();
        $kit_code = 'KIT-CODE-' . $this->suffix();
        $kit_data = ['name' => 'Extra barcode kit owner', 'description' => '', 'item_kit_number' => $kit_code];
        $this->assertTrue((new Item_kit())->save_value($kit_data, $kit_id));

        $conflicts = [
            (string) $this->database->table('items')->select('item_number')->where('item_id', $main_owner_id)->get()->getRow('item_number') => 'Main owner',
            str_pad((string) $main_owner_id, 8, '0', STR_PAD_LEFT)                                                                          => 'Main owner',
            $offer_code                                                                                                                     => (string) $this->database->table('items')->select('name')->where('item_id', $offer_owner_id)->get()->getRow('name'),
            $box_code                                                                                                                       => (string) $this->database->table('items')->select('name')->where('item_id', $box_owner_id)->get()->getRow('name'),
            $kit_code                                                                                                                       => 'Extra barcode kit owner',
        ];

        foreach ($conflicts as $barcode => $owner_name) {
            $error = $this->barcodes()->save_changes_for_item($target_id, [$barcode], []);

            $this->assertNotNull($error, $barcode);
            $this->assertStringContainsString($barcode, $error);
            $this->assertStringContainsString($owner_name, $error);
            $this->assertSame([], $this->barcodes()->get_for_item($target_id));
        }
    }

    /**
     * Allows exactly one of two database connections to claim the same code as a main or extra item barcode.
     */
    public function testConcurrentMainAndExtraBarcodeSavesHaveOneOwner(): void
    {
        $main_item_id  = $this->createItem();
        $extra_item_id = $this->createItem();
        $barcode       = 'RACE-' . $this->suffix();
        $results       = $this->runConcurrentBarcodeSaves([
            ['operation' => 'main', 'item_id' => $main_item_id, 'barcode' => $barcode, 'hold_transaction' => true],
            ['operation' => 'extra', 'item_id' => $extra_item_id, 'barcode' => $barcode, 'wait_for_claim' => true],
        ]);

        $winner = (string) $this->database->table('items')->select('name')->where('item_id', $main_item_id)->get()->getRow('name');
        $this->assertStringContainsString($winner, $results[1]['message']);
        $this->assertCount(1, array_filter($results, static fn (array $result): bool => $result['success'] === true));
        $this->assertNotNull($this->offers()->get_barcode_owner($barcode));
    }

    /**
     * Allows exactly one of two database connections to claim the same code as an extra barcode or a kit barcode.
     */
    public function testConcurrentExtraAndKitBarcodeSavesHaveOneOwner(): void
    {
        $extra_item_id = $this->createItem();
        $kit_id        = $this->createKit();
        $barcode       = 'RACE-KIT-' . $this->suffix();
        $results       = $this->runConcurrentBarcodeSaves([
            ['operation' => 'extra', 'item_id' => $extra_item_id, 'barcode' => $barcode, 'hold_transaction' => true],
            ['operation' => 'kit', 'item_kit_id' => $kit_id, 'barcode' => $barcode, 'wait_for_claim' => true],
        ]);

        $this->assertCount(1, array_filter($results, static fn (array $result): bool => $result['success'] === true));
        $this->assertNotNull($this->offers()->get_barcode_owner($barcode));
    }

    /**
     * Allows exactly one of two database connections to claim the same code as an extra barcode.
     */
    public function testConcurrentExtraBarcodeSavesHaveOneOwner(): void
    {
        $first   = $this->createItem();
        $second  = $this->createItem();
        $barcode = 'RACE-EXTRA-' . $this->suffix();
        $results = $this->runConcurrentBarcodeSaves([
            ['operation' => 'extra', 'item_id' => $first, 'barcode' => $barcode, 'hold_transaction' => true],
            ['operation' => 'extra', 'item_id' => $second, 'barcode' => $barcode, 'wait_for_claim' => true],
        ]);

        $winner = (string) $this->database->table('items')->select('name')->where('item_id', $first)->get()->getRow('name');
        $this->assertStringContainsString($winner, $results[1]['message']);
        $this->assertCount(1, array_filter($results, static fn (array $result): bool => $result['success'] === true));
    }

    /**
     * Releases an extra barcode for the item's own box within the same transaction.
     */
    public function testRemovedExtraBarcodeCanBecomeItsOwnBoxBarcodeInOneTransaction(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix());
        $barcode = 'MOVE-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->assertTrue($this->database->transBegin());

        $error = $this->barcodes()->save_changes_for_item($item_id, [], [$barcode]);
        $this->assertNull($error);
        $box_error = (new Item_box())->save_for_item($item_id, [[
            'box_kind'     => 'box',
            'quantity'     => '12',
            'box_cost'     => '1.00',
            'price'        => null,
            'offer_number' => $barcode,
        ]], 89500);

        if ($box_error !== null) {
            $this->database->transRollback();
        } else {
            $this->database->transCommit();
        }

        $this->assertNull($box_error);
        $this->assertSame([], $this->barcodes()->get_for_item($item_id));
        $this->assertSame($item_id, (int) (new Item_box())->get_by_number($barcode)['item_id']);
    }

    /**
     * Makes an extra barcode appear once in the item, stock, receiving, and saved-box suggestion lists.
     */
    public function testExtraBarcodeSuggestionsIncludeTheMatchingCodeOnlyOnce(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix(), 'Tea bag ' . $this->suffix(), HAS_STOCK);
        $barcode = 'SUGGEST-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $this->assertNull((new Item_box())->save_for_item($item_id, [[
            'box_kind'     => 'box',
            'quantity'     => '12',
            'box_cost'     => '1.00',
            'price'        => null,
            'offer_number' => 'BOX-' . $this->suffix(),
        ]], 89500));

        $suggestions = $this->items()->get_search_suggestions($barcode);
        $stock       = $this->items()->get_stock_search_suggestions($barcode, ['is_deleted' => false, 'search_custom' => false], true);
        $receiving   = $this->items()->get_receiving_box_item_suggestions($barcode);
        $boxes       = (new Item_box())->get_search_suggestions($barcode);

        foreach ([$suggestions, $stock, $receiving] as $list) {
            $matches = array_values(array_filter($list, static fn (array $row): bool => (int) ($row['value'] ?? 0) === $item_id));
            $this->assertCount(1, $matches);
            $this->assertStringContainsString($barcode, $matches[0]['label']);
        }
        $this->assertCount(1, $boxes);
        $this->assertSame('box', $boxes[0]['kind']);

        $name_match_id = $this->createItem('MAIN-' . $this->suffix(), 'Name includes ' . $barcode, HAS_STOCK);
        $name_matches  = $this->items()->get_search_suggestions($barcode);
        $name_rows     = array_values(array_filter($name_matches, static fn (array $row): bool => (int) ($row['value'] ?? 0) === $name_match_id));
        $this->assertCount(1, $name_rows);
    }

    /**
     * Finds a matching extra barcode in the Items page search and its distinct item count.
     */
    public function testItemsSearchAndCountMatchExtraBarcodeWithoutDuplicatingRows(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix(), 'Search item ' . $this->suffix(), HAS_STOCK);
        $barcode = 'LIST-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($location === null || $this->employee_id < 1) {
            $this->markTestSkipped('The item search test needs an active stock location and employee.');
        }
        $this->database->table('inventory')->insert([
            'trans_date'      => date('Y-m-d H:i:s'),
            'trans_items'     => $item_id,
            'trans_user'      => $this->employee_id,
            'trans_location'  => (int) $location->location_id,
            'trans_comment'   => 'extra barcode test',
            'trans_inventory' => 0,
        ]);
        $filters = [
            'stock_location_id' => NEW_ENTRY,
            'start_date'        => date('Y-m-d'),
            'end_date'          => date('Y-m-d'),
            'definition_ids'    => [],
            'search_custom'     => false,
            'is_deleted'        => 0,
            'empty_upc'         => false,
            'low_inventory'     => false,
            'is_serialized'     => false,
            'no_description'    => false,
            'temporary'         => false,
        ];

        $rows = $this->items()->search($barcode, $filters)->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame($item_id, (int) $rows[0]['item_id']);
        $this->assertSame(1, (int) $this->items()->get_found_rows($barcode, $filters));
        config(OSPOS::class)->settings['till_layout'] = 'restaurant';
        $this->assertSame(0, (int) $this->items()->get_found_rows($barcode, $filters));
        config(OSPOS::class)->settings['till_layout'] = 'shop';
    }

    /**
     * Runs the barcode table migration down and up with data while proving item and sale rows survive.
     */
    public function testBarcodeMigrationDownAndUpLeavesItemsAndSalesUntouched(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix());
        $barcode = 'MIGRATION-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $this->database->table('sales')->insert(['employee_id' => $this->employee_id, 'comment' => 'Barcode migration preservation test']);
        $sale_id          = (int) $this->database->insertID();
        $this->sale_ids[] = $sale_id;
        $this->database->table('sales_items')->insert([
            'sale_id'            => $sale_id,
            'item_id'            => $item_id,
            'line'               => 1,
            'quantity_purchased' => '1.000',
            'item_cost_price'    => '1.00',
            'item_unit_price'    => '2.00',
            'item_location'      => 1,
        ]);
        $sale_lines_before = $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getResultArray();
        $saved_barcodes    = $this->database->table('item_barcodes')->orderBy('barcode_id')->get()->getResultArray();
        $item_count        = $this->database->table('items')->countAllResults();
        $sale_count        = $this->database->table('sales')->countAllResults();
        $items_before      = $this->database->table('items')->orderBy('item_id')->get()->getResultArray();
        $sales_before      = $this->database->table('sales')->orderBy('sale_id')->get()->getResultArray();

        try {
            $this->migration()->down();
            $this->assertFalse($this->database->tableExists('item_barcodes'));
            $this->assertSame($item_count, $this->database->table('items')->countAllResults());
            $this->assertSame($sale_count, $this->database->table('sales')->countAllResults());
            $this->assertSame($items_before, $this->database->table('items')->orderBy('item_id')->get()->getResultArray());
            $this->assertSame($sales_before, $this->database->table('sales')->orderBy('sale_id')->get()->getResultArray());
            $this->assertSame($sale_lines_before, $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getResultArray());

            $this->migration()->up();
            $this->assertSame([], $this->database->table('item_barcodes')->get()->getResultArray());
            if ($saved_barcodes !== []) {
                $this->database->table('item_barcodes')->insertBatch($saved_barcodes);
            }
            $this->assertSame($item_count, $this->database->table('items')->countAllResults());
            $this->assertSame($sale_count, $this->database->table('sales')->countAllResults());
            $this->assertSame($items_before, $this->database->table('items')->orderBy('item_id')->get()->getResultArray());
            $this->assertSame($sales_before, $this->database->table('sales')->orderBy('sale_id')->get()->getResultArray());
            $this->assertSame($sale_lines_before, $this->database->table('sales_items')->where('sale_id', $sale_id)->get()->getResultArray());
            $this->assertSame($saved_barcodes, $this->database->table('item_barcodes')->orderBy('barcode_id')->get()->getResultArray());
        } finally {
            if (! $this->database->tableExists('item_barcodes')) {
                $this->migration()->up();
            }
            $this->database->table('item_barcodes')->truncate();
            if ($saved_barcodes !== []) {
                $this->database->table('item_barcodes')->insertBatch($saved_barcodes);
            }
        }
    }

    /**
     * Makes the shop till merge an extra-barcode scan with the main-barcode cart line.
     */
    public function testExtraBarcodeScanJoinsTheMainItemCartLine(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix(), null, HAS_STOCK);
        $barcode = 'CART-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($location === null) {
            $this->markTestSkipped('The item cart test needs an active stock location.');
        }

        $sale = new Sale_lib();
        $sale->empty_cart();
        $sale->set_sale_location((int) $location->location_id);
        $discount_one = '0';
        $discount_two = '0';
        $main_barcode = (string) $this->database->table('items')->select('item_number')->where('item_id', $item_id)->get()->getRow('item_number');
        $main_scan    = $main_barcode;
        $extra_scan   = $barcode;

        $this->assertTrue($sale->add_item($main_scan, (int) $location->location_id, '1', $discount_one, PERCENT));
        $this->assertTrue($sale->add_item($extra_scan, (int) $location->location_id, '1', $discount_two, PERCENT));
        $cart = $sale->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame($item_id, (int) reset($cart)['item_id']);
        $this->assertSame(2.0, (float) reset($cart)['quantity']);
        $this->assertSame($main_barcode, (string) reset($cart)['item_number']);
        $this->database->table('item_quantities')->insert([
            'item_id'     => $item_id,
            'location_id' => (int) $location->location_id,
            'quantity'    => '1.000',
        ]);
        $this->assertSame(lang('Sales.quantity_less_than_zero'), $sale->out_of_stock((int) $extra_scan, (int) $location->location_id));
        $sale->empty_cart();
    }

    /**
     * Adds an extra barcode through a receiving cart as the same item's single-piece unit.
     */
    public function testExtraBarcodeAddsOneReceivingPiece(): void
    {
        $item_id = $this->createItem('MAIN-' . $this->suffix());
        $barcode = 'RECEIVE-' . $this->suffix();
        $this->assertNull($this->barcodes()->save_changes_for_item($item_id, [$barcode], []));
        $location = $this->database->table('stock_locations')->select('location_id')->where('deleted', 0)->orderBy('location_id')->get()->getRow();
        if ($location === null) {
            $this->markTestSkipped('The receiving barcode test needs an active stock location.');
        }

        $receiving = new Receiving_lib();
        $receiving->empty_cart();
        $receiving->set_mode('receive');
        $receiving->set_stock_source((int) $location->location_id);
        $this->assertTrue($receiving->add_item($barcode, 1, (int) $location->location_id));
        $cart = $receiving->get_cart();
        $this->assertCount(1, $cart);
        $this->assertSame($item_id, (int) reset($cart)['item_id']);
        $this->assertSame(1.0, (float) reset($cart)['quantity']);
        $receiving->empty_cart();
    }

    /**
     * Creates one item with the fields needed by real item barcode and lookup code.
     */
    private function createItem(?string $item_number = null, ?string $name = null, int $stock_type = HAS_NO_STOCK): int
    {
        $item_data = [
            'name'                  => $name ?? ('Barcode item ' . $this->suffix()),
            'category'              => 'Test',
            'supplier_id'           => null,
            'item_number'           => $item_number,
            'description'           => '',
            'cost_price'            => '0.20',
            'unit_price'            => '0.45',
            'reorder_level'         => 0,
            'receiving_quantity'    => 1,
            'allow_alt_description' => 0,
            'is_serialized'         => 0,
            'deleted'               => 0,
            'stock_type'            => $stock_type,
            'item_type'             => ITEM,
            'tax_category_id'       => null,
            'taxable'               => 0,
            'tax_exemption_reason'  => 'exempt',
            'pic_filename'          => '',
            'qty_per_pack'          => 1,
            'pack_name'             => 'Each',
            'low_sell_item_id'      => 0,
            'hsn_code'              => '',
        ];
        if (! $this->items()->save_value($item_data, NEW_ENTRY, true)) {
            throw new RuntimeException('Unable to create an item barcode fixture.');
        }

        $item_id          = (int) $item_data['item_id'];
        $this->item_ids[] = $item_id;

        return $item_id;
    }

    /**
     * Creates a saved item kit with an empty barcode for owner-conflict tests.
     */
    private function createKit(): int
    {
        $this->database->table('item_kits')->insert(['name' => 'Barcode test kit ' . $this->suffix(), 'description' => '', 'item_kit_number' => null]);
        $kit_id               = (int) $this->database->insertID();
        $this->item_kit_ids[] = $kit_id;

        return $kit_id;
    }

    /**
     * Starts independent worker connections together and returns their saved ownership results.
     *
     * @param list<array<string, bool|int|string>> $tasks
     *
     * @return list<array{success: bool}>
     */
    private function runConcurrentBarcodeSaves(array $tasks): array
    {
        $launch_lock = 'ospos_barcode_go_' . bin2hex(random_bytes(8));
        $claim_lock  = $launch_lock . '_claimed';
        $ready_locks = [];
        $processes   = [];
        $this->assertSame(1, (int) $this->database->query('SELECT GET_LOCK(?, 0) AS acquired', [$launch_lock])->getRow()->acquired);

        foreach ($tasks as $index => $task) {
            $ready_lock          = $launch_lock . '_r' . $index;
            $ready_locks[$index] = $ready_lock;
            $task['launch_lock'] = $launch_lock;
            $task['ready_lock']  = $ready_lock;
            $task['claim_lock']  = $claim_lock;
            $command             = [PHP_BINARY, TESTPATH . '_support/ItemBarcodeWorker.php', base64_encode(json_encode($task, JSON_THROW_ON_ERROR))];
            $pipes               = [];
            $process             = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOTPATH);
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start an item barcode worker.');
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $processes[] = ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'done' => false];
        }

        $deadline = microtime(true) + 20;

        do {
            $ready_count = 0;

            foreach ($ready_locks as $ready_lock) {
                $ready_count += $this->database->query('SELECT IS_USED_LOCK(?) AS owner', [$ready_lock])->getRow()->owner === null ? 0 : 1;
            }
            if ($ready_count === count($tasks)) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->database->query('SELECT RELEASE_LOCK(?)', [$launch_lock]);
        $all_workers_ready = $ready_count === count($tasks);
        $deadline          = microtime(true) + 30;

        do {
            $remaining = 0;

            foreach ($processes as &$entry) {
                $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);
                $entry['stderr'] .= stream_get_contents($entry['pipes'][2]);
                if (! $entry['done']) {
                    $status        = proc_get_status($entry['process']);
                    $entry['done'] = ! $status['running'];
                }
                $remaining += $entry['done'] ? 0 : 1;
            }
            unset($entry);
            if ($remaining === 0) {
                break;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $results = [];

        foreach ($processes as $entry) {
            $entry['stdout'] .= stream_get_contents($entry['pipes'][1]);

            foreach ([1, 2] as $pipe_id) {
                fclose($entry['pipes'][$pipe_id]);
            }
            proc_close($entry['process']);
            $this->assertStringContainsString('RESULT:', $entry['stdout'], $entry['stderr']);
            preg_match('/RESULT:(\{[^\n]+\})/', $entry['stdout'], $matches);
            $decoded = json_decode($matches[1] ?? '', true);
            $this->assertIsArray($decoded, $entry['stdout'] . $entry['stderr']);
            $this->assertArrayNotHasKey('error', $decoded, $entry['stderr']);
            $results[] = ['success' => (bool) ($decoded['success'] ?? false), 'message' => (string) ($decoded['message'] ?? '')];
        }

        $this->assertTrue($all_workers_ready, 'Every barcode worker must reach the launch barrier.');
        $barcode = (string) ($tasks[0]['barcode'] ?? '');
        $owners  = $this->database->table('items')->where('item_number', $barcode)->countAllResults()
            + $this->database->table('item_barcodes')->where('barcode', $barcode)->countAllResults()
            + $this->database->table('item_offers')->where('offer_number', $barcode)->where('deleted', 0)->countAllResults()
            + $this->database->table('item_kits')->where('item_kit_number', $barcode)->countAllResults();
        $this->assertSame(1, $owners, 'The shared barcode must have exactly one persisted owner.');

        return $results;
    }

    /**
     * Returns the item model connected to the application database.
     */
    private function items(): Item
    {
        return new Item();
    }

    /**
     * Returns the extra barcode model connected to the application database.
     */
    private function barcodes(): Item_barcode
    {
        return new Item_barcode();
    }

    /**
     * Returns the offer model used for shared barcode ownership checks.
     */
    private function offers(): Item_offer
    {
        return new Item_offer();
    }

    /**
     * Returns the idempotent extra item barcode migration.
     */
    private function migration(): Migration_item_barcodes
    {
        return new Migration_item_barcodes(Database::forge('tests'));
    }

    /**
     * Returns the idempotent item offer migration required by shared barcode checks.
     */
    private function offersMigration(): Migration_item_offers
    {
        return new Migration_item_offers(Database::forge('tests'));
    }

    /**
     * Returns the idempotent quick offer migration required by the current item offer model.
     */
    private function quickOffersMigration(): Migration_item_offers_show_in_quick
    {
        return new Migration_item_offers_show_in_quick(Database::forge('tests'));
    }

    /**
     * Returns the idempotent saved box migration required by shared barcode checks.
     */
    private function boxesMigration(): Migration_item_boxes
    {
        return new Migration_item_boxes(Database::forge('tests'));
    }

    /**
     * Generates a short random test suffix for names and barcodes.
     */
    private function suffix(): string
    {
        return bin2hex(random_bytes(5));
    }
}
