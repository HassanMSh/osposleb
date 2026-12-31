<?php

namespace App\Models;

use App\Libraries\Till_layout;
use CodeIgniter\Model;
use Config\OSPOS;

class Item_box extends Model
{
    protected $table            = 'item_offers';
    protected $primaryKey       = 'offer_id';
    protected $useAutoIncrement = true;
    protected $useSoftDeletes   = false;
    protected $allowedFields    = ['item_id', 'box_kind', 'quantity', 'price', 'box_cost', 'offer_number', 'show_in_quick', 'deleted'];

    /**
     * Returns the active saved boxes for an item, small box first.
     *
     * @return list<array<string, mixed>>
     */
    public function get_for_item(int $item_id): array
    {
        return $this->db->table('item_offers')
            ->where('item_id', $item_id)
            ->where('box_kind IS NOT NULL', null, false)
            ->where('deleted', 0)
            ->orderBy('box_kind', 'DESC')
            ->get()->getResultArray();
    }

    /**
     * Returns boxes ticked for the shop till's quick window that a scan would accept: live, standard, stock-tracked, non-serialized items.
     *
     * @return list<array<string, mixed>>
     */
    public function get_quick_boxes(): array
    {
        return $this->db->table('item_offers AS boxes')
            ->select('boxes.offer_id, boxes.offer_number, boxes.box_kind, boxes.quantity, boxes.price, items.name, items.unit_price')
            ->join('items', 'items.item_id = boxes.item_id', 'inner')
            ->where('boxes.deleted', 0)
            ->whereIn('boxes.box_kind', ['olba', 'box'])
            ->where('boxes.show_in_quick', 1)
            ->where('items.deleted', 0)
            ->where('items.item_type', ITEM)
            ->where('items.is_serialized', 0)
            ->where('items.stock_type', HAS_STOCK)
            ->orderBy('items.name', 'ASC')
            ->orderBy('boxes.quantity', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * Returns the exact LL and dollar prices used when a saved box is scanned, or null when its required rate is missing.
     *
     * @return array{price: string, price_lbp: int|null}|null
     */
    public function get_till_price(array $box, ?float $lbp_rate, int $currency_decimals): ?array
    {
        $has_rate = $lbp_rate !== null && $lbp_rate > 0;
        $price    = $box['price'];
        if ($price === null) {
            if (! $has_rate) {
                return null;
            }

            $box_price_lbp = round_lbp_to_thousand((float) $box['unit_price'] * $lbp_rate) * (int) $box['quantity'];
            $price         = lbp_to_dollar_string($box_price_lbp, $lbp_rate, null, true, $currency_decimals, $box_price_lbp);
        }

        // The cart shows the LL amount of the dollar price, which can differ from the piece total on very cheap items.
        return [
            'price'     => (string) $price,
            'price_lbp' => $has_rate ? round_lbp_to_thousand((float) $price * $lbp_rate) : null,
        ];
    }

    /**
     * Returns label details only for a live saved box.
     */
    public function get_label_info(int $offer_id): ?array
    {
        return $this->db->table('item_offers AS boxes')
            ->select('boxes.offer_id, boxes.item_id, boxes.box_kind, boxes.quantity, boxes.price, boxes.offer_number, items.name, items.unit_price')
            ->join('items', 'items.item_id = boxes.item_id', 'inner')
            ->where('boxes.offer_id', $offer_id)
            ->where('boxes.box_kind IS NOT NULL', null, false)
            ->where('boxes.deleted', 0)
            ->get()->getRowArray();
    }

    /**
     * Returns a mark that changes whenever these saved boxes change.
     *
     * @param list<array<string, mixed>> $boxes Rows from get_for_item().
     */
    public function get_version(array $boxes): string
    {
        return md5((string) json_encode($boxes));
    }

    /**
     * Returns a saved box and its item for a scanned box barcode.
     *
     * @param bool $include_deleted Whether removed box rows can be returned for till refusal messages.
     */
    public function get_by_number(string $barcode, bool $include_deleted = false): ?array
    {
        $builder = $this->db->table('item_offers AS boxes')
            ->select('boxes.offer_id, boxes.item_id, boxes.box_kind, boxes.quantity, boxes.box_cost, boxes.price, boxes.offer_number, boxes.deleted, items.name, items.unit_price, items.item_type, items.is_serialized, items.stock_type, items.deleted AS item_deleted')
            ->join('items', 'items.item_id = boxes.item_id', 'inner')
            ->where('boxes.offer_number', $barcode)
            ->where('boxes.box_kind IS NOT NULL', null, false);
        if (! $include_deleted) {
            $builder->where('boxes.deleted', 0);
        }

        return $builder->get()->getRowArray();
    }

    /**
     * Returns saved box barcodes whose item name, piece barcode, or box barcode matches receiving or till search text.
     *
     * @return list<array{value: string, label: string}>
     */
    public function get_search_suggestions(string $search): array
    {
        $extra_barcodes = '';
        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $extra_barcodes = $this->db->table('item_barcodes')->select('item_id')->like('barcode', $search)->getCompiledSelect();
        }
        $builder = $this->db->table('item_offers AS boxes')
            ->select('boxes.offer_number, boxes.box_kind, items.name')
            ->join('items', 'items.item_id = boxes.item_id', 'inner')
            ->where('boxes.box_kind IS NOT NULL', null, false)
            ->where('boxes.deleted', 0)
            ->where('items.deleted', 0)
            ->where('items.item_type', ITEM)
            ->where('items.is_serialized', 0)
            ->groupStart()
            ->like('boxes.offer_number', $search)
            ->orLike('items.name', $search)
            ->orLike('items.item_number', $search);
        if (Till_layout::get_layout(config(OSPOS::class)->settings) !== 'restaurant') {
            $builder->orWhere($this->db->prefixTable('items') . '.item_id IN (' . $extra_barcodes . ')', null, false);
        }
        $rows = $builder->groupEnd()
            ->orderBy('items.name', 'ASC')
            ->orderBy('boxes.box_kind', 'ASC')
            ->limit(25)
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'value' => (string) $row['offer_number'],
            'label' => (string) $row['name'] . ' · ' . lang('Receivings.unit_' . (string) $row['box_kind']) . ' · ' . (string) $row['offer_number'],
            'kind'  => 'box',
        ], $rows);
    }

    /**
     * Saves a finished receiving's box cost when it was typed or the box had none, and the named box still has these pieces.
     */
    public function save_received_cost(int $item_id, string $kind, float $pieces, float $cost, bool $cost_typed): bool
    {
        foreach ($this->get_for_item($item_id) as $box) {
            if ($box['box_kind'] !== $kind || round((float) $box['quantity'], 3) !== round($pieces, 3)
                                           || (! $cost_typed && $box['box_cost'] !== null)) {
                continue;
            }

            return $this->db->table('item_offers')
                ->where('offer_id', (int) $box['offer_id'])
                ->where('item_id', $item_id)
                ->where('box_kind', $kind)
                ->where('quantity', $box['quantity'])
                ->where('deleted', 0)
                ->update(['box_cost' => number_format($cost, 2, '.', '')]);
        }

        return true;
    }

    /**
     * Saves an item's active boxes after validating names, sizes, prices, and shared barcode ownership.
     * A box with an empty barcode gets a free generated one.
     *
     * @param list<array{box_kind: string, quantity: string, barcode: string}>|null $generated Boxes that got a generated barcode, empty when an error is returned.
     */
    public function save_for_item(int $item_id, array $boxes, float $lbp_rate, ?array &$generated = null): ?string
    {
        $generated       = [];
        $generated_boxes = [];
        $barcode_db      = model(Item_offer::class);
        $existing        = $this->get_for_item($item_id);
        $owned           = array_column($existing, null, 'offer_id');
        $seen_ids        = [];
        $seen_kinds      = [];
        $seen_codes      = [];
        $save_rows       = [];

        if (count($boxes) > 2) {
            return lang('Items.box_row_error', [3, lang('Items.box_kind_error')]);
        }

        // Free this item's own box barcodes first, so one save can swap them. The caller rolls back when an error is returned.
        $this->db->table('item_offers')->where('item_id', $item_id)->where('box_kind IS NOT NULL', null, false)->where('deleted', 0)->update(['deleted' => 1]);

        foreach ($boxes as $index => $box) {
            $row_number = (int) ($box['_row_number'] ?? ($index + 1));
            $kind       = (string) ($box['box_kind'] ?? '');
            $quantity   = $box['quantity'] ?? null;
            $cost       = $box['box_cost'] ?? null;
            $price      = $box['price'] ?? null;
            $barcode    = (string) ($box['offer_number'] ?? '');
            $offer_id   = empty($box['offer_id']) ? null : (int) $box['offer_id'];

            if (! in_array($kind, ['olba', 'box'], true) || isset($seen_kinds[$kind])) {
                return lang('Items.box_row_error', [$row_number, lang('Items.box_kind_error')]);
            }
            $seen_kinds[$kind] = true;
            if (! is_numeric($quantity) || (float) $quantity < 2 || floor((float) $quantity) !== (float) $quantity) {
                return lang('Items.box_row_error', [$row_number, lang('Items.box_quantity_error')]);
            }
            if ($cost === null || ! is_numeric($cost) || (float) $cost < 0
                               || ($price !== null && (! is_numeric($price) || (float) $price <= 0))) {
                return lang('Items.box_row_error', [$row_number, lang('Items.box_price_error')]);
            }
            if ($offer_id !== null && (! isset($owned[$offer_id]) || isset($seen_ids[$offer_id]))) {
                return lang('Items.box_row_error', [$row_number, lang('Items.box_kind_error')]);
            }
            if ($offer_id !== null) {
                $seen_ids[$offer_id] = true;
            }
            if ($barcode === '') {
                $barcode = $barcode_db->generate_offer_number();
                if ($barcode === null) {
                    return lang('Items.box_row_error', [$row_number, lang('Items.offer_barcode_format')]);
                }
                $generated_boxes[] = [
                    'box_kind' => $kind,
                    'quantity' => (string) $quantity,
                    'barcode'  => $barcode,
                ];
            }
            $barcode_error = $barcode_db->get_barcode_validation_error($barcode, $seen_codes, true);
            if ($barcode_error !== null) {
                return lang('Items.box_row_error', [$row_number, $barcode_error]);
            }
            $seen_codes[strtolower($barcode)] = true;

            $saved_price_lbp = $price === null ? null : round_lbp_to_thousand((float) $price * $lbp_rate);
            $existing_price  = $offer_id === null ? null : $this->db->table('item_offers')
                ->select('price')->where('offer_id', $offer_id)->where('item_id', $item_id)->get()->getRow('price');
            $saved_cost = $offer_id === null ? null : $this->db->table('item_offers')
                ->select('box_cost')->where('offer_id', $offer_id)->where('item_id', $item_id)->get()->getRow('box_cost');
            $shown_price = $existing_price === null ? null : round_lbp_to_thousand((float) $existing_price * $lbp_rate);
            $shown_cost  = $saved_cost === null ? null : round_lbp_to_thousand((float) $saved_cost * $lbp_rate);
            $reusable    = $this->db->table('item_offers')
                ->where('offer_number', $barcode)->where('deleted', 1)->get()->getRowArray();

            $show_in_quick = array_key_exists('show_in_quick', $box)
                ? ((int) $box['show_in_quick'] === 1 ? 1 : 0)
                : ($offer_id !== null ? (int) ($owned[$offer_id]['show_in_quick'] ?? 0) : 0);
            $save_rows[] = [
                'offer_id'      => $reusable['offer_id'] ?? null,
                'box_kind'      => $kind,
                'show_in_quick' => $show_in_quick,
                'quantity'      => (string) $quantity,
                'price'         => $price === null ? null : lbp_to_dollar_string((string) $price, $lbp_rate, $existing_price, true, (int) (config(OSPOS::class)->settings['currency_decimals'] ?? 2), $shown_price ?? $saved_price_lbp),
                'box_cost'      => lbp_to_dollar_string((string) ($cost ?? 0), $lbp_rate, $saved_cost, true, (int) (config(OSPOS::class)->settings['currency_decimals'] ?? 2), $shown_cost),
                'offer_number'  => $barcode,
                '_row_number'   => $row_number,
            ];
        }

        foreach ($save_rows as $box) {
            $row_number = $box['_row_number'];
            unset($box['_row_number']);
            $box['item_id'] = $item_id;
            $box['deleted'] = 0;
            if ($box['offer_id'] !== null) {
                // Another save may have taken this removed barcode a moment ago.
                if (! $this->db->table('item_offers')->where('offer_id', (int) $box['offer_id'])->where('deleted', 1)->update($box) || $this->db->affectedRows() !== 1) {
                    return lang('Items.box_row_error', [$row_number, lang('Items.box_barcode_error')]);
                }
            } else {
                if (! $this->db->table('item_offers')->insert($box)) {
                    return lang('Items.box_row_error', [$row_number, lang('Items.box_barcode_error')]);
                }
            }
        }

        $generated = $generated_boxes;

        return null;
    }
}
