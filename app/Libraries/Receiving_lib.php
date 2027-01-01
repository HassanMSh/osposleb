<?php

namespace app\Libraries;

use App\Libraries\Till_layout;
use App\Models\Attribute;
use App\Models\Item;
use App\Models\Item_box;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Receiving;
use App\Models\Stock_location;
use CodeIgniter\Session\Session;
use Config\OSPOS;
use Throwable;

/**
 * Receiving library
 *
 * Library with utilities to manage receivings
 */
class Receiving_lib
{
    private const PROCESSED_OPS_KEY = 'recv_processed_ops';
    private const MAX_PROCESSED_OPS = 50;

    private Attribute $attribute;
    private Item $item;
    private Item_taxes $item_taxes;
    private Item_kit_items $item_kit_items;
    private Item_quantity $item_quantity;
    private Receiving $receiving;
    private Stock_location $stock_location;
    private Session $session;

    public function __construct()
    {
        $this->attribute      = model(Attribute::class);
        $this->item           = model(Item::class);
        $this->item_taxes     = model(Item_taxes::class);
        $this->item_kit_items = model(Item_kit_items::class);
        $this->item_quantity  = model(Item_quantity::class);
        $this->receiving      = model(Receiving::class);
        $this->stock_location = model(Stock_location::class);

        $this->session = session();
    }

    /**
     * Refreshes unsaved lines with the current VAT-price setting and saved lines with their stored rule.
     */
    public function get_cart(): array
    {
        if (! $this->session->get('recv_cart')) {
            $this->set_cart([]);
        }

        $cart             = $this->session->get('recv_cart');
        $priceIncludesVat = ! empty(config(OSPOS::class)->settings['receiving_cost_includes_vat'] ?? false);

        foreach ($cart as &$line) {
            $line['free_quantity'] ??= 0;
            $line['vat_rate'] ??= 0;
            $line['price_manually_edited'] ??= false;
            $line['saved_receiving'] ??= false;
            $line['price_includes_vat'] = ! empty($line['saved_receiving'])
                ? ! empty($line['price_includes_vat'])
                : $priceIncludesVat;
            $amounts = $this->get_item_amounts(
                (float) ($line['quantity'] ?? 0),
                (float) ($line['price'] ?? 0),
                (float) ($line['discount'] ?? 0),
                $line['discount_type'] ?? FIXED,
                (float) ($line['receiving_quantity'] ?? 0),
                (float) $line['free_quantity'],
                (float) $line['vat_rate'],
                isset($line['pack_price']) ? (float) $line['pack_price'] : null,
                $line['price_includes_vat'],
            );
            $line['net']   = $amounts['net'];
            $line['vat']   = $amounts['vat'];
            $line['total'] = $amounts['total'];
        }
        unset($line);
        $this->set_cart($cart);

        return $cart;
    }

    public function set_cart(array $cart_data): void
    {
        $this->session->set('recv_cart', $cart_data);
    }

    public function empty_cart(): void
    {
        $this->session->remove('recv_cart');
    }

    public function get_mode(): string
    {
        if (! $this->session->get('recv_mode')) {
            $this->set_mode('receive');
        }

        return $this->session->get('recv_mode');
    }

    public function set_mode(string $mode): void
    {
        $this->session->set('recv_mode', $mode);
    }

    public function clear_mode(): void    // TODO: This function verb is inconsistent from the others.  Consider refactoring to remove_mode()
    {
        $this->session->remove('recv_mode');
    }

    public function get_stock_source(): int
    {
        if (! $this->session->get('recv_stock_source')) {
            $this->set_stock_source($this->stock_location->get_default_location_id('receivings'));
        }

        return $this->session->get('recv_stock_source');
    }

    public function get_comment(): string
    {
        $comment = $this->session->get('recv_comment');

        return empty($comment) ? '' : $comment;
    }

    public function set_comment(string $comment): void
    {
        $this->session->set('recv_comment', $comment);
    }

    public function clear_comment(): void    // TODO: This function verb is inconsistent from the others.  Consider refactoring to remove_comment()
    {
        $this->session->remove('recv_comment');
    }

    public function get_reference(): string
    {
        return $this->session->get('recv_reference') ?? '';
    }

    public function set_reference(string $reference): void
    {
        $this->session->set('recv_reference', $reference);
    }

    public function clear_reference(): void    // TODO: This function verb is inconsistent from the others.  Consider refactoring to remove_reference()
    {
        $this->session->remove('recv_reference');
    }

    /**
     * Returns the merchant selected for the current receiving.
     */
    public function get_supplier_id(): ?int
    {
        $supplier_id = $this->session->get('recv_supplier_id');

        return is_numeric($supplier_id) && (int) $supplier_id > 0 ? (int) $supplier_id : null;
    }

    /**
     * Stores or clears the merchant selected for the current receiving.
     */
    public function set_supplier_id(?int $supplier_id): void
    {
        if ($supplier_id === null) {
            $this->clear_supplier_id();

            return;
        }

        $this->session->set('recv_supplier_id', $supplier_id);
    }

    /**
     * Clears the merchant selected for the current receiving.
     */
    public function clear_supplier_id(): void
    {
        $this->session->remove('recv_supplier_id');
    }

    /**
     * Returns the selected payment type for the current receiving.
     */
    public function get_payment_type(): ?string
    {
        $payment_type = $this->session->get('recv_payment_type');

        return is_string($payment_type) ? $payment_type : null;
    }

    /**
     * Stores the selected payment type for the current receiving.
     */
    public function set_payment_type(string $payment_type): void
    {
        $this->session->set('recv_payment_type', $payment_type);
    }

    public function is_print_after_sale(): bool
    {
        return $this->session->get('recv_print_after_sale') == 'true'
            || $this->session->get('recv_print_after_sale') == '1';
    }

    public function set_print_after_sale(bool $print_after_sale): void
    {
        $this->session->set('recv_print_after_sale', $print_after_sale);
    }

    public function set_stock_source(int $stock_source): void
    {
        $this->session->set('recv_stock_source', $stock_source);
    }

    public function clear_stock_source(): void
    {
        $this->session->remove('recv_stock_source');
    }

    public function get_stock_destination(): string
    {
        if (! $this->session->get('recv_stock_destination')) {
            $this->set_stock_destination($this->stock_location->get_default_location_id('receivings'));
        }

        return $this->session->get('recv_stock_destination');
    }

    public function set_stock_destination(?string $stock_destination): void
    {
        $this->session->set('recv_stock_destination', $stock_destination);
    }

    public function clear_stock_destination(): void
    {
        $this->session->remove('recv_stock_destination');
    }

    /**
     * Returns the currency selected for the receiving, defaulting old sessions to USD.
     */
    public function get_currency(): string
    {
        if (! isset($this->session)) {
            return 'USD';
        }

        $currency = $this->session->get('recv_currency');

        return in_array($currency, ['USD', 'LBP'], true) ? $currency : 'USD';
    }

    /**
     * Stores one of the two currencies accepted for a receiving.
     */
    public function set_currency(string $currency): void
    {
        if (in_array($currency, ['USD', 'LBP'], true)) {
            $this->session->set('recv_currency', $currency);
        }
    }

    /**
     * Stores the saved exchange rate when loading an entire receiving for return.
     */
    public function set_exchange_rate(?float $rate): void
    {
        if ($rate !== null && $rate > 0) {
            $this->session->set('recv_exchange_rate', $rate);
        } else {
            $this->session->remove('recv_exchange_rate');
        }
    }

    /**
     * Returns the saved exchange rate only for a Return cart with a line from a saved delivery.
     */
    public function get_exchange_rate(float|int|string|null $default): float|int|string|null
    {
        if (! isset($this->session)
            || $this->get_mode() !== 'return'
            || ! $this->get_cart_line_sources()['saved_receiving']
        ) {
            return $default;
        }

        return $this->session->get('recv_exchange_rate') ?? $default;
    }

    /**
     * Reports whether the cart has saved-delivery lines, other lines, or both.
     *
     * @return array{saved_receiving: bool, other: bool}
     */
    public function get_cart_line_sources(): array
    {
        $sources = ['saved_receiving' => false, 'other' => false];

        foreach ($this->get_cart() as $line) {
            if (! empty($line['saved_receiving'])) {
                $sources['saved_receiving'] = true;
            } else {
                $sources['other'] = true;
            }

            if ($sources['saved_receiving'] && $sources['other']) {
                break;
            }
        }

        return $sources;
    }

    /**
     * Checks whether a background operation was already applied in this receiving session.
     */
    public function has_processed_op(int $op): bool
    {
        return in_array($op, $this->processed_ops(), true);
    }

    /**
     * Returns the highest operation number accepted in this receiving session.
     */
    public function highest_processed_op(): int
    {
        $ops = $this->processed_ops();

        return $ops === [] ? 0 : max($ops);
    }

    /**
     * Remembers the most recent operation numbers without clearing them with the cart.
     */
    public function record_processed_op(int $op): void
    {
        $ops = $this->processed_ops();
        if (! in_array($op, $ops, true)) {
            $ops[] = $op;
        }

        $this->session->set(self::PROCESSED_OPS_KEY, array_slice($ops, -self::MAX_PROCESSED_OPS));
    }

    /**
     * Returns valid operation numbers saved for this session.
     *
     * @return list<int>
     */
    private function processed_ops(): array
    {
        $ops = $this->session->get(self::PROCESSED_OPS_KEY);
        if (! is_array($ops)) {
            return [];
        }

        return array_values(array_filter($ops, static fn ($op): bool => is_int($op) && $op > 0));
    }

    /**
     * Adds or merges a receiving line with its piece or saved-box unit and cost.
     *
     * @param float|null $freeQuantity     Units given free in the same unit as quantity.
     * @param float|null $vatRate          Saved line VAT rate, or null to resolve it from the item and settings.
     * @param bool       $addById          Whether itemId is surely an item ID, never another item's barcode.
     * @param bool       $priceIncludesVat Saved VAT-price rule for a receiving loaded from storage.
     */
    public function add_item(string $itemId, float $quantity = 1, ?int $itemLocation = null, float $discount = 0, int $discountType = 0, ?float $price = null, ?string $description = null, ?string $serialNumber = null, ?float $receivingQuantity = null, ?int $receivingId = null, bool $includeDeleted = false, ?float $freeQuantity = null, ?float $vatRate = null, ?string $packUnit = null, ?float $packPrice = null, ?string $unitBarcode = null, bool $addById = false, bool $priceIncludesVat = false): bool
    {
        $config   = config(OSPOS::class)->settings;
        $itemInfo = $addById ? $this->item->get_info((int) $itemId) : $this->item->get_info_by_id_or_number($itemId, $includeDeleted);

        if (empty($itemInfo)) {
            return false;
        }

        $itemId         = $itemInfo->item_id;
        $items          = $this->get_cart();
        $shop_pack_mode = Till_layout::get_layout($config) === 'shop' && in_array($this->get_mode(), ['receive', 'return'], true);
        if ((! $shop_pack_mode && $receivingId === null) || ! in_array($packUnit, ['olba', 'box'], true)) {
            $packUnit    = null;
            $packPrice   = null;
            $unitBarcode = null;
        }

        $itemInfo = $this->item->get_info((int) $itemId);
        $price ??= $itemInfo->cost_price;
        $priceIncludesVat = $receivingId === null
            ? ! empty($config['receiving_cost_includes_vat'] ?? false)
            : $priceIncludesVat;
        $receivingBoxes = model(Item_box::class)->get_for_item((int) $itemId);
        if ($unitBarcode === null && $packUnit !== null) {
            foreach ($receivingBoxes as $box) {
                if ($box['box_kind'] === $packUnit) {
                    $unitBarcode = (string) $box['offer_number'];
                    break;
                }
            }
        }

        $maxKey            = 0;
        $itemAlreadyInSale = false;
        $updateKey         = 0;

        foreach ($items as $item) {
            if ($maxKey <= $item['line']) {
                $maxKey = $item['line'];
            }

            $same_unit = ($item['pack_unit'] ?? null) === $packUnit
                && (float) ($item['receiving_quantity'] ?? 1) === (float) ($receivingQuantity ?? 1);
            // A returned line saved with VAT in its price keeps its own VAT rate, so a new scan never joins it.
            $same_vat_rule = (bool) ($item['price_includes_vat'] ?? false) === $priceIncludesVat
                && ! ($priceIncludesVat && ! empty($item['saved_receiving']));
            if ($receivingId === null && $item['item_id'] == $itemId && $item['item_location'] == $itemLocation && $same_unit && $same_vat_rule) {
                $itemAlreadyInSale = true;
                $updateKey         = $item['line'];
            }
        }

        $insertKey = $maxKey + 1;

        if ($config['multi_pack_enabled']) {
            $itemInfo->name .= NAME_SEPARATOR . $itemInfo->pack_name;
        }

        $receivingQuantityChoices = [1 => 'x1'];

        if ($receivingId === null && $packUnit === null) {
            $receivingQuantity = 1.0;
        } elseif (null === $receivingQuantity) {
            $receivingQuantity = $itemInfo->receiving_quantity;
        }

        $freeQuantity ??= 0.0;
        $vatRate ??= $this->get_mode() === 'requisition' ? 0.0 : $this->get_item_vat_rate((int) $itemId);

        // Saved lines keep the signs they were stored with, so old returns reprint with their old totals.
        if ($receivingId === null) {
            if ($this->get_mode() === 'return') {
                $quantity = $this->with_sign($quantity, true);
            }
            if ($quantity < 0 && $discountType == FIXED) {
                $discount = $this->with_sign($discount, true);
            }
            if ($quantity < 0) {
                $freeQuantity = $this->with_sign($freeQuantity, true);
            }
            if ($receivingQuantity == 0) {
                $receivingQuantity = 1;
            }
        }

        $attributeLinks = $this->attribute->get_link_values((int) $itemId, 'receiving_id', $receivingId, Attribute::SHOW_IN_RECEIVINGS)->getRowObject();

        $item = [
            $insertKey => [
                'item_id'                    => $itemId,
                'item_location'              => $itemLocation,
                'item_number'                => $unitBarcode ?? $itemInfo->item_number,
                'stock_name'                 => $this->stock_location->get_location_name($itemLocation),
                'line'                       => $insertKey,
                'name'                       => $itemInfo->name,
                'description'                => $description != null ? $description : $itemInfo->description,
                'serialnumber'               => $serialNumber != null ? $serialNumber : '',
                'attribute_values'           => $attributeLinks->attribute_values,
                'attribute_dtvalues'         => $attributeLinks->attribute_dtvalues,
                'allow_alt_description'      => $itemInfo->allow_alt_description,
                'is_serialized'              => $itemInfo->is_serialized,
                'quantity'                   => $quantity,
                'discount'                   => $discount,
                'discount_type'              => $discountType,
                'in_stock'                   => $this->item_quantity->get_item_quantity((int) $itemId, $itemLocation)->quantity,
                'price'                      => $price,
                'receiving_quantity'         => $receivingQuantity,
                'item_receiving_quantity'    => (float) ($itemInfo->receiving_quantity ?? 1),
                'pack_unit'                  => $packUnit,
                'pack_price'                 => $packPrice,
                'unit_barcode'               => $unitBarcode ?? $itemInfo->item_number,
                'piece_barcode'              => $itemInfo->item_number,
                'receiving_boxes'            => $receivingBoxes,
                'piece_price_before_pack'    => (float) $price,
                'pack_price_manually_edited' => $receivingId === null && $packPrice !== null,
                'receiving_quantity_choices' => $receivingQuantityChoices,
                'free_quantity'              => $freeQuantity,
                'vat_rate'                   => $vatRate,
                'price_includes_vat'         => $priceIncludesVat,
                'vat'                        => '0.00',
                'net'                        => '0.00',
                'price_manually_edited'      => false,
                'saved_receiving'            => $receivingId !== null,
                'total'                      => '0.00',
            ],
        ];
        $item[$insertKey] = array_merge($item[$insertKey], $this->get_item_amounts($quantity, $price, $discount, $discountType, $receivingQuantity, $freeQuantity, $vatRate, $packPrice, $priceIncludesVat));

        if ($itemAlreadyInSale) {
            $items[$updateKey]['unit_barcode'] = $unitBarcode ?? $itemInfo->item_number;
            $items[$updateKey]['item_number']  = $unitBarcode ?? $itemInfo->item_number;
            $items[$updateKey]['quantity'] += $quantity;
            $items[$updateKey]['free_quantity'] = ($items[$updateKey]['free_quantity'] ?? 0) + $freeQuantity;
            $items[$updateKey]['total']         = $this->get_item_total($items[$updateKey]['quantity'], $items[$updateKey]['price'], $items[$updateKey]['discount'], $items[$updateKey]['discount_type'], $items[$updateKey]['receiving_quantity'], $items[$updateKey]['free_quantity'], $items[$updateKey]['vat_rate'] ?? 0, $items[$updateKey]['pack_price'] ?? null, ! empty($items[$updateKey]['price_includes_vat']));
            $amounts                            = $this->get_item_amounts($items[$updateKey]['quantity'], $items[$updateKey]['price'], $items[$updateKey]['discount'], $items[$updateKey]['discount_type'], $items[$updateKey]['receiving_quantity'], $items[$updateKey]['free_quantity'], $items[$updateKey]['vat_rate'] ?? 0, $items[$updateKey]['pack_price'] ?? null, ! empty($items[$updateKey]['price_includes_vat']));
            $items[$updateKey]['net']           = $amounts['net'];
            $items[$updateKey]['vat']           = $amounts['vat'];
        } else {
            $items += $item;
        }

        $this->set_cart($items);

        return true;
    }

    /**
     * Updates a receiving line and marks typed stock-move quantity or price changes for mode restoration.
     *
     * @param int|string $line         Cart line key.
     * @param bool       $boxCostTyped Whether a person typed this box cost, so finishing saves it to the box.
     */
    public function edit_item($line, string $description, string $serialnumber, float $quantity, float $discount, ?int $discount_type, float $price, float $receiving_quantity, float $freeQuantity = 0, ?string $packUnit = null, ?float $packPrice = null, bool $packPriceWasChanged = false, ?string $unitBarcode = null, bool $boxCostTyped = false): bool
    {
        if ($receiving_quantity < 0) {
            return false;
        }

        $items = $this->get_cart();
        if (isset($items[$line])) {
            $line                           = &$items[$line];
            $mode                           = $this->get_mode();
            $shop                           = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';
            $old_pack_unit                  = $line['pack_unit'] ?? null;
            $old_pack_size                  = (float) ($line['receiving_quantity'] ?? 1);
            $old_pack_price_manually_edited = (bool) ($line['pack_price_manually_edited'] ?? false);
            if ($mode === 'requisition' && isset($line['requisition_restore']) && is_array($line['requisition_restore'])) {
                if ((float) $quantity != (float) ($line['quantity'] ?? 0)) {
                    $line['requisition_restore']['quantity_changed'] = true;
                }
                if ((float) $price != (float) ($line['price'] ?? 0)) {
                    $line['requisition_restore']['price_changed'] = true;
                }
            }
            if (! $shop || $mode === 'requisition') {
                $packUnit = null;
            }
            if ($packUnit === null) {
                $line['unit_barcode'] = $line['piece_barcode'] ?? $line['item_number'] ?? '';
                $line['item_number']  = $line['unit_barcode'];
            } elseif ($unitBarcode !== null) {
                $line['unit_barcode'] = $unitBarcode;
                $line['item_number']  = $unitBarcode;
            }
            // Boxes loaded from a saved receiving keep their unit and price in a return, and all boxes do so in the restaurant version, which has no unit choice.
            if ($old_pack_unit !== null && $mode !== 'requisition' && (($mode === 'return' && ! empty($line['saved_receiving'])) || ! $shop)) {
                $packUnit            = $old_pack_unit;
                $receiving_quantity  = (float) ($line['receiving_quantity'] ?? 0);
                $packPrice           = isset($line['pack_price']) ? (float) $line['pack_price'] : null;
                $price               = (float) ($line['price'] ?? 0);
                $packPriceWasChanged = (bool) ($line['pack_price_manually_edited'] ?? false);
            } elseif ($packUnit === null && $old_pack_unit !== null) {
                $pack_price = isset($line['pack_price']) ? (float) $line['pack_price'] : null;
                if (! $packPriceWasChanged) {
                    if ($old_pack_price_manually_edited && $pack_price !== null && $old_pack_size > 1) {
                        $price = round($pack_price / $old_pack_size, 2, PHP_ROUND_HALF_UP);
                    } else {
                        $price = (float) ($line['piece_price_before_pack'] ?? $line['price'] ?? 0);
                    }
                }
                $line['pack_price']                 = null;
                $line['pack_price_manually_edited'] = false;
                $line['pack_unit']                  = null;
                $line['piece_price_before_pack']    = $price;
                $receiving_quantity                 = 1.0;
            } elseif ($packUnit !== null) {
                if ($old_pack_unit === null) {
                    $line['piece_price_before_pack']    = (float) ($line['price'] ?? 0);
                    $line['pack_price_manually_edited'] = false;
                } elseif ($old_pack_unit !== $packUnit) {
                    $line['pack_price_manually_edited'] = false;
                }
                if ($packPriceWasChanged) {
                    $line['pack_price']                 = $packPrice;
                    $line['pack_price_manually_edited'] = true;
                } elseif (! empty($line['pack_price_manually_edited'])) {
                    $line['pack_price'] = isset($line['pack_price']) ? (float) $line['pack_price'] : null;
                } elseif ($receiving_quantity > 1) {
                    $line['pack_price'] = round((float) ($line['piece_price_before_pack'] ?? $line['price'] ?? 0) * $receiving_quantity, 2, PHP_ROUND_HALF_UP);
                } else {
                    $line['pack_price'] = null;
                }
                $line['box_cost_typed'] = $boxCostTyped || ($old_pack_unit === $packUnit && ! empty($line['box_cost_typed']));
                $line['pack_unit']      = $packUnit;
                if (isset($line['pack_price']) && $receiving_quantity > 1) {
                    $price = round((float) $line['pack_price'] / $receiving_quantity, 2, PHP_ROUND_HALF_UP);
                } else {
                    $price = (float) ($line['piece_price_before_pack'] ?? $line['price'] ?? 0);
                }
            } else {
                $line['pack_unit']                  = null;
                $line['pack_price']                 = null;
                $line['pack_price_manually_edited'] = false;
                $line['piece_price_before_pack']    = $price;
            }

            if ($packUnit !== null) {
                // Stock and money use the same precision the database keeps, so a return reverses them exactly.
                $quantity     = round($quantity, 3, PHP_ROUND_HALF_UP);
                $freeQuantity = round($freeQuantity, 3, PHP_ROUND_HALF_UP);
            }

            if ($old_pack_unit === null && $packUnit === null && empty($line['saved_receiving'])) {
                $receiving_quantity = 1.0;
            }
            if ($this->get_mode() === 'return') {
                $quantity = $this->with_sign($quantity, true);
            }
            $line['description']        = $description;
            $line['serialnumber']       = $serialnumber;
            $line['quantity']           = $quantity;
            $line['receiving_boxes']    = model(Item_box::class)->get_for_item((int) $line['item_id']);
            $line['receiving_quantity'] = $receiving_quantity;
            $line['discount']           = $discount;
            $line['free_quantity']      = $this->with_sign($freeQuantity, $quantity < 0);

            if (null !== $discount_type) {
                $line['discount_type'] = $discount_type;
            }

            if ($line['discount_type'] == FIXED) {
                $line['discount'] = $this->with_sign($discount, $quantity < 0);
            }

            $old_price     = (float) ($line['price'] ?? 0);
            $line['price'] = $price;
            if ($old_pack_unit !== null && $packUnit === null) {
                $line['price_manually_edited'] = $packPriceWasChanged || $old_pack_price_manually_edited;
            } elseif ($old_pack_unit === null && $packUnit === null && round($old_price, 2, PHP_ROUND_HALF_UP) != round($price, 2, PHP_ROUND_HALF_UP)) {
                $line['price_manually_edited'] = true;
            }
            $amounts       = $this->get_item_amounts($quantity, $price, $line['discount'], $line['discount_type'], $receiving_quantity, $line['free_quantity'], $line['vat_rate'] ?? 0, $line['pack_price'] ?? null, ! empty($line['price_includes_vat']));
            $line['net']   = $amounts['net'];
            $line['vat']   = $amounts['vat'];
            $line['total'] = $amounts['total'];
            $this->set_cart($items);
        }

        return false;    // TODO: This function will always return false.
    }

    /**
     * Applies the new mode's signs and restores untouched saved receiving lines after a stock move.
     */
    public function apply_mode_to_lines(?string $previous_mode = null): void
    {
        $mode           = $this->get_mode();
        $is_requisition = $mode === 'requisition';
        $shop_layout    = Till_layout::get_layout(config(OSPOS::class)->settings) === 'shop';
        $items          = $this->get_cart();
        $restore_key    = 'requisition_restore';
        $restore_fields = ['vat_rate', 'free_quantity', 'quantity', 'receiving_quantity', 'pack_unit', 'pack_price', 'pack_price_manually_edited', 'price'];

        foreach ($items as &$line) {
            $save_requisition_line     = $is_requisition && ! empty($line['saved_receiving']) && ! array_key_exists($restore_key, $line);
            $restored_requisition_line = false;
            if ($save_requisition_line) {
                $line[$restore_key] = [
                    'values' => array_intersect_key($line, array_flip($restore_fields)),
                ];
            }

            if (! $is_requisition && in_array($mode, ['return', 'receive'], true) && isset($line[$restore_key]) && is_array($line[$restore_key])) {
                $restore = $line[$restore_key];
                $changed = ! empty($restore['quantity_changed']) || ! empty($restore['price_changed'])
                                                                 || (float) ($line['quantity'] ?? 0) != (float) ($restore['requisition_quantity'] ?? $line['quantity'] ?? 0)
                                                                 || (float) ($line['price'] ?? 0) != (float) ($restore['requisition_price'] ?? $line['price'] ?? 0);
                unset($line[$restore_key]);
                $restored_requisition_line = true;

                foreach ($restore_fields as $field) {
                    if ((! $changed || $field === 'vat_rate') && array_key_exists($field, $restore['values'] ?? [])) {
                        $line[$field] = $restore['values'][$field];
                    }
                }

                foreach ($line['receiving_boxes'] ?? [] as $box) {
                    if ($box['box_kind'] === ($line['pack_unit'] ?? null)) {
                        $line['unit_barcode'] = (string) $box['offer_number'];
                        $line['item_number']  = $line['unit_barcode'];
                    }
                }
            }

            if ($mode === 'return' || $mode === 'receive' || ($is_requisition && $previous_mode === 'return')) {
                $negative              = $mode === 'return';
                $line['quantity']      = $this->with_sign((float) $line['quantity'], $negative);
                $line['free_quantity'] = $this->with_sign((float) ($line['free_quantity'] ?? 0), $negative);
                if (($line['discount_type'] ?? FIXED) == FIXED) {
                    $line['discount'] = $this->with_sign((float) ($line['discount'] ?? 0), $negative);
                }
            }

            if ($is_requisition) {
                if (! empty($line['pack_unit'])) {
                    $pack_size = (float) ($line['receiving_quantity'] ?? 0);
                    if ($pack_size > 1) {
                        $line['quantity'] = (float) $line['quantity'] * $pack_size;
                        $line['price']    = ! empty($line['pack_price_manually_edited']) && isset($line['pack_price'])
                            ? round((float) $line['pack_price'] / $pack_size, 2, PHP_ROUND_HALF_UP)
                            : (float) ($line['piece_price_before_pack'] ?? $line['price']);
                    }
                    $line['pack_unit']                  = null;
                    $line['pack_price']                 = null;
                    $line['pack_price_manually_edited'] = false;
                    $line['receiving_quantity']         = 1.0;
                }
                $line['free_quantity'] = 0;
                $line['vat_rate']      = 0;
                if ($save_requisition_line) {
                    $line[$restore_key]['requisition_quantity'] = (float) $line['quantity'];
                    $line[$restore_key]['requisition_price']    = (float) $line['price'];
                }
            } elseif (! $restored_requisition_line && $shop_layout && $mode === 'return' && ! empty($line['pack_unit']) && (float) ($line['receiving_quantity'] ?? 0) <= 1) {
                $line['pack_unit']                  = null;
                $line['pack_price']                 = null;
                $line['pack_price_manually_edited'] = false;
                $line['price']                      = (float) ($line['piece_price_before_pack'] ?? $line['price']);
                $line['receiving_quantity']         = 1.0;
            } elseif (! $line['saved_receiving']) {
                $line['vat_rate'] = $this->get_item_vat_rate((int) $line['item_id']);
            }
        }
        unset($line);

        // Reading the cart again recalculates the changed lines.
        $this->set_cart($items);
        $this->get_cart();
    }

    /**
     * Applies a receiving direction without storing negative zero.
     */
    private function with_sign(float $value, bool $negative): float
    {
        if ($value == 0.0) {
            return 0.0;
        }

        return $negative ? -abs($value) : abs($value);
    }

    /**
     * Updates the cart lines of an item that was just edited, and keeps every other line as it is.
     * A cost typed by hand stays. Lines loaded from a saved receiving keep their saved cost and VAT rate.
     */
    public function refresh_item(int $item_id): bool
    {
        $item_info = $this->item->get_info($item_id);
        if ((int) ($item_info->item_id ?? 0) !== $item_id) {
            return false;
        }

        $config = config(OSPOS::class)->settings;
        $items  = $this->get_cart();

        foreach ($items as &$line) {
            if ((int) $line['item_id'] !== $item_id) {
                continue;
            }

            $line['item_number']           = $item_info->item_number;
            $line['name']                  = $item_info->name . (! empty($config['multi_pack_enabled']) ? NAME_SEPARATOR . $item_info->pack_name : '');
            $line['allow_alt_description'] = $item_info->allow_alt_description;
            $line['is_serialized']         = $item_info->is_serialized;
            $line['in_stock']              = $this->item_quantity->get_item_quantity($item_id, $line['item_location'])->quantity;

            if (! $item_info->allow_alt_description) {
                $line['description'] = $item_info->description;
            }

            if (! $line['saved_receiving']) {
                $line['vat_rate'] = $this->get_item_vat_rate($item_id);
                if (! empty($line['pack_unit']) && empty($line['pack_price_manually_edited'])) {
                    $line['piece_price_before_pack'] = (float) $item_info->cost_price;
                    $line['pack_price']              = (float) ($line['receiving_quantity'] ?? 0) > 1
                        ? round((float) $item_info->cost_price * (float) $line['receiving_quantity'], 2, PHP_ROUND_HALF_UP)
                        : null;
                    $line['price'] = (float) $item_info->cost_price;
                } elseif (empty($line['pack_unit']) && ! $line['price_manually_edited']) {
                    $line['price'] = (float) $item_info->cost_price;
                }
            }

            $line['item_receiving_quantity'] = (float) ($item_info->receiving_quantity ?? 1);
            $line['piece_barcode']           = $item_info->item_number;
            $line['receiving_boxes']         = model(Item_box::class)->get_for_item((int) $item_id);
            $line['unit_barcode']            = $item_info->item_number;

            foreach ($line['receiving_boxes'] as $box) {
                if ($box['box_kind'] === ($line['pack_unit'] ?? null)) {
                    $line['unit_barcode'] = (string) $box['offer_number'];
                }
            }
            $line['item_number'] = $line['unit_barcode'];

            // The line keeps the pack size it was received in, even when the item no longer offers it.
            // It comes first because the screen preselects the first choice.
            $choices = [];

            foreach ([$line['receiving_quantity'], $item_info->receiving_quantity, 1] as $pack_size) {
                if ($pack_size != 0) {
                    $key           = $pack_size == 1 ? 1 : to_quantity_decimals($pack_size);
                    $choices[$key] = 'x' . $key;
                }
            }
            $line['receiving_quantity_choices'] = $choices;
        }
        unset($line);

        // Reading the cart again recalculates the changed lines.
        $this->set_cart($items);
        $this->get_cart();

        return true;
    }

    /**
     * Removes a receiving line and clears the saved rate when no saved-delivery line remains.
     *
     * @param int|string $line The item_number or item_id of the item to remove.
     */
    public function delete_item($line): void
    {
        $items = $this->get_cart();
        unset($items[$line]);
        $this->set_cart($items);

        if (! $this->get_cart_line_sources()['saved_receiving']) {
            $this->set_exchange_rate(null);
        }
    }

    /**
     * Adds a prior receiving to the return cart by its ID or reference with reversed quantities.
     * When a line is refused or fails, the open receiving stays as it was, with its lines, comment, merchant, currency and rate.
     */
    public function return_entire_receiving(int|string $receipt_receiving_id): bool
    {
        // RECV #
        $pieces = explode(' ', $receipt_receiving_id);

        if (preg_match('/(RECV|KIT)/', $pieces[0])) {    // TODO: this needs to be converted to ternary notation.
            $receiving_id = $pieces[1];
        } else {
            $receiving_id = $this->receiving->get_receiving_by_reference($receipt_receiving_id)->getRow()->receiving_id;
        }

        $receiving_items = $this->receiving->get_receiving_items((int) $receiving_id)->getResult();

        foreach ($receiving_items as $row) {
            if ((float) $row->receiving_quantity < 0) {
                return false;
            }
        }

        $receiving    = $this->receiving->get_info((int) $receiving_id)->getRowArray();
        $open_session = $_SESSION ?? [];
        $this->empty_cart();
        $this->clear_comment();

        $this->set_supplier_id(isset($receiving['supplier_id']) ? (int) $receiving['supplier_id'] : null);
        $this->set_currency(in_array($receiving['currency'] ?? null, ['USD', 'LBP'], true) ? $receiving['currency'] : 'USD');
        $this->set_exchange_rate(isset($receiving['lbp_exchange_rate']) ? (float) $receiving['lbp_exchange_rate'] : null);

        try {
            foreach ($receiving_items as $row) {
                $discount = $row->discount_type == FIXED ? -$row->discount : $row->discount;
                if (! $this->add_item($row->item_id, -$row->quantity_purchased, $row->item_location, $discount, $row->discount_type, $row->item_unit_price, $row->description, $row->serialnumber, $row->receiving_quantity, $receiving_id, true, -((float) ($row->free_quantity ?? 0)), (float) ($row->vat_rate ?? 0), $row->pack_unit ?? null, isset($row->pack_price) ? (float) $row->pack_price : null, null, false, ! empty($row->price_includes_vat))) {
                    $_SESSION = $open_session;

                    return false;
                }
            }
        } catch (Throwable $exception) {
            $_SESSION = $open_session;

            throw $exception;
        }

        return true;
    }

    public function add_item_kit(string $external_item_kit_id, int $item_location, float $discount, int $discount_type): bool
    {
        // KIT #
        $pieces      = explode(' ', $external_item_kit_id);
        $item_kit_id = count($pieces) > 1 ? $pieces[1] : $external_item_kit_id;
        $kit_items   = $this->item_kit_items->get_info((int) $item_kit_id);

        $original_cart = $this->get_cart();

        try {
            foreach ($kit_items as $item_kit_item) {
                if (! $this->add_item($item_kit_item['item_id'], $item_kit_item['quantity'], $item_location, $discount, $discount_type)) {
                    $this->set_cart($original_cart);

                    return false;
                }
            }
        } catch (Throwable $exception) {
            $this->set_cart($original_cart);

            throw $exception;
        }

        return true;
    }

    /**
     * Copies a saved receiving's items and quantities into the current cart.
     */
    public function copy_entire_receiving(int $receiving_id): void
    {
        $this->empty_cart();

        $receiving = $this->receiving->get_info($receiving_id)->getRowArray();
        $this->set_currency(in_array($receiving['currency'] ?? null, ['USD', 'LBP'], true) ? $receiving['currency'] : 'USD');

        foreach ($this->receiving->get_receiving_items($receiving_id)->getResult() as $row) {
            $this->add_item($row->item_id, $row->quantity_purchased, $row->item_location, $row->discount, $row->discount_type, $row->item_unit_price, $row->description, $row->serialnumber, $row->receiving_quantity, $receiving_id, true, (float) ($row->free_quantity ?? 0), (float) ($row->vat_rate ?? 0), $row->pack_unit ?? null, isset($row->pack_price) ? (float) $row->pack_price : null, null, false, ! empty($row->price_includes_vat));
        }
    }

    /**
     * Clears receiving cart state, including its selected currency and saved return rate.
     */
    public function clear_all(): void
    {
        $this->clear_mode();
        $this->empty_cart();
        $this->clear_comment();
        $this->clear_reference();
        $this->clear_supplier_id();
        $this->session->remove('recv_payment_type');
        $this->session->remove('recv_currency');
        $this->session->remove('recv_exchange_rate');
    }

    /**
     * Returns the amount due for a line using the selected VAT-price rule.
     */
    public function get_item_total(float $quantity, float $price, float $discount, ?int $discount_type, float $receiving_quantity, ?float $freeQuantity = null, ?float $vatRate = null, ?float $packPrice = null, bool $priceIncludesVat = false): string
    {
        if ($packPrice !== null || $freeQuantity !== null || $vatRate !== null) {
            return $this->get_item_amounts($quantity, $price, $discount, $discount_type, $receiving_quantity, $freeQuantity ?? 0, $vatRate ?? 0, $packPrice, $priceIncludesVat)['total'];
        }

        $extended_quantity = bcmul($quantity, $receiving_quantity);
        $total             = bcmul($extended_quantity, $price);
        $discount_amount   = $discount;

        if ($discount_type == PERCENT) {    // TODO: === ?
            $discount_fraction = bcdiv($discount, 100);
            $discount_amount   = bcmul($total, $discount_fraction);
        }

        return bcsub($total, $discount_amount);
    }

    /**
     * Calculates net, rounded VAT, and amount due after free units and discounts using fixed decimal precision.
     * An inclusive price extracts VAT from the discounted total; a fixed return discount uses its stored negative sign.
     *
     * @param bool $priceIncludesVat Whether the typed piece or pack price already contains VAT.
     *
     * @return array{net: string, vat: string, total: string}
     */
    public function get_item_amounts(float $quantity, float $price, float $discount, ?int $discountType, float $receivingQuantity, float $freeQuantity = 0, float $vatRate = 0, ?float $packPrice = null, bool $priceIncludesVat = false): array
    {
        $scale = 16;
        $pack  = $receivingQuantity == 0 ? '0' : $this->decimal($receivingQuantity, 3);
        $paid  = bcsub($this->decimal($quantity, 3), $this->decimal($freeQuantity, 3), $scale);
        $gross = $packPrice === null
            ? bcmul(bcmul($this->decimal($price, 2), $paid, $scale), $pack, $scale)
            : bcmul($this->decimal($packPrice, 2), $paid, $scale);
        if ($discountType == PERCENT) {
            $discountAmount = bcdiv(bcmul($gross, $this->decimal($discount, 2), $scale), '100', $scale);
        } else {
            $discountAmount = $this->decimal($discount, 2);
        }

        $net = bcsub($gross, $discountAmount, $scale);
        if ($priceIncludesVat) {
            $total = $net;
            $vat   = $this->round_money(bcdiv(bcmul($total, $this->decimal($vatRate, 3), $scale), bcadd('100', $this->decimal($vatRate, 3), $scale), $scale));
            $net   = bcsub($total, $vat, $scale);

            return ['net' => $net, 'vat' => $vat, 'total' => $total];
        }

        $vat = $this->round_money(bcdiv(bcmul($net, $this->decimal($vatRate, 3), $scale), '100', $scale));

        return [
            'net'   => $net,
            'vat'   => $vat,
            'total' => bcadd($net, $vat, $scale),
        ];
    }

    /**
     * Resolves the receiving VAT rate in the same order as the till's ordinary tax calculation.
     */
    public function get_item_vat_rate(int $itemId): float
    {
        $config   = config(OSPOS::class)->settings;
        $itemInfo = $this->item->get_info($itemId);
        if ((int) ($itemInfo->taxable ?? 1) === 0 || ! empty($config['use_destination_based_tax'])) {
            return 0.0;
        }

        $taxRows = $this->item_taxes->get_info($itemId);
        if ($taxRows !== []) {
            $rate = '0.000';

            foreach ($taxRows as $taxRow) {
                if (is_numeric($taxRow['percent'] ?? null)) {
                    $rate = bcadd($rate, $this->decimal($taxRow['percent'], 3), 3);
                }
            }

            return (float) $rate;
        }

        return is_numeric($config['default_tax_1_rate'] ?? null) ? (float) $config['default_tax_1_rate'] : 0.0;
    }

    /**
     * Formats a number for stable BCMath calculations.
     */
    private function decimal(float|int|string $value, int $places): string
    {
        return number_format((float) $value, $places, '.', '');
    }

    /**
     * Rounds a decimal amount to cents, with halves away from zero.
     */
    private function round_money(string $amount): string
    {
        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        $rounded  = bcdiv(bcmul(bcadd($absolute, '0.005', 16), '100', 16), '100', 2);

        return $negative && bccomp($rounded, '0', 2) !== 0 ? '-' . $rounded : $rounded;
    }

    /**
     * Returns the total payable in dollars for the current receiving cart.
     */
    public function get_total(): string
    {
        $total = 0;

        foreach ($this->get_cart() as $item) {
            $amount = $this->get_item_amounts($item['quantity'], $item['price'], $item['discount'], $item['discount_type'], $item['receiving_quantity'], $item['free_quantity'] ?? 0, $item['vat_rate'] ?? 0, isset($item['pack_price']) ? (float) $item['pack_price'] : null, ! empty($item['price_includes_vat']));
            $total  = bcadd($total, $amount['total'], 8);
        }

        return $total;
    }
}
