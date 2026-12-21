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
     * @return list<array<string, mixed>>
     */
    public function get_for_item(int $item_id): array
    {
        return $this->db->table('item_offers')->where('item_id', $item_id)->where('deleted', 0)->orderBy('offer_id')->get()->getResultArray();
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
            ->where('offers.show_in_quick', 1)
            ->where('items.deleted', 0)
            ->where('items.item_type', ITEM)
            ->where('items.is_serialized', 0)
            ->orderBy('items.name', 'ASC')
            ->orderBy('offers.quantity', 'ASC')
            ->get()->getResultArray();
    }

    public function get_live_offer(string $offer_number): ?object
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, items.name, items.deleted AS item_deleted')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $offer_number)
            ->where('offers.deleted', 0)
            ->get()->getRow();
    }

    public function get_offer_by_number(string $offer_number): ?object
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, offers.deleted AS offer_deleted, items.name, items.deleted AS item_deleted, items.item_type, items.is_serialized')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $offer_number)
            ->get()->getRow();
    }

    public function get_price_for_item(int $offer_id, int $item_id): ?string
    {
        $row = $this->db->table('item_offers')->select('price')->where('offer_id', $offer_id)->where('item_id', $item_id)->get()->getRow();

        return $row === null ? null : (string) $row->price;
    }

    public function get_label_info(int $offer_id): ?array
    {
        return $this->db->table('item_offers AS offers')
            ->select('offers.offer_id, offers.item_id, offers.quantity, offers.price, offers.offer_number, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'inner')
            ->where('offers.offer_id', $offer_id)
            ->where('offers.deleted', 0)
            ->get()->getRowArray();
    }

    /**
     * Returns a human readable owner of a barcode, including deleted items.
     */
    public function get_barcode_owner(string $barcode): ?array
    {
        $item = $this->db->table('items')->select('item_id, name')->where('item_number', $barcode)->get()->getRowArray();
        if ($item !== null) {
            return ['kind' => 'item', 'id' => (int) $item['item_id'], 'name' => (string) $item['name']];
        }

        if (ctype_digit($barcode)) {
            $item = $this->db->table('items')->select('item_id, name')->where('item_id', (int) $barcode)->get()->getRowArray();
            if ($item !== null) {
                return ['kind' => 'item_id', 'id' => (int) $item['item_id'], 'name' => (string) $item['name']];
            }
        }

        $kit = $this->db->table('item_kits')->select('item_kit_id, name')->where('item_kit_number', $barcode)->get()->getRowArray();
        if ($kit !== null) {
            return ['kind' => 'kit', 'id' => (int) $kit['item_kit_id'], 'name' => (string) $kit['name']];
        }

        $builder = $this->db->table('item_offers AS offers')->select('offers.offer_id, offers.item_id, items.name')
            ->join('items', 'items.item_id = offers.item_id', 'left')
            ->where('offers.offer_number', $barcode)->where('offers.deleted', 0);
        $offer = $builder->get()->getRowArray();
        if ($offer !== null) {
            return ['kind' => 'offer', 'id' => (int) $offer['offer_id'], 'name' => (string) ($offer['name'] ?? '')];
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

    public function generate_offer_number(): ?string
    {
        return $this->generate_free_barcode('22');
    }

    /**
     * Generates an EAN-13 barcode with the requested two-digit prefix when it has no owner.
     */
    public function generate_free_barcode(string $prefix): ?string
    {
        if (preg_match('/^\d{2}$/', $prefix) !== 1) {
            return null;
        }

        $counter = random_int(0, 9999999999);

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
        $existing         = $this->db->table('item_offers')->where('item_id', $item_id)->get()->getResultArray();
        $owned            = array_column($existing, null, 'offer_id');
        $posted_ids       = [];
        $barcodes         = [];

        // Free this item's own barcodes first, so one save can move a barcode between its offers.
        // The caller rolls the transaction back when an error is returned.
        $this->db->table('item_offers')->where('item_id', $item_id)->where('deleted', 0)->update(['deleted' => 1]);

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
            if (preg_match('/^[A-Za-z0-9._-]+$/', $barcode) !== 1 && $barcode !== '') {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_error')]);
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
            if (ctype_digit($barcode) && strlen($barcode) < 8) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_short')]);
            }
            if (! $this->is_barcode_parse_stable($barcode)) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_format')]);
            }
            // The database compares barcodes without looking at upper and lower case.
            if (isset($barcodes[strtolower($barcode)])) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_duplicate')]);
            }
            $barcodes[strtolower($barcode)] = true;

            $owner = $this->get_barcode_owner($barcode);
            if ($owner !== null) {
                return lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_taken', [$owner['name']])]);
            }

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
                'quantity'      => $offer['quantity'],
                'price'         => $offer['price'],
                'offer_number'  => $offer['offer_number'],
                'show_in_quick' => (int) ($offer['show_in_quick'] ?? 0),
                'deleted'       => 0,
            ];
            if ($offer['_save_id'] !== null) {
                if (! $this->db->table('item_offers')->where('offer_id', (int) $offer['_save_id'])->update($data)) {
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
