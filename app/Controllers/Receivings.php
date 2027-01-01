<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Receiving_lib;
use App\Libraries\Till_layout;
use App\Libraries\Token_lib;
use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_box;
use App\Models\Item_kit;
use App\Models\Item_offer;
use App\Models\Receiving;
use App\Models\Stock_location;
use App\Models\Supplier;
use Config\OSPOS;
use ReflectionException;

class Receivings extends Secure_Controller
{
    private Receiving_lib $receiving_lib;
    private Token_lib $token_lib;
    private Barcode_lib $barcode_lib;
    private Item $item;
    private Item_kit $item_kit;
    private Receiving $receiving;
    private Stock_location $stock_location;
    private Supplier $supplier;
    private array $config;

    /**
     * The operation that counts once and is handled by this request.
     */
    private ?int $current_op = null;

    public function __construct()
    {
        parent::__construct('receivings');

        $this->receiving_lib = new Receiving_lib();
        $this->token_lib     = new Token_lib();
        $this->barcode_lib   = new Barcode_lib();

        $this->item_kit       = model(Item_kit::class);
        $this->item           = model(Item::class);
        $this->receiving      = model(Receiving::class);
        $this->stock_location = model(Stock_location::class);
        $this->supplier       = model(Supplier::class);
        $this->config         = config(OSPOS::class)->settings;
    }

    /**
     * Shows the receiving screen or recovers it when saved locations lost their grants.
     */
    public function getIndex(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        $this->_reload();
    }

    /**
     * Returns search suggestions for an item. Used in app/Views/sales/register.php
     *
     * @noinspection PhpUnused
     */
    public function getItemSearch(): void
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        echo json_encode($suggestions);
    }

    /**
     * Gets stocked-item, saved-box, and kit suggestions for the receiving search field.
     *
     * @noinspection PhpUnused
     */
    public function getStockItemSearch(): void
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->item->get_stock_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);
        if (Till_layout::get_layout($this->config) === 'shop' && in_array($this->receiving_lib->get_mode(), ['receive', 'return'], true) && is_string($search)) {
            $suggestions = array_merge($suggestions, model(Item_box::class)->get_search_suggestions($search));
        }
        $suggestions = array_merge($suggestions, $this->item_kit->get_search_suggestions($search));

        echo json_encode($suggestions);
    }

    /**
     * Returns items and their extra barcodes for updating a missing receiving barcode.
     *
     * @noinspection PhpUnused
     */
    public function getMissingItemSearch(): void
    {
        if (! $this->canResolveMissingReceivingItem()) {
            echo json_encode([]);

            return;
        }

        $search = $this->request->getGet('term');
        if (! is_string($search) || trim($search) === '') {
            echo json_encode([]);

            return;
        }

        $suggestions = $this->item->get_receiving_box_item_suggestions($search);
        $suggestions = array_merge(
            $suggestions,
            model(Item_box::class)->get_search_suggestions($search),
            model(Item_offer::class)->get_receiving_search_suggestions($search),
        );

        echo json_encode($suggestions);
    }

    /**
     * Resolves a saved piece, box, or offer barcode for the missing item picker.
     *
     * @noinspection PhpUnused
     */
    public function postResolveMissingItem(): void
    {
        if (! $this->canResolveMissingReceivingItem()) {
            echo json_encode(['item_id' => null, 'kind' => null]);

            return;
        }

        $lookup = $this->request->getPost('lookup');
        if (! is_string($lookup) || trim($lookup) === '') {
            echo json_encode(['item_id' => null, 'kind' => null]);

            return;
        }
        $lookup = trim($lookup);

        if (Till_layout::get_layout($this->config) !== 'restaurant') {
            $extra_owner = model(Item_barcode::class)->get_owner($lookup);
            if ($extra_owner !== null && (int) $extra_owner->item_deleted === 0 && $this->item->is_receiving_box_item((int) $extra_owner->item_id)) {
                echo json_encode(['item_id' => (int) $extra_owner->item_id, 'kind' => 'piece']);

                return;
            }
        }

        $owner = $this->item->get_item_number_owner($lookup);
        if ($owner !== null && (int) $owner->deleted === 0 && $this->item->is_receiving_box_item((int) $owner->item_id)) {
            echo json_encode(['item_id' => (int) $owner->item_id, 'kind' => 'piece']);

            return;
        }

        $named_item = $this->item->get_receiving_box_item_by_name($lookup);
        if ($named_item !== null) {
            echo json_encode(['item_id' => (int) $named_item->item_id, 'kind' => 'item']);

            return;
        }

        $box = model(Item_box::class)->get_by_number($lookup);
        if ($box !== null && (int) $box['item_deleted'] === 0 && $this->item->is_receiving_box_item((int) $box['item_id'])) {
            echo json_encode(['item_id' => (int) $box['item_id'], 'kind' => 'box']);

            return;
        }

        $offer = model(Item_offer::class)->get_offer_by_number($lookup);
        if ($offer !== null && (int) $offer->offer_deleted === 0 && (int) $offer->item_deleted === 0
            && $this->item->is_receiving_box_item((int) $offer->item_id)
        ) {
            echo json_encode(['item_id' => (int) $offer->item_id, 'kind' => 'offer']);

            return;
        }

        echo json_encode(['item_id' => null, 'kind' => null]);
    }

    /**
     * Changes receiving mode or stock locations after checking the cart and current location access.
     * A Return mode change is refused when saved-delivery and other lines are both present.
     *
     * @noinspection PhpUnused
     */
    public function postChangeMode(): void
    {
        $stock_destination   = $this->request->getPost('stock_destination', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $stock_source        = $this->request->getPost('stock_source', FILTER_SANITIZE_NUMBER_INT);
        $requested_locations = [];

        if ($stock_source) {
            $requested_locations[] = $stock_source;
        }
        if ($stock_destination) {
            $requested_locations[] = $stock_destination;
        }

        if (! $this->hasReceivingLocationAccess($requested_locations)) {
            return;
        }

        $same_locations = (! $stock_source || $stock_source == $this->receiving_lib->get_stock_source())
            && (! $stock_destination || $stock_destination == $this->receiving_lib->get_stock_destination());
        $mode = $this->request->getPost('mode', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        if ($same_locations && $mode === 'return') {
            $line_sources = $this->receiving_lib->get_cart_line_sources();
            if ($line_sources['saved_receiving'] && $line_sources['other']) {
                $this->_reload(['error' => lang('Receivings.delivery_and_others_mixed')]);

                return;
            }
        }

        $this->persistPostedSupplierSelection();

        if ($same_locations) {
            $this->receiving_lib->clear_reference();
            $previous_mode = $this->receiving_lib->get_mode();
            $this->receiving_lib->set_mode($mode);
            $this->receiving_lib->apply_mode_to_lines($previous_mode);
        } elseif ($this->stock_location->is_allowed_location($stock_source, 'receivings')) {
            $this->receiving_lib->set_stock_source($stock_source);
            $this->receiving_lib->set_stock_destination($stock_destination);
        }

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Changes the receiving currency after checking the active location grants.
     */
    public function postChangeCurrency(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        $repeated = $this->beginBackgroundMutation('idempotent') === 'duplicate';
        if (! $repeated) {
            $this->persistPostedSupplierSelection();
        }

        $currency = $this->request->getPost('currency');
        if (is_string($currency) && in_array($currency, ['USD', 'LBP'], true)) {
            // A repeated change is already saved, but its typed amount is still in the other currency.
            $previous_currency = $repeated ? ($currency === 'USD' ? 'LBP' : 'USD') : $this->receiving_lib->get_currency();
            $amount_tendered   = $this->request->getPost('amount_tendered');
            $data              = [];
            if (is_string($amount_tendered) && trim($amount_tendered) !== '') {
                $parsed_amount = parse_decimals($amount_tendered);
                $rate          = $this->receiving_lib->get_exchange_rate($this->config['lbp_exchange_rate'] ?? 0);
                if (is_numeric($parsed_amount) && is_numeric($rate) && (float) $rate > 0) {
                    $converted = $previous_currency == 'USD' && $currency == 'LBP'
                        ? round((float) $parsed_amount * (float) $rate, 0, PHP_ROUND_HALF_UP)
                        : ($previous_currency == 'LBP' && $currency == 'USD' ? (float) $parsed_amount / (float) $rate : (float) $parsed_amount);
                    $data['amount_tendered_input'] = $currency == 'LBP'
                        ? format_lbp_input($converted)
                        : to_currency_no_money(number_format($converted, 2, '.', ''));
                }
            }

            if ($repeated) {
                // Another tab may have changed the currency back since; the converted amount would then be wrong.
                $this->_reload($this->receiving_lib->get_currency() === $currency ? $data : []);

                return;
            }

            $this->receiving_lib->set_currency($currency);
            if (is_string($this->request->getPost('comment'))) {
                $this->receiving_lib->set_comment($this->postedText('comment'));
            }
            if (is_string($this->request->getPost('recv_reference'))) {
                $this->receiving_lib->set_reference($this->postedText('recv_reference'));
            }
            $this->_reload($data);

            return;
        }

        $this->_reload();
    }

    /**
     * Refreshes existing cart lines after an item is saved from the receiving dialog.
     */
    public function postRefreshItem(): void
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        if (! $this->employee->has_grant('items', $employee_id)) {
            echo view('no_access', ['module_name' => lang('Module.items'), 'permission_id' => 'items']);

            return;
        }
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if ($this->beginBackgroundMutation('idempotent') === 'duplicate') {
            $this->_reload();

            return;
        }

        $this->persistPostedSupplierSelection();

        if (is_string($this->request->getPost('comment'))) {
            $this->receiving_lib->set_comment($this->postedText('comment'));
        }
        if (is_string($this->request->getPost('recv_reference'))) {
            $this->receiving_lib->set_reference($this->postedText('recv_reference'));
        }

        $item_id = filter_var($this->request->getPost('item_id'), FILTER_VALIDATE_INT);
        if ($item_id === false || $item_id < 1) {
            $this->_reload(['error' => lang('Receivings.unable_to_add_item')]);

            return;
        }

        if (! $this->receiving_lib->refresh_item($item_id)) {
            $this->_reload(['error' => lang('Receivings.unable_to_add_item')]);

            return;
        }

        $this->_reload();
    }

    /**
     * Stores the receiving comment as typed, trimmed but not HTML-encoded.
     *
     * @noinspection PhpUnused
     */
    public function postSetComment(): void
    {
        $this->receiving_lib->set_comment($this->postedText('comment'));
        if ($this->request->isAJAX()) {
            $this->_reload();
        }
    }

    /**
     * Sets the print after sale flag for the receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postSetPrintAfterSale(): void
    {
        if ($this->answeredEarlierSave()) {
            return;
        }

        $this->receiving_lib->set_print_after_sale($this->request->getPost('recv_print_after_sale') != null);
        if ($this->request->isAJAX()) {
            $this->_reload();
        }
    }

    /**
     * Stores the receiving reference as typed, trimmed but not HTML-encoded.
     *
     * @noinspection PhpUnused
     */
    public function postSetReference(): void
    {
        if ($this->answeredEarlierSave()) {
            return;
        }

        $this->receiving_lib->set_reference($this->postedText('recv_reference'));
        if ($this->request->isAJAX()) {
            $this->_reload();
        }
    }

    /**
     * Stores the chosen payment type for the open receiving.
     *
     * @noinspection PhpUnused
     */
    public function postSetPaymentType(): void
    {
        if ($this->answeredEarlierSave()) {
            return;
        }

        $this->keepPostedPaymentType();
        if ($this->request->isAJAX()) {
            $this->_reload();
        }
    }

    /**
     * Keeps a posted payment type for the open receiving when it is one of the offered types.
     */
    private function keepPostedPaymentType(): void
    {
        $payment_type = $this->request->getPost('payment_type');
        if (is_string($payment_type) && array_key_exists($payment_type, $this->receiving->get_payment_options())) {
            $this->receiving_lib->set_payment_type($payment_type);
        }
    }

    /**
     * Stores a requested merchant only when it is active or already selected in this receiving.
     *
     * @noinspection PhpUnused
     */
    public function postSetSupplier(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if ($this->answeredEarlierSave()) {
            return;
        }

        $this->persistPostedSupplierSelection();
        if ($this->request->isAJAX()) {
            $this->_reload();
        }
    }

    /**
     * Checks access, adds the requested entry, and reports owners for visible refused scans.
     * A return never mixes the lines of a saved delivery with other lines.
     *
     * @noinspection PhpUnused
     */
    public function postAdd(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if ($this->beginBackgroundMutation('idempotent') === 'duplicate') {
            $this->_reload($this->postedRefusedScanOwnerData());

            return;
        }

        $this->persistPostedSupplierSelection();
        $refused_scan_owner_data = $this->postedRefusedScanOwnerData();

        $data = [];

        $mode                                     = $this->receiving_lib->get_mode();
        $item_id_or_number_or_item_kit_or_receipt = $this->request->getPost('item', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $raw_scan                                 = $this->request->getPost('item');
        $scanned_barcode                          = is_string($raw_scan) ? trim($raw_scan) : '';
        $this->token_lib->parse_barcode($quantity, $price, $item_id_or_number_or_item_kit_or_receipt);
        $quantity      = ($mode == 'receive' || $mode == 'requisition') ? $quantity : -$quantity;
        $item_location = $this->receiving_lib->get_stock_source();
        $discount      = $this->config['default_receivings_discount'];
        $discount_type = $this->config['default_receivings_discount_type'];

        // An exact box barcode comes before a delivery whose reference is the same number.
        $box = Till_layout::get_layout($this->config) === 'shop' && in_array($mode, ['receive', 'return'], true)
            ? model(Item_box::class)->get_by_number($scanned_barcode)
            : null;
        $receiving_id = $box === null && $mode == 'return'
            ? $this->receiving->get_id_by_number($item_id_or_number_or_item_kit_or_receipt)
            : null;
        $is_delivery_number = $receiving_id !== null;
        $line_sources       = $this->receiving_lib->get_cart_line_sources();

        if ($mode == 'return' && ! $is_delivery_number && $line_sources['saved_receiving']) {
            $data['error'] = lang('Receivings.delivery_and_others_mixed');
        } elseif ($box !== null) {
            if (! $this->addReceivingBox($box, $scanned_barcode, $quantity, $item_location, (float) $discount, (int) $discount_type)) {
                $data['error'] = lang('Receivings.unable_to_add_item');
            }
        } elseif ($is_delivery_number) {
            if ($this->hasSavedReceivingLocationAccess([$receiving_id])) {
                if (! $this->isPlainDelivery($receiving_id)) {
                    $data['error'] = lang('Receivings.only_deliveries_returned');
                } elseif ($line_sources['other']) {
                    $data['error'] = lang('Receivings.delivery_and_others_mixed');
                } elseif (! $this->receiving_lib->return_entire_receiving($receiving_id)) {
                    $data['error'] = lang('Receivings.pack_size_non_negative');
                }
            } else {
                $data['error'] = lang('Receivings.unable_to_add_item');
            }
        } elseif ($this->item_kit->is_valid_item_kit($item_id_or_number_or_item_kit_or_receipt)) {
            if (! $this->receiving_lib->add_item_kit($item_id_or_number_or_item_kit_or_receipt, $item_location, $discount, $discount_type)) {
                $data['error'] = lang('Receivings.pack_size_non_negative');
            }
        } else {
            if (! $this->receiving_lib->add_item($item_id_or_number_or_item_kit_or_receipt, $quantity, $item_location, $discount, $discount_type)) {
                $data['error'] = lang('Receivings.unable_to_add_item');
                if ($this->canResolveMissingReceivingItem() && $this->isUnknownReceivingBarcode($scanned_barcode)) {
                    $data['unknown_barcode'] = $scanned_barcode;
                }
            }
        }

        $this->_reload(array_merge($data, $refused_scan_owner_data));    // TODO: Hungarian notation
    }

    /**
     * Adds the unit that owns the scanned barcode after its item was saved.
     * A new item saved with another barcode is added as one piece, and an existing item without this barcode is refused, so the scan stays in the list.
     * Returns owners for visible refused scans with the receiving partial.
     *
     * @noinspection PhpUnused
     */
    public function postAddAssignedBarcode(): void
    {
        if (! $this->hasReceivingLocationAccess() || ! $this->canResolveMissingReceivingItem()) {
            return;
        }

        if ($this->beginBackgroundMutation('idempotent') === 'duplicate') {
            $this->_reload($this->postedRefusedScanOwnerData());

            return;
        }

        $this->persistPostedSupplierSelection();
        $refused_scan_owner_data = $this->postedRefusedScanOwnerData();

        $barcode = $this->request->getPost('item');
        $item_id = $this->request->getPost('item_id');
        if (! is_string($barcode) || trim($barcode) === '' || ! is_numeric($item_id) || (int) $item_id < 1) {
            $this->_reload($refused_scan_owner_data);

            return;
        }
        $barcode = trim($barcode);
        $item_id = (int) $item_id;

        $location      = $this->receiving_lib->get_stock_source();
        $discount      = (float) $this->config['default_receivings_discount'];
        $discount_type = (int) $this->config['default_receivings_discount_type'];
        $item_owner    = $this->item->get_item_number_owner($barcode);
        $owns_piece    = $item_owner !== null && (int) $item_owner->deleted === 0 && (int) $item_owner->item_id === $item_id;
        if (! $owns_piece && Till_layout::get_layout($this->config) !== 'restaurant') {
            $extra_owner = model(Item_barcode::class)->get_owner($barcode);
            $owns_piece  = $extra_owner !== null && (int) $extra_owner->item_deleted === 0 && (int) $extra_owner->item_id === $item_id;
        }
        $box = $owns_piece ? null : model(Item_box::class)->get_by_number($barcode);

        if ($box !== null && (int) $box['item_id'] === $item_id) {
            $added = $this->addReceivingBox($box, $barcode, 1, $location, $discount, $discount_type);
        } else {
            $added = ($owns_piece || $this->request->getPost('new_item') === '1')
                && $this->receiving_lib->add_item((string) $item_id, 1, $location, $discount, $discount_type, addById: true);
        }

        $data = $added ? [] : [
            'error'           => lang('Receivings.unable_to_add_item'),
            'unknown_barcode' => $this->isUnknownReceivingBarcode($barcode) ? $barcode : '',
        ];
        $this->_reload(array_merge($data, $refused_scan_owner_data));
    }

    /**
     * Returns the live item that owns each posted refused code, for at most 200 codes. The list is null when no codes were posted.
     *
     * @return array{refused_scan_owners: list<array{code: string, item_id: int}>|null}
     */
    private function postedRefusedScanOwnerData(): array
    {
        $codes = $this->request->getPost('refused_scan_codes');
        if (! is_array($codes) || $codes === []) {
            return ['refused_scan_owners' => null];
        }
        $codes = array_filter($codes, static fn ($code): bool => is_string($code) && trim($code) !== '');

        $layout = Till_layout::get_layout($this->config);
        $owners = [];

        foreach (array_slice(array_unique($codes, SORT_STRING), 0, 200) as $code) {
            $item_id = $this->refusedScanBarcodeOwner($code, $layout);
            if ($item_id !== null) {
                $owners[] = ['code' => $code, 'item_id' => $item_id];
            }
        }

        return ['refused_scan_owners' => $owners];
    }

    /**
     * Finds a live item for a main, extra, box, or offer barcode in this layout.
     */
    private function refusedScanBarcodeOwner(string $code, string $layout): ?int
    {
        $owner = $this->item->get_item_number_owner($code);
        if ($owner !== null && (int) $owner->deleted === 0) {
            return (int) $owner->item_id;
        }
        if ($layout === 'restaurant') {
            return null;
        }

        $extra_owner = model(Item_barcode::class)->get_owner($code);
        if ($extra_owner !== null && (int) $extra_owner->item_deleted === 0) {
            return (int) $extra_owner->item_id;
        }

        $box = model(Item_box::class)->get_by_number($code);
        if ($box !== null && (int) $box['item_deleted'] === 0) {
            return (int) $box['item_id'];
        }

        $offer = model(Item_offer::class)->get_offer_by_number($code);
        if ($offer !== null && (int) $offer->offer_deleted === 0 && (int) $offer->item_deleted === 0) {
            return (int) $offer->item_id;
        }

        return null;
    }

    /**
     * Adds a saved box at its saved cost or the current piece cost multiplied by its size.
     *
     * @param array<string, mixed> $box
     */
    private function addReceivingBox(array $box, string $barcode, float $quantity, int $item_location, float $discount, int $discount_type): bool
    {
        if ((int) $box['item_deleted'] !== 0 || (int) $box['item_type'] !== ITEM || (int) $box['is_serialized'] !== 0) {
            return false;
        }

        $box_pieces = (float) $box['quantity'];
        if ($box_pieces < 2 || floor($box_pieces) !== $box_pieces) {
            return false;
        }
        $box_cost   = $box['box_cost'] === null ? null : (float) $box['box_cost'];
        $item_info  = $this->item->get_info((int) $box['item_id']);
        $piece_cost = $box_cost === null ? (float) $item_info->cost_price : round($box_cost / $box_pieces, 2, PHP_ROUND_HALF_UP);

        return $this->receiving_lib->add_item((string) $box['item_id'], $quantity, $item_location, $discount, $discount_type, $piece_cost, null, null, $box_pieces, null, false, null, null, (string) $box['box_kind'], $box_cost, $barcode, true);
    }

    /**
     * Validates a receiving line's selected saved box, entered prices, free quantity, and VAT inputs.
     *
     * @noinspection PhpUnused
     *
     * @param mixed $item_id
     */
    public function postEditItem($item_id): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if ($this->answeredEarlierSave()) {
            return;
        }

        $posted_item_id = $this->request->getPost('item_id');
        if ($posted_item_id !== null) {
            $cart         = $this->receiving_lib->get_cart();
            $current_item = $cart[$item_id]['item_id'] ?? null;
            if ((string) $posted_item_id !== (string) $current_item) {
                $this->_reload(['error' => lang('Receivings.changed_line_cancelled_action')]);

                return;
            }
        }

        $data                   = [];
        $price_input            = $this->request->getPost('price');
        $quantity_input         = $this->request->getPost('quantity');
        $discount_input         = $this->request->getPost('discount');
        $raw_receiving_quantity = $this->request->getPost('receiving_quantity');
        $description            = $this->request->getPost('description');
        $serialnumber           = $this->request->getPost('serialnumber');
        $free_input             = $this->request->getPost('free_quantity');
        $posted_pack_unit       = $this->request->getPost('pack_unit');
        $posted_price_unit      = $this->request->getPost('price_unit');
        $posted_currency        = $this->request->getPost('currency');
        $currency               = $this->receiving_lib->get_currency();

        if (! is_string($posted_currency) || $posted_currency !== $currency) {
            $data['error'] = lang('Receivings.currency_changed_retry');
            $this->_reload($data);

            return;
        }

        if (! is_string($price_input)
            || ! is_string($quantity_input)
            || ! is_string($discount_input)
            || ! is_string($raw_receiving_quantity)
            || ! is_string($description)
            || ! is_string($serialnumber)
            || ($free_input !== null && ! is_string($free_input))
            || ($posted_price_unit !== null && ! is_string($posted_price_unit))
        ) {
            $data['error'] = lang('Receivings.error_editing_item');
            $this->_reload($data);

            return;
        }

        $cart         = $this->receiving_lib->get_cart();
        $line_item    = $cart[$item_id] ?? [];
        $mode         = $this->receiving_lib->get_mode();
        $shop_layout  = Till_layout::get_layout($this->config) === 'shop';
        $pack_unit    = null;
        $selected_box = null;
        if ($shop_layout && $mode === 'receive') {
            if ($posted_pack_unit !== null && ! is_string($posted_pack_unit)) {
                $this->_reload(['error' => lang('Receivings.error_editing_item')]);

                return;
            }
            if (is_string($posted_pack_unit) && ! in_array($posted_pack_unit, ['', 'olba', 'box'], true)) {
                $this->_reload(['error' => lang('Receivings.error_editing_item')]);

                return;
            }
            $pack_unit = is_string($posted_pack_unit) && $posted_pack_unit !== '' ? $posted_pack_unit : null;
            if ($pack_unit !== null) {
                foreach (model(Item_box::class)->get_for_item((int) ($line_item['item_id'] ?? 0)) as $box) {
                    if ($box['box_kind'] === $pack_unit) {
                        $selected_box = $box;
                        break;
                    }
                }
                if ($selected_box === null && ($line_item['pack_unit'] ?? null) !== $pack_unit) {
                    $this->_reload(['error' => lang('Receivings.error_editing_item')]);

                    return;
                }
                if ($selected_box !== null && ($line_item['pack_unit'] ?? null) !== $pack_unit) {
                    $raw_receiving_quantity = (string) (int) $selected_box['quantity'];
                }
            }
        } elseif ($mode === 'return' && ! empty($line_item['pack_unit'])) {
            $pack_unit = $line_item['pack_unit'];
        }
        $own_return_box = $mode === 'return' && $pack_unit !== null && empty($line_item['saved_receiving']);
        $unit_pricing   = $shop_layout && ($mode === 'receive' || $own_return_box);
        $is_pack_line   = $unit_pricing && $pack_unit !== null;
        $may_edit_cost  = ! $shop_layout || $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);

        // The page names the unit only when a person typed the price. Any other price is kept from the saved line.
        $is_transition_to_piece = $shop_layout && $mode === 'receive' && $pack_unit === null && ! empty($line_item['pack_unit']);
        $price_was_typed        = $may_edit_cost && $unit_pricing && trim($price_input) !== '' && $posted_price_unit === ($pack_unit ?? 'piece');
        $box_cost_typed         = $price_was_typed && $is_pack_line;
        $keep_saved_price       = ! $may_edit_cost || ($unit_pricing && ! $price_was_typed
            && ($is_pack_line || $is_transition_to_piece || ! in_array($posted_price_unit, [null, 'piece'], true)));

        $validation_rule = [
            'price'         => $keep_saved_price ? 'permit_empty' : 'trim|required|decimal_locale',
            'quantity'      => 'trim|required|decimal_locale',
            'discount'      => 'trim|permit_empty|decimal_locale',
            'free_quantity' => 'trim|permit_empty|decimal_locale',
        ];

        if (! $this->validate($validation_rule)) {
            $data['error'] = lang('Receivings.error_editing_item');
            $this->_reload($data);

            return;
        }

        $price_input_value = $keep_saved_price ? 0 : parse_decimals($price_input);
        if (! is_numeric($price_input_value) || $price_input_value < 0) {
            $data['error'] = lang('Receivings.price_non_negative');
            $this->_reload($data);

            return;
        }

        $quantity = parse_quantity($quantity_input);
        if (is_quantity_zero($quantity)) {
            $data['error'] = lang('Receivings.quantity_zero');
            $this->_reload($data);

            return;
        }

        if ($quantity < 0 && $this->receiving_lib->get_mode() === 'receive') {
            $data['error'] = lang('Receivings.negative_quantity_use_return');
            $this->_reload($data);

            return;
        }

        $free_input    = trim((string) ($free_input ?? '')) === '' ? '0' : $free_input;
        $free_quantity = parse_quantity($free_input);
        if (! is_numeric($free_quantity) || $free_quantity < 0 || $free_quantity > abs($quantity)) {
            $data['error'] = lang('Receivings.free_quantity_invalid');
            $this->_reload($data);

            return;
        }

        $lbp_rate = $this->config['lbp_exchange_rate'] ?? null;
        if (! is_numeric($lbp_rate) || (float) $lbp_rate <= 0) {
            $data['error'] = lang('Common.lbp_rate_missing');
            $this->_reload($data);

            return;
        }
        $entry_rate = $this->receiving_lib->get_exchange_rate($lbp_rate);

        $description  = trim($description);
        $serialnumber = trim($serialnumber);
        if (trim($discount_input) === '') {
            $discount_input = '0';
        }

        $posted_discount_type = $this->request->getPost('discount_type', FILTER_SANITIZE_NUMBER_INT);
        $discount_type        = $posted_discount_type === null ? ($line_item['discount_type'] ?? FIXED) : (int) $posted_discount_type;
        $currency_decimals    = (int) ($this->config['currency_decimals'] ?? 2);
        if ((int) $discount_type === FIXED) {
            $fixed_discount = parse_decimals($discount_input);
            if ($currency === 'USD') {
                $discount = number_format((float) $fixed_discount, 2, '.', '');
            } else {
                $stored_discount = $line_item['discount'] ?? null;
                if ((float) ($line_item['quantity'] ?? 0) < 0 && is_numeric($stored_discount)) {
                    $stored_discount = abs((float) $stored_discount);
                }
                $discount = lbp_to_dollar_string(
                    (string) $fixed_discount,
                    $entry_rate,
                    $stored_discount,
                    true,
                    $currency_decimals,
                );
            }
        } else {
            $discount = parse_quantity($discount_input);
        }

        $stored_price = $is_pack_line ? ($line_item['pack_price'] ?? null) : ($line_item['price'] ?? null);
        if ($keep_saved_price) {
            $price = (float) ($line_item['price'] ?? 0);
        } else {
            $price = $currency === 'USD'
                ? number_format((float) $price_input_value, 2, '.', '')
                : lbp_to_dollar_string(
                    (string) $price_input_value,
                    $entry_rate,
                    $is_transition_to_piece ? null : $stored_price,
                    true,
                    $currency_decimals,
                );
        }

        if ($is_pack_line) {
            $pieces_text = trim($raw_receiving_quantity);
            if ($pieces_text === '') {
                $receiving_quantity = 0;
            } elseif (! preg_match('/^[0-9]+$/D', $pieces_text) || filter_var($pieces_text, FILTER_VALIDATE_INT) === false || (int) $pieces_text <= 1) {
                $this->_reload(['error' => lang('Receivings.pack_pieces_required'), 'invalid_pack_line' => $item_id]);

                return;
            } else {
                $receiving_quantity = (float) (int) $pieces_text;
            }
        } else {
            $receiving_quantity = filter_var($raw_receiving_quantity, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
        }
        if (! is_numeric($receiving_quantity) || (float) $receiving_quantity < 0) {
            $data['error'] = lang('Receivings.pack_size_non_negative');
            $this->_reload($data);

            return;
        }

        $pack_price   = $is_pack_line && $price_was_typed ? (float) $price : null;
        $unit_barcode = null;
        if ($selected_box !== null) {
            $unit_barcode = (string) $selected_box['offer_number'];
            if (($line_item['pack_unit'] ?? null) !== $pack_unit && ! $price_was_typed && $selected_box['box_cost'] !== null) {
                $pack_price      = (float) $selected_box['box_cost'];
                $price_was_typed = true;
            }
        }
        $this->receiving_lib->edit_item($item_id, $description, $serialnumber, $quantity, (float) $discount, $discount_type, (float) $price, (float) $receiving_quantity, (float) $free_quantity, $pack_unit, $pack_price, $price_was_typed, $unit_barcode, $box_cost_typed);

        $this->_reload($data);    // TODO: Hungarian notation
    }

    /**
     * Loads editable receiving details with active merchants and its saved merchant if deleted.
     *
     * @noinspection PhpUnused
     *
     * @param mixed $receiving_id
     */
    public function getEdit($receiving_id): void
    {
        $receiving_id = (int) $receiving_id;
        if (! $this->receiving->can_open_saved($receiving_id)) {
            echo esc(lang('Receivings.location_not_allowed'));

            return;
        }

        $data = [];

        $data['employees'] = [];

        foreach ($this->employee->get_all()->getResult() as $employee) {
            $data['employees'][$employee->person_id] = $employee->first_name . ' ' . $employee->last_name;
        }

        $receiving_info           = $this->receiving->get_info($receiving_id)->getRowArray();
        $data['receiving_info']   = $receiving_info;
        $data['supplier_options'] = $this->supplierOptions(isset($receiving_info['supplier_id']) ? (int) $receiving_info['supplier_id'] : null);

        echo view('receivings/form', $data);
    }

    /**
     * Deletes a cart line only after checking the current receiving locations. Used in the receiving view.
     *
     * @noinspection PhpUnused
     *
     * @param mixed $item_number
     */
    public function getDeleteItem($item_number): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if ($this->beginBackgroundMutation('idempotent', true) === 'duplicate') {
            $this->_reload();

            return;
        }

        $requested_item_id = $this->request->getGet('item_id');
        if ($requested_item_id !== null) {
            $cart         = $this->receiving_lib->get_cart();
            $current_item = $cart[$item_number]['item_id'] ?? null;
            if ((string) $requested_item_id !== (string) $current_item) {
                $this->_reload(['error' => lang('Receivings.changed_line_cancelled_action')]);

                return;
            }
        }

        $this->receiving_lib->delete_item($item_number);

        $this->_reload();    // TODO: Hungarian notation
    }

    /**
     * Deletes receivings only when the employee can access their current and saved stock locations.
     *
     * @throws ReflectionException
     */
    public function postDelete(int $receiving_id = -1, bool $update_inventory = true): void
    {
        $receiving_ids = $receiving_id == -1 ? $this->request->getPost('ids', FILTER_SANITIZE_NUMBER_INT) : [$receiving_id];    // TODO: Replace -1 with constant

        if (! is_array($receiving_ids)) {
            $receiving_ids = $receiving_ids === null ? [] : [$receiving_ids];
        }

        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        if (! $this->hasSavedReceivingLocationAccess($receiving_ids)) {
            echo json_encode(['success' => false, 'message' => lang('Receivings.location_not_allowed')]);

            return;
        }

        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;

        if ($this->receiving->delete_list($receiving_ids, $employee_id, $update_inventory)) {    // TODO: Likely need to surround this block of code in a try-catch to catch the ReflectionException
            echo json_encode([
                'success' => true,
                'message' => lang('Receivings.successfully_deleted') . ' ' . count($receiving_ids) . ' ' . lang('Receivings.one_or_multiple'),
                'ids'     => $receiving_ids,
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => lang('Receivings.cannot_be_deleted')]);
        }
    }

    /**
     * Validates free quantities and receiving values, then saves currency-specific totals and VAT.
     * Successful receivings keep the rounded LL total and exchange rate used at entry.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postComplete(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        $this->keepPostedPaymentType();

        $mode = $this->receiving_lib->get_mode();
        $cart = $this->receiving_lib->get_cart();

        foreach ($cart as $item) {
            if ((float) ($item['receiving_quantity'] ?? 0) < 0) {
                $this->_reload(['error' => lang('Receivings.pack_size_non_negative')]);

                return;
            }

            $quantity = (float) ($item['quantity'] ?? 0);
            if (Till_layout::get_layout($this->config) === 'shop' && $mode === 'receive'
                && ! empty($item['pack_unit']) && (float) ($item['receiving_quantity'] ?? 0) <= 1
            ) {
                $this->_reload(['error' => lang('Receivings.pack_pieces_required'), 'invalid_pack_line' => $item['line'] ?? null]);

                return;
            }
            if ($mode === 'receive' && $quantity < 0) {
                $this->_reload(['error' => lang('Receivings.negative_quantity_use_return')]);

                return;
            }
            if ($mode === 'return' && $quantity > 0) {
                $this->receiving_lib->apply_mode_to_lines('receive');
                $this->_reload(['error' => lang('Receivings.lines_turned_to_return')]);

                return;
            }
        }

        $lbp_rate = $this->config['lbp_exchange_rate'] ?? null;
        if (! is_numeric($lbp_rate) || (float) $lbp_rate <= 0) {
            $this->_reload(['error' => lang('Common.lbp_rate_missing')]);

            return;
        }

        foreach ($cart as $item) {
            if ((float) ($item['price'] ?? 0) < 0) {
                $this->_reload(['error' => lang('Receivings.price_non_negative')]);

                return;
            }

            if (is_quantity_zero($item['quantity'] ?? 0)) {
                $this->_reload(['error' => lang('Receivings.quantity_zero')]);

                return;
            }

            $free_raw = $item['free_quantity'] ?? 0;
            $free     = is_numeric($free_raw) ? (float) $free_raw : 0;
            $quantity = (float) ($item['quantity'] ?? 0);
            if (! is_numeric($free_raw)
                || ($quantity > 0 && $free < 0)
                || ($quantity < 0 && $free > 0)
                || abs($free) > abs($quantity)
            ) {
                $this->_reload(['error' => lang('Receivings.free_quantity_invalid')]);

                return;
            }
        }

        $data = [];

        $data['cart']                 = $cart;
        $data['total']                = $this->receiving_lib->get_total();
        $data['transaction_time']     = to_datetime(time());
        $data['mode']                 = $this->receiving_lib->get_mode();
        $data['currency']             = $data['mode'] == 'requisition' ? null : $this->receiving_lib->get_currency();
        $data['comment']              = '';
        $data['reference']            = $this->receiving_lib->get_reference();
        $posted_payment_type          = $this->request->getPost('payment_type', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        $data['payment_type']         = $posted_payment_type === null ? null : localize_payment_type((string) $posted_payment_type);
        $data['show_stock_locations'] = $this->stock_location->show_locations('receivings');
        $data['stock_location']       = $this->receiving_lib->get_stock_source();
        $amount_tendered_input        = $this->request->getPost('amount_tendered');

        $employee_id      = $this->employee->get_logged_in_employee_info()->person_id;
        $employee_info    = $this->employee->get_info($employee_id);
        $data['employee'] = $employee_info->first_name . ' ' . $employee_info->last_name;

        $lbp_rate           = $this->receiving_lib->get_exchange_rate($lbp_rate);
        $data['lbp_rate']   = lbp_rate_to_save($lbp_rate);
        $data['lbp_totals'] = get_receiving_lbp_totals($data['cart'], $data['lbp_rate'] ?? 0, $data['currency']);
        $data['lbp_total']  = $data['lbp_rate'] === null ? null : $data['lbp_totals']['total'];
        $data['subtotal']   = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['net'] ?? 0), 0.0);
        $data['vat_total']  = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['vat'] ?? 0), 0.0);
        if ($amount_tendered_input !== null && $amount_tendered_input !== '') {
            $amount_tendered = parse_decimals((string) $amount_tendered_input);
            if ($data['currency'] === 'LBP') {
                $data['amount_tendered'] = (int) round((float) $amount_tendered, 0, PHP_ROUND_HALF_UP);
                $data['amount_change']   = format_lbp($data['amount_tendered'] - $data['lbp_totals']['total']);
            } else {
                $data['amount_tendered'] = (float) $amount_tendered;
                $data['amount_change']   = to_currency((string) ($data['amount_tendered'] - (float) $data['total']));
            }
        }

        $supplier_id           = $data['mode'] == 'requisition' ? null : $this->supplierIdForCompletion();
        $data['merchant_name'] = $this->supplierName($supplier_id);

        // SAVE receiving to database
        $data['receiving_id'] = 'RECV ' . $this->receiving->save_value($data['cart'], $supplier_id, $employee_id, $data['comment'], $data['reference'], $data['payment_type'], $data['stock_location'], $data['lbp_total'], $data['lbp_rate'], $data['currency'], $data['mode'] == 'requisition', $data['mode'] == 'return');

        if ($data['receiving_id'] == 'RECV -1') {
            $data['error_message'] = lang('Receivings.transaction_failed');
        } else {
            $data['barcode'] = $this->barcode_lib->generate_receipt_barcode($data['receiving_id']);
        }

        $data['print_after_sale'] = $this->receiving_lib->is_print_after_sale();

        echo view('receivings/receipt', $data);

        // A receiving that was not saved stays in the cart, so it can be finished again.
        if (! isset($data['error_message'])) {
            $this->receiving_lib->clear_all();
        }
    }

    /**
     * Moves requisition cart lines after checking grants for the source, destination, and cart locations.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postRequisitionComplete(): void
    {
        if (! $this->hasReceivingLocationAccess()) {
            return;
        }

        // The mode may have changed in another tab. Outside a stock move both halves would get the same sign.
        if ($this->receiving_lib->get_mode() !== 'requisition') {
            $this->_reload(['error' => lang('Receivings.changed_line_cancelled_action')]);

            return;
        }

        if ($this->receiving_lib->get_stock_source() != $this->receiving_lib->get_stock_destination()) {
            $original_cart = $this->receiving_lib->get_cart();
            $this->receiving_lib->set_cart([]);

            foreach ($original_cart as $item) {
                $destination_added = $this->receiving_lib->add_item($item['item_id'], $item['quantity'], (int) $this->receiving_lib->get_stock_destination(), 0, FIXED, null, null, null, null, null, false, 0, 0);
                $source_added      = $destination_added && $this->receiving_lib->add_item($item['item_id'], -$item['quantity'], $this->receiving_lib->get_stock_source(), 0, FIXED, null, null, null, null, null, false, 0, 0);

                if (! $source_added) {
                    $this->receiving_lib->set_cart($original_cart);
                    $this->_reload(['error' => lang('Receivings.pack_size_non_negative')]);

                    return;
                }
            }

            $this->postComplete();
        } else {
            $data['error'] = lang('Receivings.error_requisition');

            $this->_reload($data);    // TODO: Hungarian notation
        }
    }

    /**
     * Reprints a saved receiving with its merchant, reference, pound total, and exchange rate.
     * The receiving that is open stays as it is.
     *
     * @noinspection PhpUnused
     *
     * @param mixed $receiving_id
     */
    public function getReceipt($receiving_id): void
    {
        $receiving_id = (int) $receiving_id;
        if (! $this->receiving->can_open_saved($receiving_id)) {
            $this->showReceivingNoAccess();

            return;
        }

        $receiving_info               = $this->receiving->get_info($receiving_id)->getRowArray();
        $data                         = $this->loadSavedReceiving($receiving_id);
        $data['lbp_rate']             = lbp_rate_to_save($receiving_info['lbp_exchange_rate'] ?? null);
        $data['lbp_total']            = $receiving_info['lbp_total'] ?? null;
        $data['currency']             = $receiving_info['currency'] ?? null;
        $data['lbp_totals']           = get_receiving_lbp_totals($data['cart'], $data['lbp_rate'] ?? 0, $data['currency']);
        $data['subtotal']             = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['net'] ?? 0), 0.0);
        $data['vat_total']            = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['vat'] ?? 0), 0.0);
        $data['transaction_time']     = to_datetime(strtotime($receiving_info['receiving_time']));
        $data['show_stock_locations'] = $this->stock_location->show_locations('receivings');
        $data['payment_type']         = localize_payment_type((string) $receiving_info['payment_type']);
        $data['reference']            = $receiving_info['reference'] ?? '';
        $data['merchant_name']        = $this->supplierName(isset($receiving_info['supplier_id']) ? (int) $receiving_info['supplier_id'] : null);
        $data['receiving_id']         = 'RECV ' . $receiving_id;
        $data['barcode']              = $this->barcode_lib->generate_receipt_barcode($data['receiving_id']);
        $employee_info                = $this->employee->get_info($receiving_info['employee_id']);
        $data['employee']             = $employee_info->first_name . ' ' . $employee_info->last_name;

        $data['print_after_sale'] = false;

        echo view('receivings/receipt', $data);
    }

    /**
     * Reads the lines, total, and mode of a saved receiving without changing the receiving that is open.
     *
     * The saved receiving is worked out in the same session values as the open one, so the whole session
     * is put back before anything is shown. It starts empty, so nothing of the open receiving reaches the receipt.
     *
     * @return array{cart: array, total: string, mode: string}
     */
    private function loadSavedReceiving(int $receiving_id): array
    {
        $open_session = $_SESSION ?? [];

        try {
            $this->receiving_lib->clear_all();
            $this->receiving_lib->copy_entire_receiving($receiving_id);

            return [
                'cart'  => $this->receiving_lib->get_cart(),
                'total' => $this->receiving_lib->get_total(),
                'mode'  => $this->receiving_lib->get_mode(),
            ];
        } finally {
            $_SESSION = $open_session;
        }
    }

    /**
     * Reloads the receiving screen with the cart's dollar and pound totals.
     */
    private function _reload(array $data = []): void    // TODO: Hungarian notation
    {
        // An operation counts as done only after its change, so a failed or refused one can be sent again.
        if ($this->current_op !== null && ! isset($data['error'])) {
            $this->receiving_lib->record_processed_op($this->current_op);
        }
        if (! isset($data['op_status'])) {
            $data['op_status'] = isset($data['error']) ? 'error' : 'ok';
        }
        $data['unknown_barcode'] ??= '';
        $data['cart']                 = $this->receiving_lib->get_cart();
        $data['modes']                = ['receive' => lang('Receivings.receiving'), 'return' => lang('Receivings.return')];
        $data['mode']                 = $this->receiving_lib->get_mode();
        $data['stock_locations']      = $this->stock_location->get_allowed_locations('receivings');
        $data['show_stock_locations'] = count($data['stock_locations']) > 1;
        if ($data['show_stock_locations']) {
            $data['modes']['requisition'] = lang('Receivings.requisition');
            $data['stock_source']         = $this->receiving_lib->get_stock_source();
            $data['stock_destination']    = $this->receiving_lib->get_stock_destination();
        }

        $data['total']                = $this->receiving_lib->get_total();
        $data['lbp_rate']             = lbp_rate_to_save($this->config['lbp_exchange_rate'] ?? null);
        $data['currency']             = $this->receiving_lib->get_currency();
        $data['lbp_rate']             = lbp_rate_to_save($this->receiving_lib->get_exchange_rate($data['lbp_rate']));
        $data['lbp_totals']           = get_receiving_lbp_totals($data['cart'], $data['lbp_rate'] ?? 0, $data['currency']);
        $data['lbp_total']            = $data['lbp_rate'] === null ? null : $data['lbp_totals']['total'];
        $data['subtotal']             = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['net'] ?? 0), 0.0);
        $data['vat_total']            = array_reduce($data['cart'], static fn (float $sum, array $line): float => $sum + (float) ($line['vat'] ?? 0), 0.0);
        $data['items_module_allowed'] = $this->employee->has_grant('items', $this->employee->get_logged_in_employee_info()->person_id);
        $data['reference']            = $this->receiving_lib->get_reference();
        $data['payment_type']         = $this->receiving_lib->get_payment_type();
        $data['supplier_id']          = $this->receiving_lib->get_supplier_id();
        $data['print_after_sale']     = $this->receiving_lib->is_print_after_sale();
        $data['merchants']            = [];

        foreach ($this->supplier->get_all_merchants()->getResult() as $merchant) {
            $data['merchants'][] = [
                'id'     => (int) $merchant->person_id,
                'name'   => $this->decodedSupplierName($merchant->company_name),
                'agency' => $this->decodedSupplierName($merchant->agency_name ?? ''),
            ];
        }
        $data['recent_merchant_ids'] = $this->receiving->get_recent_supplier_ids(5);
        $data['selected_merchant']   = null;
        if ($data['supplier_id'] !== null && $this->supplier->exists((int) $data['supplier_id'])) {
            $selected = $this->supplier->get_info((int) $data['supplier_id']);
            if ((int) ($selected->person_id ?? 0) === (int) $data['supplier_id']) {
                $selected_name = $this->decodedSupplierName($selected->company_name ?? '');
                if ((int) ($selected->deleted ?? 0) !== 0) {
                    $selected_name .= ' (' . lang('Reports.deleted') . ')';
                }
                $data['selected_merchant'] = [
                    'id'      => (int) $selected->person_id,
                    'name'    => $selected_name,
                    'agency'  => $this->decodedSupplierName($selected->agency_name ?? ''),
                    'deleted' => (int) ($selected->deleted ?? 0) !== 0,
                ];
            }
        }
        $data['payment_options'] = $this->receiving->get_payment_options();

        $data['last_op'] = $this->receiving_lib->highest_processed_op();

        echo $this->request->isAJAX()
            ? view('receivings/register_content', $data)
            : view('receivings/receiving', $data);
    }

    /**
     * Reports an operation that is already done, or an ordered one that is older than the newest done. _reload() records a new one after its change.
     */
    private function beginBackgroundMutation(string $kind, bool $allowGet = false): string
    {
        $raw_op = $allowGet ? $this->request->getGet('op') : $this->request->getPost('op');
        $op     = is_string($raw_op) || is_int($raw_op) ? filter_var($raw_op, FILTER_VALIDATE_INT) : false;
        if ($op === false || $op === null || $op < 1) {
            return 'none';
        }

        if ($this->receiving_lib->has_processed_op((int) $op)) {
            return 'duplicate';
        }

        // A value that arrives late must not replace a newer one.
        if ($kind === 'ordered' && $op < $this->receiving_lib->highest_processed_op()) {
            return 'stale';
        }

        $this->current_op = (int) $op;

        return 'new';
    }

    /**
     * Answers a posted value that is already saved, or is older than the newest save, without changing anything.
     */
    private function answeredEarlierSave(): bool
    {
        $state = $this->beginBackgroundMutation('ordered');
        if ($state !== 'duplicate' && $state !== 'stale') {
            return false;
        }
        $this->_reload(['op_status' => $state === 'stale' ? 'stale' : 'ok']);

        return true;
    }

    /**
     * Checks current grants and clears the receiving if its saved locations are no longer allowed.
     *
     * @param array<int, int|string> $additional_locations
     */
    private function hasReceivingLocationAccess(array $additional_locations = []): bool
    {
        $allowed_locations = $this->stock_location->get_allowed_locations('receivings');
        if ($allowed_locations === []) {
            $this->showReceivingNoAccess();

            return false;
        }

        $session_locations = [
            $this->receiving_lib->get_stock_source(),
            $this->receiving_lib->get_stock_destination(),
        ];

        foreach ($this->receiving_lib->get_cart() as $item) {
            if (! isset($item['item_location'])) {
                $this->resetReceivingForCurrentLocations($allowed_locations);

                return false;
            }

            $session_locations[] = $item['item_location'];
        }

        foreach ($session_locations as $location_id) {
            if (! is_numeric($location_id) || (int) $location_id < 1 || ! $this->stock_location->is_allowed_location((int) $location_id, 'receivings')) {
                $this->resetReceivingForCurrentLocations($allowed_locations);

                return false;
            }
        }

        foreach ($additional_locations as $location_id) {
            if (! is_numeric($location_id) || (int) $location_id < 1 || ! $this->stock_location->is_allowed_location((int) $location_id, 'receivings')) {
                $this->_reload(['error' => lang('Receivings.location_not_allowed')]);

                return false;
            }
        }

        return true;
    }

    /**
     * Checks the shop receiving mode and item grant required for missing barcode recovery.
     */
    private function canResolveMissingReceivingItem(): bool
    {
        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;

        return Till_layout::get_layout($this->config) === 'shop'
            && $this->receiving_lib->get_mode() === 'receive'
            && $this->employee->has_grant('items', $employee_id);
    }

    /**
     * Confirms that a failed scan looks like a barcode, not a typed name, and that no item, offer, or box owns it.
     */
    private function isUnknownReceivingBarcode(string $barcode): bool
    {
        return preg_match('/^[A-Za-z0-9._-]*[0-9][A-Za-z0-9._-]*$/D', $barcode) === 1
            && $this->item->get_item_number_owner($barcode) === null
            && model(Item_offer::class)->get_live_extra_barcode($barcode) === null;
    }

    /**
     * Clears a stale receiving and starts it at the employee's first granted location.
     *
     * @param array<int|string, string> $allowed_locations
     */
    private function resetReceivingForCurrentLocations(array $allowed_locations): void
    {
        $default_location_id = $this->stock_location->get_default_location_id('receivings');
        $location_id         = isset($allowed_locations[$default_location_id])
            ? $default_location_id
            : (int) array_key_first($allowed_locations);

        $this->receiving_lib->clear_all();
        $this->receiving_lib->set_stock_source($location_id);
        $this->receiving_lib->set_stock_destination((string) $location_id);
        $this->_reload(['error' => lang('Receivings.locations_changed')]);
    }

    /**
     * Checks current location grants for all stock locations in saved receivings.
     *
     * @param array<int, int|string> $receiving_ids
     */
    private function hasSavedReceivingLocationAccess(array $receiving_ids): bool
    {
        if (empty($this->stock_location->get_allowed_locations('receivings'))) {
            return false;
        }

        foreach ($receiving_ids as $receiving_id) {
            if (! is_numeric($receiving_id) || (int) $receiving_id < 1) {
                return false;
            }

            foreach ($this->receiving->get_receiving_items((int) $receiving_id)->getResultArray() as $item) {
                if (! isset($item['item_location'])
                    || ! is_numeric($item['item_location'])
                    || ! $this->stock_location->is_allowed_location((int) $item['item_location'], 'receivings')
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Checks that a saved receiving has only delivery quantities before returning it by number.
     */
    private function isPlainDelivery(int $receiving_id): bool
    {
        foreach ($this->receiving->get_receiving_items($receiving_id)->getResultArray() as $item) {
            if ((float) ($item['quantity_purchased'] ?? 0) < 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Shows the same no-access page used when the receiving screen has no location grants.
     */
    private function showReceivingNoAccess(): void
    {
        echo view('no_access', [
            'module_name'   => lang('Module.receivings'),
            'permission_id' => 'receivings_<location>',
        ]);
    }

    /**
     * Saves editable receiving details and stores comment and reference text as typed.
     *
     * @throws ReflectionException
     */
    public function postSave(int $receiving_id = -1): void    // TODO: Replace -1 with a constant
    {
        if (! $this->receiving->can_open_saved($receiving_id)) {
            echo json_encode(['success' => false, 'message' => lang('Receivings.location_not_allowed')]);

            return;
        }

        $posted_data    = $this->request->getPost();
        $receiving_info = $this->receiving->get_info($receiving_id)->getRowArray();
        $receiving_data = [];

        if (is_array($posted_data) && array_key_exists('supplier_id', $posted_data)) {
            $supplier_id         = $this->parseSupplierId($posted_data['supplier_id']);
            $current_supplier_id = isset($receiving_info['supplier_id']) ? (int) $receiving_info['supplier_id'] : null;

            if ($supplier_id === false || ($supplier_id !== null && ! $this->isSupplierSelectionAllowed($supplier_id, $current_supplier_id))) {
                echo json_encode([
                    'success' => false,
                    'message' => lang('Receivings.invalid_merchant'),
                    'id'      => $receiving_id,
                ]);

                return;
            }

            $receiving_data['supplier_id'] = $supplier_id;
        }

        $newdate = $this->request->getPost('date', FILTER_SANITIZE_FULL_SPECIAL_CHARS);    // TODO: newdate does not follow naming conventions

        $date_formatter = date_create_from_format($this->config['dateformat'] . ' ' . $this->config['timeformat'], $newdate);
        $receiving_time = $date_formatter->format('Y-m-d H:i:s');

        $receiving_data += [
            'receiving_time' => $receiving_time,
            'employee_id'    => $this->request->getPost('employee_id', FILTER_SANITIZE_NUMBER_INT),
            'comment'        => $this->postedText('comment'),
            'reference'      => $this->postedText('reference') !== '' ? $this->postedText('reference') : null,
        ];

        $logged_in_employee_id = (int) $this->employee->get_logged_in_employee_info()->person_id;
        if ($this->receiving->update_with_audit($receiving_id, $receiving_data, $logged_in_employee_id)) {
            echo json_encode([
                'success' => true,
                'message' => lang('Receivings.successfully_updated'),
                'id'      => $receiving_id,
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => lang('Receivings.unsuccessfully_updated'),
                'id'      => $receiving_id,
            ]);
        }
    }

    /**
     * Cancel an in-process receiving. Used in app/Views/receivings/receiving.php
     *
     * @noinspection PhpUnused
     */
    public function postCancelReceiving(): void
    {
        $this->receiving_lib->clear_all();

        $this->_reload();    // TODO: Hungarian Notation
    }

    /**
     * Returns active merchant options and the current deleted merchant when one is selected.
     */
    private function supplierOptions(?int $current_supplier_id = null): array
    {
        $options = ['' => esc(lang('Receivings.no_merchant'))];

        foreach ($this->supplier->get_all_merchants()->getResult() as $supplier) {
            $options[(int) $supplier->person_id] = esc($this->decodedSupplierName($supplier->company_name));
        }

        if ($current_supplier_id !== null && ! array_key_exists($current_supplier_id, $options)) {
            $supplier = $this->supplier->get_info($current_supplier_id);
            if ((int) ($supplier->person_id ?? 0) === $current_supplier_id && (int) ($supplier->deleted ?? 0) !== 0) {
                $name                          = $this->decodedSupplierName($supplier->company_name);
                $options[$current_supplier_id] = esc($name . ' (' . lang('Reports.deleted') . ')');
            }
        }

        return $options;
    }

    /**
     * Parses an optional positive merchant ID, returning false for malformed values.
     */
    private function parseSupplierId(mixed $value): false|int|null
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (! ctype_digit($value)) {
            return false;
        }

        $normalized = ltrim($value, '0');
        if ($normalized === '') {
            return false;
        }

        $supplier_id = filter_var($normalized, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $supplier_id === false ? false : $supplier_id;
    }

    /**
     * Checks that a merchant is active or is the unchanged current merchant.
     */
    private function isSupplierSelectionAllowed(int $supplier_id, ?int $current_supplier_id): bool
    {
        if (! $this->supplier->exists($supplier_id)) {
            return false;
        }

        $supplier = $this->supplier->get_info($supplier_id);

        return (int) ($supplier->deleted ?? 1) === 0 || $supplier_id === $current_supplier_id;
    }

    /**
     * Saves a posted picker choice when the request includes one.
     */
    private function persistPostedSupplierSelection(): void
    {
        $posted_data = $this->request->getPost();
        if (! is_array($posted_data) || ! array_key_exists('supplier_id', $posted_data)) {
            return;
        }

        $supplier_id = $this->parseSupplierId($posted_data['supplier_id']);
        if ($supplier_id === null) {
            $this->receiving_lib->clear_supplier_id();
        } elseif ($supplier_id !== false && $this->isSupplierSelectionAllowed($supplier_id, $this->receiving_lib->get_supplier_id())) {
            $this->receiving_lib->set_supplier_id($supplier_id);
        }
    }

    /**
     * Resolves the merchant posted by Finish or falls back to the validated session choice.
     */
    private function supplierIdForCompletion(): ?int
    {
        $posted_data = $this->request->getPost();
        $current_id  = $this->receiving_lib->get_supplier_id();

        if (is_array($posted_data) && array_key_exists('supplier_id', $posted_data)) {
            $supplier_id = $this->parseSupplierId($posted_data['supplier_id']);
            if ($supplier_id === null) {
                $this->receiving_lib->clear_supplier_id();

                return null;
            }
            if ($supplier_id !== false && $this->isSupplierSelectionAllowed($supplier_id, $current_id)) {
                $this->receiving_lib->set_supplier_id($supplier_id);

                return $supplier_id;
            }
        }

        return $current_id !== null && $this->supplier->exists($current_id) ? $current_id : null;
    }

    /**
     * Decodes the supplier name stored by OSPOS before the final output context escapes it.
     */
    private function decodedSupplierName(?string $supplier_name): string
    {
        return html_entity_decode((string) $supplier_name, ENT_QUOTES | ENT_HTML5);
    }

    /**
     * Returns a decoded merchant company name, including for deleted merchants.
     */
    private function supplierName(?int $supplier_id): ?string
    {
        if ($supplier_id === null || ! $this->supplier->exists($supplier_id)) {
            return null;
        }

        $supplier = $this->supplier->get_info($supplier_id);

        return $this->decodedSupplierName($supplier->company_name ?? '');
    }

    /**
     * Returns a posted receiving text field trimmed and unencoded, or an empty string for invalid input.
     */
    private function postedText(string $field): string
    {
        $value = $this->request->getPost($field);

        return is_string($value) ? trim($value) : '';
    }
}
