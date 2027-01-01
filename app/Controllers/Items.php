<?php

namespace App\Controllers;

use App\Libraries\Barcode_lib;
use App\Libraries\Item_lib;
use App\Libraries\Till_layout;
use App\Models\Attribute;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_barcode;
use App\Models\Item_box;
use App\Models\Item_kit;
use App\Models\Item_offer;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\Tax_category;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\Images\Handlers\BaseHandler;
use Config\OSPOS;
use Config\Services;
use DateTimeImmutable;
use Picqer\Barcode\BarcodeGenerator;
use ReflectionException;
use Throwable;

require_once 'Secure_Controller.php';

class Items extends Secure_Controller
{
    private BaseHandler $image;
    private Barcode_lib $barcode_lib;
    private Item_lib $item_lib;
    private Attribute $attribute;
    private Inventory $inventory;
    private Item $item;
    private Item_kit $item_kit;
    private Item_quantity $item_quantity;
    private Item_taxes $item_taxes;
    private Stock_location $stock_location;
    private Supplier $supplier;
    private Tax_category $tax_category;
    private array $config;

    public function __construct()
    {
        parent::__construct('items');

        $this->session = Services::session();

        $this->image = Services::image();

        $this->barcode_lib = new Barcode_lib();
        $this->item_lib    = new Item_lib();

        $this->attribute      = model(Attribute::class);
        $this->inventory      = model(Inventory::class);
        $this->item           = model(Item::class);
        $this->item_kit       = model(Item_kit::class);
        $this->item_quantity  = model(Item_quantity::class);
        $this->item_taxes     = model(Item_taxes::class);
        $this->stock_location = model(Stock_location::class);
        $this->supplier       = model(Supplier::class);
        $this->tax_category   = model(Tax_category::class);
        $this->config         = config(OSPOS::class)->settings;
    }

    public function getIndex(): void
    {
        $this->session->set('allow_temp_items', 0);

        $data['table_headers']   = get_items_manage_table_headers();
        $data['stock_location']  = $this->item_lib->get_item_location();
        $data['stock_locations'] = $this->stock_location->get_allowed_locations();

        // Filters that will be loaded in the multiselect dropdown
        $data['filters'] = [
            'empty_upc'      => lang('Items.empty_upc_items'),
            'low_inventory'  => lang('Items.low_inventory_items'),
            'is_serialized'  => lang('Items.serialized_items'),
            'no_description' => lang('Items.no_description_items'),
            'search_custom'  => lang('Items.search_attributes'),
            'is_deleted'     => lang('Items.is_deleted'),
            'temporary'      => lang('Items.temp'),
        ];

        echo view('items/manage', $data);
    }

    /**
     * Returns Items table data rows. This will be called with AJAX.
     *
     * @noinspection PhpUnused
     */
    public function getSearch(): void
    {
        $search = $this->request->getGet('search');
        $limit  = $this->request->getGet('limit', FILTER_SANITIZE_NUMBER_INT);
        $offset = $this->request->getGet('offset', FILTER_SANITIZE_NUMBER_INT);
        $sort   = $this->sanitizeSortColumn(item_headers(), $this->request->getGet('sort', FILTER_SANITIZE_FULL_SPECIAL_CHARS), 'items.item_id');
        $order  = $this->request->getGet('order', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

        $this->item_lib->set_item_location($this->request->getGet('stock_location'));

        $definition_names = $this->attribute->get_definitions_by_flags(Attribute::SHOW_IN_ITEMS);

        $filters = [
            'start_date'        => $this->request->getGet('start_date'),
            'end_date'          => $this->request->getGet('end_date'),
            'stock_location_id' => $this->item_lib->get_item_location(),
            'empty_upc'         => false,
            'low_inventory'     => false,
            'is_serialized'     => false,
            'no_description'    => false,
            'search_custom'     => false,
            'is_deleted'        => false,
            'temporary'         => false,
            'definition_ids'    => array_keys($definition_names),
        ];

        // Check if any filter is set in the multiselect dropdown
        $request_filters = array_fill_keys($this->request->getGet('filters', FILTER_SANITIZE_FULL_SPECIAL_CHARS) ?? [], true);
        $filters         = array_merge($filters, $request_filters);
        $items           = $this->item->search($search, $filters, $limit, $offset, $sort, $order);
        $total_rows      = $this->item->get_found_rows($search, $filters);
        $data_rows       = [];

        foreach ($items->getResult() as $item) {
            $data_rows[] = get_item_data_row($item);

            if ($item->pic_filename !== null) {
                $this->update_pic_filename($item);
            }
        }

        $this->response->setContentType('application/json');
        echo json_encode(['total' => $total_rows, 'rows' => $data_rows]);
    }

    /**
     * AJAX function. Processes thumbnail of image. Called via tabular_helper
     *
     * @noinspection PhpUnused
     */
    public function getPicThumb(string $pic_filename): void
    {
        helper('file');

        $file_extension = pathinfo($pic_filename, PATHINFO_EXTENSION);
        $images         = glob("./uploads/item_pics/{$pic_filename}");
        $base_path      = './uploads/item_pics/' . pathinfo($pic_filename, PATHINFO_FILENAME);

        if (count($images) > 0) {
            $image_path = $images[0];
            $thumb_path = $base_path . "_thumb.{$file_extension}";

            if (count($images) < 2 && ! file_exists($thumb_path)) {
                $image = Services::image('gd2');
                $image->withFile($image_path)
                    ->resize(52, 32, true, 'height')
                    ->save($thumb_path);
            }

            $this->response->setContentType(mime_content_type($thumb_path));
            $this->response->setBody(file_get_contents($thumb_path));
            $this->response->send();
        }
    }

    /**
     * Gives search suggestions based on what is being searched for
     *
     * @noinspection PhpUnused
     */
    public function suggest_search(): void
    {
        $options = [
            'search_custom' => $this->request->getPost('search_custom'),
            'is_deleted'    => $this->request->getPost('is_deleted') !== null,
        ];

        $search      = $this->request->getPost('term');
        $suggestions = $this->item->get_search_suggestions($search, $options);

        echo json_encode($suggestions);
    }

    /**
     * AJAX Function used to get search suggestions from the model and return them in JSON format
     *
     * @noinspection PhpUnused
     */
    public function getSuggest(): void
    {
        $search      = $this->request->getGet('term');
        $suggestions = $this->item->get_search_suggestions($search, ['search_custom' => false, 'is_deleted' => false], true);

        echo json_encode($suggestions);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getSuggestLowSell(): void
    {
        $suggestions = $this->item->get_low_sell_suggestions($this->request->getPostGet('name'));

        echo json_encode($suggestions);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getSuggestKits(): void
    {
        $suggestions = $this->item->get_kit_search_suggestions($this->request->getGet('term'), ['search_custom' => false, 'is_deleted' => false], true);

        echo json_encode($suggestions);
    }

    /**
     * Gives search suggestions based on what is being searched for. Called from the view.
     *
     * @noinspection PhpUnused
     */
    public function getSuggestCategory(): void
    {
        $suggestions = $this->item->get_category_suggestions($this->request->getGet('term'));

        echo json_encode($suggestions);
    }

    /**
     * Gives search suggestions based on what is being searched for.
     *
     * @noinspection PhpUnused
     */
    public function getSuggestLocation(): void
    {
        $suggestions = $this->item->get_location_suggestions($this->request->getGet('term'));

        echo json_encode($suggestions);
    }

    public function getRow(string $item_ids): void    // TODO: An array would be better for parameter.
    {
        $item_infos = $this->item->get_multiple_info(explode(':', $item_ids), $this->item_lib->get_item_location());

        $result = [];

        foreach ($item_infos->getResult() as $item_info) {
            $result[$item_info->item_id] = get_item_data_row($item_info);
        }

        $this->response->setContentType('application/json');
        echo json_encode($result);
    }

    /**
     * Renders the item form with shop-only barcode controls, a pending receiving barcode choice, and the merchant the item has now.
     */
    public function getView(int $item_id = NEW_ENTRY): void    // TODO: Long function. Perhaps we need to refactor out some methods.
    {
        $item_id ??= NEW_ENTRY;

        if ($item_id === NEW_ENTRY) {
            $data = [];
        }

        $data['allow_temp_item']      = $this->session->get('allow_temp_items'); // allow_temp_items is set in the index function of items.php or sales.php
        $data['item_tax_info']        = $this->item_taxes->get_info($item_id);
        $data['default_tax_1_rate']   = $this->config['default_tax_1_rate'] ?? '';
        $data['default_tax_1_name']   = $this->config['default_tax_1_name'] ?? '';
        $data['default_tax_2_rate']   = '';
        $data['tax_mode']             = 'inherit';
        $data['tax_exemption_reason'] = 'exempt';
        $data['item_kit_disabled']    = ! $this->employee->has_grant('item_kits', $this->employee->get_logged_in_employee_info()->person_id);
        $data['definition_values']    = $this->attribute->get_attributes_by_item($item_id);
        $data['definition_names']     = $this->attribute->get_definition_names();

        foreach ($data['definition_values'] as $definition_id => $definition) {
            unset($data['definition_names'][$definition_id]);
        }

        $item_info                 = $this->item->get_info($item_id);
        $receiving_scanned_barcode = $this->request === null ? null : $this->request->getGet('receiving_scan');
        $receiving_scanned_barcode = is_string($receiving_scanned_barcode) ? trim($receiving_scanned_barcode) : '';
        if (strlen($receiving_scanned_barcode) > 255) {
            $receiving_scanned_barcode = '';
        }

        $data['allow_temp_item'] = ($data['allow_temp_item'] === 1 && $item_id !== NEW_ENTRY && (int) $item_info->item_type !== ITEM_TEMP) ? 0 : 1;

        $use_destination_based_tax = (bool) $this->config['use_destination_based_tax'];
        $data['include_hsn']       = $this->config['include_hsn'] === '1';
        $data['category_dropdown'] = $this->config['category_dropdown'];

        if ($data['category_dropdown'] === '1') {
            $categories         = ['' => lang('Items.none')];
            $category_options   = $this->attribute->get_definition_values(CATEGORY_DEFINITION_ID);
            $category_options   = array_combine($category_options, $category_options);    // Overwrite indexes with values for saving in items table instead of attributes
            $data['categories'] = array_merge($categories, $category_options);

            $data['selected_category'] = $item_info->category;
        }

        if ($item_id === NEW_ENTRY) {
            $data['default_tax_2_rate'] = $this->config['default_tax_2_rate'];

            $item_info->receiving_quantity   = 1;
            $item_info->reorder_level        = 1;
            $item_info->item_type            = ITEM;    // Standard
            $item_info->item_id              = $item_id;
            $item_info->stock_type           = HAS_STOCK;
            $item_info->tax_category_id      = null;
            $item_info->taxable              = 1;
            $item_info->tax_exemption_reason = 'exempt';
            $item_info->qty_per_pack         = 1;
            $item_info->pack_name            = lang('Items.default_pack_name');
            if ($receiving_scanned_barcode !== '') {
                $item_info->item_number = $receiving_scanned_barcode;
            }

            if ($use_destination_based_tax) {
                $item_info->tax_category_id = $this->config['default_tax_category'];
            }

            $requested_supplier = $this->request === null ? null : $this->request->getGet('supplier_id');
            $requested_supplier = is_scalar($requested_supplier)
                ? filter_var($requested_supplier, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : false;
            if ($requested_supplier !== false && $this->supplier->exists((int) $requested_supplier)) {
                $supplier_info = $this->supplier->get_info((int) $requested_supplier);
                if ((int) ($supplier_info->person_id ?? 0) === (int) $requested_supplier && (int) ($supplier_info->deleted ?? 1) === 0) {
                    $item_info->supplier_id = (int) $requested_supplier;
                }
            }
        }

        $data['standard_item_locked'] = (
            $data['item_kit_disabled']
            && (int) $item_info->item_type === ITEM_KIT
            && ! $data['allow_temp_item']
            && ! ($this->config['derive_sale_quantity'] === '1')
        );

        $data['item_info']             = $item_info;
        $data['can_view_item_history'] = $item_id !== NEW_ENTRY
            && $this->employee->has_grant('config', $this->employee->get_logged_in_employee_info()->person_id);
        parse_str($this->request === null ? '' : $this->request->getUri()->getQuery(), $new_item_query);
        unset($new_item_query['item_id']);
        $new_item_query_string       = http_build_query($new_item_query);
        $data['new_item_url']        = site_url('items/view') . ($new_item_query_string === '' ? '' : '?' . $new_item_query_string);
        $data['show_offers']         = Till_layout::get_layout($this->config) !== 'restaurant';
        $data['show_boxes']          = $data['show_offers'];
        $data['show_extra_barcodes'] = $data['show_offers'];
        $data['extra_barcodes']      = $data['show_extra_barcodes'] && $item_id !== NEW_ENTRY
            ? model(Item_barcode::class)->get_with_ids_for_item((int) $item_id)
            : [];
        $data['offer_rows'] = $data['show_offers'] && $item_id !== NEW_ENTRY
            ? model(Item_offer::class)->get_for_item($item_id)
            : [];
        $data['box_rows'] = $data['show_boxes'] && $item_id !== NEW_ENTRY
            ? model(Item_box::class)->get_for_item($item_id)
            : [];
        $data['boxes_version']                  = $data['show_boxes'] && $item_id !== NEW_ENTRY ? model(Item_box::class)->get_version($data['box_rows']) : '';
        $data['receiving_scanned_barcode']      = $data['show_boxes'] ? $receiving_scanned_barcode : '';
        $data['receiving_box_full_code']        = '';
        $data['receiving_scan_requires_choice'] = $data['show_boxes'] && $item_id !== NEW_ENTRY && $receiving_scanned_barcode !== '';
        if ($data['receiving_scan_requires_choice'] && count($data['box_rows']) >= 2) {
            $data['receiving_box_full_code'] = $receiving_scanned_barcode;
        }
        $data['lbp_rate'] = (float) ($this->config['lbp_exchange_rate'] ?? 0);

        $data['suppliers']         = $this->supplierOptions(isset($item_info->supplier_id) ? (int) $item_info->supplier_id : null);
        $data['selected_supplier'] = $item_info->supplier_id;

        $data['hsn_code'] = $data['include_hsn']
            ? $item_info->hsn_code
            : '';

        if ($use_destination_based_tax) {
            $data['use_destination_based_tax'] = true;
            $tax_categories                    = [];

            foreach ($this->tax_category->get_all()->getResultArray() as $row) {
                $tax_categories[$row['tax_category_id']] = $row['tax_category'];
            }

            $tax_category = '';

            if ($item_info->tax_category_id !== null) {
                $tax_category_info = $this->tax_category->get_info($item_info->tax_category_id);
                $tax_category      = $tax_category_info->tax_category;
            }

            $data['tax_categories']  = $tax_categories;
            $data['tax_category']    = $tax_category;
            $data['tax_category_id'] = $item_info->tax_category_id;
        } else {
            $data['use_destination_based_tax'] = false;
            $data['tax_categories']            = [];
            $data['tax_category']              = '';
        }

        if (! $use_destination_based_tax) {
            if ((int) $item_info->taxable === 0) {
                $data['tax_mode'] = 'none';
            } elseif (empty($data['item_tax_info'])) {
                $data['tax_mode'] = 'inherit';
            } else {
                $data['tax_mode'] = 'own';
            }

            $data['tax_exemption_reason'] = in_array($item_info->tax_exemption_reason, ['exempt', 'zero-rated'], true)
                ? $item_info->tax_exemption_reason
                : 'exempt';
        }

        $data['logo_exists'] = $item_info->pic_filename !== null;
        if ($item_info->pic_filename !== null) {
            $file_extension = pathinfo($item_info->pic_filename, PATHINFO_EXTENSION);
            if (empty($file_extension)) {
                $images = glob("./uploads/item_pics/{$item_info->pic_filename}.*");
            } else {
                $images = glob("./uploads/item_pics/{$item_info->pic_filename}");
            }
            $data['image_path'] = count($images) > 0 ? base_url($images[0]) : '';
        } else {
            $data['image_path'] = '';
        }

        $stock_locations = $this->stock_location->get_undeleted_all()->getResultArray();

        foreach ($stock_locations as $location) {
            $quantity                                 = $this->item_quantity->get_item_quantity($item_id, $location['location_id'])->quantity;
            $quantity                                 = ($item_id === NEW_ENTRY) ? 0 : $quantity;
            $location_array[$location['location_id']] = ['location_name' => $location['location_name'], 'quantity' => $quantity];
            $data['stock_locations']                  = $location_array;
        }

        $data['selected_low_sell_item_id'] = $item_info->low_sell_item_id;

        if ($item_id !== NEW_ENTRY && (int) $item_info->item_id !== (int) $item_info->low_sell_item_id) {
            $low_sell_item_info             = $this->item->get_info($item_info->low_sell_item_id);
            $data['selected_low_sell_item'] = implode(NAME_SEPARATOR, [$low_sell_item_info->name, $low_sell_item_info->pack_name]);
        } else {
            $data['selected_low_sell_item'] = '';
        }

        echo view('items/form', $data);
    }

    /**
     * AJAX called function which returns the update inventory form view for an item
     *
     * @noinspection PhpUnused
     */
    public function getInventory(int $item_id = NEW_ENTRY): void
    {
        $item_info = $this->item->get_info($item_id);    // TODO: Duplicate code

        foreach (get_object_vars($item_info) as $property => $value) {
            $item_info->{$property} = $value;
        }

        $data['item_info']       = $item_info;
        $data['stock_locations'] = [];
        $stock_locations         = $this->stock_location->get_allowed_locations();

        foreach ($stock_locations as $location_id => $location_name) {
            $quantity = $this->item_quantity->get_item_quantity($item_id, (int) $location_id)->quantity;

            $data['stock_locations'][$location_id] = $location_name;
            $data['item_quantities'][$location_id] = $quantity;
        }

        echo view('items/form_inventory', $data);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getCountDetails(int $item_id = NEW_ENTRY): void
    {
        $item_info = $this->item->get_info($item_id);    // TODO: Duplicate code

        foreach (get_object_vars($item_info) as $property => $value) {
            $item_info->{$property} = $value;
        }

        $data['item_info']       = $item_info;
        $data['stock_locations'] = [];
        $stock_locations         = $this->stock_location->get_undeleted_all()->getResultArray();

        foreach ($stock_locations as $location) {
            $quantity = $this->item_quantity->get_item_quantity($item_id, $location['location_id'])->quantity;

            $data['stock_locations'][$location['location_id']] = $location['location_name'];
            $data['item_quantities'][$location['location_id']] = $quantity;
        }

        echo view('items/form_count_details', $data);
    }

    /**
     * Generates barcodes for selected existing items without creating partial item rows.
     *
     * @param string $item_ids Colon separated list of item_id values to generate barcodes for.
     *
     * @noinspection PhpUnused
     */
    public function getGenerateBarcodes(string $item_ids): void    // TODO: Passing these through as a string instead of an array limits the contents of the item_ids. Perhaps a better approach would to serialize as JSON in an array and pass through post variables?
    {
        $requested_ids = array_map('intval', explode(':', $item_ids));
        $copies_query  = $this->request->getGet('copies');
        $copies        = self::parseBarcodeCopies(is_string($copies_query) ? $copies_query : ($copies_query === null ? null : ''), count($requested_ids));
        if ($copies === false) {
            echo view('barcodes/barcode_error');

            return;
        }

        $result                 = $this->item->get_multiple_info($requested_ids, $this->item_lib->get_item_location())->getResultArray();
        $data['barcode_config'] = $this->barcode_lib->get_barcode_config();
        $items_by_id            = [];

        foreach ($result as &$item) {
            if (($item['item_number'] ?? null) !== null && ($item['item_number'] ?? null) !== '') {
                $items_by_id[(int) $item['item_id']] = $item;

                continue;
            }

            if ($this->config['barcode_generate_if_empty'] && isset($item['item_id'])) {
                $save_item = ['item_number' => $item['item_number'] ?? null];

                if (! $this->item->save_value($save_item, $item['item_id'])) {
                    // The dialog said a barcode would be created, so do not print a label without one (#407).
                    echo view('barcodes/barcode_error', ['message' => lang('Items.barcode_generation_failed', [html_entity_decode((string) $item['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')])]);

                    return;
                }
                $item['item_number'] = $save_item['item_number'];
            }
            $items_by_id[(int) $item['item_id']] = $item;
        }
        unset($item);
        $items = [];

        foreach ($requested_ids as $index => $requested_id) {
            if (! isset($items_by_id[$requested_id])) {
                continue;
            }

            for ($copy = 0; $copy < $copies[$index]; $copy++) {
                $items[] = $items_by_id[$requested_id];
            }
        }
        $data['items'] = $items;

        echo view('barcodes/barcode_sheet', $data);
    }

    /**
     * Parses the copies query, returning one copy per ID for old links without the query.
     *
     * @return false|list<int>
     */
    public static function parseBarcodeCopies(?string $copies, int $item_count): array|false
    {
        if ($item_count < 0) {
            return false;
        }
        if ($copies === null) {
            return array_fill(0, $item_count, 1);
        }

        $values = explode(':', $copies);
        if (count($values) !== $item_count) {
            return false;
        }

        $parsed = [];

        foreach ($values as $value) {
            if (preg_match('/^\d+$/D', $value) !== 1) {
                return false;
            }

            $count = (int) $value;
            if ($count < 1 || $count > 500) {
                return false;
            }
            $parsed[] = $count;
        }

        return $parsed;
    }

    /**
     * Prints one or more copies of an offer using the existing barcode sheet and desktop label printer flow.
     */
    public function getPrintOfferLabel(int $offer_id): void
    {
        $offer = model(Item_offer::class)->get_label_info($offer_id);
        if ($offer === null) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Offer not found');
        }

        $copies_query = $this->request->getGet('copies');
        $copies       = self::parseBarcodeCopies(is_string($copies_query) ? $copies_query : ($copies_query === null ? null : ''), 1);
        if ($copies === false) {
            echo view('barcodes/barcode_error', ['message' => lang('Items.offer_copies_invalid')]);

            return;
        }

        $offer['offer_price_lbp'] = round_lbp_to_thousand((float) $offer['price'] * (float) ($this->config['lbp_exchange_rate'] ?? 0));
        $offer['offer_number']    = (string) $offer['offer_number'];
        $data['items']            = array_fill(0, $copies[0], $offer);
        $data['barcode_config']   = $this->barcode_lib->get_barcode_config();

        echo view('barcodes/barcode_sheet', $data);
    }

    /**
     * Prints copies of one saved box label with its till price and barcode.
     */
    public function getPrintBoxLabel(int $offer_id): void
    {
        $box = model(Item_box::class)->get_label_info($offer_id);
        if ($box === null) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Box not found');
        }

        $copies_query = $this->request->getGet('copies');
        $copies       = self::parseBarcodeCopies(is_string($copies_query) ? $copies_query : ($copies_query === null ? null : ''), 1);
        if ($copies === false) {
            echo view('barcodes/barcode_error', ['message' => lang('Items.offer_copies_invalid')]);

            return;
        }

        $rate = $this->config['lbp_exchange_rate'] ?? null;
        if (! is_numeric($rate) || (float) $rate <= 0) {
            echo view('barcodes/barcode_error', ['message' => lang('Common.lbp_rate_missing')]);

            return;
        }

        // A box without its own price goes through whole cents like on the till, so the label shows the price that is charged.
        $piece_total_lbp        = round_lbp_to_thousand((float) $box['unit_price'] * (float) $rate) * (int) $box['quantity'];
        $box_price              = $box['price'] ?? lbp_to_dollar_string($piece_total_lbp, $rate, null, true, (int) ($this->config['currency_decimals'] ?? 2));
        $box['offer_price_lbp'] = round_lbp_to_thousand((float) $box_price * (float) $rate);
        $box['offer_number']    = (string) $box['offer_number'];
        $data['items']          = array_fill(0, $copies[0], $box);
        $data['barcode_config'] = $this->barcode_lib->get_barcode_config();

        echo view('barcodes/barcode_sheet', $data);
    }

    /**
     * Prints copies of one saved extra barcode using the item's normal label rows.
     */
    public function getPrintExtraBarcodeLabel(int $barcode_id): void
    {
        $item = model(Item_barcode::class)->get_label_info($barcode_id);
        if ($item === null) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Barcode not found');
        }

        $copies_query = $this->request->getGet('copies');
        $copies       = self::parseBarcodeCopies(is_string($copies_query) ? $copies_query : ($copies_query === null ? null : ''), 1);
        if ($copies === false) {
            echo view('barcodes/barcode_error', ['message' => lang('Items.offer_copies_invalid')]);

            return;
        }

        $data['items']                             = array_fill(0, $copies[0], $item);
        $data['barcode_config']                    = $this->barcode_lib->get_barcode_config();
        $data['barcode_config']['barcode_content'] = 'number';
        $data['barcode_config']['barcode_type']    = BarcodeGenerator::TYPE_CODE_128;

        echo view('barcodes/barcode_sheet', $data);
    }

    /**
     * Gathers attribute value information for an item and returns it in a view.
     */
    public function getAttributes(int $item_id = NEW_ENTRY): void
    {
        $data['item_id']           = $item_id;
        $definition_ids            = json_decode($this->request->getGet('definition_ids') ?? '', true);
        $data['definition_values'] = $this->attribute->get_attributes_by_item($item_id) + $this->attribute->get_values_by_definitions($definition_ids);
        $data['definition_names']  = $this->attribute->get_definition_names();

        foreach ($data['definition_values'] as $definition_id => $definition_value) {
            $attribute_value           = $this->attribute->get_attribute_value($item_id, $definition_id);
            $attribute_id              = (empty($attribute_value) || empty($attribute_value->attribute_id)) ? null : $attribute_value->attribute_id;
            $values                    = &$data['definition_values'][$definition_id];
            $values['attribute_id']    = $attribute_id;
            $values['attribute_value'] = $attribute_value;
            $values['selected_value']  = '';

            if ($definition_value['definition_type'] === DROPDOWN) {
                $values['values']         = $this->attribute->get_definition_values($definition_id);
                $link_value               = $this->attribute->get_link_value($item_id, $definition_id);
                $values['selected_value'] = (empty($link_value)) ? '' : $link_value->attribute_id;
            }

            if (! empty($definition_ids[$definition_id])) {
                $values['selected_value'] = $definition_ids[$definition_id];
            }

            unset($data['definition_names'][$definition_id]);
        }

        echo view('attributes/item', $data);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postAttributes(int $item_id = NEW_ENTRY): void
    {
        $data['item_id']           = $item_id;
        $definition_ids            = json_decode($this->request->getPost('definition_ids'), true);
        $data['definition_values'] = $this->attribute->get_attributes_by_item($item_id) + $this->attribute->get_values_by_definitions($definition_ids);
        $data['definition_names']  = $this->attribute->get_definition_names();

        foreach ($data['definition_values'] as $definition_id => $definition_value) {
            $attribute_value           = $this->attribute->get_attribute_value($item_id, $definition_id);
            $attribute_id              = (empty($attribute_value) || empty($attribute_value->attribute_id)) ? null : $attribute_value->attribute_id;
            $values                    = &$data['definition_values'][$definition_id];
            $values['attribute_id']    = $attribute_id;
            $values['attribute_value'] = $attribute_value;
            $values['selected_value']  = '';

            if ($definition_value['definition_type'] === DROPDOWN) {
                $values['values']         = $this->attribute->get_definition_values($definition_id);
                $link_value               = $this->attribute->get_link_value($item_id, $definition_id);
                $values['selected_value'] = (empty($link_value)) ? '' : $link_value->attribute_id;
            }

            if (! empty($definition_ids[$definition_id])) {
                $values['selected_value'] = $definition_ids[$definition_id];
            }

            unset($data['definition_names'][$definition_id]);
        }

        echo view('attributes/item', $data);
    }

    /**
     * Edit multiple items. Used in app/Views/items/manage.php
     *
     * @noinspection PhpUnused
     */
    public function getBulkEdit(): void
    {
        $data['suppliers']                     = $this->supplierOptions();
        $data['allow_alt_description_choices'] = [
            '' => lang('Items.do_nothing'),
            1  => lang('Items.change_all_to_allow_alt_desc'),
            0  => lang('Items.change_all_to_not_allow_allow_desc'),
        ];

        $data['serialization_choices'] = [
            '' => lang('Items.do_nothing'),
            1  => lang('Items.change_all_to_serialized'),
            0  => lang('Items.change_all_to_unserialized'),
        ];

        echo view('items/form_bulk', $data);
    }

    /**
     * Returns the goods merchants that are not deleted, and the current merchant of an item also when it is deleted or a cost merchant.
     */
    private function supplierOptions(?int $current_supplier_id = null): array
    {
        $options = ['' => esc(lang('Items.none'))];

        foreach ($this->supplier->get_all()->getResultArray() as $row) {
            $options[$row['person_id']] = esc(html_entity_decode((string) $row['company_name'], ENT_QUOTES | ENT_HTML5));
        }

        if ($current_supplier_id !== null && ! array_key_exists($current_supplier_id, $options) && $this->supplier->exists($current_supplier_id)) {
            $supplier = $this->supplier->get_info($current_supplier_id);
            $name     = html_entity_decode((string) $supplier->company_name, ENT_QUOTES | ENT_HTML5);
            if ((int) $supplier->deleted !== 0) {
                $name .= ' (' . lang('Reports.deleted') . ')';
            }
            $options[$current_supplier_id] = esc($name);
        }

        return $options;
    }

    /**
     * Validates item and barcode changes, then saves the item, extra barcodes, offers, boxes, and TVA mode atomically.
     *
     * @throws ReflectionException
     */
    public function postSave(int $item_id = NEW_ENTRY): void
    {
        $posted_item_number     = $this->request->getPost('item_number');
        $raw_receiving_quantity = $this->request->getPost('receiving_quantity');
        $posted_boxes           = $this->request->getPost('boxes') ?? [];

        $receiving_quantity = parse_quantity($raw_receiving_quantity);
        if ($receiving_quantity < 0) {
            echo json_encode(['success' => false, 'message' => lang('Items.pack_size_non_negative'), 'id' => $item_id]);

            return;
        }

        $item_type = $this->request->getPost('item_type') === null ? ITEM : (int) ($this->request->getPost('item_type'));

        if ($receiving_quantity === 0.0 && $item_type !== ITEM_TEMP) {
            $receiving_quantity = 1;
        }

        $default_pack_name = lang('Items.default_pack_name');

        $raw_cost_price       = $this->request->getPost('cost_price') ?? '';
        $shop_layout          = Till_layout::get_layout($this->config) !== 'restaurant';
        $posted_extra_added   = $shop_layout ? ($this->request->getPost('extra_barcodes_added') ?? []) : [];
        $posted_extra_removed = $shop_layout ? ($this->request->getPost('extra_barcodes_removed') ?? []) : [];
        if ($shop_layout && (! is_array($posted_extra_added) || ! is_array($posted_extra_removed))) {
            echo json_encode(['success' => false, 'message' => lang('Items.extra_barcode_error'), 'id' => $item_id]);

            return;
        }

        if (! is_array($posted_boxes)) {
            if ($shop_layout) {
                echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [1, lang('Items.box_barcode_error')]), 'id' => $item_id]);

                return;
            }
            $posted_boxes = [];
        }

        $raw_unit_price = $this->request->getPost('unit_price') ?? '';
        $cost_lbp       = parse_decimals((string) $raw_cost_price);
        $unit_lbp       = parse_decimals((string) $raw_unit_price);

        $box_cost_piece_cost_touched = $this->request->getPost('box_cost_piece_cost_touched') === '1';
        if ($shop_layout && $item_id === NEW_ENTRY && ! $box_cost_piece_cost_touched) {
            foreach ($posted_boxes as $posted_box) {
                if (! is_array($posted_box)) {
                    continue;
                }
                $box_cost_text = trim((string) ($posted_box['cost_lbp'] ?? ''));
                $box_pieces    = parse_quantity((string) ($posted_box['quantity'] ?? ''));
                $box_cost_lbp  = $box_cost_text === '' ? 0 : parse_decimals($box_cost_text);
                if ($box_cost_text !== '' && is_numeric($box_cost_lbp) && $box_pieces >= 2) {
                    $cost_lbp = round((float) $box_cost_lbp / $box_pieces, 0, PHP_ROUND_HALF_UP);
                    break;
                }
            }
        }
        $name = $this->request->getPost('name');

        if (! is_string($name)) {
            $name = '';
        }

        $validation_error = self::getItemEntryValidationError($name, $cost_lbp, $unit_lbp);

        if ($validation_error !== null) {
            echo json_encode(['success' => false, 'message' => $validation_error, 'id' => $item_id]);

            return;
        }

        $lbp_rate = $this->config['lbp_exchange_rate'] ?? null;

        if (! is_numeric($lbp_rate) || (float) $lbp_rate <= 0) {
            echo json_encode(['success' => false, 'message' => lang('Common.lbp_rate_missing'), 'id' => $item_id]);

            return;
        }

        $shop_item_fields = [];
        if (Till_layout::get_layout($this->config) !== 'restaurant') {
            foreach (['creation_date', 'expiry_date', 'reminder_date'] as $date_field) {
                $raw_date = $this->request->getPost($date_field);
                $raw_date = $raw_date === null ? '' : $raw_date;
                $date     = self::parse_item_date($raw_date, (string) ($this->config['dateformat'] ?? 'Y-m-d'));

                if ($date === false) {
                    echo json_encode([
                        'success' => false,
                        'message' => lang('Items.item_date_invalid', [lang('Items.' . $date_field)]),
                        'id'      => $item_id,
                    ]);

                    return;
                }

                $shop_item_fields[$date_field] = $date;
            }

            $shop_item_fields['show_in_quick_categories'] = $this->request->getPost('show_in_quick_categories') !== null;
        }

        $stored_item       = $item_id === NEW_ENTRY ? null : $this->item->get_info($item_id);
        $currency_decimals = (int) ($this->config['currency_decimals'] ?? 2);
        $cost_price        = lbp_to_dollar_string((string) $cost_lbp, $lbp_rate, $stored_item->cost_price ?? null, true, $currency_decimals);
        $unit_price        = lbp_to_dollar_string((string) $unit_lbp, $lbp_rate, $stored_item->unit_price ?? null, true, $currency_decimals);

        $reorder_level             = parse_quantity($this->request->getPost('reorder_level'));
        $qty_per_pack              = parse_quantity($this->request->getPost('qty_per_pack') ?? '');
        $use_destination_based_tax = (bool) $this->config['use_destination_based_tax'];
        $tax_mode                  = $this->request->getPost('tax_mode') ?? 'inherit';
        $tax_exemption_reason      = $this->request->getPost('tax_exemption_reason') ?? 'exempt';
        $tax_names                 = $this->request->getPost('tax_names') ?? [];
        $tax_percents              = $this->request->getPost('tax_percents') ?? [];
        $items_taxes_data          = [];

        if (! $use_destination_based_tax) {
            if (! in_array($tax_mode, ['inherit', 'own', 'none'], true)) {
                echo json_encode(['success' => false, 'message' => lang('Items.tax_mode_invalid'), 'id' => $item_id]);

                return;
            }

            if (! in_array($tax_exemption_reason, ['exempt', 'zero-rated'], true)) {
                $tax_exemption_reason = 'exempt';
            }

            if ($tax_mode === 'own') {
                if (! is_array($tax_names) || ! is_array($tax_percents)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.tax_mode_invalid'), 'id' => $item_id]);

                    return;
                }

                foreach ($tax_percents as $tax_index => $tax_percent) {
                    if ($tax_percent === '') {
                        continue;
                    }

                    if (! is_string($tax_percent)) {
                        echo json_encode(['success' => false, 'message' => lang('Items.tax_percent_number'), 'id' => $item_id]);

                        return;
                    }

                    $tax_percentage = parse_tax($tax_percent);

                    if (! is_numeric($tax_percentage) || $tax_percentage < 0 || $tax_percentage > 100) {
                        echo json_encode(['success' => false, 'message' => lang('Items.tax_percent_number'), 'id' => $item_id]);

                        return;
                    }

                    $tax_name = $tax_names[$tax_index] ?? lang('Items.sales_tax_1');

                    if (! is_string($tax_name)) {
                        echo json_encode(['success' => false, 'message' => lang('Items.tax_mode_invalid'), 'id' => $item_id]);

                        return;
                    }

                    $items_taxes_data[] = [
                        'name'    => $tax_name,
                        'percent' => $tax_percentage,
                    ];
                }

                if (empty($items_taxes_data)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.tax_percent_required'), 'id' => $item_id]);

                    return;
                }
            }
        }

        // Save item data
        $item_data = [
            'name'                  => $name,
            'description'           => $this->request->getPost('description'),
            'category'              => $this->request->getPost('category'),
            'item_type'             => $item_type,
            'stock_type'            => $this->request->getPost('stock_type') === null ? HAS_STOCK : (int) ($this->request->getPost('stock_type')),
            'supplier_id'           => empty($this->request->getPost('supplier_id')) ? null : (int) ($this->request->getPost('supplier_id')),
            'item_number'           => $this->request->getPost('item_number'),
            'cost_price'            => $cost_price,
            'unit_price'            => $unit_price,
            'reorder_level'         => $reorder_level,
            'receiving_quantity'    => $receiving_quantity,
            'allow_alt_description' => $this->request->getPost('allow_alt_description') !== null,
            'is_serialized'         => $this->request->getPost('is_serialized') !== null,
            'qty_per_pack'          => $this->request->getPost('qty_per_pack') === null ? 1 : parse_quantity($qty_per_pack),
            'pack_name'             => $this->request->getPost('pack_name') === null ? $default_pack_name : $this->request->getPost('pack_name'),
            'low_sell_item_id'      => $this->request->getPost('low_sell_item_id') === null ? $item_id : (int) ($this->request->getPost('low_sell_item_id')),
            'deleted'               => $this->request->getPost('is_deleted') !== null,
            'hsn_code'              => $this->request->getPost('hsn_code') === null ? '' : $this->request->getPost('hsn_code'),
            'taxable'               => $use_destination_based_tax || $tax_mode !== 'none',
            'tax_exemption_reason'  => $tax_exemption_reason,
        ];

        $item_data = array_merge($item_data, $shop_item_fields);

        $offer_model    = model(Item_offer::class);
        $box_model      = model(Item_box::class);
        $existing_boxes = $item_id === NEW_ENTRY ? [] : $box_model->get_for_item((int) $item_id);
        $box_values     = [];
        $box_row_number = 0;

        if ($shop_layout) {
            foreach ($posted_boxes as $posted_box) {
                $row_number = ++$box_row_number;
                if (! is_array($posted_box)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [$row_number, lang('Items.box_barcode_error')]), 'id' => $item_id]);

                    return;
                }

                foreach (['box_kind', 'offer_number', 'quantity', 'cost_lbp', 'price_lbp', 'offer_id', 'show_in_quick'] as $field) {
                    if (isset($posted_box[$field]) && ! is_string($posted_box[$field])) {
                        echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [$row_number, lang('Items.box_barcode_error')]), 'id' => $item_id]);

                        return;
                    }
                }
                $kind        = trim((string) ($posted_box['box_kind'] ?? ''));
                $code        = trim((string) ($posted_box['offer_number'] ?? ''));
                $pieces_text = trim((string) ($posted_box['quantity'] ?? ''));
                $cost_text   = trim((string) ($posted_box['cost_lbp'] ?? ''));
                $price_text  = trim((string) ($posted_box['price_lbp'] ?? ''));
                if ($kind === '' && $code === '' && $pieces_text === '' && $cost_text === '' && $price_text === '') {
                    continue;
                }
                if ($cost_text === '') {
                    echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [$row_number, lang('Items.box_price_error')]), 'id' => $item_id]);

                    return;
                }
                $box_cost_lbp = parse_decimals($cost_text);
                $price_lbp    = $price_text === '' ? null : parse_decimals($price_text);
                if (! is_numeric($box_cost_lbp) || $box_cost_lbp < 0
                                                || ($price_lbp !== null && (! is_numeric($price_lbp) || $price_lbp <= 0))
                ) {
                    echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [$row_number, lang('Items.box_price_error')]), 'id' => $item_id]);

                    return;
                }
                $posted_box_id = trim((string) ($posted_box['offer_id'] ?? ''));
                if ($posted_box_id !== '' && preg_match('/^\d+$/', $posted_box_id) !== 1) {
                    echo json_encode(['success' => false, 'message' => lang('Items.box_row_error', [$row_number, lang('Items.box_kind_error')]), 'id' => $item_id]);

                    return;
                }
                $box_values[] = [
                    'offer_id'      => $posted_box_id === '' ? null : (int) $posted_box_id,
                    'box_kind'      => $kind,
                    'quantity'      => parse_quantity($pieces_text),
                    'box_cost'      => $box_cost_lbp,
                    'price'         => $price_lbp,
                    'offer_number'  => $code,
                    'show_in_quick' => ($posted_box['show_in_quick'] ?? null) === '1' ? 1 : 0,
                    '_row_number'   => $row_number,
                ];
            }
        }

        if (($item_type !== ITEM || $item_data['is_serialized']) && $existing_boxes !== []) {
            echo json_encode(['success' => false, 'message' => lang('Items.box_item_type_error'), 'id' => $item_id]);

            return;
        }
        if (($item_type !== ITEM || $item_data['is_serialized']) && $box_values !== []) {
            echo json_encode(['success' => false, 'message' => lang('Items.box_item_type_error'), 'id' => $item_id]);

            return;
        }
        if (($item_type !== ITEM || $item_data['is_serialized']) && $offer_model->get_for_item((int) $item_id) !== []) {
            echo json_encode(['success' => false, 'message' => lang('Items.offer_item_type_error'), 'id' => $item_id]);

            return;
        }
        $offers_to_save = [];
        if ($shop_layout) {
            $posted_offers = $this->request->getPost('offers') ?? [];
            if (! is_array($posted_offers)) {
                echo json_encode(['success' => false, 'message' => lang('Items.offer_row_error', [1, lang('Items.offer_barcode_error')]), 'id' => $item_id]);

                return;
            }

            if (($item_type !== ITEM || $item_data['is_serialized'])
                && ($offer_model->get_for_item((int) $item_id) !== [] || $posted_offers !== [])) {
                $has_offer_values = array_filter($posted_offers, static fn ($row): bool => is_array($row)
                    && array_filter([
                        $row['quantity'] ?? '',
                        $row['price_lbp'] ?? '',
                        $row['offer_number'] ?? '',
                    ], static fn ($value): bool => $value !== '' && $value !== null) !== []);
                if ($has_offer_values !== [] || $offer_model->get_for_item((int) $item_id) !== []) {
                    echo json_encode(['success' => false, 'message' => lang('Items.offer_item_type_error'), 'id' => $item_id]);

                    return;
                }
            }

            $row_count = 0;

            foreach ($posted_offers as $posted_offer) {
                $row_number = ++$row_count;
                if (! is_array($posted_offer)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_error')]), 'id' => $item_id]);

                    return;
                }

                $quantity_value = $posted_offer['quantity'] ?? '';
                $price_value    = $posted_offer['price_lbp'] ?? '';
                $barcode_value  = $posted_offer['offer_number'] ?? '';
                if (! is_string($quantity_value) || ! is_string($price_value) || ! is_string($barcode_value)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.offer_row_error', [$row_number, lang('Items.offer_barcode_error')]), 'id' => $item_id]);

                    return;
                }

                $quantity_text = trim($quantity_value);
                $price_text    = trim($price_value);
                $barcode       = $barcode_value;
                if ($quantity_text === '' && $price_text === '' && $barcode === '') {
                    continue;
                }

                $posted_offer_id = $posted_offer['offer_id'] ?? '';
                if ($posted_offer_id !== '' && (! is_string($posted_offer_id) || preg_match('/^\d+$/', $posted_offer_id) !== 1)) {
                    echo json_encode(['success' => false, 'message' => lang('Items.offer_row_error', [$row_number, lang('Items.offer_id_error')]), 'id' => $item_id]);

                    return;
                }

                $offer_id         = $posted_offer_id === '' ? null : (int) $posted_offer_id;
                $stored_price     = $offer_id === null ? null : $offer_model->get_price_for_item($offer_id, (int) $item_id);
                $price_lbp        = parse_decimals($price_text);
                $shown_lbp        = $stored_price === null ? null : round_lbp_to_thousand((float) $stored_price * (float) $lbp_rate);
                $offers_to_save[] = [
                    'offer_id'      => $offer_id,
                    'quantity'      => parse_quantity($quantity_text),
                    'price'         => lbp_to_dollar_string((string) $price_lbp, $lbp_rate, $stored_price, true, (int) ($this->config['currency_decimals'] ?? 2), $shown_lbp),
                    'offer_number'  => $barcode,
                    'show_in_quick' => ($posted_offer['show_in_quick'] ?? null) === '1' ? 1 : 0,
                    '_row_number'   => $row_number,
                ];
            }
        }

        if ($item_data['item_type'] === ITEM_TEMP) {
            $item_data['stock_type']         = HAS_NO_STOCK;
            $item_data['receiving_quantity'] = 0;
            $item_data['reorder_level']      = 0;
        }

        $tax_category_id = (int) ($this->request->getPost('tax_category_id'));

        if (! isset($tax_category_id)) {
            $item_data['tax_category_id'] = '';
        } else {
            $item_data['tax_category_id'] = empty($this->request->getPost('tax_category_id')) ? null : (int) ($this->request->getPost('tax_category_id'));
        }

        if ($item_data['item_number'] !== null && $item_data['item_number'] !== '') {
            $existing_item = $this->item->get_item_number_owner((string) $item_data['item_number'], (string) $item_id);

            if ($existing_item !== null) {
                $message_key = (int) $existing_item->deleted === 1
                    ? 'Items.item_number_duplicate_deleted'
                    : 'Items.item_number_duplicate';
                $message = lang($message_key, [$existing_item->name, $existing_item->item_id]);
                echo json_encode(['success' => false, 'message' => $message, 'id' => $item_id]);

                return;
            }

            $existing_offer         = $offer_model->get_live_extra_barcode((string) $item_data['item_number']);
            $removed_from_this_item = $shop_layout && $existing_offer !== null
                && (int) $existing_offer->item_id === (int) $item_id
                && $existing_offer->offer_id === null
                && $existing_offer->box_kind === null
                && in_array(strtolower((string) $item_data['item_number']), array_map(
                    static fn ($barcode): string => is_string($barcode) ? strtolower(trim($barcode)) : '',
                    $posted_extra_removed,
                ), true);
            if ($existing_offer !== null && ! $removed_from_this_item) {
                $message = $shop_layout && $existing_offer->offer_id === null && $existing_offer->box_kind === null
                    ? lang('Items.barcode_owner_taken', [(string) $item_data['item_number'], (string) $existing_offer->name])
                    : lang('Items.offer_barcode_taken', [$existing_offer->name]);
                echo json_encode(['success' => false, 'message' => $message, 'id' => $item_id]);

                return;
            }
        }

        $has_extra_changes = $shop_layout && (
            array_filter($posted_extra_added, static fn ($barcode): bool => is_string($barcode) && trim($barcode) !== '') !== []
            || array_filter($posted_extra_removed, static fn ($barcode): bool => is_string($barcode) && trim($barcode) !== '') !== []
        );
        $main_barcode_is_set        = $item_data['item_number'] !== null && $item_data['item_number'] !== '';
        $main_barcode_will_generate = ($this->config['barcode_generate_if_empty'] ?? '0') == '1'
            && ($item_data['item_number'] === null || $item_data['item_number'] === '');
        $offer_or_box_barcodes  = $shop_layout && ($offers_to_save !== [] || $box_values !== []);
        $lock_barcode_ownership = $has_extra_changes || $main_barcode_is_set || $main_barcode_will_generate || $offer_or_box_barcodes;

        $receiving_scan = $this->request->getPost('receiving_scanned_barcode');
        if ($shop_layout && $item_id !== NEW_ENTRY && is_string($receiving_scan) && trim($receiving_scan) !== '') {
            $receiving_scan  = strtolower(trim($receiving_scan));
            $scan_was_placed = is_string($item_data['item_number']) && strtolower(trim($item_data['item_number'])) === $receiving_scan;

            foreach ($box_values as $box_value) {
                if (strtolower(trim((string) ($box_value['offer_number'] ?? ''))) === $receiving_scan) {
                    $scan_was_placed = true;
                    break;
                }
            }

            foreach ($posted_extra_added as $barcode) {
                if (is_string($barcode) && strtolower(trim($barcode)) === $receiving_scan) {
                    $scan_was_placed = true;
                    break;
                }
            }
            if (! $scan_was_placed) {
                echo json_encode(['success' => false, 'message' => lang('Items.extra_barcode_receiving_choose'), 'id' => $item_id]);

                return;
            }
        }

        $employee_id     = $this->employee->get_logged_in_employee_info()->person_id;
        $stock_locations = $this->stock_location->get_undeleted_all()->getResultArray();
        usort($stock_locations, static fn (array $left, array $right): int => (int) $left['location_id'] <=> (int) $right['location_id']);
        $posted_values = $this->request->getPost();
        $db            = db_connect();

        try {
            model(Item_quantity::class)->begin_stock_transaction();

            if ($lock_barcode_ownership && ! model(Item_barcode::class)->lock_barcode_ownership()) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $name, 'id' => $item_id]);

                return;
            }

            // This must be the first read in the transaction so the item lock serializes every stock/cost writer.
            $locked_items = $item_id === NEW_ENTRY ? [] : $this->item->lock_items([$item_id]);
            if ($locked_items === false || ($item_id !== NEW_ENTRY && ! isset($locked_items[$item_id]))) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $name, 'id' => $item_id]);

                return;
            }

            $locked_item    = $item_id === NEW_ENTRY ? null : $locked_items[$item_id];
            $quantity_plan  = [];
            $stock_warnings = [];
            $decimals       = quantity_decimals();
            $same_quantity  = static fn (float|int|string $left, float|int|string $right): bool => number_format((float) $left, $decimals, '.', '') === number_format((float) $right, $decimals, '.', '');

            foreach ($stock_locations as $location) {
                $location_id = (int) $location['location_id'];
                $current     = $item_id === NEW_ENTRY ? (object) ['quantity' => 0] : $this->item_quantity->get_item_quantity_for_update($item_id, $location_id);

                if ($current === false) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $name, 'id' => $item_id]);

                    return;
                }

                $quantity_post = $posted_values['quantity_' . $location_id] ?? '0';
                $updated       = parse_quantity((string) $quantity_post);
                if (! is_numeric($updated)) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $name, 'id' => $item_id]);

                    return;
                }

                $original_key = 'original_quantity_' . $location_id;
                $has_original = array_key_exists($original_key, $posted_values);
                $original     = $has_original ? parse_quantity((string) $posted_values[$original_key]) : 0;

                if ($has_original && ! is_numeric($original)) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => lang('Items.stock_changed_reopen_form'), 'id' => $item_id]);

                    return;
                }

                $current_quantity = (float) $current->quantity;
                if ($item_id !== NEW_ENTRY && ! $has_original && ! $same_quantity($updated, $current_quantity)) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => lang('Items.stock_changed_reopen_form'), 'id' => $item_id]);

                    return;
                }

                if ($item_id !== NEW_ENTRY && ! $has_original) {
                    $original = $current_quantity;
                }

                if ($item_data['item_type'] === ITEM_TEMP) {
                    $updated = 0;
                    $delta   = 0 - $current_quantity;
                } elseif ($same_quantity($updated, $original)) {
                    $delta = 0;
                } else {
                    $delta = (float) $updated - (float) $original;
                }

                $quantity_plan[$location_id] = [
                    'current' => $current_quantity,
                    'delta'   => $delta,
                    'new'     => $current_quantity + $delta,
                    // Kept per location, so each audit line names its own location (#392).
                    'location_name' => (string) ($location['location_name'] ?? ''),
                ];

                if ($has_original && $item_data['item_type'] !== ITEM_TEMP && ! $same_quantity($updated, $original) && ! $same_quantity($current_quantity, $original)) {
                    $delta_label      = $delta > 0 ? '+' . to_quantity_decimals((string) $delta) : to_quantity_decimals((string) $delta);
                    $stock_warnings[] = lang('Items.stock_changed_while_form_open', [
                        $location['location_name'],
                        $delta_label,
                        to_quantity_decimals((string) ($current_quantity + $delta)),
                    ]);
                }
            }

            $cost_original_key = 'original_cost_price';
            $has_cost_original = array_key_exists($cost_original_key, $posted_values);
            $cost_original     = $has_cost_original ? parse_decimals((string) $posted_values[$cost_original_key]) : null;
            if ($item_id !== NEW_ENTRY && $has_cost_original && ! is_numeric($cost_original)) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.stock_changed_reopen_form'), 'id' => $item_id]);

                return;
            }

            $current_cost   = $locked_item->cost_price ?? null;
            $cost_unchanged = $item_id === NEW_ENTRY
                ? $has_cost_original && round((float) $cost_lbp) === round((float) $cost_original)
                : ($has_cost_original && round((float) $cost_lbp) === round((float) $cost_original));
            $item_data['cost_price'] = $cost_unchanged && $current_cost !== null
                ? (string) $current_cost
                : lbp_to_dollar_string((string) $cost_lbp, $lbp_rate, $current_cost ?? ($stored_item->cost_price ?? null), true, $currency_decimals, $has_cost_original ? (int) round((float) $cost_original) : null);

            $upload_data    = $this->upload_image();
            $upload_success = empty($upload_data['error']);
            if (! empty($upload_data['orig_name']) && $upload_data['raw_name']) {
                $item_data['pic_filename'] = $upload_data['raw_name'] . '.' . $upload_data['file_ext'];
            }

            $audit_snapshot = $item_id === NEW_ENTRY ? null : $this->item->get_item_audit_snapshot((int) $item_id);
            if ($shop_layout && $item_id !== NEW_ENTRY) {
                $removal_error = model(Item_barcode::class)->save_changes_for_item((int) $item_id, [], $posted_extra_removed);
                if ($removal_error !== null) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => $removal_error, 'id' => $item_id]);

                    return;
                }
            }
            $saved = $this->item->save_value($item_data, $item_id, true);
            if (! $saved) {
                $db->transRollback();
                $existing_item    = null;
                $duplicate_number = $item_data['item_number'] ?? null;

                $duplicate_offer = $duplicate_number === null || $duplicate_number === '' ? null : $offer_model->get_live_extra_barcode((string) $duplicate_number);

                if ($duplicate_number !== null && $duplicate_number !== '') {
                    $existing_item = $this->item->get_item_number_owner((string) $duplicate_number, (string) $item_id);
                }

                $barcode_owner = $duplicate_number === null || $duplicate_number === '' ? null : $offer_model->get_barcode_owner((string) $duplicate_number);
                $message       = $duplicate_offer !== null
                    ? lang('Items.offer_barcode_taken', [$duplicate_offer->name])
                    : ($existing_item === null
                        ? ($barcode_owner === null
                            ? lang('Items.error_adding_updating') . ' ' . $item_data['name']
                            : lang('Items.barcode_owner_taken', [(string) $duplicate_number, $barcode_owner['name']]))
                        : lang((int) $existing_item->deleted === 1 ? 'Items.item_number_duplicate_deleted' : 'Items.item_number_duplicate', [$existing_item->name, $existing_item->item_id]));
                echo json_encode(['success' => false, 'message' => $message, 'id' => NEW_ENTRY]);

                return;
            }

            if ($shop_layout) {
                $extra_barcode_error = model(Item_barcode::class)->save_changes_for_item((int) $item_data['item_id'], $posted_extra_added, []);
                if ($extra_barcode_error !== null) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => $extra_barcode_error, 'id' => $item_id]);

                    return;
                }
            }

            $generated_offers = [];
            $generated_boxes  = [];
            if ($shop_layout) {
                $offer_error = $offer_model->save_for_item((int) $item_data['item_id'], $offers_to_save, $generated_offers);
                if ($offer_error !== null) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => $offer_error, 'id' => $item_id]);

                    return;
                }

                $boxes_version = $this->request->getPost('boxes_version');
                $box_error     = is_string($boxes_version) && $boxes_version !== '' && $boxes_version !== $box_model->get_version($box_model->get_for_item((int) $item_data['item_id']))
                    ? lang('Items.boxes_changed_elsewhere')
                    : $box_model->save_for_item((int) $item_data['item_id'], $box_values, (float) $lbp_rate, $generated_boxes);
                if ($box_error !== null) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => $box_error, 'id' => $item_id]);

                    return;
                }
            }

            if (! $this->item->audit_item_change($audit_snapshot, (int) $item_data['item_id'], $item_id === NEW_ENTRY ? 'create' : 'edit')) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $item_data['name'], 'id' => $item_id]);

                return;
            }

            $success  = true;
            $new_item = $item_id === NEW_ENTRY;
            if ($new_item) {
                $item_id   = $item_data['item_id'];
                $new_locks = $this->item->lock_items([$item_id]);
                if ($new_locks === false || ! isset($new_locks[$item_id])) {
                    $db->transRollback();
                    echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $item_data['name'], 'id' => NEW_ENTRY]);

                    return;
                }
            }

            if (! $use_destination_based_tax) {
                $success &= $this->item_taxes->save_value($items_taxes_data, $item_id);
            }

            foreach ($quantity_plan as $location_id => $plan) {
                // A new item always gets its stock row, even at zero, because the Items list needs one.
                if (! $new_item && $same_quantity($plan['delta'], 0)) {
                    continue;
                }

                if (! $this->item_quantity->change_quantity($item_id, (int) $location_id, $plan['delta'])) {
                    $success = false;

                    break;
                }

                $inv_data = [
                    'trans_date'      => date('Y-m-d H:i:s'),
                    'trans_items'     => $item_id,
                    'trans_user'      => $employee_id,
                    'trans_location'  => $location_id,
                    'trans_comment'   => lang('Items.manually_editing_of_quantity'),
                    'trans_inventory' => $plan['delta'],
                ];

                $success &= $this->inventory->insert($inv_data, false);
                if ($success && ! $same_quantity($plan['delta'], 0)) {
                    $success = (new \App\Models\Audit_log($db))->insert([
                        'employee_id' => $employee_id,
                        'action'      => 'adjust',
                        'record_type' => 'stock',
                        'record_id'   => (int) $item_id,
                        'old_values'  => ['quantity' => (string) $plan['current']],
                        'new_values'  => [
                            'item_name'       => html_entity_decode((string) $item_data['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                            'location'        => $plan['location_name'],
                            'quantity_change' => (string) $plan['delta'],
                            'quantity'        => (string) $plan['new'],
                            'comment'         => lang('Items.manually_editing_of_quantity'),
                        ],
                    ]);
                }

                if (! $success) {
                    break;
                }
            }

            $this->saveItemAttributes($item_id);

            if ($success && $upload_success && $db->transComplete() && $db->transStatus()) {
                $message = lang('Items.successful_' . ($new_item ? 'adding' : 'updating')) . ' ' . $item_data['name'];
                if ($stock_warnings !== []) {
                    $message .= '. ' . implode(' ', $stock_warnings);
                }

                $barcode_notices     = [];
                $item_barcode_notice = self::automaticBarcodeNotice($posted_item_number, $item_data['item_number'] ?? null);
                if ($item_barcode_notice !== null) {
                    $barcode_notices[] = $item_barcode_notice;
                }

                foreach ($generated_offers as $offer) {
                    $price_lbp         = round_lbp_to_thousand((float) $offer['price'] * (float) $lbp_rate);
                    $barcode_notices[] = lang('Items.offer_barcode_created_automatically', [
                        (string) (int) $offer['quantity'],
                        format_lbp_input($price_lbp),
                        (string) $offer['barcode'],
                    ]);
                }

                foreach ($generated_boxes as $box) {
                    $barcode_notices[] = lang('Items.box_barcode_created_automatically', [
                        lang('Items.box_kind_' . $box['box_kind']),
                        (string) (int) $box['quantity'],
                        (string) $box['barcode'],
                    ]);
                }

                $response = ['success' => true, 'message' => $message, 'id' => $item_id];
                if ($barcode_notices !== []) {
                    $response['barcode_notice'] = implode("\n", $barcode_notices);
                }
                echo json_encode($response);
            } else {
                $db->transRollback();
                $message = $upload_success ? lang('Items.error_adding_updating') . ' ' . $item_data['name'] : strip_tags($upload_data['error']);
                echo json_encode(['success' => false, 'message' => $message, 'id' => $item_id]);
            }
        } catch (Throwable $exception) {
            log_message('error', 'Item save failed: ' . $exception->getMessage());
            $db->transRollback();
            echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating') . ' ' . $name, 'id' => $item_id]);
        }
    }

    /**
     * Builds the item barcode notice only when a blank posted barcode was filled during save.
     */
    public static function automaticBarcodeNotice(mixed $posted_barcode, mixed $saved_barcode): ?string
    {
        if (($posted_barcode === null || $posted_barcode === '') && is_string($saved_barcode) && $saved_barcode !== '') {
            return lang('Items.barcode_created_automatically', [$saved_barcode]);
        }

        return null;
    }

    /**
     * Builds the CSV import notice for successfully committed generated barcodes.
     *
     * @param list<array{name:string, barcode:string}> $items
     */
    public static function csvAutomaticBarcodeNotice(array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        $shown = array_slice($items, 0, 20);
        $names = array_map(
            static fn (array $item): string => lang('Items.csv_auto_barcode_item', [$item['name'], $item['barcode']]),
            $shown,
        );
        $notice = count($items) === 1
            ? lang('Items.csv_auto_barcode_summary_one', [$names[0]])
            : lang('Items.csv_auto_barcode_summary', [count($items), implode(', ', $names)]);
        $more = count($items) - count($shown);

        return $more > 0 ? $notice . ' ' . lang('Items.csv_auto_barcode_more', [$more]) : $notice;
    }

    /**
     * Returns a localized error when an item name or parsed price is missing or outside the allowed entry limits.
     *
     * @param false|float|int|string|null $cost_price Parsed wholesale price or raw CSV value.
     * @param false|float|int|string|null $unit_price Parsed retail price or raw CSV value.
     */
    public static function getItemEntryValidationError(string $name, mixed $cost_price, mixed $unit_price): ?string
    {
        $name_error = self::getItemNameValidationError($name);

        if ($name_error !== null) {
            return $name_error;
        }

        if ($cost_price === '') {
            return lang('Items.cost_price_required');
        }

        if ($cost_price === false || ! is_numeric($cost_price)) {
            return lang('Items.cost_price_number');
        }

        if ((float) $cost_price < 0) {
            return lang('Items.cost_price_non_negative');
        }

        if ($unit_price === '') {
            return lang('Items.unit_price_required');
        }

        if ($unit_price === false || ! is_numeric($unit_price)) {
            return lang('Items.unit_price_number');
        }

        if ((float) $unit_price < 0) {
            return lang('Items.unit_price_non_negative');
        }

        return null;
    }

    /**
     * Strictly parses an optional item date in the configured display format.
     *
     * @return false|string|null False for invalid input, null for an empty value, or a stored Y-m-d date.
     */
    private static function parse_item_date(mixed $value, string $format): false|string|null
    {
        if (! is_string($value)) {
            return false;
        }

        if ($value === '') {
            return null;
        }

        $date   = DateTimeImmutable::createFromFormat('!' . $format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->format($format) !== $value) {
            return false;
        }

        return $date->format('Y-m-d');
    }

    /**
     * Returns a localized error when a CSV row breaks the item name or price limits.
     *
     * A blank cost counts as zero, as the importer saves it. A blank retail price is allowed only when the row updates an existing item, which keeps its current price.
     *
     * @param array<string, mixed> $item_data Row values keyed by item column.
     */
    public static function getCsvRowValidationError(array $item_data, bool $is_update): ?string
    {
        $cost_price = $item_data['cost_price'] ?? '';
        $unit_price = $item_data['unit_price'] ?? '';

        return self::getItemEntryValidationError(
            (string) ($item_data['name'] ?? ''),
            $cost_price === '' ? 0.0 : $cost_price,
            $is_update && $unit_price === '' ? 0.0 : $unit_price,
        );
    }

    /**
     * Parses optional CSV stock and tax columns and returns item fields, tax rows, or a localized error.
     *
     * @param array<string, mixed> $row CSV values keyed by their header names.
     *
     * @return array<string, mixed>
     */
    public static function getCsvStockAndTaxData(array $row, bool $use_destination_based_tax): array
    {
        $result               = [];
        $stock_type           = strtolower(trim((string) ($row['Stock Type'] ?? '')));
        $tax_mode             = strtolower(trim((string) ($row['Tax Mode'] ?? '')));
        $tax_exemption_reason = strtolower(trim((string) ($row['Tax Exemption Reason'] ?? '')));

        // "No VAT" is the name shown in the app; files written with the older "No TVA" still import.
        if ($tax_mode === 'no vat') {
            $tax_mode = 'no tva';
        }

        if ($stock_type !== '') {
            if ($stock_type === 'stock') {
                $result['stock_type'] = HAS_STOCK;
            } elseif ($stock_type === 'non-stock') {
                $result['stock_type'] = HAS_NO_STOCK;
            } else {
                return ['error' => lang('Items.csv_import_stock_type_invalid')];
            }
        }

        if ($tax_mode === '') {
            if ($tax_exemption_reason !== '') {
                return ['error' => lang('Items.csv_import_tax_exemption_reason_invalid')];
            }

            return $result;
        }

        if (! in_array($tax_mode, ['default', 'own', 'no tva'], true)) {
            return ['error' => lang('Items.csv_import_tax_mode_invalid')];
        }

        if ($tax_mode === 'no tva' && $use_destination_based_tax) {
            return ['error' => lang('Items.csv_import_no_tva_destination_based_tax')];
        }

        if ($tax_mode !== 'no tva' && $tax_exemption_reason !== '') {
            return ['error' => lang('Items.csv_import_tax_exemption_reason_invalid')];
        }

        $tax_columns = [
            [
                'name'    => trim((string) ($row['Tax 1 Name'] ?? '')),
                'percent' => trim((string) ($row['Tax 1 Percent'] ?? '')),
            ],
            [
                'name'    => trim((string) ($row['Tax 2 Name'] ?? '')),
                'percent' => trim((string) ($row['Tax 2 Percent'] ?? '')),
            ],
        ];

        if ($tax_mode !== 'own') {
            foreach ($tax_columns as $tax_column) {
                if ($tax_column['name'] !== '' || $tax_column['percent'] !== '') {
                    return ['error' => lang('Items.csv_import_tax_columns_must_be_empty')];
                }
            }
        }

        if ($tax_mode === 'no tva') {
            if ($tax_exemption_reason !== '' && ! in_array($tax_exemption_reason, ['exempt', 'zero-rated'], true)) {
                return ['error' => lang('Items.csv_import_tax_exemption_reason_invalid')];
            }

            $result['taxable']              = 0;
            $result['tax_exemption_reason'] = $tax_exemption_reason === '' ? 'exempt' : $tax_exemption_reason;
            $result['taxes']                = [];

            return $result;
        }

        $result['taxable'] = 1;

        if ($tax_mode === 'default') {
            $result['taxes'] = [];

            return $result;
        }

        $taxes = [];

        foreach ($tax_columns as $tax_column) {
            $name    = $tax_column['name'];
            $percent = $tax_column['percent'];

            if ($name === '' && $percent === '') {
                continue;
            }

            if ($name === '' || $percent === '' || ! is_numeric($percent)) {
                return ['error' => lang('Items.csv_import_own_tax_required')];
            }

            $taxes[] = ['name' => $name, 'percent' => $percent];
        }

        if ($taxes === []) {
            return ['error' => lang('Items.csv_import_own_tax_required')];
        }

        $result['taxes'] = $taxes;

        return $result;
    }

    /**
     * Returns a localized error when an item name is blank or longer than 255 Unicode characters.
     */
    public static function getItemNameValidationError(string $name): ?string
    {
        if (trim($name) === '') {
            return lang('Items.name_required');
        }

        if (mb_strlen($name, 'UTF-8') > 255) {
            return lang('Items.name_max_length');
        }

        return null;
    }

    /**
     * Let files be uploaded with their original name
     */
    private function upload_image(): array
    {
        $file = $this->request->getFile('items_image');
        if (! $file) {
            return [];
        }

        helper(['form']);
        $validation_rule = [
            'items_image' => [
                'label' => 'Item Image',
                'rules' => [
                    'uploaded[items_image]',
                    'is_image[items_image]',
                    'max_size[items_image,' . $this->config['image_max_size'] . ']',
                    'mime_in[items_image,image/png,image/jpg,image/jpeg,image/gif]',
                    'ext_in[items_image,' . $this->config['image_allowed_types'] . ']',
                    'max_dims[items_image,' . $this->config['image_max_width'] . ',' . $this->config['image_max_height'] . ']',
                ],
            ],
        ];

        if (! $this->validate($validation_rule)) {
            return ['error' => $this->validator->getError('items_image')];
        }

        $filename = $file->getClientName();
        $info     = pathinfo($filename);

        $file_info = [
            'orig_name' => $filename,
            'raw_name'  => $info['filename'],
            'file_ext'  => $file->guessExtension(),
        ];

        $file->move(FCPATH . 'uploads/item_pics/', $file_info['raw_name'] . '.' . $file_info['file_ext'], true);

        return $file_info;
    }

    /**
     * Returns a JSON validation result or a localized duplicate-barcode message with the existing item's ID and name.
     *
     * @noinspection PhpUnused
     */
    public function postCheckItemNumber(): void
    {
        $item_number = $this->request->getPost('item_number');

        if ($item_number === null || $item_number === '') {
            echo json_encode(true);

            return;
        }

        $existing_offer = model(Item_offer::class)->get_live_extra_barcode((string) $item_number);
        if ($existing_offer !== null) {
            $removed        = $this->request->getPost('extra_barcodes_removed');
            $removed        = is_string($removed) ? explode(',', strtolower($removed)) : [];
            $own_item_extra = $existing_offer->offer_id === null && $existing_offer->box_kind === null
                && $this->request->getPost('item_id') !== null
                && (int) $existing_offer->item_id === (int) $this->request->getPost('item_id');
            if ($own_item_extra && Till_layout::get_layout($this->config) !== 'restaurant' && in_array(strtolower((string) $item_number), $removed, true)) {
                echo json_encode(true);

                return;
            }
            echo json_encode($own_item_extra
                ? lang('Items.barcode_owner_taken', [(string) $item_number, (string) $existing_offer->name])
                : lang('Items.offer_barcode_taken', [$existing_offer->name]));

            return;
        }

        $existing_item = $this->item->get_item_number_owner($item_number, $this->request->getPost('item_id'));

        echo json_encode($existing_item === null
            ? true
            : lang((int) $existing_item->deleted === 1 ? 'Items.item_number_duplicate_deleted' : 'Items.item_number_duplicate', [$existing_item->name, $existing_item->item_id]));
    }

    /**
     * Validates one extra item barcode and returns a localized owner or format error.
     */
    public function postCheckExtraBarcode(): void
    {
        $barcode = $this->request->getPost('barcode');
        $item_id = $this->request->getPost('item_id');
        if (! is_string($barcode) || (! is_numeric($item_id) && $item_id !== null)) {
            echo json_encode(lang('Items.extra_barcode_error'));

            return;
        }

        $barcode = trim($barcode);
        if ($barcode === '') {
            echo json_encode(lang('Items.extra_barcode_error'));

            return;
        }

        $item_id = is_numeric($item_id) ? (int) $item_id : null;
        $owner   = model(Item_offer::class)->get_barcode_owner($barcode);
        if ($owner !== null && $owner['kind'] === 'item' && $item_id !== null && (int) $owner['id'] === $item_id) {
            // The main field of the open form may already hold a new barcode, which frees the old one for the list.
            $main_in_form = $this->request->getPost('main_barcode');
            $is_replaced  = is_string($main_in_form) && strtolower(trim($main_in_form)) !== strtolower($barcode);
            $format_error = model(Item_offer::class)->get_barcode_format_error($barcode);
            if (! $is_replaced) {
                echo json_encode(lang('Items.extra_barcode_main', [$barcode]));
            } else {
                echo json_encode($format_error === null ? true : lang('Items.extra_barcode_row_error', [$barcode, $format_error]));
            }

            return;
        }

        $error = model(Item_offer::class)->get_barcode_validation_error($barcode, [], false, $item_id, true);
        if ($error === null) {
            echo json_encode(true);

            return;
        }

        $same_item_extra = $owner !== null && $owner['kind'] === 'item_barcode' && $item_id !== null && (int) $owner['id'] === $item_id;
        echo json_encode($owner !== null && ! $same_item_extra
            ? [
                'message' => lang('Items.extra_barcode_used', [$barcode, $owner['name']]),
                'barcode' => $barcode,
                'owner'   => (string) $owner['name'],
            ]
            : lang('Items.extra_barcode_row_error', [$barcode, $error]));
    }

    /**
     * Checks to see if an item kit with the same name as the item already exists.
     */
    public function check_kit_exists(): void    // TODO: This function appears to be never called in the code.  Need to confirm.
    {
        if ($this->request->getPost('item_number') === NEW_ENTRY) {
            $exists = $this->item_kit->item_kit_exists_for_name($this->request->getPost('name'));    // TODO: item_kit_exists_for_name doesn't exist in Item_kit.  I looked at the blame and it appears to have never existed.
        } else {
            $exists = false;
        }
        echo ! $exists ? 'true' : 'false';
    }

    /**
     * Clears an existing item's image filename and returns whether the update succeeded.
     *
     * @param mixed $item_id
     *
     * @noinspection PhpUnused
     */
    public function getRemoveLogo($item_id): void
    {
        $item_data = ['pic_filename' => null];
        $result    = $this->item->save_value($item_data, $item_id);

        echo json_encode(['success' => $result]);
    }

    /**
     * @noinspection PhpUnused
     *
     * @param mixed $item_id
     *
     * @throws ReflectionException
     */
    public function postSaveInventory($item_id = NEW_ENTRY): void
    {
        $location_id = filter_var($this->request->getPost('stock_location'), FILTER_VALIDATE_INT);
        if ($location_id === false || $location_id < 1 || ! $this->stock_location->is_allowed_location((int) $location_id, 'items')) {
            echo json_encode(['success' => false, 'message' => lang('Items.stock_location_not_allowed'), 'id' => NEW_ENTRY]);

            return;
        }

        $employee_id = $this->employee->get_logged_in_employee_info()->person_id;
        $change      = parse_quantity((string) $this->request->getPost('newquantity'));
        $db          = db_connect();

        try {
            model(Item_quantity::class)->begin_stock_transaction();
            $locked_items = $this->item->lock_items([(int) $item_id]);
            if ($locked_items === false || ! isset($locked_items[(int) $item_id]) || ! is_numeric($change)) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating'), 'id' => NEW_ENTRY]);

                return;
            }

            $current_quantity = $this->item_quantity->get_item_quantity_for_update((int) $item_id, (int) $location_id);
            if ($current_quantity === false) {
                $db->transRollback();
                echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating'), 'id' => NEW_ENTRY]);

                return;
            }

            $inv_data = [
                'trans_date'      => date('Y-m-d H:i:s'),
                'trans_items'     => $item_id,
                'trans_user'      => $employee_id,
                'trans_location'  => $location_id,
                'trans_comment'   => $this->request->getPost('trans_comment'),
                'trans_inventory' => $change,
            ];

            $success = $this->inventory->insert($inv_data, false) !== false
                && $this->item_quantity->change_quantity((int) $item_id, $location_id, $change);

            if ($success) {
                $new_quantity = $this->item_quantity->get_item_quantity_for_update((int) $item_id, (int) $location_id);
                $locations    = $this->stock_location->get_allowed_locations('items');
                $success      = $new_quantity !== false && (new \App\Models\Audit_log($db))->insert([
                    'employee_id' => $employee_id,
                    'action'      => 'adjust',
                    'record_type' => 'stock',
                    'record_id'   => (int) $item_id,
                    'old_values'  => ['quantity' => (string) $current_quantity->quantity],
                    'new_values'  => [
                        'item_name'       => html_entity_decode((string) $locked_items[(int) $item_id]->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'location'        => (string) ($locations[(int) $location_id] ?? ''),
                        'quantity_change' => (string) $change,
                        'quantity'        => (string) $new_quantity->quantity,
                        'comment'         => (string) ($this->request->getPost('trans_comment') ?? ''),
                    ],
                ]);
            }

            if ($success && $db->transComplete() && $db->transStatus()) {
                $message = lang('Items.successful_updating') . ' ' . $locked_items[(int) $item_id]->name;
                echo json_encode(['success' => true, 'message' => $message, 'id' => $item_id]);
            } else {
                $db->transRollback();
                $message = lang('Items.error_adding_updating') . ' ' . $locked_items[(int) $item_id]->name;
                echo json_encode(['success' => false, 'message' => $message, 'id' => NEW_ENTRY]);
            }
        } catch (Throwable $exception) {
            log_message('error', 'Stock adjustment failed: ' . $exception->getMessage());
            $db->transRollback();
            echo json_encode(['success' => false, 'message' => lang('Items.error_adding_updating'), 'id' => NEW_ENTRY]);
        }
    }

    /**
     * Validates item entry fields before applying the selected bulk update.
     *
     * @noinspection PhpUnused
     */
    public function postBulkUpdate(): void
    {
        $items_to_update = $this->request->getPost('item_ids');
        $item_data       = [];

        $name_value           = $this->request->getPost('name');
        $cost_price_value     = $this->request->getPost('cost_price');
        $unit_price_value     = $this->request->getPost('unit_price');
        $has_item_entry_value = ($name_value !== null && $name_value !== '')
            || ($cost_price_value !== null && $cost_price_value !== '')
            || ($unit_price_value !== null && $unit_price_value !== '');

        if ($has_item_entry_value) {
            $validation_error = self::getItemEntryValidationError(
                is_string($name_value) ? $name_value : '',
                is_string($cost_price_value) && $cost_price_value !== '' ? parse_decimals($cost_price_value) : 0.0,
                is_string($unit_price_value) && $unit_price_value !== '' ? parse_decimals($unit_price_value) : 0.0,
            );

            if ($validation_error !== null) {
                echo json_encode(['success' => false, 'message' => $validation_error]);

                return;
            }
        }

        foreach ($_POST as $key => $value) {
            // This field is nullable, so treat it differently
            if ($key === 'supplier_id' && $value !== '') {
                $item_data[$key] = $value;
            } elseif ($value !== '' && ! (in_array($key, ['item_ids', 'tax_names', 'tax_percents'], true))) {
                $item_data[$key] = $value;
            }
        }

        // Item data could be empty if tax information is being updated
        if (empty($item_data) || $this->item->update_multiple($item_data, $items_to_update)) {
            $items_taxes_data = [];
            $tax_names        = $this->request->getPost('tax_names');
            $tax_percents     = $this->request->getPost('tax_percents');
            $tax_updated      = false;

            foreach ($tax_percents as $tax_percent) {
                if (! empty($tax_names[$tax_percent]) && is_numeric($tax_percents[$tax_percent])) {
                    $tax_updated        = true;
                    $items_taxes_data[] = ['name' => $tax_names[$tax_percent], 'percent' => $tax_percents[$tax_percent]];
                }
            }

            if ($tax_updated) {
                $this->item_taxes->save_multiple($items_taxes_data, $items_to_update);
            }

            echo json_encode(['success' => true, 'message' => lang('Items.successful_bulk_edit'), 'id' => $items_to_update]);
        } else {
            echo json_encode(['success' => false, 'message' => lang('Items.error_updating_multiple')]);
        }
    }

    public function postDelete(): void
    {
        $items_to_delete = $this->request->getPost('ids');

        if ($this->item->delete_list($items_to_delete)) {
            $message = lang('Items.successful_deleted') . ' ' . count($items_to_delete) . ' ' . lang('Items.one_or_multiple');
            echo json_encode(['success' => true, 'message' => $message]);
        } else {
            echo json_encode(['success' => false, 'message' => lang('Items.cannot_be_deleted')]);
        }
    }

    /**
     * Generates a template CSV file for item import/update containing headers for current stock locations and attributes. Used in app/Views/items/form_csv_import.php
     *
     * @noinspection PhpUnused
     */
    public function getGenerateCsvFile(): DownloadResponse
    {
        helper('importfile_helper');
        $name               = 'import_items.csv';
        $allowed_locations  = $this->stock_location->get_allowed_locations();
        $allowed_attributes = $this->attribute->get_definition_names();
        $data               = generate_import_items_csv($allowed_locations, $allowed_attributes);

        return $this->response->download($name, $data);
    }

    /**
     * @noinspection PhpUnused
     */
    public function getCsvImport(): void
    {
        echo view('items/form_csv_import');
    }

    /**
     * Imports complete CSV item rows after validation and includes the barcode owner's ID and name in duplicate errors.
     *
     * @throws ReflectionException
     * @noinspection PhpUnused
     */
    public function postImportCsvFile(): void
    {
        helper('importfile_helper');
        if ($_FILES['file_path']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'message' => lang('Items.csv_import_failed')]);
        } else {
            if (file_exists($_FILES['file_path']['tmp_name'])) {
                set_time_limit(240);

                $failCodes                  = [];
                $failure_details            = [];
                $generated_csv_barcodes     = [];
                $csv_rows                   = get_csv_file($_FILES['file_path']['tmp_name']);
                $employee_id                = $this->employee->get_logged_in_employee_info()->person_id;
                $allowed_stock_locations    = $this->stock_location->get_allowed_locations();
                $attribute_definition_names = $this->attribute->get_definition_names();

                unset($attribute_definition_names[NEW_ENTRY]);    // Removes the common_none_selected_text from the array

                $attribute_data = [];

                foreach ($attribute_definition_names as $definition_name) {
                    $attribute_data[$definition_name] = $this->attribute->get_definition_by_name($definition_name)[0];

                    if ($attribute_data[$definition_name]['definition_type'] === DROPDOWN) {
                        $attribute_data[$definition_name]['dropdown_values'] = $this->attribute->get_definition_values($attribute_data[$definition_name]['definition_id']);
                    }
                }
                $db = db_connect();

                try {
                    model(Item_quantity::class)->begin_stock_transaction();    // TODO: This section needs to be reworked so that the data array is being created then passed to the Item model because $db doesn't exist in the controller without being instantiated, but database operations should be restricted to the model

                    $new_csv_items_set_barcodes = ($this->config['barcode_generate_if_empty'] ?? '0') == '1'
                        && array_filter($csv_rows, static fn (array $csv_row): bool => (int) ($csv_row['Id'] ?? 0) < 1) !== [];
                    $new_csv_items_set_barcodes = $new_csv_items_set_barcodes || array_filter(
                        $csv_rows,
                        static fn (array $csv_row): bool => (int) ($csv_row['Id'] ?? 0) < 1
                            && is_string($csv_row['Barcode'] ?? null)
                            && $csv_row['Barcode'] !== '',
                    ) !== [];
                    if ($new_csv_items_set_barcodes && ! model(Item_barcode::class)->lock_barcode_ownership()) {
                        $db->transRollback();
                        echo json_encode(['success' => false, 'message' => lang('Items.csv_import_failed')]);

                        return;
                    }

                    $csv_item_ids = array_values(array_unique(array_filter(array_map(
                        static fn (array $csv_row): int => (int) ($csv_row['Id'] ?? 0),
                        $csv_rows,
                    ), static fn (int $csv_item_id): bool => $csv_item_id > 0)));
                    $locked_csv_items = $this->item->lock_items($csv_item_ids);

                    if ($locked_csv_items === false) {
                        $db->transRollback();
                        echo json_encode(['success' => false, 'message' => lang('Items.csv_import_failed')]);

                        return;
                    }

                    $known_quantities = [];
                    $known_suppliers  = [];
                    if ($csv_item_ids !== [] && $allowed_stock_locations !== []) {
                        $quantity_rows = $db->table('item_quantities')
                            ->select('item_id, location_id, quantity')
                            ->whereIn('item_id', $csv_item_ids)
                            ->whereIn('location_id', array_keys($allowed_stock_locations))
                            ->get()
                            ->getResultArray();

                        foreach ($quantity_rows as $quantity_row) {
                            $known_quantities[(int) $quantity_row['item_id']][(int) $quantity_row['location_id']] = (string) $quantity_row['quantity'];
                        }
                    }

                    foreach ($csv_rows as $key => $row) {
                        $is_failed_row      = false;
                        $duplicate_item     = null;
                        $row_error          = null;
                        $validated_tax_data = null;
                        $item_id            = (int) $row['Id'];
                        $is_update          = ($item_id > 0);
                        $item_data          = [
                            'item_id'       => $item_id,
                            'name'          => $row['Item Name'],
                            'description'   => $row['Description'],
                            'category'      => $row['Category'],
                            'cost_price'    => $row['Cost Price'],
                            'unit_price'    => $row['Unit Price'],
                            'reorder_level' => $row['Reorder Level'],
                            'deleted'       => false,
                            'hsn_code'      => $row['HSN'],
                            'pic_filename'  => $row['Image'],
                        ];

                        $stock_tax_data = self::getCsvStockAndTaxData(
                            $row,
                            (bool) ($this->config['use_destination_based_tax'] ?? false),
                        );

                        if (isset($stock_tax_data['error'])) {
                            $row_error     = $stock_tax_data['error'];
                            $is_failed_row = true;
                        } else {
                            $validated_tax_data = $stock_tax_data['taxes'] ?? null;
                            unset($stock_tax_data['taxes']);
                            $item_data = array_merge($item_data, $stock_tax_data);
                        }

                        $supplier_id = $this->validateCsvSupplierId($row['Supplier ID'], $known_suppliers);
                        if (isset($supplier_id['supplier_id'])) {
                            $item_data['supplier_id'] = $supplier_id['supplier_id'];
                        } elseif (isset($supplier_id['error'])) {
                            $row_error ??= $supplier_id['error'];
                            $is_failed_row = true;
                        }

                        if ($is_update) {
                            $item_data['allow_alt_description'] = empty($row['Allow Alt Description']) ? null : $row['Allow Alt Description'];
                            $item_data['is_serialized']         = empty($row['Item has Serial Number']) ? null : $row['Item has Serial Number'];
                        } else {
                            $item_data['allow_alt_description'] = empty($row['Allow Alt Description']) ? '0' : '1';
                            $item_data['is_serialized']         = empty($row['Item has Serial Number']) ? '0' : '1';
                        }

                        if ($row['Barcode'] !== null && $row['Barcode'] !== '' && ! $is_update) {
                            $item_data['item_number'] = $row['Barcode'];
                            $duplicate_item           = $this->item->get_item_number_owner($item_data['item_number']);
                            $is_failed_row            = $is_failed_row || $duplicate_item !== null;
                            $duplicate_offer          = model(Item_offer::class)->get_live_extra_barcode((string) $item_data['item_number']);
                            if ($duplicate_offer !== null) {
                                $row_error = $duplicate_offer->offer_id === null && $duplicate_offer->box_kind === null
                                    ? lang('Items.barcode_owner_taken', [(string) $item_data['item_number'], (string) $duplicate_offer->name])
                                    : lang('Items.offer_barcode_taken', [$duplicate_offer->name]);
                                $is_failed_row = true;
                            }
                        }

                        if (! $is_failed_row) {
                            $row_error     = self::getCsvRowValidationError($item_data, $is_update);
                            $is_failed_row = $row_error !== null;
                        }

                        if (! $is_failed_row) {
                            $is_failed_row = $this->data_error_check($row, $item_data, $allowed_stock_locations, $attribute_definition_names, $attribute_data);
                        }

                        // Remove false, null, '' and empty strings but keep 0
                        $item_data             = array_filter($item_data, static fn ($value) => $value !== null && strlen($value));
                        $csv_barcode_was_empty = ! $is_update && ($row['Barcode'] === null || $row['Barcode'] === '')
                            && ($this->config['barcode_generate_if_empty'] ?? '0') == '1';

                        if (! $is_failed_row && $this->item->save_value($item_data, $item_id)) {
                            if ($csv_barcode_was_empty && is_string($item_data['item_number'] ?? null) && $item_data['item_number'] !== '') {
                                $generated_csv_barcodes[] = ['name' => (string) $row['Item Name'], 'barcode' => $item_data['item_number']];
                            }
                            $this->save_tax_data($row, $item_data, $validated_tax_data);
                            if (! $this->save_inventory_quantities($row, $item_data, $allowed_stock_locations, $employee_id, $known_quantities, $is_update)) {
                                throw new RuntimeException('Unable to save imported item quantities and their audit lines.');
                            }
                            $is_failed_row = $this->save_attribute_data($row, $item_data, $attribute_data);    // TODO: $is_failed_row never gets used after this.

                            if ($is_update) {
                                $item_data = array_merge($item_data, get_object_vars($this->item->get_info_by_id_or_number($item_id)));
                            }
                        } else {
                            $duplicate_number = $item_data['item_number'] ?? null;

                            if ($duplicate_item === null && $duplicate_number !== null && $duplicate_number !== '') {
                                $duplicate_item = $this->item->get_item_number_owner((string) $duplicate_number, (string) $item_id);
                            }

                            $duplicate_offer = $duplicate_number === null || $duplicate_number === '' ? null : model(Item_offer::class)->get_live_extra_barcode((string) $duplicate_number);
                            if ($duplicate_offer !== null) {
                                $row_error = $duplicate_offer->offer_id === null && $duplicate_offer->box_kind === null
                                    ? lang('Items.barcode_owner_taken', [(string) $duplicate_number, (string) $duplicate_offer->name])
                                    : lang('Items.offer_barcode_taken', [$duplicate_offer->name]);
                            }

                            $failed_row        = $key + 2;
                            $failCodes[]       = $failed_row;
                            $failure_details[] = $row_error !== null
                                ? "{$failed_row}: {$row_error}"
                                : ($duplicate_item === null
                                    ? (string) $failed_row
                                    : lang((int) $duplicate_item->deleted === 1 ? 'Items.csv_import_barcode_duplicate_deleted' : 'Items.csv_import_barcode_duplicate', [
                                        $failed_row,
                                        $duplicate_number,
                                        $duplicate_item->name,
                                        $duplicate_item->item_id,
                                    ]));
                            log_message('error', "CSV Item import failed on line {$failed_row}. This item was not imported.");
                        }

                        unset($csv_rows[$key]);
                    }

                    $csv_rows = null;

                    if (count($failCodes) > 0) {
                        $message = lang('Items.csv_import_partially_failed', [count($failCodes), implode(', ', $failCodes)]);

                        if ($failure_details !== []) {
                            $message .= ' ' . implode(' ', $failure_details);
                        }

                        $db->transRollback();
                        echo json_encode(['success' => false, 'message' => $message]);
                    } else {
                        if ($db->transStatus() && $db->transCommit()) {
                            $response       = ['success' => true, 'message' => lang('Items.csv_import_success')];
                            $barcode_notice = self::csvAutomaticBarcodeNotice($generated_csv_barcodes);
                            if ($barcode_notice !== null) {
                                $response['barcode_notice'] = $barcode_notice;
                            }
                            echo json_encode($response);
                        } else {
                            if ($db->transDepth > 0) {
                                $db->transRollback();
                            }

                            echo json_encode(['success' => false, 'message' => lang('Items.csv_import_failed')]);
                        }
                    }
                } catch (Throwable $exception) {
                    log_message('error', 'CSV import failed: ' . $exception->getMessage());
                    if ($db->transDepth > 0) {
                        $db->transRollback();
                    }

                    echo json_encode(['success' => false, 'message' => lang('Items.csv_import_failed')]);
                }
            } else {
                echo json_encode(['success' => false, 'message' => lang('Items.csv_import_nodata_wrongformat')]);
            }
        }
    }

    /**
     * Validates a CSV Supplier ID and caches whether each active merchant exists.
     *
     * @param array<int, bool> $known_suppliers
     *
     * @return array{supplier_id?: int|null, error?: string}
     */
    private function validateCsvSupplierId(mixed $supplier_id, array &$known_suppliers): array
    {
        if (! is_scalar($supplier_id)) {
            return ['error' => lang('Items.csv_import_supplier_invalid', [''])];
        }

        $supplier_id = trim((string) $supplier_id);
        if ($supplier_id === '') {
            return ['supplier_id' => null];
        }

        if (! ctype_digit($supplier_id)) {
            return ['error' => lang('Items.csv_import_supplier_invalid', [$supplier_id])];
        }

        $supplier_number = filter_var(ltrim($supplier_id, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($supplier_number === false) {
            return ['error' => lang('Items.csv_import_supplier_invalid', [$supplier_id])];
        }

        $supplier_number = (int) $supplier_number;
        if (! array_key_exists($supplier_number, $known_suppliers)) {
            $supplier                          = $this->supplier->get_info($supplier_number);
            $known_suppliers[$supplier_number] = (int) ($supplier->person_id ?? 0) === $supplier_number && (int) ($supplier->deleted ?? 1) === 0;
        }

        if (! $known_suppliers[$supplier_number]) {
            return ['error' => lang('Items.csv_import_supplier_invalid', [$supplier_id])];
        }

        return ['supplier_id' => $supplier_number];
    }

    /**
     * Checks the entire line of data in an import file for errors
     *
     * @return bool Returns false if all data checks out and true when there is an error in the data
     */
    private function data_error_check(array $row, array $item_data, array $allowed_locations, array $definition_names, array $attribute_data): bool    // TODO: Long function and large number of parameters in the declaration... perhaps refactoring is needed
    {
        $item_id   = $row['Id'];
        $is_update = (bool) $item_id;

        // Check for empty required fields
        $check_for_empty = [
            'name'       => $item_data['name'],
            'category'   => $item_data['category'],
            'unit_price' => $item_data['unit_price'],
        ];

        foreach ($check_for_empty as $key => $val) {
            if (empty($val) && ! $is_update) {
                log_message('error', "Empty required value in {$key}.");

                return true;
            }
        }

        if (! $is_update) {
            $item_data['cost_price'] = empty($item_data['cost_price']) ? 0 : $item_data['cost_price'];    // Allow for zero wholesale price
        } else {
            if (! $this->item->exists_by_item_id((int) $item_id)) {
                log_message('error', "non-existent item_id: '{$item_id}' when either existing item_id or no item_id is required.");

                return true;
            }
        }

        // Build array of fields to check for numerics
        $check_for_numeric_values = [
            'cost_price'    => $item_data['cost_price'],
            'unit_price'    => $item_data['unit_price'],
            'reorder_level' => $item_data['reorder_level'],
            'Tax 1 Percent' => $row['Tax 1 Percent'],
            'Tax 2 Percent' => $row['Tax 2 Percent'],
        ];

        foreach ($allowed_locations as $location_name) {
            $check_for_numeric_values[] = $row["location_{$location_name}"];
        }

        // Check for non-numeric values which require numeric
        foreach ($check_for_numeric_values as $key => $value) {
            if (! is_numeric($value) && ! empty($value)) {
                log_message('error', "non-numeric: '{$value}' for '{$key}' when numeric is required");

                return true;
            }
        }

        // Check Attribute Data
        foreach ($definition_names as $definition_name) {
            if (! empty($row["attribute_{$definition_name}"])) {
                $definition_type = $attribute_data[$definition_name]['definition_type'];
                $attribute_value = $row["attribute_{$definition_name}"];

                switch ($definition_type) {
                    case DROPDOWN:
                        $dropdown_values   = $attribute_data[$definition_name]['dropdown_values'];
                        $dropdown_values[] = '';

                        if (! empty($attribute_value) && ! in_array($attribute_value, $dropdown_values, true)) {
                            log_message('error', "Value: '{$attribute_value}' is not an acceptable DROPDOWN value");

                            return true;
                        }
                        break;

                    case DECIMAL:
                        if (! is_numeric($attribute_value) && ! empty($attribute_value)) {
                            log_message('error', "'{$attribute_value}' is not an acceptable DECIMAL value");

                            return true;
                        }
                        break;

                    case DATE:
                        if (! valid_date($attribute_value) && ! empty($attribute_value)) {
                            log_message('error', "'{$attribute_value}' is not an acceptable DATE value. The value must match the set locale.");

                            return true;
                        }
                        break;
                }
            }
        }

        return false;
    }

    /**
     * Saves attribute data found in the CSV import.
     */
    private function save_attribute_data(array $row, array $item_data, array $definitions): bool
    {
        foreach ($definitions as $definition) {
            $attribute_name  = $definition['definition_name'];
            $attribute_value = $row["attribute_{$attribute_name}"];

            // Create attribute value
            if (! empty($attribute_value) || $attribute_value === '0') {
                if ($definition['definition_type'] === CHECKBOX) {
                    $checkbox_is_unchecked = (strcasecmp($attribute_value, 'false') === 0 || $attribute_value === '0');
                    $attribute_value       = $checkbox_is_unchecked ? '0' : '1';

                    $attribute_id = $this->store_attribute_value($attribute_value, $definition, $item_data['item_id']);
                } elseif (! empty($attribute_value)) {
                    $attribute_id = $this->store_attribute_value($attribute_value, $definition, $item_data['item_id']);
                } else {
                    return true;
                }

                if (! $attribute_id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Saves the attribute_value and attribute_link if necessary
     */
    private function store_attribute_value(string $value, array $attribute_data, int $item_id)
    {
        $attribute_id = $this->attribute->attributeValueExists($value, $attribute_data['definition_type']);

        $this->attribute->deleteAttributeLinks($item_id, $attribute_data['definition_id']);

        if (! $attribute_id) {
            $attribute_id = $this->attribute->saveAttributeValue($value, $attribute_data['definition_id'], $item_id, false, $attribute_data['definition_type']);
        } elseif (! $this->attribute->saveAttributeLink($item_id, $attribute_data['definition_id'], $attribute_id)) {
            return false;
        }

        return $attribute_id;
    }

    /**
     * Saves inventory quantities for the row in the appropriate stock locations.
     *
     * @throws ReflectionException
     */
    private function save_inventory_quantities(array $row, array $item_data, array $allowed_locations, int $employee_id, array &$known_quantities, bool $is_update): bool
    {
        // Quantities & Inventory Section
        $comment  = lang('Items.inventory_CSV_import_quantity');
        $item_id  = (int) $item_data['item_id'];
        $decimals = quantity_decimals();

        $same_quantity = static fn (float|int|string $left, float|int|string $right): bool => number_format((float) $left, $decimals, '.', '') === number_format((float) $right, $decimals, '.', '');

        foreach ($allowed_locations as $location_id => $location_name) {
            $item_quantity_data = ['item_id' => $item_data['item_id'], 'location_id' => $location_id];

            $csv_data = [
                'trans_items'    => $item_data['item_id'],
                'trans_user'     => $employee_id,
                'trans_comment'  => $comment,
                'trans_location' => $location_id,
            ];

            if (! empty($row["location_{$location_name}"]) || $row["location_{$location_name}"] === '0') {
                $quantity                       = (string) $row["location_{$location_name}"];
                $old                            = (string) ($known_quantities[$item_id][(int) $location_id] ?? '0');
                $item_quantity_data['quantity'] = $quantity;
                if (! $this->item_quantity->save_value($item_quantity_data, $item_id, (int) $location_id)) {
                    return false;
                }

                $csv_data['trans_inventory'] = $row["location_{$location_name}"];
                if ($this->inventory->insert($csv_data, false) === false) {
                    return false;
                }

                if ($is_update && ! $same_quantity($old, $quantity)) {
                    $change = round((float) $quantity - (float) $old, $decimals);
                    if (! (new \App\Models\Audit_log(db_connect()))->insert([
                        'employee_id' => $employee_id,
                        'action'      => 'adjust',
                        'record_type' => 'stock',
                        'record_id'   => $item_id,
                        'old_values'  => ['quantity' => $old],
                        'new_values'  => [
                            'item_name'       => html_entity_decode((string) $item_data['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                            'location'        => (string) $location_name,
                            'quantity_change' => (string) $change,
                            'quantity'        => $quantity,
                            'comment'         => $comment,
                        ],
                    ])) {
                        return false;
                    }
                }

                $known_quantities[$item_id][(int) $location_id] = $quantity;
            } elseif ($is_update) {
                return true;
            } else {
                $item_quantity_data['quantity'] = 0;
                if (! $this->item_quantity->save_value($item_quantity_data, $item_id, (int) $location_id)) {
                    return false;
                }

                $csv_data['trans_inventory'] = 0;
                if ($this->inventory->insert($csv_data, false) === false) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Saves validated tax rows or the legacy tax columns from one imported CSV row.
     *
     * @param array<int, array{name: string, percent: string}>|null $validated_tax_data Tax rows from the optional Tax Mode column.
     */
    private function save_tax_data(array $row, array $item_data, ?array $validated_tax_data = null): void
    {
        $items_taxes_data = $validated_tax_data ?? [];

        if ($validated_tax_data === null) {
            if (is_numeric($row['Tax 1 Percent']) && $row['Tax 1 Name'] !== '') {
                $items_taxes_data[] = ['name' => $row['Tax 1 Name'], 'percent' => $row['Tax 1 Percent']];
            }

            if (is_numeric($row['Tax 2 Percent']) && $row['Tax 2 Name'] !== '') {
                $items_taxes_data[] = ['name' => $row['Tax 2 Name'], 'percent' => $row['Tax 2 Percent']];
            }
        }

        $this->item_taxes->save_value($items_taxes_data, $item_data['item_id']);
    }

    /**
     * Updates the filename of an existing item's image when the old extension-less format is found.
     *
     * @param $item object item to update
     */
    private function update_pic_filename(object $item): void
    {
        $filename = pathinfo($item->pic_filename, PATHINFO_FILENAME);

        // If the field is empty there's nothing to check
        if (! empty($filename)) {
            $ext = pathinfo($item->pic_filename, PATHINFO_EXTENSION);
            if (empty($ext)) {
                $images = glob(FCPATH . "uploads/item_pics/{$item->pic_filename}.*");
                if (count($images) > 0) {
                    $new_pic_filename = pathinfo($images[0], PATHINFO_BASENAME);
                    $item_data        = ['pic_filename' => $new_pic_filename];
                    $this->item->save_value($item_data, $item->item_id);
                }
            }
        }
    }

    /**
     * Saves item attributes for a given item.
     *
     * @param int $itemId The item for which attributes need to be saved to.
     */
    public function saveItemAttributes(int $itemId): void
    {
        $attributeLinks = $this->request->getPost('attribute_links') ?? [];
        $attributeIds   = $this->request->getPost('attribute_ids');

        $this->attribute->deleteAttributeLinks($itemId);

        foreach ($attributeLinks as $definitionId => $attributeValue) {
            $definitionType = $this->attribute->getAttributeInfo($definitionId)->definition_type;

            switch ($definitionType) {
                case DROPDOWN:
                    $attributeId = $attributeValue;
                    break;

                case DECIMAL:
                    $attributeValue = parse_decimals($attributeValue);

                    // Fall through to save the attribute value
                    // no break
                default:
                    $attributeId = $this->attribute->saveAttributeValue($attributeValue, $definitionId, $itemId, $attributeIds[$definitionId], $definitionType);
                    break;
            }

            $this->attribute->saveAttributeLink($itemId, $definitionId, $attributeId);
        }
    }
}
