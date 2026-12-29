<?php

namespace App\Models;

use App\Libraries\Token_lib;
use CodeIgniter\Model;

class Item_offer extends Model
{
    protected $table            = 'item_offers';
    protected $primaryKey       = 'offer_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = ['item_id', 'quantity', 'price', 'offer_number', 'show_in_quick', 'deleted'];

    /**
     * Returns only active offer rows for an item.
     *
     * @return list<array<string, mixed>>
     */
    public function get_for_item(int $item_id): array
    {
        return $this->db->table('item_offers')->where('item_id', $item_id)->where('box_kind', null)->where('deleted', 0)->orderBy('offer_id')->get()->getResultArray();
    }

    /**
     * Returns live offer barcodes for the receiving item picker.
     *
     * @return list<array{value: string, label: string, kind: string}>
     */
    public function get_receiving_search_suggestions(string $search): array
    {
        $rows = $this->db->table('item_offers AS offers')
            ->select('offers.offer_number, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'inner')
            ->where('offers.box_kind', null)
            ->where('offers.deleted', 0)
            ->where('items.deleted', 0)
            ->where('items.item_type', ITEM)
            ->where('items.is_serialized', 0)
            ->where('items.stock_type', HAS_STOCK)
            ->like('offers.offer_number', $search)
            ->orderBy('items.name', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'value' => (string) $row['offer_number'],
            'label' => (string) $row['name'] . ' · ' . lang('Items.offer_title') . ' · ' . (string) $row['offer_number'],
            'kind'  => 'offer',
        ], $rows);
    }

    /**
     * Returns the offers ticked for the shop till's quick window, for live standard, non-serialized items.
     *
     * @return list<array<string, mixed>>
     */
    public function get_quick_offers(): array
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.offer_number, offers.quantity, offers.price, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'inner')
            ->where('offers.deleted', 0)
            ->where('offers.box_kind', null)
            ->where('offers.show_in_quick', 1)
            ->where('items.deleted', 0)
            ->where('items.item_type', ITEM)
            ->where('items.is_serialized', 0)
            ->orderBy('items.name', 'ASC')
            ->orderBy('offers.quantity', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * Returns a live offer for till scanning without returning saved boxes.
     */
    public function get_live_offer(string $offer_number): ?object
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, items.name, items.deleted AS item_deleted')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $offer_number)
            ->where('offers.box_kind', null)
            ->where('offers.deleted', 0)
            ->get()->getRow();
    }

    /**
     * Returns the active owner that reserves a barcode, including extra item barcodes.
     */
    public function get_live_extra_barcode(string $barcode): ?object
    {
        $extra = $this->getRow($this->db->table('item_offers AS extra')
            ->select('extra.offer_id, extra.item_id, extra.box_kind, extra.offer_number, items.name, extra.deleted')
            ->join('items', 'items.item_id = extra.item_id', 'left')
            ->where('extra.offer_number', $barcode)
            ->where('extra.deleted', 0));
        if ($extra !== null) {
            return (object) $extra;
        }

        $item_barcode = model(Item_barcode::class)->get_owner($barcode);
        if ($item_barcode === null) {
            return null;
        }

        return (object) [
            'offer_id'     => null,
            'item_id'      => (int) $item_barcode->item_id,
            'box_kind'     => null,
            'offer_number' => (string) $item_barcode->barcode,
            'name'         => (string) ($item_barcode->name ?? ''),
            'deleted'      => 0,
        ];
    }

    /**
     * Returns a saved offer by barcode, including removed rows for the item form's checks.
     */
    public function get_offer_by_number(string $offer_number): ?object
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, offers.deleted AS offer_deleted, items.name, items.deleted AS item_deleted, items.item_type, items.is_serialized')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $offer_number)
            ->where('offers.box_kind', null)
            ->get()->getRow();
    }

    /**
     * Returns an offer's saved selling price for an item.
     */
    public function get_price_for_item(int $offer_id, int $item_id): ?string
    {
        $row = $this->db->table('item_offers')->select('price')->where('offer_id', $offer_id)->where('item_id', $item_id)->where('box_kind', null)->get()->getRow();

        return $row === null ? null : (string) $row->price;
    }

    /**
     * Returns label details only for a live offer.
     */
    public function get_label_info(int $offer_id): ?array
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'inner')
            ->where('offers.offer_id', $offer_id)
            ->where('offers.box_kind', null)
            ->where('offers.deleted', 0)
            ->get()->getRowArray();
    }

    /**
     * Returns the human-readable owner of a barcode, including deleted items and extra item barcodes.
     */
    public function get_barcode_owner(string $barcode): ?array
    {
        $item = $this->getRow($this->db->table('items')->select('item_id, name')->where('item_number', $barcode));
        if ($item !== null) {
            return ['kind' => 'item', 'id' => (int) $item['item_id'], 'name' => (string) $item['name']];
        }

        if (ctype_digit($barcode)) {
            $item = $this->getRow($this->db->table('items')->select('item_id, name')->where('item_id', (int) $barcode));
            if ($item !== null) {
                return ['kind' => 'item_id', 'id' => (int) $item['item_id'], 'name' => (string) $item['name']];
            }
        }

        $kit = $this->getRow($this->db->table('item_kits')->select('item_kit_id, name')->where('item_kit_number', $barcode));
        if ($kit !== null) {
            return ['kind' => 'kit', 'id' => (int) $kit['item_kit_id'], 'name' => (string) $kit['name']];
        }

        $builder = $this->db->table('item_offers AS offers')->select('offers.offer_id, offers.item_id, offers.box_kind, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $barcode)->where('offers.deleted', 0);
        $offer = $this->getRow($builder);
        if ($offer !== null) {
            return [
                'kind' => $offer['box_kind'] === null ? 'offer' : 'box',
                'id'   => (int) $offer['offer_id'],
                'name' => (string) ($offer['name'] ?? ''),
            ];
        }

        $item_barcode = $this->getRow($this->db->table('item_barcodes AS extra')
            ->select('extra.barcode_id, extra.item_id, items.name')
            ->join('items', 'items.item_id = extra.item_id', 'left')
            ->where('extra.barcode', $barcode));
        if ($item_barcode !== null) {
            return ['kind' => 'item_barcode', 'id' => (int) $item_barcode['item_id'], 'name' => (string) ($item_barcode['name'] ?? '')];
        }

        return null;
    }

    /**
     * Returns the error for a barcode with refused characters, too few digits, or a price or weight format, without checking its owner.
     */
    public function get_barcode_format_error(string $barcode, bool $barcode_required = false): ?string
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,255}$/D', $barcode) !== 1) {
            return lang($barcode_required ? 'Items.box_barcode_error' : 'Items.offer_barcode_error');
        }
        if (ctype_digit($barcode) && strlen($barcode) < 8) {
            return lang('Items.offer_barcode_short');
        }
        if (! $this->is_barcode_parse_stable($barcode)) {
            return lang('Items.offer_barcode_format');
        }

        return null;
    }

    /**
     * Returns the shared validation error for a barcode that is invalid, duplicated, or already owned.
     *
     * @param array<string, bool> $seen_barcodes            Barcodes already validated in the current item form.
     * @param bool                $barcode_required         Whether the barcode must be present rather than generated.
     * @param int|null            $allow_item_barcode_owner Allow this item's existing extra barcode to remain.
     * @param bool                $extra_item_context       Use item-list wording for a duplicate extra barcode.
     */
    public function get_barcode_validation_error(string $barcode, array $seen_barcodes = [], bool $barcode_required = false, ?int $allow_item_barcode_owner = null, bool $extra_item_context = false): ?string
    {
        $format_error = $this->get_barcode_format_error($barcode, $barcode_required);
        if ($format_error !== null) {
            return $format_error;
        }
        if (isset($seen_barcodes[strtolower($barcode)])) {
            return lang('Items.offer_barcode_duplicate');
        }

        $owner = $this->get_barcode_owner($barcode);
        if ($owner !== null) {
            if ($allow_item_barcode_owner !== null && $owner['kind'] === 'item_barcode' && $owner['id'] === $allow_item_barcode_owner) {
                return null;
            }

            return lang($extra_item_context ? 'Items.extra_barcode_taken' : 'Items.offer_barcode_taken', [$owner['name']]);
        }

        return null;
    }

    public function is_barcode_parse_stable(string $barcode): bool
    {
        $quantity = null;
        $price    = null;
        $parsed   = $barcode;
        (new Token_lib())->parse_barcode($quantity, $price, $parsed);

        return $parsed === $barcode;
    }

    /**
     * Reads a barcode owner without locking its item row.
     *
     * @param object $builder A query builder for one ownership table.
     *
     * @return array<string, mixed>|null
     */
    private function getRow($builder): ?array
    {
        return $builder->get()->getRowArray();
    }

    public function generate_offer_number(): ?string
    {
        return $this->generate_free_barcode('22');
    }

    /**
     * Generates a free EAN-13 barcode with the requested prefix, optionally starting at a supplied counter.
     */
    public function generate_free_barcode(string $prefix, ?int $starting_counter = null): ?string
    {
        if (preg_match('/^\d{2}$/', $prefix) !== 1) {
            return null;
        }

        $counter = $starting_counter ?? random_int(0, 9999999999);

        for ($attempt = 0; $attempt < 10000; $attempt++) {
            $digits = $prefix . str_pad((string) (($counter + $attempt) % 10000000000), 10, '0', STR_PAD_LEFT);
            $sum    = 0;

            for ($position = 0; $position < 12; $position++) {
                $sum += (int) $digits[$position] * ($position % 2 === 0 ? 1 : 3);
            }
            $barcode = $digits . (string) ((10 - ($sum % 10)) % 10);

            if ($this->is_barcode_parse_stable($barcode) && $this->get_barcode_owner($barcode) === null) {
                return $barcode;
            }
        }

        return null;
    }

    /**
     * Saves the complete set of offers for an item. The caller owns the surrounding item transaction.
     * Each row must have quantity, dollar price, barcode and an optional offer_id.
     */
    public function save_for_item(int $item_id, array $offers, ?array &$generated = null): ?string
    {
        $generated        = [];
        $generated_offers = [];
        $existing         = $this->db->table('item_offers')->where('item_id', $item_id)->where('box_kind', null)->get()->getResultArray();
        $owned            = array_column($existing, null, 'offer_id');
        $posted_ids       = [];
        $barcodes         = [];

        // Free this item's own barcodes first, so one save can move a barcode between its offers.
        // The caller rolls the transaction back when an error is returned.
        $this->db->table('item_offers')->where('item_id', $item_id)->where('box_kind', null)->where('deleted', 0)->update(['deleted' => 1]);

        foreach ($offers as $index => &$offer) {
            $row_number = (int) ($offer['_row_number'] ?? ($index + 1));
            $quantity   = $offer['quantity'] ?? null;
            $price      = $offer['price'] ?? null;
            $barcode    = (string) ($offer['offer_number'] ?? '');
            $offer_id   = empty($offer['offer_id']) ? null : (int) $offer['offer_id'];

            if (! is_numeric($quantity) || (float) $quantity < 2 || floor((float) $quantity) !== (float) $quantity) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_quantity_error')]);
            }
            if (! is_numeric($price) || (float) $price <= 0) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_price_error')]);
            }
            if ($offer_id !== null && ! isset($owned[$offer_id])) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_id_error')]);
            }
            if ($offer_id !== null && isset($posted_ids[$offer_id])) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_id_error')]);
            }
            if ($offer_id !== null) {
                $posted_ids[$offer_id] = true;
            }
            if ($barcode === '') {
                $barcode = $this->generate_offer_number();
                if ($barcode === null) {
                    return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_format')]);
                }
                $generated_offers[] = [
                    'quantity' => (string) $quantity,
                    'price'    => (string) $price,
                    'barcode'  => $barcode,
                ];
            }
            $barcode_error = $this->get_barcode_validation_error($barcode, $barcodes);
            if ($barcode_error !== null) {
                return lang('Items.offer_row_error', [$row_number, $barcode_error]);
            }
            $barcodes[strtolower($barcode)] = true;

            $reusable              = $this->db->table('item_offers')->where('offer_number', $barcode)->where('deleted', 1)->get()->getRowArray();
            $offer['_save_id']     = $reusable['offer_id'] ?? null;
            $offer['_row_number']  = $row_number;
            $offer['offer_number'] = $barcode;
        }
        unset($offer);

        foreach ($offers as $offer) {
            $row_number = (int) ($offer['_row_number'] ?? 1);
            $data       = [
                'item_id'       => $item_id,
                'box_kind'      => null,
                'quantity'      => $offer['quantity'],
                'price'         => $offer['price'],
                'box_cost'      => null,
                'offer_number'  => $offer['offer_number'],
                'show_in_quick' => (int) ($offer['show_in_quick'] ?? 0),
                'deleted'       => 0,
            ];
            if ($offer['_save_id'] !== null) {
                // Another save may have taken this removed barcode a moment ago.
                if (! $this->db->table('item_offers')->where('offer_id', (int) $offer['_save_id'])->where('deleted', 1)->update($data) || $this->db->affectedRows() !== 1) {
                    return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_duplicate')]);
                }
            } else {
                if (! $this->db->table('item_offers')->insert($data)) {
                    return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_duplicate')]);
                }
            }
        }

        $generated = $generated_offers;

        return null;
    }
}
