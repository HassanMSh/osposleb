<?php

namespace app\Libraries;

use App\Libraries\Return_settlement;
use App\Libraries\Till_layout;
use App\Models\Attribute;
use App\Models\Customer;
use App\Models\Dinner_table;
use App\Models\Enums\Rounding_mode;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Sale;
use App\Models\Stock_location;
use CodeIgniter\Session\Session;
use Config\OSPOS;

/**
 * Sale library
 *
 * Library with utilities to manage sales
 */
class Sale_lib
{
    private Attribute $attribute;
    private Customer $customer;
    private Dinner_table $dinner_table;
    private Item $item;
    private Item_kit_items $item_kit_items;
    private Item_quantity $item_quantity;
    private Item_taxes $item_taxes;
    private Sale $sale;
    private Stock_location $stock_location;
    private Session $session;
    private array $config;
    private array $return_settlement_lbp_cache     = [];
    private array $return_settlement_receipt_cache = [];
    private array $return_settlement_state_cache   = [];
    private array $return_settlement_source_cache  = [];
    private array $return_settlement_tax_cache     = [];

    public function __construct()
    {
        $this->session = session();

        $this->attribute      = model(Attribute::class);
        $this->customer       = model(Customer::class);
        $this->dinner_table   = model(Dinner_table::class);
        $this->item           = model(Item::class);
        $this->item_kit_items = model(Item_kit_items::class);
        $this->item_quantity  = model(Item_quantity::class);
        $this->item_taxes     = model(Item_taxes::class);
        $this->sale           = model(Sale::class);
        $this->stock_location = model(Stock_location::class);
        $this->config         = config(OSPOS::class)->settings;
    }

    public function get_line_sequence_options(): array
    {
        return [
            '0' => lang('Sales.entry'),
            '1' => lang('Sales.group_by_type'),
            '2' => lang('Sales.group_by_category'),
        ];
    }

    /**
     * Returns the three sale modes supported by the shop register with their till labels.
     *
     * @return array<string, string>
     */
    public function get_register_mode_options(): array
    {
        return [
            'sale'       => lang('Sales.mode_sale'),
            'sale_quote' => lang('Sales.quote'),
            'return'     => lang('Sales.return'),
        ];
    }

    public function get_invoice_type_options(): array
    {
        $invoice_types                       = [];
        $invoice_types['invoice']            = lang('Sales.invoice_type_invoice');
        $invoice_types['tax_invoice']        = lang('Sales.invoice_type_tax_invoice');
        $invoice_types['custom_invoice']     = lang('Sales.invoice_type_custom_invoice');
        $invoice_types['custom_tax_invoice'] = lang('Sales.invoice_type_custom_tax_invoice');

        return $invoice_types;
    }

    public function get_cart(): array
    {
        $cart = $this->session->get('sales_cart');
        if (! is_array($cart)) {
            $this->session->set('sales_cart', []);

            return [];
        }

        return $cart;
    }

    /**
     * Filters out lines that are not printed and sorts the rest by the line sequence setting.
     * The restaurant till always sorts by entry sequence.
     */
    public function sort_and_filter_cart(array $cart): array
    {
        if (empty($cart)) {
            return $cart;
        }

        $filtered_cart = [];

        foreach ($cart as $k => $v) {    // TODO: We should not be using single-letter variable names for readability.  Several of these foreach loops should be refactored.
            if ($v['print_option'] == PRINT_YES) {
                if ((($v['offer_id'] ?? null) !== null ? $v['offer_price'] : $v['price']) == 0.0) {
                    $v['discount'] = 0.0;
                }
                $filtered_cart[] = $v;
            }
        }

        // TODO: This set of if/elseif/else needs to be converted to a switch statement
        // Entry sequence (this will render kits in the expected sequence)
        // The restaurant till always uses entry sequence, so an add-on stays under the item it belongs to.
        if ($this->config['line_sequence'] == '0' || Till_layout::get_layout($this->config) === 'restaurant') {
            $sort = [];

            foreach ($filtered_cart as $k => $v) {
                $sort['line'][$k] = $v['line'];
            }
            array_multisort($sort['line'], SORT_ASC, $filtered_cart);
        }
        // Group by Stock Type (nonstock first - type 1, stock next - type 0)
        elseif ($this->config['line_sequence'] == '1') {    // TODO: Need to change these to constants
            $sort = [];

            foreach ($filtered_cart as $k => $v) {
                $sort['stock_type'][$k]  = $v['stock_type'];
                $sort['description'][$k] = $v['description'];
                $sort['name'][$k]        = $v['name'];
            }
            array_multisort($sort['stock_type'], SORT_DESC, $sort['description'], SORT_ASC, $sort['name'], SORT_ASC, $filtered_cart);
        }
        // Group by Item Category
        elseif ($this->config['line_sequence'] == '2') {    // TODO: Need to change these to constants
            $sort = [];

            foreach ($filtered_cart as $k => $v) {
                $sort['category'][$k]    = $v['stock_type'];
                $sort['description'][$k] = $v['description'];
                $sort['name'][$k]        = $v['name'];
            }
            array_multisort($sort['category'], SORT_DESC, $sort['description'], SORT_ASC, $sort['name'], SORT_ASC, $filtered_cart);
        }
        // Group by entry sequence in descending sequence (the Standard)
        else {
            $sort = [];

            foreach ($filtered_cart as $k => $v) {
                $sort['line'][$k] = $v['line'];
            }
            array_multisort($sort['line'], SORT_ASC, $filtered_cart);
        }

        return $filtered_cart;
    }

    /**
     * Sets each line's exact discounted amount, recalculates live discount shares, and applies saved receipt balances.
     */
    public function set_cart(array $cart_data): void
    {
        if ($cart_data === []) {
            $this->clear_sale_discount(false);
            $this->clear_return_sale_discount();
            $this->session->set('sales_cart', []);

            return;
        }

        // add_item() and edit_item() still hold a reference to the line they changed. Copy every
        // line, or the trial carts used to share the discount would change the real cart too.
        $cart = [];

        foreach ($cart_data as $line => $item) {
            $item['sale_discount_share'] = (string) ($item['sale_discount_share'] ?? '0.00');
            $total_item                  = $item + ['quantity' => '0', 'price' => '0.00', 'discount' => '0.00', 'discount_type' => PERCENT];
            $item['exact_total']         = $this->get_cart_item_total($total_item, true, 8);
            $cart[$line]                 = $item;
        }

        $this->recalculate_sale_discount_shares($cart);
        $cart = Return_settlement::applyToCart($cart);
        $this->session->set('sales_cart', $cart);
    }

    /**
     * Refreshes linked return balances from saved receipts and reports when the cashier must review a changed total.
     *
     * @return array{quantity_available: bool, amount_changed: bool} Whether the current quantities remain available and whether amounts changed.
     */
    public function refresh_return_settlement(): array
    {
        $this->forget_return_settlement();
        $cart = $this->get_cart();
        if ($cart === []) {
            return ['quantity_available' => true, 'amount_changed' => false];
        }

        $has_linked_lines = false;

        foreach ($cart as $item) {
            if (($item['return_sale_id'] ?? null) !== null && ($item['return_line'] ?? null) !== null) {
                $has_linked_lines = true;
                break;
            }
        }
        if (! $has_linked_lines) {
            return ['quantity_available' => true, 'amount_changed' => false];
        }

        if (! $this->sale->check_return_links($cart, $this->get_sale_id())) {
            return ['quantity_available' => false, 'amount_changed' => false];
        }

        $before = $this->return_amounts($cart);

        foreach ($cart as $key => $item) {
            if (($item['return_sale_id'] ?? null) === null || ($item['return_line'] ?? null) === null) {
                continue;
            }

            $snapshot = $this->return_line_snapshot((int) $item['return_sale_id'], (int) $item['return_line']);
            if ($snapshot === null) {
                return ['quantity_available' => false, 'amount_changed' => false];
            }

            $cart[$key]['sale_discount_share']   = (string) ($item['return_settlement_normal_share'] ?? $item['sale_discount_share'] ?? '0.00');
            $cart[$key]['return_settlement']     = $this->settlement_metadata($snapshot);
            $cart[$key]['cost_price']            = (string) $snapshot['original']['item_cost_price'];
            $cart[$key]['return_quantity_limit'] = (string) $snapshot['remaining_quantity'];
            unset($cart[$key]['return_settlement_applied_quantity']);
        }

        $this->set_cart($cart);

        return ['quantity_available' => true, 'amount_changed' => $before !== $this->return_amounts($this->get_cart())];
    }

    /**
     * Drops the receipt amounts read earlier, so the next lookup reads them from the database again.
     */
    private function forget_return_settlement(): void
    {
        $this->return_settlement_lbp_cache     = [];
        $this->return_settlement_receipt_cache = [];
        $this->return_settlement_state_cache   = [];
        $this->return_settlement_source_cache  = [];
        $this->return_settlement_tax_cache     = [];
    }

    /**
     * Returns what is left of one receipt line, reading each receipt only once until forget_return_settlement().
     */
    private function return_line_snapshot(int $sale_id, int $line): ?array
    {
        $this->return_settlement_state_cache[$sale_id] ??= $this->sale->get_return_settlement_state($sale_id);

        return $this->sale->get_return_settlement_snapshot($this->return_settlement_state_cache[$sale_id], $line);
    }

    /**
     * Returns the rounded dollar total and the pound total that the till shows for the open cart.
     *
     * @return array{0: string, 1: int}
     */
    private function return_amounts(array $cart): array
    {
        $taxes = (new Tax_lib())->get_taxes($cart);
        $rate  = get_lbp_cart_rate($cart, $this->config['lbp_exchange_rate'] ?? 0) ?? 0;

        return [
            Return_settlement::round((string) $this->get_totals($taxes[0])['total'], 2),
            get_lbp_cart_totals($cart, $taxes[1], $rate)['total'],
        ];
    }

    /**
     * Tells whether the entered payments refund more dollars than the open receipt return is worth.
     *
     * Returns without a receipt and tills that round cash keep their own amounts.
     *
     * @param string|null $total Dollar total of the cart when it is already known, otherwise it is worked out here.
     */
    public function refund_is_too_high(?string $total = null): bool
    {
        $cart = $this->get_cart();
        if ($this->get_payments() === [] || $this->session->get('cash_rounding') || array_filter(array_column($cart, 'return_settlement')) === []) {
            return false;
        }

        $worth = $total === null ? $this->return_amounts($cart)[0] : Return_settlement::round($total, 2);

        return bccomp(Return_settlement::round($this->get_payments_total(), 2), $worth, 2) < 0;
    }

    /**
     * Converts a saved receipt snapshot into cart metadata consumed by the return settlement arithmetic.
     *
     * @param array<string, mixed> $snapshot Source row, prior returns, remaining amounts, and fingerprint.
     *
     * @return array<string, mixed> Session-only metadata for one linked return line.
     */
    private function settlement_metadata(array $snapshot): array
    {
        $metadata = [
            'remaining_quantity'         => (string) $snapshot['remaining_quantity'],
            'remaining_net'              => (string) $snapshot['remaining_net'],
            'remaining_taxes'            => $snapshot['remaining_taxes'],
            'fingerprint'                => (string) $snapshot['fingerprint'],
            'receipt_remaining_net'      => (string) $snapshot['receipt_remaining_net'],
            'receipt_remaining_quantity' => (string) $snapshot['receipt_remaining_quantity'],
        ];

        $source_id = (int) $snapshot['original']['sale_id'];
        $line      = (int) $snapshot['original']['line'];
        $rate      = Till_layout::get_layout($this->config) === 'shop'
            ? lbp_rate_to_save($snapshot['original']['lbp_exchange_rate'] ?? null)
            : null;
        if ($rate !== null) {
            $source_lines  = $this->get_receipt_line_lbp_allocations($source_id);
            $remaining_lbp = (int) ($source_lines[$line] ?? 0);

            foreach ($snapshot['previous_returns'] as $return_row) {
                $remaining_lbp += $this->get_saved_return_line_lbp($return_row, $snapshot['original'], $rate);
            }
            $metadata['remaining_lbp'] = max(0, $remaining_lbp);

            $metadata['receipt_remaining_lbp'] = $this->get_receipt_remaining_lbp($source_id, $snapshot);
        }

        return $metadata;
    }

    /**
     * Returns the pounds still available on the returnable lines of a receipt, using the saved totals of its earlier returns.
     */
    private function get_receipt_remaining_lbp(int $sale_id, array $snapshot): int
    {
        if (isset($this->return_settlement_receipt_cache[$sale_id])) {
            return $this->return_settlement_receipt_cache[$sale_id];
        }

        $shop_layout  = Till_layout::get_layout($this->config) === 'shop';
        $source_lines = $this->get_receipt_line_lbp_allocations($sale_id);
        $paid_lbp     = 0;

        foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $row) {
            if (bccomp((string) $row->quantity_purchased, '0', 8) <= 0) {
                continue;
            }
            if (($row->offer_id ?? null) !== null && (! $shop_layout || ($row->box_kind ?? null) === null)) {
                continue;
            }
            $paid_lbp += (int) ($source_lines[(int) $row->line] ?? 0);
        }

        // Never more than the customer paid for the whole receipt.
        $saved_total = $this->return_source_discount($sale_id)[0]['lbp_total'] ?? null;
        if (is_numeric($saved_total)) {
            $paid_lbp = min($paid_lbp, (int) $saved_total);
        }

        $returns_by_sale = [];

        foreach ($snapshot['receipt_returns'] as $return_row) {
            $returns_by_sale[(int) $return_row['sale_id']][] = $return_row;
        }

        foreach ($returns_by_sale as $return_sale_id => $return_rows) {
            $saved_total = $return_rows[0]['lbp_total'] ?? null;
            $line_count  = (int) ($snapshot['return_sale_line_counts'][$return_sale_id] ?? 0);
            if ($line_count === count($return_rows) && is_numeric($saved_total)) {
                $paid_lbp += (int) $saved_total;

                continue;
            }

            foreach ($return_rows as $return_row) {
                $original = $this->sale->get_return_original_line($sale_id, (int) $return_row['return_line']);
                if ($original !== null) {
                    $paid_lbp += $this->get_saved_return_line_lbp($return_row, (array) $original, lbp_rate_to_save($snapshot['original']['lbp_exchange_rate']) ?? '0');
                }
            }
        }

        return $this->return_settlement_receipt_cache[$sale_id] = max(0, $paid_lbp);
    }

    /**
     * Rebuilds the LL paid for each line of a receipt from its saved rows, so that the lines add up to its saved total.
     *
     * @return array<int, int> Saved LBP amount by original sale line.
     */
    private function get_receipt_line_lbp_allocations(int $sale_id): array
    {
        if (isset($this->return_settlement_lbp_cache[$sale_id])) {
            return $this->return_settlement_lbp_cache[$sale_id];
        }

        $discount_data = $this->sale->get_sale_discount_data($sale_id);
        $rate          = lbp_rate_to_save($discount_data['lbp_exchange_rate'] ?? null);
        if ($rate === null) {
            return [];
        }

        $cart = [];

        foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $row) {
            $offer = $this->get_saved_offer_data($row);
            $item  = [
                'item_id'             => (int) $row->item_id,
                'line'                => (int) $row->line,
                'quantity'            => (string) $row->quantity_purchased,
                'price'               => (string) $row->item_unit_price,
                'discount'            => (string) $row->discount,
                'discount_type'       => (int) $row->discount_type,
                'sale_discount_share' => (string) $row->sale_discount_share,
                'offer_id'            => $offer['offer_id'] ?? null,
                'offer_quantity'      => $offer['offer_quantity'] ?? null,
                'offer_price'         => $offer['offer_price'] ?? null,
                'offer_discount'      => $offer['offer_discount'] ?? '0.00',
                'box_kind'            => $offer['box_kind'] ?? null,
            ];
            $item['discounted_total'] = $this->get_cart_item_total($item, true);
            $item['exact_total']      = $this->get_cart_item_total($item, true, 8);
            if ($discount_data['sale_discount'] !== null && $discount_data['sale_discount_type'] !== null) {
                $item['sale_discount_value'] = (string) $discount_data['sale_discount'];
                $item['sale_discount_type']  = (int) $discount_data['sale_discount_type'];
            }
            $cart[(int) $row->line] = $item;
        }

        $lbp_totals     = get_saved_sale_lbp_totals($cart, $this->sale->get_saved_item_taxes($sale_id), $rate, $discount_data['lbp_total'] ?? null);
        $line_totals    = array_map(static fn (array $line): int => $line['line_total_lbp'], $lbp_totals['lines']);
        $baseline_total = array_sum($line_totals);
        $saved_total    = is_numeric($discount_data['lbp_total'] ?? null) ? (int) $discount_data['lbp_total'] : $lbp_totals['total'];
        $reduction      = $baseline_total - $saved_total;
        $weights        = array_filter(array_map(static fn (array $item): string => $item['sale_discount_share'], $cart), static fn (string $share): bool => bccomp($share, '0', 2) > 0) ?: array_map('strval', $line_totals);
        $weight_total   = array_reduce($weights, static fn (string $sum, string $weight): string => bcadd($sum, $weight, 2), '0');
        $last_line      = array_key_last($weights);
        $running_weight = '0';
        $taken          = 0;

        // What the receipt took off follows the dollar share of each line in steps of 1,000 LL, and the last line takes the rest.
        foreach ($weights as $line => $weight) {
            $running_weight = bcadd($running_weight, $weight, 2);
            $share          = $line === $last_line || bccomp($weight_total, '0', 2) === 0
                ? $reduction - $taken
                : round_lbp_decimal_to_thousand(bcdiv(bcmul((string) $reduction, $running_weight, 8), $weight_total, 8)) - $taken;
            $share = min($share, max(0, $line_totals[$line]));
            $taken += $share;
            $line_totals[$line] -= $share;
        }

        $this->return_settlement_lbp_cache[$sale_id] = $line_totals;

        return $line_totals;
    }

    /**
     * Returns a receipt's saved whole-sale discount and the total of its line shares, reading them once.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function return_source_discount(int $sale_id): array
    {
        if (! isset($this->return_settlement_source_cache[$sale_id])) {
            $share_total = '0.00';

            foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $row) {
                if (bccomp((string) $row->quantity_purchased, '0', 8) > 0) {
                    $share_total = bcadd($share_total, (string) $row->sale_discount_share, 2);
                }
            }
            $this->return_settlement_source_cache[$sale_id] = [$this->sale->get_sale_discount_data($sale_id), $share_total];
        }

        return $this->return_settlement_source_cache[$sale_id];
    }

    /**
     * Rebuilds an earlier return line's LBP amount with the same cart-total helper used by the till.
     */
    private function get_saved_return_line_lbp(array $row, array $original, string $rate): int
    {
        $offer       = $this->get_saved_offer_data((object) $row);
        $return_rate = lbp_rate_to_save($row['lbp_exchange_rate'] ?? null) ?? $rate;
        $item        = [
            'item_id'                         => (int) $row['item_id'],
            'line'                            => (int) $row['line'],
            'quantity'                        => (string) $row['quantity_purchased'],
            'price'                           => (string) $row['item_unit_price'],
            'discount'                        => (string) $row['discount'],
            'discount_type'                   => (int) $row['discount_type'],
            'sale_discount_share'             => (string) $row['sale_discount_share'],
            'sale_discount_frozen'            => true,
            'sale_discount_original_quantity' => (string) $original['quantity_purchased'],
            'sale_discount_original_share'    => (string) $original['sale_discount_share'],
            'return_lbp_rate'                 => $return_rate,
            'offer_id'                        => $offer['offer_id'] ?? null,
            'offer_quantity'                  => $offer['offer_quantity'] ?? null,
            'offer_price'                     => $offer['offer_price'] ?? null,
            'offer_discount'                  => $offer['offer_discount'] ?? '0.00',
            'box_kind'                        => $offer['box_kind'] ?? null,
        ];
        $item['discounted_total']        = $this->get_cart_item_total($item, true);
        $item['exact_total']             = $this->get_cart_item_total($item, true, 8);
        [$source_discount, $share_total] = $this->return_source_discount((int) $original['sale_id']);
        if (($source_discount['sale_discount'] ?? null) !== null && ($source_discount['sale_discount_type'] ?? null) !== null) {
            $item['sale_discount_return_value']       = (string) $source_discount['sale_discount'];
            $item['sale_discount_return_type']        = (int) $source_discount['sale_discount_type'];
            $item['sale_discount_return_share_total'] = $share_total;
            $item['sale_discount_return_saved_rate']  = (string) ($source_discount['lbp_exchange_rate'] ?? '');
        }

        $this->return_settlement_tax_cache[$row['sale_id']] ??= $this->sale->get_saved_item_taxes((int) $row['sale_id']);

        $saved_total   = $row['lbp_total'] ?? null;
        $round_weighed = ! is_numeric($saved_total) || (int) $saved_total % 1000 === 0;

        return (int) get_lbp_cart_totals([(int) $row['line'] => $item], $this->return_settlement_tax_cache[$row['sale_id']], $return_rate, $round_weighed)['total'];
    }

    /**
     * Stores the cashier's whole-sale discount. Shares are recalculated by set_cart().
     */
    public function set_sale_discount(?string $value, ?int $type): void
    {
        if ($value === null || $type === null || bccomp($value, '0', 4) <= 0) {
            $this->clear_sale_discount();

            return;
        }

        $this->session->set('sales_sale_discount', $value);
        $this->session->set('sales_sale_discount_type', $type);
        $cart = $this->session->get('sales_cart');
        if (is_array($cart) && $cart !== []) {
            $this->set_cart($cart);
        }
    }

    public function get_sale_discount(): ?string
    {
        $value = $this->session->get('sales_sale_discount');

        return is_string($value) ? $value : null;
    }

    public function get_sale_discount_type(): ?int
    {
        $type = $this->session->get('sales_sale_discount_type');

        return is_numeric($type) ? (int) $type : null;
    }

    public function clear_sale_discount(bool $recalculate = true): void
    {
        $this->session->remove('sales_sale_discount');
        $this->session->remove('sales_sale_discount_type');

        $cart = $this->session->get('sales_cart');
        if ($recalculate && is_array($cart) && $cart !== []) {
            $this->set_cart($cart);
        }
    }

    /**
     * Return receipts keep the source discount for refund math while return mode clears the live discount.
     */
    public function set_return_sale_discount(?string $value, ?int $type, ?string $original_share_total, ?string $saved_rate = null): void
    {
        if ($value === null || $type === null) {
            $this->clear_return_sale_discount();

            return;
        }

        $this->session->set('sales_return_sale_discount', $value);
        $this->session->set('sales_return_sale_discount_type', $type);
        $this->session->set('sales_return_sale_discount_share_total', $original_share_total ?? '0.00');
        $this->session->set('sales_return_sale_discount_saved_rate', $saved_rate);
    }

    public function get_return_sale_discount(): ?array
    {
        $value = $this->session->get('sales_return_sale_discount');
        $type  = $this->session->get('sales_return_sale_discount_type');

        if (! is_string($value) || ! is_numeric($type)) {
            return null;
        }

        return [
            'value'       => $value,
            'type'        => (int) $type,
            'share_total' => (string) ($this->session->get('sales_return_sale_discount_share_total') ?? '0.00'),
            'saved_rate'  => $this->session->get('sales_return_sale_discount_saved_rate'),
        ];
    }

    public function clear_return_sale_discount(): void
    {
        $this->session->remove('sales_return_sale_discount');
        $this->session->remove('sales_return_sale_discount_type');
        $this->session->remove('sales_return_sale_discount_share_total');
        $this->session->remove('sales_return_sale_discount_saved_rate');
    }

    public function get_sale_discount_share_total(): string
    {
        $total = '0.00';

        foreach ($this->get_cart() as $item) {
            $total = bcadd($total, (string) ($item['sale_discount_share'] ?? '0.00'), 2);
        }

        return $total;
    }

    /**
     * Returns the whole-sale discount details used when saving or printing this cart.
     */
    public function get_sale_discount_details(?string $current_rate = null): array
    {
        $return_discount = $this->get_return_sale_discount();
        if ($return_discount !== null) {
            $value = $return_discount['value'];
            if ($return_discount['type'] === FIXED && bccomp($return_discount['share_total'], '0', 2) > 0) {
                $returned_share = '0.00';

                foreach ($this->get_cart() as $item) {
                    if (empty($item['sale_discount_frozen'])) {
                        continue;
                    }
                    $original_quantity = (string) ($item['sale_discount_original_quantity'] ?? '0');
                    $original_share    = (string) ($item['sale_discount_original_share'] ?? '0.00');
                    $quantity          = $this->absolute_decimal((string) ($item['quantity'] ?? '0'), 8);
                    if (bccomp($original_quantity, '0', 8) > 0 && bccomp($original_share, '0', 2) > 0) {
                        if (bccomp($quantity, $original_quantity, 8) > 0) {
                            $quantity = $original_quantity;
                        }
                        $line_share = bcmul($original_share, bcdiv($quantity, $original_quantity, 8), 8);
                    } else {
                        $line_share = $this->absolute_decimal((string) ($item['sale_discount_share'] ?? '0.00'), 2);
                    }
                    $returned_share = bcadd($returned_share, $line_share, 8);
                }
                $fallback_rate = $current_rate ?? $this->config['lbp_exchange_rate'] ?? $return_discount['saved_rate'];
                $active_rate   = (string) get_receipt_lbp_rate($this->get_cart(), $fallback_rate);
                $rate_ratio    = is_numeric($return_discount['saved_rate'] ?? null) && bccomp((string) $return_discount['saved_rate'], '0', 8) > 0
                    ? bcdiv($active_rate, (string) $return_discount['saved_rate'], 8)
                    : '1';
                $value = (string) round_lbp_decimal_to_thousand(
                    bcmul(bcdiv(bcmul($return_discount['value'], $returned_share, 8), $return_discount['share_total'], 8), $rate_ratio, 8),
                );
                if (! str_contains($value, '.')) {
                    $value .= '.00';
                }
            }

            return [
                'value'       => $value,
                'type'        => $return_discount['type'],
                'share_total' => $return_discount['share_total'],
            ];
        }

        return [
            'value'       => $this->get_sale_discount(),
            'type'        => $this->get_sale_discount_type(),
            'share_total' => $this->get_sale_discount_share_total(),
        ];
    }

    /**
     * Shares a live shop discount using integer minor units and largest remainders.
     * Frozen receipt lines are retained as loaded, so removing another line cannot move their share.
     */
    private function recalculate_sale_discount_shares(array &$cart): void
    {
        $discount = $this->get_sale_discount();
        $type     = $this->get_sale_discount_type();
        if ($discount !== null && (Till_layout::get_layout($this->config) === 'restaurant' || $this->is_return_mode())) {
            $discount = null;
            $type     = null;
        }
        $return_discount = $this->get_return_sale_discount();

        $eligible = [];
        $total    = '0.00';

        foreach ($cart as $key => &$item) {
            unset($item['sale_discount_value'], $item['sale_discount_type'], $item['sale_discount_return_value'], $item['sale_discount_return_type'], $item['sale_discount_return_share_total'], $item['sale_discount_return_saved_rate']);
            if ($discount !== null && $type !== null) {
                $item['sale_discount_value'] = $discount;
                $item['sale_discount_type']  = $type;
            } elseif ($return_discount !== null) {
                $item['sale_discount_return_value']       = $return_discount['value'];
                $item['sale_discount_return_type']        = $return_discount['type'];
                $item['sale_discount_return_share_total'] = $return_discount['share_total'];
                $item['sale_discount_return_saved_rate']  = $return_discount['saved_rate'] ?? null;
            }

            if (! empty($item['sale_discount_frozen'])) {
                continue;
            }

            $item['sale_discount_share'] = '0.00';
            $line_total                  = (string) ($item['discounted_total'] ?? '0.00');
            if (bccomp($line_total, '0', 4) > 0) {
                $eligible[$key] = $line_total;
                $total          = bcadd($total, $line_total, 8);
            }
        }
        unset($item);

        if ($discount === null || $type === null || $eligible === [] || bccomp($total, '0', 4) <= 0) {
            return;
        }

        // Shares are persisted as dollars with two decimals, so allocate cents even
        // when the display currency is configured with fewer decimal places.
        $decimals = 2;
        $tax_data = ['amounts' => [], 'rates' => []];
        $tax_lib  = null;

        $takes_everything = false;
        if ($type === PERCENT) {
            $pool               = bcdiv(bcmul($total, $discount, 8), '100', 8);
            $allocation_weights = $eligible;
        } else {
            $rate = $this->config['lbp_exchange_rate'] ?? null;
            if (! is_numeric($rate) || (float) $rate <= 0) {
                return;
            }

            // Tax_lib remains the sole source of item, default, exemption, and
            // destination tax rates. Its internal Sale_lib only reads session state;
            // it does not call set_cart(), so this lookup cannot recurse.
            $tax_lib            = new Tax_lib();
            $tax_cart           = $cart;
            $baseline_tax_rows  = $tax_lib->get_taxes($tax_cart);
            $cart               = $tax_cart;
            $tax_data           = Tax_lib::get_excluded_tax_data_by_line($baseline_tax_rows[1]);
            $pool               = bcdiv($discount, (string) $rate, 8);
            $allocation_weights = [];
            $baseline_lbp_total = get_lbp_cart_totals($cart, $baseline_tax_rows[1], $rate);
            $takes_everything   = bccomp($discount, (string) ($baseline_lbp_total['total'] + $baseline_lbp_total['sale_discount_reduction_lbp']), 2) >= 0;

            foreach ($eligible as $key => $line_total) {
                $line_number = (string) ($cart[$key]['line'] ?? $key);
                $gross_total = bcadd($line_total, (string) ($tax_data['amounts'][$line_number] ?? '0'), 8);
                if (bccomp($gross_total, '0', 8) > 0) {
                    $allocation_weights[$key] = $gross_total;
                }
            }
        }

        $weight_total = '0';

        foreach ($allocation_weights as $weight) {
            $weight_total = bcadd($weight_total, $weight, 8);
        }

        // Pounds are rounded per unit, so an LL amount equal to the LL total can be worth a few
        // cents less than the dollar total. It still has to leave nothing to pay.
        if ($takes_everything || bccomp($pool, $weight_total, 8) > 0) {
            $pool = $weight_total;
        }
        $pool       = $this->round_decimal_string($pool, $decimals);
        $pool_units = (int) bcmul($pool, '100', 0);

        if ($pool_units <= 0) {
            return;
        }

        $allocated           = 0;
        $remainders          = [];
        $share_units_by_line = [];
        $line_limits         = [];

        foreach ($allocation_weights as $key => $weight) {
            $numerator                 = bcmul((string) $pool_units, $weight, 8);
            $share_units               = (int) bcdiv($numerator, $weight_total, 0);
            $remainders[$key]          = bcsub($numerator, bcmul((string) $share_units, $weight_total, 8), 8);
            $share_units_by_line[$key] = $share_units;
            $line_limits[$key]         = $this->ceil_to_cents($weight);
            $allocated += $share_units;
        }

        $remainder_units = $pool_units - $allocated;
        $keys            = array_keys($remainders);
        usort($keys, static function ($left, $right) use ($remainders, $cart): int {
            $remainder_order = bccomp($remainders[$right], $remainders[$left], 8);

            return $remainder_order !== 0 ? $remainder_order : ((int) ($cart[$left]['line'] ?? $left) <=> (int) ($cart[$right]['line'] ?? $right));
        });

        while ($remainder_units > 0) {
            $given = false;

            foreach ($keys as $key) {
                if ($remainder_units > 0 && $share_units_by_line[$key] < $line_limits[$key]) {
                    $share_units_by_line[$key]++;
                    $remainder_units--;
                    $given = true;
                }
            }
            if (! $given) {
                break;
            }
        }

        foreach ($share_units_by_line as $key => $units) {
            if ($type === FIXED) {
                $line_number = (string) ($cart[$key]['line'] ?? $key);
                $tax_rate    = (string) ($tax_data['rates'][$line_number] ?? '0');
                $factor      = bcadd('1', bcdiv($tax_rate, '100', 8), 8);
                $gross_share = $this->minor_units_to_decimal($units, 2);
                $base_share  = $this->round_decimal_string(bcdiv($gross_share, $factor, 8), 2);
                $max_share   = $this->minor_units_to_decimal($this->ceil_to_cents((string) $eligible[$key]), 2);
                if (bccomp($base_share, $max_share, 2) > 0) {
                    $base_share = $max_share;
                }
                $cart[$key]['sale_discount_share'] = $base_share;
            } else {
                $cart[$key]['sale_discount_share'] = $this->minor_units_to_decimal($units, 2);
            }
        }

        if ($type === FIXED && $tax_lib !== null) {
            $this->align_fixed_discount_to_cent_total($cart, $eligible, $pool, $tax_lib, $baseline_tax_rows[0], $tax_data['rates']);
        }
    }

    /**
     * Moves a deterministic share cent when per-group TVA rounding leaves a cent off the target.
     * TVA rows always come from Tax_lib; if no cent adjustment reaches the target, its rounded TVA wins.
     */
    private function align_fixed_discount_to_cent_total(array &$cart, array $eligible, string $pool, Tax_lib $tax_lib, array $baseline_taxes, array $tax_rates): void
    {
        $baseline_cart = $cart;

        foreach (array_keys($eligible) as $key) {
            $baseline_cart[$key]['sale_discount_share'] = '0.00';
        }
        $baseline_total = $this->cart_total_from_tax_rows($baseline_cart, $baseline_taxes);
        $target_total   = $this->round_decimal_string(bcsub($baseline_total, $pool, 8), 2);
        $line_keys      = array_keys($eligible);
        usort($line_keys, static fn ($left, $right): int => (int) ($cart[$left]['line'] ?? $left) <=> (int) ($cart[$right]['line'] ?? $right));
        $current_total = $baseline_total;

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $tax_cart      = $cart;
            $tax_rows      = $tax_lib->get_taxes($tax_cart);
            $current_total = $this->cart_total_from_tax_rows($tax_cart, $tax_rows[0]);
            if (bccomp($current_total, $target_total, 2) === 0) {
                $cart = $tax_cart;

                return;
            }

            $increase_share = bccomp($current_total, $target_total, 2) > 0;
            $best_cart      = null;
            $best_distance  = null;
            $tried_rates    = [];

            foreach ($line_keys as $key) {
                // A cent has the same effect on every line with the same TVA rate, so one line per rate is enough.
                $tax_rate = (string) ($tax_rates[(string) ($cart[$key]['line'] ?? $key)] ?? '0');
                if (isset($tried_rates[$tax_rate])) {
                    continue;
                }
                $share_units = (int) bcmul((string) ($cart[$key]['sale_discount_share'] ?? '0.00'), '100', 0);
                $line_units  = $this->ceil_to_cents((string) $eligible[$key]);
                $next_units  = $share_units + ($increase_share ? 1 : -1);
                if ($next_units < 0 || $next_units > $line_units) {
                    continue;
                }
                $tried_rates[$tax_rate] = true;

                $trial_cart                              = $cart;
                $trial_cart[$key]['sale_discount_share'] = $this->minor_units_to_decimal($next_units, 2);
                $trial_taxes                             = $tax_lib->get_taxes($trial_cart);
                $trial_total                             = $this->cart_total_from_tax_rows($trial_cart, $trial_taxes[0]);
                $distance                                = bccomp($trial_total, $target_total, 2) >= 0
                    ? bcsub($trial_total, $target_total, 2)
                    : bcsub($target_total, $trial_total, 2);

                if (bccomp($distance, '0', 2) === 0) {
                    $cart = $trial_cart;

                    return;
                }
                if (bccomp($distance, $increase_share ? bcsub($current_total, $target_total, 2) : bcsub($target_total, $current_total, 2), 2) < 0
                    && ($best_distance === null || bccomp($distance, $best_distance, 2) < 0)) {
                    $best_distance = $distance;
                    $best_cart     = $trial_cart;
                }
            }

            if ($best_cart === null) {
                return;
            }

            $cart = $best_cart;
        }
    }

    /**
     * Totals the line bases, shares, and excluded Tax_lib groups at currency precision.
     */
    private function cart_total_from_tax_rows(array $cart, array $taxes): string
    {
        $total = '0.00';

        foreach ($cart as $item) {
            $base  = $this->get_cart_item_total($item, true, 8);
            $total = bcadd($total, bcsub($base, (string) ($item['sale_discount_share'] ?? '0.00'), 8), 8);
        }

        foreach ($taxes as $tax) {
            if (($tax['tax_type'] ?? null) === Tax_lib::TAX_TYPE_EXCLUDED) {
                $total = bcadd($total, (string) $tax['sale_tax_amount'], 8);
            }
        }

        return $this->round_decimal_string($total, 2);
    }

    /**
     * Returns the largest share a line can take: its total in cents, rounded up for weighed items.
     */
    private function ceil_to_cents(string $amount): int
    {
        return (int) bcadd(bcmul($amount, '100', 8), '0.99999999', 0);
    }

    private function minor_units_to_decimal(int $units, int $decimals): string
    {
        $amount = bcdiv((string) $units, (string) (10 ** $decimals), $decimals);

        if (! str_contains($amount, '.')) {
            return $amount . '.00';
        }

        return $amount . str_repeat('0', max(0, 2 - strlen(substr(strrchr($amount, '.'), 1))));
    }

    private function absolute_decimal(string $amount, int $scale): string
    {
        return bccomp($amount, '0', $scale) < 0 ? bcmul($amount, '-1', $scale) : $amount;
    }

    /**
     * Allocates a box return's saved whole-sale discount share and reserves any cent remainder for the final boxes.
     */
    private function box_return_discount_share(string $return_quantity, string $remaining_quantity, string $remaining_share): string
    {
        $return_quantity    = $this->absolute_decimal($return_quantity, 8);
        $remaining_quantity = $this->absolute_decimal($remaining_quantity, 8);
        $remaining_share    = $this->absolute_decimal($remaining_share, 2);
        if (bccomp($remaining_quantity, '0', 8) <= 0 || bccomp($remaining_share, '0', 2) <= 0) {
            return '0.00';
        }
        if (bccomp($return_quantity, $remaining_quantity, 8) >= 0) {
            return bcsub('0', $remaining_share, 2);
        }

        $share = $this->round_decimal_string(bcdiv(bcmul($remaining_share, $return_quantity, 8), $remaining_quantity, 8), 2);
        if (bccomp($share, $remaining_share, 2) >= 0) {
            $share = '0.00';
        }

        return bcsub('0', $share, 2);
    }

    private function round_decimal_string(string $amount, int $decimals): string
    {
        if (bccomp($amount, '0', 8) < 0) {
            return bcmul($this->round_decimal_string(bcmul($amount, '-1', 8), $decimals), '-1', $decimals);
        }

        if ($decimals === 0) {
            return bcadd($amount, '0.5', 0);
        }

        return bcadd($amount, '0.' . str_repeat('0', $decimals) . '5', $decimals);
    }

    /**
     * Clears the cart and its restaurant add-on target.
     */
    public function empty_cart(): void
    {
        $this->session->remove('sales_cart');
        $this->clear_sale_discount(false);
        $this->clear_return_sale_discount();
        $this->clear_restaurant_target_line();
    }

    /**
     * Returns the line selected for restaurant add-ons, or null when none is stored.
     */
    public function get_restaurant_target_line(): ?int
    {
        $line = $this->session->get('sales_restaurant_target_line');

        return is_numeric($line) ? (int) $line : null;
    }

    /**
     * Stores the main cart line selected for restaurant add-ons.
     */
    public function set_restaurant_target_line(int $line): void
    {
        $this->session->set('sales_restaurant_target_line', $line);
    }

    /**
     * Clears the selected restaurant add-on target line.
     */
    public function clear_restaurant_target_line(): void
    {
        $this->session->remove('sales_restaurant_target_line');
    }

    public function remove_temp_items(): void
    {
        // Loop through the cart items and delete temporary items specific to this sale
        $cart = $this->get_cart();

        foreach ($cart as $line => $item) {
            if ($item['item_type'] == ITEM_TEMP) {    // TODO: === ?
                $this->item->delete($item['item_id']);
            }
        }
    }

    public function get_comment(): string
    {
        // Avoid returning a null that results in a 0 in the comment if nothing is set/available
        $comment = $this->session->get('sales_comment');

        return empty($comment) ? '' : $comment;
    }

    public function set_comment(string $comment): void
    {
        $this->session->set('sales_comment', $comment);
    }

    public function clear_comment(): void
    {
        $this->session->remove('sales_comment');
    }

    public function get_invoice_number(): ?string
    {
        return $this->session->get('sales_invoice_number');
    }

    public function get_quote_number(): ?string
    {
        return $this->session->get('sales_quote_number');
    }

    public function get_work_order_number(): ?string
    {
        return $this->session->get('sales_work_order_number');
    }

    public function get_sale_type(): ?int
    {
        return $this->session->get('sale_type', 0);
    }

    public function set_invoice_number(int $invoice_number, bool $keep_custom = false): void
    {
        $current_invoice_number = $this->session->get('sales_invoice_number');

        if (! $keep_custom || empty($current_invoice_number)) {
            $this->session->set('sales_invoice_number', $invoice_number);
        }
    }

    public function set_quote_number(?string $quote_number, bool $keep_custom = false): void
    {
        $current_quote_number = $this->session->get('sales_quote_number');

        if (! $keep_custom || empty($current_quote_number)) {
            $this->session->set('sales_quote_number', $quote_number);
        }
    }

    public function set_work_order_number(?string $work_order_number, bool $keep_custom = false): void
    {
        $current_work_order_number = $this->session->get('sales_work_order_number');

        if (! $keep_custom || empty($current_work_order_number)) {
            $this->session->set('sales_work_order_number', $work_order_number);
        }
    }

    public function set_sale_type(int $sale_type, bool $keep_custom = false): void
    {
        $current_sale_type = $this->session->get('sale_type');

        if (! $keep_custom || empty($current_sale_type)) {
            $this->session->set('sale_type', $sale_type);
        }
    }

    public function clear_invoice_number(): void
    {
        $this->session->remove('sales_invoice_number');
    }

    public function clear_quote_number(): void
    {
        $this->session->remove('sales_quote_number');
    }

    public function clear_work_order_number(): void
    {
        $this->session->remove('sales_work_order_number');
    }

    public function clear_sale_type(): void
    {
        $this->session->remove('sale_type');
    }

    public function set_suspended_id(int $suspended_id): void
    {
        $this->session->set('suspended_id', $suspended_id);
        $this->session->set('suspended_version', $this->sale->get_held_sale_version($suspended_id) ?? '');
    }

    public function get_suspended_id(): int
    {
        return $this->session->get('suspended_id');
    }

    public function get_suspended_version(): ?string
    {
        $version = $this->session->get('suspended_version');

        return $version === null ? null : (string) $version;
    }

    /**
     * Checks whether the validated stored mode is invoice mode.
     */
    public function is_invoice_mode(): bool
    {
        return $this->get_mode() === 'sale_invoice' && $this->config['invoice_enable'];
    }

    /**
     * Checks whether the validated stored mode is receipt mode.
     */
    public function is_sale_by_receipt_mode(): bool    // TODO: This function is not called anywhere in the code.
    {
        return $this->get_mode() === 'sale';
    }

    /**
     * Checks whether the validated stored mode is quote mode.
     */
    public function is_quote_mode(): bool
    {
        return $this->get_mode() === 'sale_quote';
    }

    /**
     * Checks whether the validated stored mode is return mode.
     */
    public function is_return_mode(): bool
    {
        return $this->get_mode() === 'return';
    }

    /**
     * Keeps the removed work-order mode disabled after validating the stored mode.
     */
    public function is_work_order_mode(): bool
    {
        return $this->get_mode() === 'sale_work_order';
    }

    public function set_price_work_orders(string $price_work_orders): void
    {
        $this->session->set('sales_price_work_orders', $price_work_orders);
    }

    public function is_price_work_orders(): bool
    {
        return $this->session->get('sales_price_work_orders') == 'true'    // TODO: === ?
            || $this->session->get('sales_price_work_orders') == '1';    // TODO: === ?
    }

    public function set_print_after_sale(bool $print_after_sale): void
    {
        $this->session->set('sales_print_after_sale', $print_after_sale);
    }

    public function is_print_after_sale(): bool
    {   // TODO: this needs to be converted to a switch statement
        if ($this->config['print_receipt_check_behaviour'] == 'always') {    // TODO: 'behaviour' is the british spelling, but the rest of the code is in American English.  Not a big deal, but noticed. Also ===
            return true;
        }
        if ($this->config['print_receipt_check_behaviour'] == 'never') {    // TODO: === ?
            return false;
        }   // Remember last setting, session based though

        return $this->session->get('sales_print_after_sale') == 'true'    // TODO: === ?
            || $this->session->get('sales_print_after_sale') == '1';    // TODO: === ?
    }

    public function set_email_receipt(string $email_receipt): void
    {
        $this->session->set('sales_email_receipt', $email_receipt);
    }

    public function clear_email_receipt(): void
    {
        $this->session->remove('sales_email_receipt');
    }

    public function is_email_receipt(): bool
    {   // TODO: this needs to be converted to a switch statement
        if ($this->config['email_receipt_check_behaviour'] == 'always') {    // TODO: 'behaviour' is the british spelling, but the rest of the code is in American English.  Not a big deal, but noticed. Also ===
            return true;
        }
        if ($this->config['email_receipt_check_behaviour'] == 'never') {    // TODO: === ?
            return false;
        }   // Remember last setting, session based though

        return $this->session->get('sales_email_receipt') == 'true'    // TODO: === ?
            || $this->session->get('sales_email_receipt') == '1';    // TODO: === ?
    }

    /**
     * Multiple Payments
     */
    public function get_payments(): array
    {
        if (! $this->session->get('sales_payments')) {
            $this->set_payments([]);
        }

        return $this->session->get('sales_payments');
    }

    /**
     * Multiple Payments
     */
    public function set_payments(array $payments_data): void
    {
        $this->session->set('sales_payments', $payments_data);
    }

    /**
     * Adds a new payment to the payments array or updates an existing one.
     * It will also disable cash_mode if a non-qualifying payment type is added.
     */
    public function add_payment(string $payment_id, string $payment_amount, int $cash_adjustment = CASH_ADJUSTMENT_FALSE): void
    {
        $payments = $this->get_payments();
        if (isset($payments[$payment_id])) {
            // payment_method already exists, add to payment_amount
            $payments[$payment_id]['payment_amount'] = bcadd($payments[$payment_id]['payment_amount'], $payment_amount);
        } else {
            // Add to existing array
            $payment = [
                $payment_id => [
                    'payment_type'    => $payment_id,
                    'payment_amount'  => $payment_amount,
                    'cash_refund'     => 0,
                    'cash_adjustment' => $cash_adjustment,
                ],
            ];

            $payments += $payment;
        }

        if ($this->session->get('cash_mode')) {
            if ($this->session->get('cash_rounding') && $payment_id != lang('Sales.cash') && $payment_id != lang('Sales.cash_adjustment')) {
                $this->session->set('cash_mode', CASH_MODE_FALSE);
            }
        }

        $this->set_payments($payments);
    }

    /**
     * Multiple Payments
     */
    public function edit_payment(string $payment_id, float $payment_amount): bool
    {
        $payments = $this->get_payments();
        if (isset($payments[$payment_id])) {
            $payments[$payment_id]['payment_type']   = $payment_id;
            $payments[$payment_id]['payment_amount'] = $payment_amount;
            $this->set_payments($payments);

            return true;
        }

        return false;
    }

    /**
     * Delete the selected payment from the payment array and if cash rounding is enabled
     * and the payment type is one of the cash types then automatically delete the other
     */
    public function delete_payment(string $payment_id): void
    {
        $payments           = $this->get_payments();
        $decoded_payment_id = urldecode($payment_id);

        unset($payments[$decoded_payment_id]);

        $cash_rounding = $this->reset_cash_rounding();

        if ($cash_rounding) {
            if ($decoded_payment_id == lang('Sales.cash')) {    // TODO: === ?
                unset($payments[lang('Sales.cash_adjustment')]);
            }

            if ($decoded_payment_id == lang('Sales.cash_adjustment')) {    // TODO: === ?
                unset($payments[lang('Sales.cash')]);
            }
        }
        $this->set_payments($payments);
    }

    /**
     * Multiple Payments
     */
    public function empty_payments(): void    // TODO: function verbs are very inconsistent in these libraries.
    {
        $this->session->remove('sales_payments');
    }

    /**
     * Retrieve the total payments made, excluding any cash adjustments
     * and establish if cash_mode is in play
     */
    public function get_payments_total(): string
    {
        $subtotal           = '0.0';
        $cash_mode_eligible = CASH_MODE_TRUE;

        foreach ($this->get_payments() as $payments) {
            if (! $payments['cash_adjustment']) {
                $subtotal = bcadd($payments['payment_amount'], $subtotal);
            }
            if (lang('Sales.cash') != $payments['payment_type'] && lang('Sales.cash_adjustment') != $payments['payment_type']) {
                $cash_mode_eligible = CASH_MODE_FALSE;
            }
        }

        if ($cash_mode_eligible && $this->session->get('cash_rounding')) {    // TODO: $cache_mode_eligible will always evaluate to true
            $this->session->set('cash_mode', CASH_MODE_TRUE);
        }

        return $subtotal;
    }

    /**
     * Returns active cart totals rounded once at currency precision, or legacy totals for an older receipt.
     *
     * @param bool $whole_cents Whether to round the goods total once for current payment and display.
     *
     * @return array<string, mixed> Receipt totals and payment coverage state.
     */
    public function get_totals(array $taxes, bool $whole_cents = true): array
    {
        $totals = [];

        $prediscount_subtotal = '0.0';
        $subtotal             = '0.0';
        $total                = '0.0';
        $total_discount       = '0.0';
        $item_count           = 0;
        $total_units          = 0.0;

        $scale = $whole_cents ? 8 : null;

        foreach ($this->get_cart() as $item) {
            if ($item['stock_type'] == HAS_STOCK) {
                $item_count++;
                $total_units += $item['quantity'];
            }

            $discount_amount     = $this->get_cart_item_discount($item, $scale);
            $total_discount      = bcadd($total_discount, $discount_amount, $scale);
            $sale_discount_share = (string) ($item['sale_discount_share'] ?? '0.00');
            if (bccomp($sale_discount_share, '0', 8) !== 0) {
                $total_discount = bcadd($total_discount, $sale_discount_share, $scale);
            }

            $extended_amount            = $this->get_cart_item_total($item, false, $scale);
            $extended_discounted_amount = $this->get_cart_item_total($item, true, $scale);
            if (bccomp($sale_discount_share, '0', 8) !== 0) {
                $extended_discounted_amount = bcsub($extended_discounted_amount, $sale_discount_share, 8);
            }
            $prediscount_subtotal = bcadd($prediscount_subtotal, $extended_amount, $scale);
            $total                = bcadd($total, $extended_discounted_amount, $scale);
            $subtotal             = bcadd($subtotal, $extended_discounted_amount, $scale);
        }

        if ($whole_cents) {
            $total                = $subtotal = $this->rounded_goods_total();
            $prediscount_subtotal = bcadd($total, $total_discount, 8);
        }

        $totals['prediscount_subtotal'] = $prediscount_subtotal;
        $totals['total_discount']       = $total_discount;
        $sales_tax                      = '0';
        $tax_scale                      = $whole_cents ? totals_decimals() : null;

        foreach ($taxes as $tax) {
            if ($tax['tax_type'] === Tax_lib::TAX_TYPE_EXCLUDED) {
                $total     = bcadd($total, $tax['sale_tax_amount'], $tax_scale);
                $sales_tax = bcadd($sales_tax, $tax['sale_tax_amount'], $tax_scale);
            } else {
                $subtotal = bcsub($subtotal, $tax['sale_tax_amount'], $tax_scale);
            }
        }

        $totals['subtotal']  = $subtotal;
        $totals['total']     = $total;
        $totals['tax_total'] = $sales_tax;

        $payment_total           = $this->get_payments_total();
        $totals['payment_total'] = $payment_total;
        $cash_rounding           = $this->session->get('cash_rounding');
        $cash_mode               = $this->session->get('cash_mode');

        if ($cash_rounding) {
            $cash_total           = $this->check_for_cash_rounding($total);
            $totals['cash_total'] = $cash_total;
        } else {
            $cash_total           = $total;
            $totals['cash_total'] = $cash_total;
        }

        $amount_due           = bcsub($total, $payment_total);
        $totals['amount_due'] = $amount_due;

        $cash_amount_due           = bcsub($cash_total, $payment_total);
        $totals['cash_amount_due'] = $cash_amount_due;

        if ($cash_mode) {    // TODO: Convert to ternary notation
            $current_due = $cash_amount_due;
        } else {
            $current_due = $amount_due;
        }

        // 0 decimal -> 1 / 2 = 0.5, 1 decimals -> 0.1 / 2 = 0.05, 2 decimals -> 0.01 / 2 = 0.005
        $threshold = bcpow('10', (string) -totals_decimals()) / 2;

        if ($this->get_mode() == 'return') {    // TODO: Convert to ternary notation.
            $totals['payments_cover_total'] = $current_due > -$threshold;
        } else {
            $totals['payments_cover_total'] = $current_due < $threshold;
        }

        $totals['item_count']             = $item_count;
        $totals['total_units']            = $total_units;
        $totals['cash_adjustment_amount'] = 0.0;

        if ($totals['payments_cover_total']) {
            $totals['cash_adjustment_amount'] = round($cash_total - $totals['total'], totals_decimals(), PHP_ROUND_HALF_UP);
        }

        $cash_mode = $this->session->get('cash_mode');    // TODO: This variable is never used.

        return $totals;
    }

    /**
     * Multiple Payments
     */
    public function get_amount_due(): string
    {
        // Payment totals need to be identified first so that we know whether or not there is a non-cash payment involved
        $payment_total = $this->get_payments_total();
        $sales_total   = $this->get_total();
        $amount_due    = bcsub($sales_total, $payment_total);
        $precision     = totals_decimals();
        $rounded_due   = bccomp((string) round((float) $amount_due, $precision, PHP_ROUND_HALF_UP), '0', $precision);    // TODO: Is round() currency safe?

        // Take care of rounding error introduced by round tripping payment amount to the browser
        return $rounded_due == 0 ? '0' : $amount_due;    // TODO: ===
    }

    public function get_customer(): int
    {
        if (! $this->session->get('sales_customer')) {
            $this->set_customer(-1);    // TODO: Replace -1 with a constant
        }

        return $this->session->get('sales_customer');
    }

    public function set_customer(int $customer_id): void
    {
        $this->session->set('sales_customer', $customer_id);
    }

    public function remove_customer(): void
    {
        $this->session->remove('sales_customer');
    }

    public function get_employee(): int
    {
        if (! $this->session->get('sales_employee')) {
            $this->set_employee(-1);    // TODO: Replace -1 with a constant
        }

        return $this->session->get('sales_employee');
    }

    public function set_employee(int $employee_id): void
    {
        $this->session->set('sales_employee', $employee_id);
    }

    public function remove_employee(): void
    {
        $this->session->remove('sales_employee');
    }

    /**
     * Returns the stored register mode, falling back to receipt mode if it is no longer supported.
     */
    public function get_mode(): string
    {
        $mode = $this->session->get('sales_mode');
        if (! is_string($mode) || ! array_key_exists($mode, $this->get_register_mode_options())) {
            $this->set_mode('sale');

            return 'sale';
        }

        return $mode;
    }

    public function set_mode(string $mode): void
    {
        $this->session->set('sales_mode', $mode);
        if ($mode === 'return') {
            $this->clear_sale_discount();
        }
    }

    public function clear_mode(): void
    {
        $this->session->remove('sales_mode');
    }

    public function get_dinner_table(): ?int
    {
        if (! $this->session->get('dinner_table')) {
            if ($this->config['dinner_table_enable']) {
                $this->set_dinner_table(1);    // TODO: Replace 1 with constant
            }
        }

        return $this->session->get('dinner_table');
    }

    public function set_dinner_table(?int $dinner_table): void
    {
        $this->session->set('dinner_table', $dinner_table);
    }

    public function clear_table(): void
    {
        $this->session->remove('dinner_table');
    }

    public function get_sale_location(): int
    {
        if (! $this->session->get('sales_location')) {
            $this->set_sale_location($this->stock_location->get_default_location_id('sales'));
        }

        return $this->session->get('sales_location');
    }

    public function set_sale_location(int $location): void
    {
        $this->session->set('sales_location', $location);
    }

    public function set_payment_type(string $payment_type): void
    {
        $this->session->set('payment_type', $payment_type);
    }

    public function get_payment_type(): ?string
    {
        return $this->session->get('payment_type');
    }

    public function clear_sale_location(): void
    {
        $this->session->remove('sales_location');
    }

    public function set_giftcard_remainder(string $value): void
    {
        $this->session->set('sales_giftcard_remainder', $value);
    }

    public function get_giftcard_remainder(): ?string
    {
        return $this->session->get('sales_giftcard_remainder');
    }

    public function clear_giftcard_remainder(): void
    {
        $this->session->remove('sales_giftcard_remainder');
    }

    public function set_rewards_remainder(string $value): void
    {
        $this->session->set('sales_rewards_remainder', $value);
    }

    public function get_rewards_remainder(): ?string
    {
        return $this->session->get('sales_rewards_remainder');
    }

    public function clear_rewards_remainder(): void
    {
        $this->session->remove('sales_rewards_remainder');
    }

    /**
     * Rounds quantity and percent discount to the decimals kept by saved sale lines before calculating the cart line.
     * Adds an item, offer, or saved box while keeping its category and restaurant tap order.
     * Restaurant add-ons go after the selected main line's group, and main item taps select their resulting line.
     * Callers can attach the source receipt's saved exchange rate, cost, and settlement snapshot to linked return lines.
     *
     * @noinspection PhpUnused
     */
    public function add_item(string &$item_id, int $item_location, string $quantity = '1', string &$discount = '0.0', int $discount_type = 0, int $price_mode = PRICE_MODE_STANDARD, ?int $kit_price_option = null, ?int $kit_print_option = null, ?string $price_override = null, ?string $description = null, ?string $serialnumber = null, ?int $sale_id = null, bool $include_deleted = false, ?bool $print_option = null, ?bool $line = null, ?string $saved_sale_discount_share = null, bool $frozen_sale_discount = false, ?string $original_quantity = null, ?string $original_sale_discount_share = null, ?int $return_sale_id = null, ?int $return_line = null, ?string $return_quantity_limit = null, ?array $offer = null, ?float $return_lbp_rate = null, ?string $saved_cost_price = null, ?array $return_settlement = null): bool
    {
        $quantity         = round_to_saved_decimals($quantity, 3);
        $applied_discount = $discount_type == PERCENT ? round_to_saved_decimals($discount, 2) : $discount;

        // An offer or box names its item by ID, which may also be another item's barcode.
        $item_info = $offer !== null
            ? $this->item->get_info((int) $item_id)
            : $this->item->get_info_by_id_or_number($item_id, $include_deleted);

        // Make sure item exists
        if (empty($item_info) || ($offer !== null && (int) $item_info->item_id < 1)) {
            $item_id = NEW_ENTRY;

            return false;
        }

        $item_id    = $item_info->item_id;
        $item_type  = $item_info->item_type;
        $stock_type = $item_info->stock_type;

        $price      = $item_info->unit_price;
        $cost_price = $item_info->cost_price;
        if ($saved_cost_price !== null) {
            $cost_price = $saved_cost_price;
        }
        if ($price_override != null) {
            $price = $price_override;
        }

        $offer_data = $offer;
        if ($offer_data !== null) {
            $offer_data['offer_id']       = (int) ($offer_data['offer_id'] ?? 0);
            $offer_data['offer_quantity'] = (string) ($offer_data['offer_quantity'] ?? '0');
            $offer_data['offer_price']    = (string) ($offer_data['offer_price'] ?? '0');
            $offer_data['offer_discount'] = isset($offer_data['offer_discount'])
                ? (string) $offer_data['offer_discount']
                : $this->calculate_offer_discount($quantity, (string) $price, $offer_data['offer_quantity'], $offer_data['offer_price']);
            $offer_data['box_kind'] ??= null;
        }

        if ($price_mode == PRICE_MODE_KIT) {
            if (! ($kit_price_option == PRICE_OPTION_ALL
                || $kit_price_option == PRICE_OPTION_KIT && $item_type == ITEM_KIT
                || $kit_price_option == PRICE_OPTION_KIT_STOCK && $stock_type == HAS_STOCK)) {    // TODO: === ?
                $price            = '0.00';
                $applied_discount = '0.00';
            }

            // If price is zero do not include a discount regardless of type
            if ($price == '0.00') {    // TODO: === ?
                $applied_discount = '0.00';
            }

            // If fixed discount then apply no more than the item price
            if ($discount_type == FIXED) {    // TODO: === ?
                if ($applied_discount > $price) {
                    $applied_discount = $price;
                    $discount -= $applied_discount;
                } else {
                    $discount = 0;
                }
            }
        }

        // Serialization and Description

        // Get all items in the cart so far...
        $items = $this->get_cart();

        // We need to loop through all items in the cart.
        // If the item is already there, get it's key($updatekey).
        // We also need to get the next key that we are going to use in case we need to add the
        // item to the cart. Since items can be deleted, we can't use a count. we use the highest key + 1.

        $maxkey            = 0;                   // Highest key so far
        $itemalreadyinsale = false;    // We did not find the item yet. // TODO: variable naming here does not match the convention
        $insertkey         = 0;                // Key to use for new entry.     // TODO: $insertkey is never used
        $updatekey         = 0;                // Key to use to update(quantity)

        $restaurant_layout = Till_layout::get_layout($this->config) === 'restaurant';
        $is_addon          = Till_layout::is_addon_category($item_info->category ?? null, $this->config);
        $target_line       = null;

        foreach ($items as $item) {
            // We primed the loop so maxkey is 0 the first time.
            // Also, we have stored the key in the element itself so we can compare.
            if ($maxkey <= $item['line']) {    // TODO: variable naming here does not match the convention
                $maxkey = $item['line'];
            }
        }

        if ($restaurant_layout) {
            $target_line = self::resolve_restaurant_target_line($items, $this->get_restaurant_target_line(), $this->config);
            if ($target_line === null) {
                $this->clear_restaurant_target_line();
            } else {
                $this->set_restaurant_target_line($target_line);
            }

            $compare_line = $is_addon
                ? self::get_restaurant_addon_group_end_line($items, $target_line, $this->config)
                : null;

            $updatekey = self::get_restaurant_item_merge_line(
                $items,
                (int) $item_id,
                $item_location,
                (bool) $item_info->is_serialized,
                (string) $price,
                (string) $applied_discount,
                $discount_type,
                $compare_line,
                $return_sale_id,
                $return_line,
                $offer_data,
            );
        } else {
            $updatekey = self::get_shop_item_merge_line(
                $items,
                (int) $item_id,
                $item_location,
                (bool) $item_info->is_serialized,
                (string) $price,
                (string) $applied_discount,
                $discount_type,
                $return_sale_id,
                $return_line,
                $offer_data,
            );
        }

        if ($updatekey !== null && ((bool) ! empty($items[$updatekey]['sale_discount_frozen'])) !== $frozen_sale_discount) {
            $updatekey = null;
        }

        // An old shop sale can hold the same item sold and returned, so a sold line never merges into a returned one.
        if ($updatekey !== null && ! $restaurant_layout && bccomp($quantity, '0', 8) * bccomp((string) $items[$updatekey]['quantity'], '0', 8) < 0) {
            $updatekey = null;
        }

        if ($updatekey !== null) {
            $itemalreadyinsale = true;
            $quantity          = bcadd($quantity, $items[$updatekey]['quantity']);
        }

        $insertkey = $maxkey + 1; // TODO: Does not follow naming conventions.
        // Array/cart records are identified by $insertkey and item_id is just another field.

        if ($price_mode == PRICE_MODE_KIT) {    // TODO: === ?
            if ($kit_print_option == PRINT_ALL) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } elseif ($kit_print_option == PRINT_KIT && $item_type == ITEM_KIT) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } elseif ($kit_print_option == PRINT_PRICED && $price > 0) {    // TODO: === ?
                $print_option_selected = PRINT_YES;
            } else {
                $print_option_selected = PRINT_NO;
            }
        } else {    // TODO: Convert this to ternary notation
            if ($print_option != null) {    // TODO: === ?
                $print_option_selected = $print_option;
            } else {
                $print_option_selected = PRINT_YES;
            }
        }

        $line_data = [
            'quantity'       => $quantity,
            'price'          => $price,
            'discount'       => $applied_discount,
            'discount_type'  => $discount_type,
            'offer_id'       => $offer_data['offer_id'] ?? null,
            'offer_quantity' => $offer_data['offer_quantity'] ?? null,
            'offer_price'    => $offer_data['offer_price'] ?? null,
            'offer_discount' => $offer_data['offer_discount'] ?? '0.00',
            'box_kind'       => $offer_data['box_kind'] ?? null,
        ];
        $total            = $this->get_cart_item_total($line_data);
        $discounted_total = $this->get_cart_item_total($line_data, true);

        if ($this->config['multi_pack_enabled']) {
            $item_info->name .= NAME_SEPARATOR . $item_info->pack_name;
        }

        $attribute_links = $this->attribute->get_link_values($item_id, 'sale_id', $sale_id, Attribute::SHOW_IN_SALES)->getRowObject();

        // Item already exists and is not serialized, add to quantity
        if (! $itemalreadyinsale || $item_info->is_serialized) {
            $item = [
                $insertkey => [
                    'item_id'                         => $item_id,
                    'item_location'                   => $item_location,
                    'stock_name'                      => $this->stock_location->get_location_name($item_location),
                    'line'                            => $insertkey,
                    'name'                            => $item_info->name,
                    'category'                        => $item_info->category ?? '',
                    'item_number'                     => $item_info->item_number,
                    'attribute_values'                => $attribute_links->attribute_values,
                    'attribute_dtvalues'              => $attribute_links->attribute_dtvalues,
                    'description'                     => $description != null ? $description : $item_info->description,
                    'serialnumber'                    => $serialnumber != null ? $serialnumber : '',
                    'allow_alt_description'           => $item_info->allow_alt_description,
                    'is_serialized'                   => $item_info->is_serialized,
                    'quantity'                        => $quantity,
                    'discount'                        => $applied_discount,
                    'discount_type'                   => $discount_type,
                    'in_stock'                        => $this->item_quantity->get_item_quantity($item_id, $item_location)->quantity,
                    'price'                           => $price,
                    'cost_price'                      => $cost_price,
                    'total'                           => $total,
                    'discounted_total'                => $discounted_total,
                    'sale_discount_share'             => $saved_sale_discount_share ?? '0.00',
                    'sale_discount_frozen'            => $frozen_sale_discount,
                    'sale_discount_original_quantity' => $original_quantity ?? '0',
                    'sale_discount_original_share'    => $original_sale_discount_share ?? '0.00',
                    'return_sale_id'                  => $return_sale_id,
                    'return_line'                     => $return_line,
                    'return_quantity_limit'           => $return_quantity_limit,
                    'return_lbp_rate'                 => $return_lbp_rate,
                    'return_settlement'               => $return_settlement,
                    'print_option'                    => $print_option_selected,
                    'stock_type'                      => $stock_type,
                    'item_type'                       => $item_type,
                    'hsn_code'                        => $item_info->hsn_code,
                    'tax_category_id'                 => $item_info->tax_category_id,
                    'offer_id'                        => $offer_data['offer_id'] ?? null,
                    'offer_quantity'                  => $offer_data['offer_quantity'] ?? null,
                    'offer_price'                     => $offer_data['offer_price'] ?? null,
                    'offer_discount'                  => $offer_data['offer_discount'] ?? '0.00',
                    'box_kind'                        => $offer_data['box_kind'] ?? null,
                ],
            ];

            if ($return_sale_id !== null || $return_line !== null) {
                $items += $item;
            } elseif ($restaurant_layout && $is_addon) {
                $result = self::insert_restaurant_addon_line($items, $item[$insertkey], $target_line, $this->config);
                $items  = $result['cart'];
                if ($result['target_line'] === null) {
                    $this->clear_restaurant_target_line();
                } else {
                    $this->set_restaurant_target_line($result['target_line']);
                }
            } else {
                // Add to existing array
                $items += $item;
                if ($restaurant_layout) {
                    $this->set_restaurant_target_line($insertkey);
                }
            }
        } else {
            $line             = &$items[$updatekey];
            $line['quantity'] = $quantity;
            if ($saved_cost_price !== null) {
                $line['cost_price'] = $saved_cost_price;
            }
            if ($offer_data !== null) {
                $line['offer_discount']      = $this->calculate_offer_discount($quantity, (string) $line['price'], $line['offer_quantity'], $line['offer_price']);
                $line_data['price']          = (string) $line['price'];
                $line_data['offer_discount'] = $line['offer_discount'];
                $total                       = $this->get_cart_item_total($line_data);
                $discounted_total            = $this->get_cart_item_total($line_data, true);
            }
            $line['total']            = $total;
            $line['discounted_total'] = $discounted_total;
            if ($frozen_sale_discount) {
                $line['sale_discount_share']             = bcadd((string) ($line['sale_discount_share'] ?? '0.00'), $saved_sale_discount_share ?? '0.00', 2);
                $line['sale_discount_original_quantity'] = bcadd((string) ($line['sale_discount_original_quantity'] ?? '0'), $original_quantity ?? '0', 8);
                $line['sale_discount_original_share']    = bcadd((string) ($line['sale_discount_original_share'] ?? '0.00'), $original_sale_discount_share ?? '0.00', 2);
                $line['sale_discount_frozen']            = true;
            }
            if ($return_settlement !== null) {
                $line['return_settlement'] = $return_settlement;
            }
            if ($restaurant_layout && ! $is_addon) {
                $this->set_restaurant_target_line((int) $updatekey);
            }
        }

        $this->set_cart($items);

        return true;
    }

    /**
     * Returns a restaurant line when item, location, price, and discount terms match the new tap.
     * Price and discount are compared at the full stored precision, not the display precision,
     * so a line whose price was edited by less than one displayed unit is never merged. A supplied
     * comparison line lets add-ons merge with the last line in their target group.
     *
     * @param array    $items           Current cart lines.
     * @param int      $item_id         Item id on the new tap.
     * @param int      $item_location   Stock location on the new tap.
     * @param bool     $is_serialized   Whether the item needs a separate line per unit.
     * @param string   $price           Unit price on the new tap.
     * @param string   $discount        Discount value on the new tap.
     * @param int      $discount_type   Discount mode on the new tap.
     * @param int|null $line_to_compare Line to compare instead of the last cart line.
     *
     * @return int|null Matching line id, or null when a new line is needed.
     */
    public static function get_restaurant_item_merge_line(array $items, int $item_id, int $item_location, bool $is_serialized, string $price, string $discount, int $discount_type, ?int $line_to_compare = null, ?int $return_sale_id = null, ?int $return_line = null, ?array $offer = null): ?int
    {
        if ($is_serialized || $items === []) {
            return null;
        }

        if ($line_to_compare !== null) {
            $last_item = $items[$line_to_compare] ?? null;
        } else {
            $last_item = null;

            foreach ($items as $item) {
                if ($last_item === null || $item['line'] > $last_item['line']) {
                    $last_item = $item;
                }
            }
        }

        if ($last_item === null) {
            return null;
        }

        return self::line_matches_item($last_item, $item_id, $item_location, $price, $discount, $discount_type, $return_sale_id, $return_line, $offer)
            ? (int) $last_item['line']
            : null;
    }

    /**
     * Returns the newest shop line that a scan may join, or null when a new line is needed.
     * A line whose price or discount was edited is left alone, so its unit price and total stay in step.
     *
     * @param array  $items         Current cart lines.
     * @param int    $item_id       Item id on the new scan.
     * @param int    $item_location Stock location on the new scan.
     * @param bool   $is_serialized Whether the item needs a separate line per unit.
     * @param string $price         Unit price on the new scan.
     * @param string $discount      Discount value on the new scan.
     * @param int    $discount_type Discount mode on the new scan.
     */
    public static function get_shop_item_merge_line(array $items, int $item_id, int $item_location, bool $is_serialized, string $price, string $discount, int $discount_type, ?int $return_sale_id = null, ?int $return_line = null, ?array $offer = null): ?int
    {
        if ($is_serialized) {
            return null;
        }

        $merge_line = null;

        foreach ($items as $item) {
            if (self::line_matches_item($item, $item_id, $item_location, $price, $discount, $discount_type, $return_sale_id, $return_line, $offer)) {
                $merge_line = (int) $item['line'];
            }
        }

        return $merge_line;
    }

    /**
     * Checks whether a cart line has the same item, location, pack identity, price, and discount terms as a new scan or tap.
     * Both tills use this check, so they agree on which lines may be merged.
     */
    private static function line_matches_item(array $line, int $item_id, int $item_location, string $price, string $discount, int $discount_type, ?int $return_sale_id = null, ?int $return_line = null, ?array $offer = null): bool
    {
        if (($line['return_sale_id'] ?? null) !== null || ($line['return_line'] ?? null) !== null || $return_sale_id !== null || $return_line !== null) {
            return false;
        }

        $line_offer_id = $line['offer_id'] ?? null;
        if (($offer === null && $line_offer_id !== null) || ($offer !== null && (
            (int) $line_offer_id !== (int) ($offer['offer_id'] ?? 0)
            || bccomp((string) ($line['offer_quantity'] ?? '0'), (string) ($offer['offer_quantity'] ?? '0'), 8) !== 0
            || bccomp((string) ($line['offer_price'] ?? '0'), (string) ($offer['offer_price'] ?? '0'), 8) !== 0
            || ($line['box_kind'] ?? null) !== ($offer['box_kind'] ?? null)
        ))) {
            return false;
        }

        return $line['item_id'] == $item_id    // TODO: === ?
            && $line['item_location'] == $item_location    // TODO: === ?
            && $line['discount_type'] == $discount_type    // TODO: === ?
            && bccomp((string) $line['price'], $price, 8) === 0
            && bccomp((string) $line['discount'], $discount, 8) === 0;
    }

    /**
     * Returns the stored main line when valid, otherwise the last main line in the restaurant cart.
     */
    public static function resolve_restaurant_target_line(array $items, ?int $target_line, array $config): ?int
    {
        $ordered_items = array_values($items);
        usort($ordered_items, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);
        $last_main_line = null;

        foreach ($ordered_items as $item) {
            $line = (int) $item['line'];
            if (Till_layout::is_addon_category($item['category'] ?? null, $config)) {
                continue;
            }

            $last_main_line = $line;
            if ($target_line === $line) {
                return $line;
            }
        }

        return $last_main_line;
    }

    /**
     * Returns the final line in a target main line's add-on group, or the final cart line with no target.
     */
    public static function get_restaurant_addon_group_end_line(array $items, ?int $target_line, array $config): ?int
    {
        $ordered_items = array_values($items);
        usort($ordered_items, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);
        if ($ordered_items === []) {
            return null;
        }

        if ($target_line === null) {
            return (int) $ordered_items[array_key_last($ordered_items)]['line'];
        }

        $in_target_group = false;
        $group_end_line  = null;

        foreach ($ordered_items as $item) {
            if ((int) $item['line'] === $target_line) {
                $in_target_group = true;
                $group_end_line  = $target_line;

                continue;
            }

            if (! $in_target_group) {
                continue;
            }

            if (! Till_layout::is_addon_category($item['category'] ?? null, $config)) {
                break;
            }

            $group_end_line = (int) $item['line'];
        }

        return $group_end_line;
    }

    /**
     * Inserts one add-on after its target group and renumbers cart keys and line fields together.
     *
     * @return array{cart: array, target_line: int|null, inserted_line: int}
     */
    public static function insert_restaurant_addon_line(array $items, array $new_item, ?int $target_line, array $config): array
    {
        $ordered_items = array_values($items);
        usort($ordered_items, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);
        $target_line  = self::resolve_restaurant_target_line($items, $target_line, $config);
        $insert_index = count($ordered_items);

        if ($target_line !== null) {
            foreach ($ordered_items as $index => $item) {
                if ((int) $item['line'] !== $target_line) {
                    continue;
                }

                $insert_index = $index + 1;

                while (
                    isset($ordered_items[$insert_index])
                    && Till_layout::is_addon_category($ordered_items[$insert_index]['category'] ?? null, $config)
                ) {
                    $insert_index++;
                }
                break;
            }
        }

        array_splice($ordered_items, $insert_index, 0, [$new_item]);
        $cart          = [];
        $new_target    = null;
        $inserted_line = $insert_index + 1;

        foreach ($ordered_items as $index => $item) {
            $new_line        = $index + 1;
            $old_line        = (int) ($item['line'] ?? 0);
            $item['line']    = $new_line;
            $cart[$new_line] = $item;

            if ($target_line !== null && $old_line === $target_line) {
                $new_target = $new_line;
            }
        }

        return ['cart' => $cart, 'target_line' => $new_target, 'inserted_line' => $inserted_line];
    }

    /**
     * Deletes a restaurant add-on alone or a main line with its following add-ons, then renumbers the cart.
     *
     * @return array{cart: array, target_line: int|null, deleted_lines: array}
     */
    public static function delete_restaurant_line_group(array $items, int $line, ?int $target_line, array $config): array
    {
        $ordered_items = array_values($items);
        usort($ordered_items, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);
        $target_line    = self::resolve_restaurant_target_line($items, $target_line, $config);
        $selected_index = null;

        foreach ($ordered_items as $index => $item) {
            if ((int) $item['line'] === $line) {
                $selected_index = $index;
                break;
            }
        }

        $deleted_lines = [];
        $new_target    = null;
        if ($selected_index !== null) {
            $selected_is_addon = Till_layout::is_addon_category($ordered_items[$selected_index]['category'] ?? null, $config);
            $delete_end_index  = $selected_index;
            if (! $selected_is_addon) {
                while (
                    isset($ordered_items[$delete_end_index + 1])
                    && Till_layout::is_addon_category($ordered_items[$delete_end_index + 1]['category'] ?? null, $config)
                ) {
                    $delete_end_index++;
                }
            }

            $deleted_lines = array_slice($ordered_items, $selected_index, $delete_end_index - $selected_index + 1);
            array_splice($ordered_items, $selected_index, $delete_end_index - $selected_index + 1);

            if ($target_line !== null) {
                foreach ($ordered_items as $index => $item) {
                    if ((int) $item['line'] === $target_line) {
                        $new_target = $index + 1;
                        break;
                    }
                }
            }
        } else {
            $new_target = $target_line;
        }

        $cart = [];

        foreach ($ordered_items as $index => $item) {
            $new_line        = $index + 1;
            $item['line']    = $new_line;
            $cart[$new_line] = $item;
        }

        return [
            'cart'          => $cart,
            'target_line'   => self::resolve_restaurant_target_line($cart, $new_target, $config),
            'deleted_lines' => $deleted_lines,
        ];
    }

    public function out_of_stock(int $item_id, int $item_location): string
    {
        // Make sure item exists
        if ($item_id != -1) {    // TODO: !== ?.  Also Replace -1 with a constant
            $item_info = $this->item->get_info_by_id_or_number($item_id);

            if ($item_info->stock_type == HAS_STOCK) {    // TODO: === ?
                $item_quantity  = $this->item_quantity->get_item_quantity($item_id, $item_location)->quantity;
                $quantity_added = $this->get_quantity_already_added($item_id, $item_location);

                if ($item_quantity - $quantity_added < 0) {
                    return lang('Sales.quantity_less_than_zero');
                }
                if ($item_quantity - $quantity_added < $item_info->reorder_level) {
                    return lang('Sales.quantity_less_than_reorder_level');
                }
            }
        }

        return '';
    }

    public function get_quantity_already_added(int $item_id, int $item_location): string
    {
        $items                  = $this->get_cart();
        $quantity_already_added = '0.0';

        foreach ($items as $item) {
            if ($item['item_id'] == $item_id && $item['item_location'] == $item_location) {    // TODO: === ?
                $quantity_already_added += $item['quantity'];    // TODO: for precision we likely need to use bcadd() since we are using that everywhere else for quantity
            }
        }

        return $quantity_already_added;
    }

    public function get_item_id(string $line_to_get): int
    {
        $items = $this->get_cart();

        foreach ($items as $line => $item) {
            if ($line == $line_to_get) {
                return $item['item_id'];
            }
        }

        return -1;    // TODO: Replace -1 with constant
    }

    /**
     * Edits cart quantity and terms while keeping saved pack prices; linked shop box returns may change only by whole boxes.
     */
    public function edit_item(string $line, string $description, string $serialnumber, string $quantity, string $discount, ?string $discount_type, ?string $price, ?string $discounted_total = null): bool
    {
        $items = $this->get_cart();
        if (isset($items[$line])) {
            $line       = &$items[$line];
            $offer_line = ($line['offer_id'] ?? null) !== null;
            $box_return = Till_layout::get_layout($this->config) === 'shop'
                && $this->get_mode() === 'return'
                && ($line['box_kind'] ?? null) !== null
                && ! empty($line['return_sale_id']);
            if ($offer_line) {
                $price            = (string) $line['price'];
                $discounted_total = null;
                $serialnumber     = (string) $line['serialnumber'];
                if (Till_layout::get_layout($this->config) === 'shop' && $this->get_mode() !== 'return' && empty($line['return_sale_id'])) {
                    $line['offer_discount'] = $this->calculate_offer_discount(
                        $quantity,
                        $price,
                        (string) $line['offer_quantity'],
                        (string) $line['offer_price'],
                    );
                } elseif ($box_return) {
                    $line['offer_discount'] = $this->calculate_offer_discount(
                        $quantity,
                        $price,
                        (string) $line['offer_quantity'],
                        (string) $line['offer_price'],
                    );
                } else {
                    $quantity = (string) $line['quantity'];
                }
            }
            if ($discounted_total != null && $discounted_total != $line['discounted_total']) {
                // Note when entered the "discounted_total" is expected to be entered without a discount
                $quantity = $this->get_quantity_sold($discounted_total, $price);
            }
            $old_quantity         = (string) ($line['quantity'] ?? '0');
            $line['description']  = $description;
            $line['serialnumber'] = $serialnumber;
            $line['quantity']     = $quantity;
            $line['discount']     = $discount;

            if ($discount_type != null) {
                $line['discount_type'] = $discount_type;
            }

            $line['price']            = $price;
            $line['total']            = $this->get_cart_item_total($line);
            $line['discounted_total'] = $this->get_cart_item_total($line, true);

            if (! empty($line['sale_discount_frozen'])) {
                $original_quantity = (string) ($line['sale_discount_original_quantity'] ?? $this->absolute_decimal($old_quantity, 8));
                $original_share    = (string) ($line['sale_discount_original_share'] ?? $this->absolute_decimal((string) ($line['sale_discount_share'] ?? '0.00'), 2));
                if (bccomp($original_quantity, '0', 8) !== 0) {
                    if ($box_return) {
                        $line['sale_discount_share'] = $this->box_return_discount_share($quantity, $original_quantity, $original_share);
                    } else {
                        $unrounded_share             = bcdiv(bcmul($original_share, $quantity, 8), $original_quantity, 8);
                        $rounded_share               = $this->round_decimal_string($this->absolute_decimal($unrounded_share, 8), 2);
                        $line['sale_discount_share'] = bccomp($unrounded_share, '0', 8) < 0
                            ? bcsub('0', $rounded_share, 2)
                            : $rounded_share;
                    }
                }
            }
            $this->set_cart($items);
        }

        return false;    // TODO: This function will always return false.
    }

    /**
     * Deletes one cart line in Shop mode, or a restaurant main line and its attached add-ons.
     */
    public function delete_item(int $line): void
    {
        $items = $this->get_cart();

        if (Till_layout::get_layout($this->config) === 'restaurant') {
            if (! isset($items[$line])) {
                return;
            }

            $result = self::delete_restaurant_line_group($items, $line, $this->get_restaurant_target_line(), $this->config);

            foreach ($result['deleted_lines'] as $deleted_item) {
                if ($deleted_item['item_type'] == ITEM_TEMP) {
                    $this->item->delete($deleted_item['item_id']);
                }
            }
            $this->set_cart($result['cart']);
            if ($result['target_line'] === null) {
                $this->clear_restaurant_target_line();
            } else {
                $this->set_restaurant_target_line($result['target_line']);
            }

            return;
        }

        $item_type = $items[$line]['item_type'];

        if ($item_type == ITEM_TEMP) {
            $item_id = $items[$line]['item_id'];
            $this->item->delete($item_id);
        }

        unset($items[$line]);
        $this->set_cart($items);
    }

    /**
     * Builds a receipt return from eligible lines with saved price, cost, discount, and settlement data, and reports skipped offers.
     */
    public function return_entire_sale(string $receipt_sale_id, ?string &$error = null): bool
    {
        // POS #
        $pieces      = explode(' ', $receipt_sale_id);
        $sale_id     = isset($pieces[1]) ? (int) $pieces[1] : 0;
        $shop_layout = Till_layout::get_layout($this->config) === 'shop';
        $return_data = $this->sale->get_returnable_sale_data($sale_id, $shop_layout);
        if ($return_data['reason'] !== null) {
            $error = match ($return_data['reason']) {
                'old'            => 'receipt_return_old',
                'offer_only'     => 'offer_return_only',
                'box_only'       => 'box_return_only',
                'box_offer_only' => 'box_offer_return_only',
                'empty'          => 'receipt_return_empty',
                default          => 'receipt_return_unavailable',
            };

            return false;
        }

        $this->empty_cart();
        $this->remove_customer();
        $this->clear_restaurant_target_line();
        $this->forget_return_settlement();

        $discount_data = $this->set_return_sale_discount_from_receipt($sale_id);
        $return_rate   = $shop_layout ? lbp_rate_to_save($discount_data['lbp_exchange_rate'] ?? null) : null;

        foreach ($return_data['items'] as $row) {
            $item_id        = (string) $row->item_id;
            $discount       = (string) $row->discount;
            $quantity       = bcsub('0', (string) $row->remaining_quantity, 8);
            $box_line       = ($row->box_kind ?? null) !== null;
            $original_qty   = $this->absolute_decimal((string) $row->quantity_purchased, 8);
            $original_share = (string) ($row->sale_discount_share ?? '0.00');
            if ($box_line) {
                $original_qty   = (string) $row->remaining_quantity;
                $original_share = (string) ($row->remaining_sale_discount_share ?? '0.00');
                $saved_share    = bcsub('0', $original_share, 2);
            } else {
                $unrounded_share = bcdiv(bcmul($original_share, (string) $row->remaining_quantity, 8), $original_qty, 8);
                $saved_share     = bcsub('0', $this->round_decimal_string($unrounded_share, 2), 2);
            }
            $saved_offer = $box_line ? $this->get_saved_offer_data($row) : null;
            if ($saved_offer !== null) {
                unset($saved_offer['offer_discount']);
            }
            $snapshot   = $this->return_line_snapshot($sale_id, (int) $row->line);
            $settlement = $snapshot === null ? null : $this->settlement_metadata($snapshot);
            $this->add_item($item_id, (int) $row->item_location, $quantity, $discount, (int) $row->discount_type, PRICE_MODE_STANDARD, null, null, (string) $row->item_unit_price, (string) $row->description, (string) $row->serialnumber, null, true, (bool) $row->print_option, null, $saved_share, true, $original_qty, $original_share, $sale_id, (int) $row->line, (string) $row->remaining_quantity, $saved_offer, $return_rate, (string) $row->item_cost_price, $settlement);
        }

        $this->set_customer($this->sale->get_customer($sale_id)->person_id);

        if (! empty($return_data['has_box_line']) && ! empty($return_data['has_offer_line'])) {
            $error = 'box_offer_return_skipped';
        } elseif (! empty($return_data['has_box_line'])) {
            $error = 'box_return_skipped';
        } elseif (! empty($return_data['has_offer_line'])) {
            $error = 'offer_return_skipped';
        }

        return true;
    }

    public function add_item_kit(string $external_item_kit_id, int $item_location, float $discount, string $discount_type, bool $kit_price_option, bool $kit_print_option, ?string &$stock_warning): bool
    {
        // KIT #
        $pieces           = explode(' ', $external_item_kit_id);
        $item_kit_id      = (count($pieces) > 1) ? $pieces[1] : $external_item_kit_id;
        $result           = true;
        $applied_discount = $discount;

        foreach ($this->item_kit_items->get_info($item_kit_id) as $item_kit_item) {
            $result &= $this->add_item($item_kit_item['item_id'], $item_location, $item_kit_item['quantity'], $discount, $discount_type, PRICE_MODE_KIT, $kit_price_option, $kit_print_option);

            if ($stock_warning == null) {
                $stock_warning = $this->out_of_stock($item_kit_item['item_id'], $item_location);
            }
        }

        return $result;
    }

    /**
     * Applies the source receipt's discount details and returns its saved exchange rate for linked lines.
     *
     * @return array<string, mixed> The source receipt's discount and exchange-rate values.
     */
    private function set_return_sale_discount_from_receipt(int $sale_id): array
    {
        $discount_data        = $this->sale->get_sale_discount_data($sale_id);
        $original_share_total = '0.00';

        foreach ($this->sale->get_sale_items_ordered($sale_id)->getResult() as $original_row) {
            if (bccomp((string) $original_row->quantity_purchased, '0', 8) > 0) {
                $original_share_total = bcadd($original_share_total, (string) ($original_row->sale_discount_share ?? '0.00'), 2);
            }
        }
        $this->set_return_sale_discount(
            $discount_data['sale_discount'] ?? null,
            isset($discount_data['sale_discount_type']) ? (int) $discount_data['sale_discount_type'] : null,
            $original_share_total,
            isset($discount_data['lbp_exchange_rate']) ? (string) $discount_data['lbp_exchange_rate'] : null,
        );

        return $discount_data;
    }

    /**
     * Reopens saved sales and returns with their original pack terms and refreshes held box-return shares.
     * Held linked returns also load the current source balance, saved cost, and source exchange rate when reopened.
     * A payment typed before the hold is cleared when it refunds more than the return is still worth.
     * Completed returns keep their saved shares and do not receive source-rate metadata.
     */
    public function copy_entire_sale(int $sale_id): void
    {
        $this->session->set('held_version', $this->sale->get_held_sale_version($sale_id));
        $this->empty_cart();
        $this->forget_return_settlement();
        $this->remove_customer();

        $rows                 = $this->sale->get_sale_items_ordered($sale_id)->getResult();
        $discount_data        = $this->sale->get_sale_discount_data($sale_id);
        $sale_type            = $this->sale->get_sale_type($sale_id);
        $sale_status          = $this->sale->get_sale_status($sale_id);
        $is_return            = $sale_type == SALE_TYPE_RETURN;
        $shop_till            = Till_layout::get_layout($this->config) !== 'restaurant';
        $reopen_live          = $shop_till && ! $is_return && (($sale_status == SUSPENDED && $sale_type == SALE_TYPE_POS) || $sale_type == SALE_TYPE_QUOTE);
        $reopen_held_return   = $shop_till && $is_return && $sale_status == SUSPENDED;
        $settle_held_return   = $is_return && $sale_status == SUSPENDED;
        $returnable_box_lines = [];

        if ($is_return && $shop_till && $sale_status == SUSPENDED) {
            foreach ($rows as $row) {
                if (($row->box_kind ?? null) === null || $row->return_sale_id === null || $row->return_line === null) {
                    continue;
                }

                $original_sale_id = (int) $row->return_sale_id;
                if (! isset($returnable_box_lines[$original_sale_id])) {
                    $returnable                              = $this->sale->get_returnable_sale_data($original_sale_id, true, $sale_id);
                    $returnable_box_lines[$original_sale_id] = array_column($returnable['items'], null, 'line');
                }
            }
        }

        if (! $is_return && $discount_data['sale_discount'] !== null && $discount_data['sale_discount_type'] !== null) {
            $this->set_sale_discount((string) $discount_data['sale_discount'], (int) $discount_data['sale_discount_type']);
        }

        $saved_share_total = '0.00';

        foreach ($rows as $row) {
            $saved_share_total = bcadd($saved_share_total, (string) ($row->sale_discount_share ?? '0.00'), 2);
        }

        $source_sale_id = null;
        if ($reopen_held_return) {
            foreach ($rows as $row) {
                if ($row->return_sale_id !== null && $row->return_line !== null) {
                    $source_sale_id = (int) $row->return_sale_id;
                    break;
                }
            }
        }

        if ($source_sale_id !== null) {
            $discount_data = $this->set_return_sale_discount_from_receipt($source_sale_id);
        } elseif ($is_return && $discount_data['sale_discount'] !== null && $discount_data['sale_discount_type'] !== null) {
            $this->set_return_sale_discount((string) $discount_data['sale_discount'], (int) $discount_data['sale_discount_type'], $this->absolute_decimal($saved_share_total, 2), isset($discount_data['lbp_exchange_rate']) ? (string) $discount_data['lbp_exchange_rate'] : null);
        }

        $source_rate = $source_sale_id !== null ? lbp_rate_to_save($discount_data['lbp_exchange_rate'] ?? null) : null;

        foreach ($rows as $row) {
            $item_id     = (string) $row->item_id;
            $discount    = (string) $row->discount;
            $saved_offer = $this->get_saved_offer_data($row);

            if ($reopen_live && $row->return_sale_id === null) {
                $this->add_item($item_id, (int) $row->item_location, (string) $row->quantity_purchased, $discount, (int) $row->discount_type, PRICE_MODE_STANDARD, null, null, (string) $row->item_unit_price, (string) $row->description, (string) $row->serialnumber, $sale_id, true, (bool) $row->print_option, null, null, false, null, null, null, null, null, $saved_offer);
            } else {
                $return_sale_id = isset($row->return_sale_id) ? (int) $row->return_sale_id : null;
                $return_line    = isset($row->return_line) ? (int) $row->return_line : null;
                $original       = $return_sale_id !== null && $return_line !== null
                    ? $this->sale->get_return_original_line($return_sale_id, $return_line)
                    : null;
                $returnable_box = ($row->box_kind ?? null) !== null && $return_sale_id !== null && $return_line !== null
                    ? ($returnable_box_lines[$return_sale_id][$return_line] ?? null)
                    : null;
                $original_quantity = $returnable_box !== null
                    ? (string) $returnable_box->remaining_quantity
                    : ($original !== null
                    ? (string) $original->quantity_purchased
                    : $this->absolute_decimal((string) $row->quantity_purchased, 8));
                $original_share = $returnable_box !== null
                    ? (string) ($returnable_box->remaining_sale_discount_share ?? '0.00')
                    : ($original !== null
                    ? (string) ($original->sale_discount_share ?? '0.00')
                    : $this->absolute_decimal((string) ($row->sale_discount_share ?? '0.00'), 2));
                $saved_return_share = (string) ($row->sale_discount_share ?? '0.00');
                if ($returnable_box !== null) {
                    $saved_return_share = $this->box_return_discount_share((string) $row->quantity_purchased, $original_quantity, $original_share);
                }
                // In a return, a line without a receipt carries no share of the receipt's whole-sale discount.
                $carries_discount = ! $is_return || $return_sale_id !== null || bccomp($saved_return_share, '0', 2) !== 0;
                $return_limit     = $return_sale_id !== null && $return_line !== null
                    ? $this->sale->get_returnable_line_quantity($return_sale_id, $return_line, $sale_id) ?? '0'
                    : null;
                $return_lbp_rate = $reopen_held_return && $return_sale_id !== null ? $source_rate : null;
                $snapshot        = $settle_held_return && $return_sale_id !== null && $return_line !== null
                    ? $this->return_line_snapshot($return_sale_id, $return_line)
                    : null;
                $settlement = $snapshot === null ? null : $this->settlement_metadata($snapshot);
                // A held share can already be settled, so the ordinary share is worked out again from the receipt line.
                if ($snapshot !== null && $returnable_box === null) {
                    $unrounded_share = bcdiv(
                        bcmul((string) $snapshot['original']['sale_discount_share'], (string) $row->quantity_purchased, 8),
                        (string) $snapshot['original']['quantity_purchased'],
                        8,
                    );
                    $saved_return_share = bccomp($unrounded_share, '0', 8) < 0
                        ? bcsub('0', $this->round_decimal_string($this->absolute_decimal($unrounded_share, 8), 2), 2)
                        : $this->round_decimal_string($unrounded_share, 2);
                }
                $saved_cost = $settle_held_return && $return_sale_id !== null && $return_line !== null
                    ? (string) ($original->item_cost_price ?? $row->item_cost_price)
                    : null;
                $this->add_item($item_id, (int) $row->item_location, (string) $row->quantity_purchased, $discount, (int) $row->discount_type, PRICE_MODE_STANDARD, null, null, (string) $row->item_unit_price, (string) $row->description, (string) $row->serialnumber, $sale_id, true, (bool) $row->print_option, null, $saved_return_share, $carries_discount, $original_quantity, $original_share, $return_sale_id, $return_line, $return_limit, $saved_offer, $return_lbp_rate, $saved_cost, $settlement);
            }
        }

        $this->session->set('cash_mode', CASH_MODE_FALSE);

        // Establish cash_mode for this sale by inspecting the payments
        if ($this->session->get('cash_rounding')) {
            $cash_types_only = true;

            foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $row) {
                $payment_type = localize_payment_type((string) $row->payment_type);

                if ($payment_type != lang('Sales.cash') && $payment_type != lang('Sales.cash_adjustment')) {
                    $cash_types_only = false;
                }
            }
            // TODO: Consider converting to ternary notation.
            // $cash_types_only
            // ? $this->session->set('cash_mode', CASH_MODE_TRUE)
            // : $this->session->set('cash_mode', CASH_MODE_FALSE);
            if ($cash_types_only) {
                $this->session->set('cash_mode', CASH_MODE_TRUE);
            } else {
                $this->session->set('cash_mode', CASH_MODE_FALSE);
            }
        }

        // Now load payments, in the current language so the cart's cash checks match a sale taken in another language
        foreach ($this->sale->get_sale_payments($sale_id)->getResult() as $row) {
            $this->add_payment(localize_payment_type((string) $row->payment_type), $row->payment_amount, $row->cash_adjustment);
        }

        $this->set_customer($this->sale->get_customer($sale_id)->person_id);
        $this->set_employee($this->sale->get_employee($sale_id)->person_id);
        $this->set_quote_number($this->sale->get_quote_number($sale_id));
        $this->set_work_order_number($this->sale->get_work_order_number($sale_id));
        $this->set_sale_type($this->sale->get_sale_type($sale_id));
        $this->set_comment($this->sale->get_comment($sale_id));
        $this->set_dinner_table($this->sale->get_dinner_table($sale_id));
        $this->session->set('sale_id', $sale_id);

        // Another return can lower the amount while this one is held, so a refund typed before that is asked for again.
        if ($settle_held_return && $this->refund_is_too_high()) {
            $this->empty_payments();
        }
    }

    /**
     * Changes legacy fixed discounts to percentages only after a held sale or quote is loaded for continuing.
     *
     * This is intentionally separate from copy_entire_sale(), which also loads saved sales for receipts and reports.
     * Lines linked to a receipt keep their saved discount, so a return refunds what was paid.
     */
    public function convert_fixed_discounts_for_resume(): void
    {
        $sale_discount_value   = $this->get_sale_discount();
        $sale_discount_type    = $this->get_sale_discount_type();
        $convert_sale_discount = $sale_discount_value !== null && $sale_discount_type === FIXED;

        if ($convert_sale_discount) {
            $this->set_sale_discount(null, null);
        }

        $cart = $this->get_cart();

        foreach ($cart as &$item) {
            if ((int) ($item['discount_type'] ?? PERCENT) !== FIXED || isset($item['return_sale_id'], $item['return_line'])) {
                continue;
            }

            $base = ($item['offer_id'] ?? null) !== null
                ? (string) ($item['offer_price'] ?? '0')
                : (string) ($item['price'] ?? '0');
            $percent = '0.00';

            if (bccomp($base, '0', 8) > 0) {
                $percent = bcadd(bcdiv(bcmul((string) ($item['discount'] ?? '0'), '100', 8), $base, 8), '0.005', 2);
                if (bccomp($percent, '100', 2) > 0) {
                    $percent = '100.00';
                }
            }

            $item['discount']         = $percent;
            $item['discount_type']    = PERCENT;
            $item['total']            = $this->get_cart_item_total($item);
            $item['discounted_total'] = $this->get_cart_item_total($item, true);
        }
        unset($item);

        $this->set_cart($cart);

        if (! $convert_sale_discount || $sale_discount_value === null) {
            return;
        }

        $rate = $this->config['lbp_exchange_rate'] ?? null;
        if (! is_numeric($rate) || (float) $rate <= 0) {
            return;
        }

        $cart        = $this->get_cart();
        $tax_details = (new Tax_lib())->get_taxes($cart);
        $lbp_totals  = get_lbp_cart_totals($cart, $tax_details[1], $rate);
        $items_total = array_sum(array_column($lbp_totals['lines'], 'line_total_lbp'));
        if ($items_total <= 0) {
            return;
        }

        $percent = bcadd(bcdiv(bcmul($sale_discount_value, '100', 8), (string) $items_total, 8), '0.005', 2);
        if (bccomp($percent, '100', 2) > 0) {
            $percent = '100.00';
        }
        $this->set_sale_discount($percent, PERCENT);
    }

    /**
     * Reconstructs a saved pack price from the sale row so edits to the current offer or box cannot change a held or reopened line.
     */
    private function get_saved_offer_data(object $row): ?array
    {
        if (($row->offer_id ?? null) === null || bccomp((string) ($row->offer_quantity ?? '0'), '0', 8) <= 0) {
            return null;
        }

        $number_of_offers = bcdiv((string) $row->quantity_purchased, (string) $row->offer_quantity, 8);
        if (bccomp($number_of_offers, '0', 8) === 0) {
            return null;
        }
        $gross = bcsub(
            bcmul((string) $row->quantity_purchased, (string) $row->item_unit_price, 8),
            (string) ($row->offer_discount ?? '0.00'),
            8,
        );

        return [
            'offer_id'       => (int) $row->offer_id,
            'offer_quantity' => (string) $row->offer_quantity,
            'offer_price'    => bcdiv($gross, $number_of_offers, 8),
            'offer_discount' => (string) ($row->offer_discount ?? '0.00'),
            'box_kind'       => $row->box_kind ?? null,
        ];
    }

    public function get_sale_id(): int
    {
        return (int) ($this->session->get('sale_id') ?: NEW_ENTRY);
    }

    public function get_held_version(): ?string
    {
        $version = $this->session->get('held_version');

        return $version === null ? null : (string) $version;
    }

    public function clear_all(): void
    {
        $this->session->set('sale_id', -1);    // TODO: Replace -1 with constant
        $this->session->remove('held_version');
        $this->clear_mode();
        $this->clear_table();
        $this->empty_cart();
        $this->clear_comment();
        $this->clear_email_receipt();
        $this->clear_invoice_number();
        $this->clear_quote_number();
        $this->clear_work_order_number();
        $this->clear_sale_type();
        $this->clear_giftcard_remainder();
        $this->empty_payments();
        $this->remove_customer();
        $this->clear_cash_flags();
    }

    public function clear_cash_flags(): void
    {
        $this->session->remove('cash_rounding');
        $this->session->remove('cash_mode');
        $this->session->remove('payment_type');
    }

    /**
     * Determines if cash rounding should be a consideration for this site
     * It also set resets the cash mode to disabled which will then be re-evaluated when
     * retrieving payments.
     */
    public function reset_cash_rounding(): int
    {
        $cash_rounding_code = $this->config['cash_rounding_code'];

        if (cash_decimals() < totals_decimals() || $cash_rounding_code == Rounding_mode::HALF_FIVE) {    // TODO: convert to ternary notation.
            $cash_rounding = 1;    // TODO: Replace with constant
        } else {
            $cash_rounding = 0;    // TODO: Replace with constant
        }
        $this->session->set('cash_rounding', $cash_rounding);
        $this->session->set('cash_mode', CASH_MODE_FALSE);

        return $cash_rounding;
    }

    public function is_customer_taxable(): bool    // TODO: This function is never called in the code
    {
        $customer_id = $this->get_customer();
        $customer    = $this->customer->get_info($customer_id);

        // Do not charge sales tax if we have a customer that is not taxable
        return $customer->taxable || $customer_id == -1;    // TODO: Replace with constant.  Also, I'm not sure we should be using the or operator instead of || here. $a || $b guarantees that the result of those two get returned.  It's possible that return $a or $b could return just the result of $a since `or` has a lower precedence.
    }

    public function apply_customer_discount(string $discount, int $discount_type): void
    {
        if ($discount_type === FIXED || (float) $discount < 0) {
            return;
        }

        // Get all items in the cart so far...
        $items = $this->get_cart();

        foreach ($items as &$item) {
            // A line returned by receipt keeps the terms of its sale.
            if (($item['return_sale_id'] ?? null) !== null) {
                continue;
            }
            if (($item['offer_id'] ?? null) !== null) {
                continue;
            }

            $quantity = $item['quantity'];
            $price    = $item['price'];

            // Set a new discount only if the current one is 0
            if ($item['discount'] == 0.0) {    // TODO: === ?
                $item['discount']         = $discount;
                $item['total']            = $this->get_item_total($quantity, $price, $discount, $discount_type);
                $item['discounted_total'] = $this->get_item_total($quantity, $price, $discount, $discount_type, true);
            }
        }

        $this->set_cart($items);
    }

    /**
     * Returns the cart's cashier discounts after calculating each percentage from its full line amount.
     */
    public function get_discount(): string
    {
        $discount = '0.0';

        foreach ($this->get_cart() as $item) {
            if ($item['discount'] > '0.0') {
                $item_discount = $this->get_cart_item_discount($item, 8);
                $discount      = bcadd($discount, $item_discount, 8);
            }
        }

        return $discount;
    }

    public function get_subtotal(bool $include_discount = false, bool $exclude_tax = false): string
    {
        return $this->calculate_subtotal($include_discount, $exclude_tax);
    }

    public function get_item_total_tax_exclusive(int $item_id, string $quantity, string $price, string $discount, int $discount_type, bool $include_discount = false, string $sale_discount_share = '0.00', ?array $cart_line = null): string
    {
        $tax_info   = $this->item_taxes->get_info($item_id);
        $item_total = $cart_line === null
            ? $this->get_item_total($quantity, $price, $discount, $discount_type, $include_discount)
            : $this->get_cart_item_total($cart_line, $include_discount);
        if ($include_discount && bccomp($sale_discount_share, '0', 8) !== 0) {
            $item_total = bcsub($item_total, $sale_discount_share, 8);
        }
        $tax_basis = $item_total;

        // Only additive tax here
        foreach ($tax_info as $tax) {
            $tax_percentage = (string) $tax['percent'];
            if ($this->config['tax_included']) {
                $tax_fraction = bcdiv(bcadd('100', $tax_percentage, 8), '100', 8);
                $tax_amount   = bcsub($tax_basis, bcdiv($tax_basis, $tax_fraction, 8), 8);
            } else {
                $tax_amount = bcmul($tax_basis, bcdiv($tax_percentage, '100', 8), 8);
            }
            $item_total = bcsub($item_total, $tax_amount, 8);
        }

        return $item_total;
    }

    // TODO: This function doesn't seem to be called anywhere in the code.

    public function get_extended_total_tax_exclusive(int $item_id, string $discounted_extended_amount, string $quantity, string $price, string $discount = '0.0', int $discount_type = 0, ?array $cart_line = null): string
    {
        $tax_info = $this->item_taxes->get_info($item_id);

        // Only additive tax here
        foreach ($tax_info as $tax) {
            $tax_percentage             = $tax['percent'];
            $discounted_extended_amount = bcsub($discounted_extended_amount, $this->get_item_tax($quantity, $price, $discount, $discount_type, $tax_percentage, '0.00', $cart_line));
        }

        return $discounted_extended_amount;
    }

    /**
     * Returns a line total at the requested precision, or at the existing BCMath default when no scale is supplied.
     *
     * @param int|null $scale Decimals to keep. VAT inside the price needs more, because a weighed line can have five.
     */
    public function get_item_total(string $quantity, string $price, string $discount, int $discount_type, bool $include_discount = false, ?int $scale = null): string
    {
        $total = bcmul($quantity, $price, $scale);
        if ($include_discount) {
            $discount_amount = $this->get_item_discount($quantity, $price, $discount, $discount_type, $scale);

            return bcsub($total, $discount_amount, $scale);
        }

        return $total;
    }

    /**
     * Returns the reduction from the piece-price total to a saved offer or box price.
     */
    public function calculate_offer_discount(string $quantity, string $price, string $offer_quantity, string $offer_price): string
    {
        $number_of_offers = bcdiv($quantity, $offer_quantity, 8);

        return bcsub(bcmul($quantity, $price, 2), bcmul($number_of_offers, $offer_price, 2), 2);
    }

    /**
     * Returns the cart line's discount rounded to cents and with a price of zero or more never more than the line is worth; 100% takes the exact worth.
     */
    public function get_cart_item_discount(array $item, ?int $scale = null): string
    {
        if (($item['offer_id'] ?? null) !== null && isset($item['offer_quantity'], $item['offer_price'])) {
            $calculation_scale = $scale ?? 8;
            $number_of_offers  = bcdiv((string) $item['quantity'], (string) $item['offer_quantity'], $calculation_scale);
            $offer_price       = (string) $item['offer_price'];
            if ((int) $item['discount_type'] === PERCENT) {
                $percent  = (string) $item['discount'];
                $discount = bcmul(bcmul($number_of_offers, $offer_price, $calculation_scale), bcdiv($percent, '100', $calculation_scale), $calculation_scale);
            } else {
                $per_offer_discount = bccomp((string) $item['discount'], $offer_price, $calculation_scale) > 0 ? $offer_price : (string) $item['discount'];
                $discount           = bcmul($number_of_offers, $per_offer_discount, $calculation_scale);
            }

            $rounded_discount = (string) round((float) $discount, totals_decimals(), PHP_ROUND_HALF_UP);
            if ((int) $item['discount_type'] === PERCENT) {
                $gross = bcsub(bcmul((string) $item['quantity'], (string) $item['price'], $calculation_scale), (string) ($item['offer_discount'] ?? '0'), $calculation_scale);

                return $this->get_capped_percent_discount($percent, $discount, $rounded_discount, $gross, (string) $item['price'], $calculation_scale);
            }

            return $rounded_discount;
        }

        return $this->get_item_discount((string) $item['quantity'], (string) $item['price'], (string) $item['discount'], (int) $item['discount_type'], $scale);
    }

    /**
     * Returns the total of a cart line, with its saved offer or box price when it has one.
     *
     * @param int|null $scale Decimals to keep for a line without an offer, the default number when null.
     */
    public function get_cart_item_total(array $item, bool $include_discount = false, ?int $scale = null): string
    {
        if (($item['offer_id'] ?? null) === null) {
            return $this->get_item_total((string) $item['quantity'], (string) $item['price'], (string) $item['discount'], (int) $item['discount_type'], $include_discount, $scale);
        }

        $gross = bcsub(
            bcmul((string) $item['quantity'], (string) $item['price'], 8),
            (string) ($item['offer_discount'] ?? '0.00'),
            8,
        );

        return $include_discount ? bcsub($gross, $this->get_cart_item_discount($item, $scale), $scale ?? 8) : $gross;
    }

    /**
     * Derive the quantity sold based on the new total entered, returning the quanitity rounded to the
     * appropriate decimal positions.
     */
    public function get_quantity_sold(string $total, string $price): string
    {
        return bcdiv($total, $price, quantity_decimals());
    }

    public function get_extended_amount(string $quantity, string $price, string $discount_amount = '0.0'): string
    {
        $extended_amount = bcmul($quantity, $price);

        return bcsub($extended_amount, $discount_amount);
    }

    /**
     * Returns the line's discount rounded to cents and with a price of zero or more never more than the line is worth; 100% takes the exact worth.
     */
    public function get_item_discount(string $quantity, string $price, string $discount, int $discount_type, ?int $scale = null): string
    {
        $calculation_scale = $scale ?? bcscale();
        $total             = bcmul($quantity, $price, $calculation_scale);
        if ($discount_type == PERCENT) {    // TODO: === ?.  Also, ternary notation
            $percent  = $discount;
            $discount = bcmul($total, bcdiv($discount, '100', $calculation_scale), $calculation_scale);
        } else {
            $discount = bcmul($quantity, $discount, $calculation_scale);
        }

        $rounded_discount = (string) round((float) $discount, totals_decimals(), PHP_ROUND_HALF_UP);    // TODO: is this safe with monetary amounts?

        if ($discount_type == PERCENT) {
            return $this->get_capped_percent_discount($percent, $discount, $rounded_discount, $total, $price, $calculation_scale);
        }

        return $rounded_discount;
    }

    /**
     * Returns the rounded percent discount, or the exact line worth at 100% or when rounding would take more than that.
     */
    private function get_capped_percent_discount(string $percent, string $discount, string $rounded_discount, string $total, string $price, int $scale): string
    {
        if (bccomp($percent, '100', 8) === 0 && bccomp($rounded_discount, $total, $scale) !== 0) {
            return $total;
        }

        $total_sign = bccomp($total, '0', $scale);
        if (bccomp($price, '0', $scale) >= 0
            && (($total_sign > 0 && bccomp($discount, $total, $scale) <= 0 && bccomp($rounded_discount, $total, $scale) > 0)
                || ($total_sign < 0 && bccomp($discount, $total, $scale) >= 0 && bccomp($rounded_discount, $total, $scale) < 0))) {
            return $total;
        }

        return $rounded_discount;
    }

    public function get_item_tax(string $quantity, string $price, string $discount, int $discount_type, string $tax_percentage, string $sale_discount_share = '0.00', ?array $cart_line = null): string
    {
        $item_total = $cart_line === null
            ? $this->get_item_total($quantity, $price, $discount, $discount_type, true)
            : $this->get_cart_item_total($cart_line, true);
        if (bccomp($sale_discount_share, '0', 8) !== 0) {
            $item_total = bcsub($item_total, $sale_discount_share, 8);
        }

        if ($this->config['tax_included']) {
            $tax_fraction   = bcdiv(bcadd('100', $tax_percentage), '100');
            $price_tax_excl = bcdiv($item_total, $tax_fraction);

            return bcsub($item_total, $price_tax_excl);
        }

        $tax_fraction = bcdiv($tax_percentage, '100');

        return bcmul($item_total, $tax_fraction);
    }

    public function calculate_subtotal(bool $include_discount = false, bool $exclude_tax = false): string
    {
        $subtotal                   = '0.0';
        $cart                       = $this->get_cart();
        $destination_included_taxes = [];

        if ($exclude_tax && $include_discount && $this->config['tax_included'] && $this->config['use_destination_based_tax']) {
            $has_sale_discount_share = false;

            foreach ($cart as $item) {
                if (bccomp((string) ($item['sale_discount_share'] ?? '0.00'), '0', 8) !== 0) {
                    $has_sale_discount_share = true;
                    break;
                }
            }

            if ($has_sale_discount_share) {
                foreach ((new Tax_lib())->get_taxes($cart)[1] as $tax) {
                    if ($tax['tax_type'] === Tax_lib::TAX_TYPE_INCLUDED) {
                        $destination_included_taxes[(string) $tax['line']][] = (string) $tax['item_tax_amount'];
                    }
                }
            }
        }

        foreach ($cart as $line => $item) {
            if ($exclude_tax && $this->config['tax_included']) {
                $sale_discount_share = (string) ($item['sale_discount_share'] ?? '0.00');
                $tax_line            = (string) ($item['line'] ?? $line);
                if (bccomp($sale_discount_share, '0', 8) !== 0 && isset($destination_included_taxes[$tax_line])) {
                    $line_total = $this->get_cart_item_total($item, true);
                    $line_total = bcsub($line_total, $sale_discount_share, 8);

                    foreach ($destination_included_taxes[$tax_line] as $tax_amount) {
                        $line_total = bcsub($line_total, $tax_amount, 8);
                    }
                    $subtotal = bcadd($subtotal, $line_total, 8);

                    continue;
                }

                $subtotal = bcadd($subtotal, $this->get_item_total_tax_exclusive(
                    $item['item_id'],
                    $item['quantity'],
                    $item['price'],
                    $item['discount'],
                    $item['discount_type'],
                    $include_discount,
                    $include_discount ? (string) ($item['sale_discount_share'] ?? '0.00') : '0.00',
                    $item,
                ));
            } else {
                $line_total = $this->get_cart_item_total($item, $include_discount);
                if ($include_discount) {
                    $sale_discount_share = (string) ($item['sale_discount_share'] ?? '0.00');
                    if (bccomp($sale_discount_share, '0', 8) !== 0) {
                        $line_total = bcsub($line_total, $sale_discount_share, 8);
                        $subtotal   = bcadd($subtotal, $line_total, 8);

                        continue;
                    }
                }
                $subtotal = bcadd($subtotal, $line_total);
            }
        }

        return $subtotal;
    }

    /**
     * Returns the once-rounded goods total plus excluded taxes, with optional cash rounding for payment entry.
     */
    public function get_total(bool $include_cash_rounding = true): string
    {
        $total = $this->rounded_goods_total();

        $cash_mode = $this->session->get('cash_mode');

        if (! $this->config['tax_included']) {
            $cart    = $this->get_cart();
            $tax_lib = new Tax_lib();

            foreach ($tax_lib->get_taxes($cart)[0] as $tax) {
                $total = bcadd($total, $tax['sale_tax_amount'], totals_decimals());
            }
        }

        if ($include_cash_rounding && $cash_mode) {
            $total = $this->check_for_cash_rounding($total);
        }

        return $total;
    }

    /**
     * Returns the discounted goods total rounded once after all cart lines are added.
     *
     * Discounts are in whole cents, so less than one cent can be left on the wrong side of zero. That rest counts as zero,
     * so a free sale pays nothing out and the last grams of a return charge nothing.
     */
    private function rounded_goods_total(): string
    {
        $sold     = '0';
        $returned = '0';

        foreach ($this->get_cart() as $item) {
            $line_total = bcsub($this->get_cart_item_total($item, true, 8), (string) ($item['sale_discount_share'] ?? '0.00'), 8);
            if (bccomp((string) $item['quantity'], '0', 3) < 0) {
                $returned = bcadd($returned, $line_total, 8);
            } else {
                $sold = bcadd($sold, $line_total, 8);
            }
        }

        $cent = bcdiv('1', (string) (10 ** totals_decimals()), totals_decimals());
        if (bccomp($sold, '0', 8) < 0 && bccomp($sold, '-' . $cent, 8) > 0) {
            $sold = '0';
        }
        if (bccomp($returned, '0', 8) > 0 && bccomp($returned, $cent, 8) < 0) {
            $returned = '0';
        }

        return Return_settlement::round(bcadd($sold, $returned, 8), totals_decimals());
    }

    public function get_empty_tables(?int $current_dinner_table_id): array
    {
        return $this->dinner_table->get_empty_tables($current_dinner_table_id);
    }

    public function check_for_cash_rounding(string $total): string
    {
        $cash_decimals      = cash_decimals();
        $cash_rounding_code = $this->config['cash_rounding_code'];

        return Rounding_mode::round_number($cash_rounding_code, (float) $total, $cash_decimals);
    }
}
