<?php
/**
 * @var string      $controller_name
 * @var array       $modes
 * @var array       $mode
 * @var array       $empty_tables
 * @var array       $selected_table
 * @var array       $stock_locations
 * @var array       $stock_location
 * @var array       $cart
 * @var int|null    $restaurant_target_line
 * @var bool        $items_module_allowed
 * @var bool        $change_price
 * @var bool        $give_discount
 * @var float|int   $item_count
 * @var float|int   $total_units
 * @var float       $subtotal
 * @var array       $taxes
 * @var array       $lbp_totals
 * @var float       $lbp_rate
 * @var int         $lbp_total
 * @var int         $lbp_amount_due
 * @var float       $total
 * @var float       $payments_total
 * @var float       $amount_due
 * @var bool        $payments_cover_total
 * @var bool        $pos_mode
 * @var array       $payments
 * @var string      $mode_label
 * @var string|null $sale_discount_value
 * @var int|null    $sale_discount_type
 * @var string      $sale_discount_share_total
 * @var string      $sale_discount_dollar_total
 * @var int         $sale_discount_lbp_reduction
 * @var string      $comment
 * @var bool        $print_after_sale
 * @var string      $invoice_number
 * @var int         $cash_mode
 * @var float       $non_cash_total
 * @var float       $cash_amount_due
 * @var array       $config
 */

use App\Libraries\Discount_limit;
use App\Libraries\Till_layout;
use App\Models\Employee;

$discount_limit ??= null;
$discount_limit_exempt ??= false;
$restaurant_till     = Till_layout::get_layout($config) === 'restaurant';
$click_sound_enabled = $restaurant_till && Till_layout::click_sound_enabled($config);
?>

<?= view('partial/header') ?>

<?php
if (isset($error)) {
    if ($restaurant_till) {
        echo '<div class="alert alert-dismissible alert-danger">' . esc($error) . '</div>';
    }
}

if (! empty($warning)) {
    if ($restaurant_till) {
        echo '<div class="alert alert-dismissible alert-warning">' . esc($warning) . '</div>';
    }
}

if (isset($success)) {
    if ($restaurant_till) {
        echo '<div class="alert alert-dismissible alert-success">' . esc($success) . '</div>';
    }
}
?>

<?php $return_mode = $mode === 'return'; ?>
<?php if (! $restaurant_till) { ?><div class="shop-till-layout<?= $return_mode ? ' register-return-mode' : '' ?>"><?php } ?>
<?php if ($return_mode) { ?>
    <div class="register-return-notice" role="status">
        <span class="glyphicon glyphicon-share-alt" aria-hidden="true"></span> <?= lang('Sales.return_mode_notice') ?>
    </div>
<?php } ?>
<?= $restaurant_till ? '<div class="restaurant-till-layout' . ($return_mode ? ' register-return-mode' : '') . '">' : '' ?><div id="register_wrapper" class="<?= ($restaurant_till ? 'till-restaurant' : 'shop-till') . ($return_mode ? ' register-return-mode' : '') ?>"<?= $restaurant_till && $click_sound_enabled ? ' data-click-sound="1"' : '' ?>>

    <!-- Top register controls -->
    <?= form_open("{$controller_name}/changeMode", ['id' => 'mode_form', 'class' => 'form-horizontal panel panel-default']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label class="control-label"><?= lang(ucfirst($controller_name) . '.mode') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_dropdown('mode', $modes, $mode, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                </li>
                <?php if ($config['dinner_table_enable']) { ?>
                    <li class="pull-left first_li">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.table') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('dinner_table', $empty_tables, $selected_table, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>
                <?php if (count($stock_locations) > 1) { ?>
                    <li class="pull-left">
                        <label class="control-label"><?= lang(ucfirst($controller_name) . '.stock_location') ?></label>
                    </li>
                    <li class="pull-left">
                        <?= form_dropdown('stock_location', $stock_locations, $stock_location, ['onchange' => "$('#mode_form').submit();", 'class' => 'selectpicker show-menu-arrow', 'data-style' => 'btn-default btn-sm', 'data-width' => 'fit']) ?>
                    </li>
                <?php } ?>

                <li class="pull-right">
                    <button class="btn btn-default btn-sm modal-dlg" id="show_suspended_sales_button" data-href="<?= esc("{$controller_name}/suspended") ?>"
                        title="<?= lang(ucfirst($controller_name) . '.suspended_sales') ?>">
                        <span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspended_sales') ?>
                    </button>
                </li>

                <?php
                $employee = model(Employee::class);
if ($employee->has_grant('reports_sales', session('person_id'))) {
    ?>
                    <li class="pull-right">
                        <?= anchor(
                            "{$controller_name}/manage",
                            '<span class="glyphicon glyphicon-list-alt">&nbsp;</span>' . lang(ucfirst($controller_name) . '.takings'),
                            ['class' => 'btn btn-primary btn-sm', 'id' => 'sales_takings_button', 'title' => lang(ucfirst($controller_name) . '.takings')],
                        ) ?>
                    </li>
                <?php } ?>
            </ul>
        </div>
    <?= form_close() ?>

    <?php
    $tabindex = 0;
if ($restaurant_till) {
    echo view('sales/restaurant_menu', ['controller_name' => $controller_name, 'restaurant_menu_items' => $restaurant_menu_items, 'config' => $config]);
}
?>

    <?php if (! $restaurant_till) { ?>
        <?= form_open("{$controller_name}/add", ['id' => 'add_item_form', 'class' => 'form-horizontal shop-scan-panel']) ?>
        <div class="panel-body form-group">
            <ul>
                <li class="pull-left first_li">
                    <label for="item" class="control-label"><?= lang(ucfirst($controller_name) . '.find_or_scan_item_or_receipt') ?></label>
                </li>
                <li class="pull-left">
                    <?= form_input(['name' => 'item', 'id' => 'item', 'class' => 'form-control input-sm', 'size' => '50', 'tabindex' => ++$tabindex, 'placeholder' => lang(ucfirst($controller_name) . '.start_typing_item_name')]) ?>
                    <span class="ui-helper-hidden-accessible" role="status"></span>
                </li>
                <?php if ($items_module_allowed) { ?>
                    <li class="pull-right">
                        <button id="new_item_button" class="btn btn-info btn-sm pull-right modal-dlg" data-btn-new="<?= lang('Common.new') ?>" data-btn-submit="<?= lang('Common.submit') ?>" data-href="<?= 'items/view' ?>" title="<?= lang(ucfirst($controller_name) . '.new_item') ?>">
                            <span class="glyphicon glyphicon-tag">&nbsp;</span><?= lang(ucfirst($controller_name) . '.new_item') ?>
                        </button>
                    </li>
                <?php } ?>
                <li class="pull-right">
                    <button id="quick_categories_button" type="button" class="btn btn-default btn-sm" data-toggle="modal" data-target="#quick_categories_modal">
                        <span class="glyphicon glyphicon-th">&nbsp;</span><?= lang('Sales.quick_categories') ?>
                    </button>
                </li>
            </ul>
        </div>
        <div id="till_notice" class="till-scan-notice" role="status" aria-live="polite">
            <?php if (isset($error)) { ?><div class="alert alert-dismissible alert-danger"><?= esc($error) ?></div><?php } ?>
            <?php if (! empty($warning)) { ?><div class="alert alert-dismissible <?= empty($item_expired) ? 'alert-warning' : 'alert-danger' ?> shop-register-warning"><?= esc($warning) ?></div><?php } ?>
            <?php if (isset($success)) { ?><div class="alert alert-dismissible alert-success"><?= esc($success) ?></div><?php } ?>
        </div>
        <?= form_close() ?>
    <?php } ?>

    <?php if ($restaurant_till) { ?>
        <?= form_open("{$controller_name}/setTargetLine", ['id' => 'restaurant_target_form']) ?>
        <?= form_close() ?>
    <?php } ?>

    <!-- Sale Items List --><?= $restaurant_till ? '<div class="restaurant-cart">' : '<div class="shop-cart-scroll">' ?>

    <table class="sales_table_100" id="register">
        <thead>
            <tr>
                <?php if ($restaurant_till) { ?><th class="restaurant-item-number-heading"><?= lang(ucfirst($controller_name) . '.item_number') ?></th><?php } ?>
                <th><?= lang(ucfirst($controller_name) . '.item_name') ?></th>
                <th><?= lang(ucfirst($controller_name) . '.price') ?></th>
                <th><?= lang(ucfirst($controller_name) . '.quantity') ?></th>
                <th>
                    <?= lang(ucfirst($controller_name) . '.discount') ?>
                    <?php if ($restaurant_till && ($give_discount ?? false) && $discount_limit !== null && ! $discount_limit_exempt) { ?>
                        <br><small class="text-muted"><?= lang('Sales.max_discount_short', [Discount_limit::format($discount_limit)]) ?></small>
                    <?php } ?>
                </th>
                <th><?= lang(ucfirst($controller_name) . '.total') ?></th>
                <th><?= lang('Common.delete') ?></th>
            </tr>
        </thead>

        <tbody id="cart_contents">
            <?php if (count($cart) === 0) { ?>
                <tr>
                    <td colspan="<?= $restaurant_till ? 7 : 6 ?>">
                        <div class="alert alert-dismissible alert-info"><?= lang(ucfirst($controller_name) . '.no_items_in_cart') ?></div>
                    </td>
                </tr>
            <?php
            } else {
                $cart_display = $restaurant_till ? $cart : array_reverse($cart, true);

                foreach ($cart_display as $line => $item) {
                    $lbp_line                   = $lbp_totals['lines'][$line];
                    $offer_line                 = ($item['offer_id'] ?? null) !== null;
                    $offer_pack_editable        = $offer_line && ! $restaurant_till && empty($item['return_sale_id']) && ! $return_mode;
                    $box_return_pack_editable   = ($item['box_kind'] ?? null) !== null && $offer_line && ! $restaurant_till && ! empty($item['return_sale_id']) && $return_mode;
                    $display_unit_price         = $offer_line ? (float) $item['offer_price'] : (float) $item['price'];
                    $customer_paid_unit_differs = abs((float) $lbp_line['customer_unit_usd'] - $display_unit_price) > 0.00000001;
                    $is_addon                   = Till_layout::is_addon_category($item['category'] ?? null, $config);
                    $is_target                  = $restaurant_till && (int) $line === $restaurant_target_line;
                    $row_class                  = $is_addon ? 'restaurant-addon-line' : '';
                    if ($is_target) {
                        $row_class .= ($row_class === '' ? '' : ' ') . 'restaurant-target-line';
                    }
                    ?>
                    <?= form_open("{$controller_name}/editItem/{$line}", ['class' => 'form-horizontal', 'id' => "cart_{$line}"]) ?>
                        <tr<?= $row_class !== '' ? ' class="' . esc($row_class) . '"' : '' ?><?= $is_target ? ' aria-current="true"' : '' ?>>
                            <?php if ($restaurant_till) { ?><td class="restaurant-item-number-cell"><?= esc($item['item_number']) ?></td><?php } ?>
                            <?php if ((int) $item['item_type'] === ITEM_TEMP) { ?>
                                <td class="shop-item-cell">
                                    <?= form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => "cart_{$line}"]) ?>
                                    <?= form_input(['type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id'], 'form' => "cart_{$line}"]) ?>
                                    <?= form_input(['name' => 'item_number', 'id' => 'item_number', 'class' => 'form-control input-sm', 'value' => $item['item_number'], 'tabindex' => ++$tabindex, 'form' => "cart_{$line}"]) ?>
                                    <?= form_input(['name' => 'name', 'id' => 'name', 'class' => 'form-control input-sm', 'value' => $item['name'], 'data-saved-item-name' => $item['name'], 'tabindex' => ++$tabindex, 'form' => "cart_{$line}"]) ?>
                                </td>
                            <?php } else { ?>
                                <td class="shop-item-cell">
                                    <?= form_input(['type' => 'hidden', 'name' => 'location', 'value' => (string) $item['item_location'], 'form' => "cart_{$line}"]) ?>
                                    <?= form_input(['type' => 'hidden', 'name' => 'item_id', 'value' => $item['item_id'], 'form' => "cart_{$line}"]) ?>
                                    <?php
                                    if ($is_addon) {
                                        echo '<bdi dir="auto">+ ' . esc($item['name']) . '</bdi>';
                                    } elseif ($restaurant_till) {
                                        echo '<button type="submit" class="restaurant-target-button" form="restaurant_target_form" formaction="' . esc(site_url("{$controller_name}/setTargetLine/{$line}")) . '" title="' . esc(lang('Sales.restaurant_target_line'), 'attr') . '" aria-label="' . esc(lang('Sales.restaurant_target_line') . ': ' . $item['name'], 'attr') . '">';
                                        echo '<span class="glyphicon glyphicon-pushpin" aria-hidden="true"></span> ' . esc($item['name']) . '</button>';
                                    } else {
                                        echo '<span class="shop-item-name" dir="auto" title="' . esc($item['name'], 'attr') . '">' . esc($item['name']) . '</span>';
                                    }
                                ?> <?= implode(' ', [$item['attribute_values'], $item['attribute_dtvalues']]) ?>
                                    <?php if (! $restaurant_till) { ?>
                                        <small class="shop-item-number"><bdi dir="ltr"><?= esc($item['item_number']) ?></bdi> <?= $offer_line ? view('sales/offer_summary', ['item' => $item]) : '' ?></small>
                                    <?php } ?>
                                </td>
                            <?php } ?>

                            <td>
                                <?php
                                if ($offer_line) {
                                    echo '<div dir="ltr">' . esc(format_lbp($lbp_line['price_unit_lbp'])) . '</div>';
                                    echo '<small class="text-muted" dir="ltr">' . to_currency($item['offer_price']) . '</small>';
                                } elseif (empty($item['return_sale_id']) && $items_module_allowed && $change_price) {
                                    echo form_input(['name' => 'price', 'class' => 'form-control input-sm', 'value' => format_lbp_input($lbp_line['price_unit_lbp']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();', 'form' => "cart_{$line}"]);
                                    echo '<small class="text-muted" dir="ltr">' . to_currency($item['price']) . '</small>';
                                } else {
                                    echo '<div dir="ltr">' . esc(format_lbp($lbp_line['price_unit_lbp'])) . '</div>';
                                    echo '<small class="text-muted" dir="ltr">' . to_currency($item['price']) . '</small>';
                                    echo form_input(['type' => 'hidden', 'name' => 'price', 'value' => format_lbp_input($lbp_line['price_unit_lbp']), 'form' => "cart_{$line}"]);
                                }
                    ?>
                            </td>

                            <td>
                                <?php
                    if ($offer_pack_editable) {
                        $offer_count = (float) $item['quantity'] / (float) $item['offer_quantity'];
                        echo '<div class="shop-offer-packs input-group input-group-sm" dir="ltr">';
                        echo form_input(['name' => 'quantity', 'type' => 'number', 'min' => '1', 'step' => '1', 'inputmode' => 'numeric', 'class' => 'form-control', 'value' => (string) (int) $offer_count, 'tabindex' => ++$tabindex, 'onClick' => 'this.select();', 'form' => "cart_{$line}"]);
                        $offer_pieces = ($item['box_kind'] ?? null) !== null
                            ? (string) (int) $item['offer_quantity']
                            : to_quantity_decimals((string) $item['offer_quantity']);
                        echo '<span class="input-group-addon">× ' . esc($offer_pieces) . '</span></div>';
                        echo '<small class="text-muted shop-offer-pieces" dir="auto">' . esc(lang('Sales.quick_offer_pieces', [(int) $item['quantity']])) . '</small>';
                    } elseif ($box_return_pack_editable) {
                        $box_count = (int) round(abs((float) $item['quantity']) / (float) $item['offer_quantity']);
                        $max_count = (int) bcdiv((string) ($item['return_quantity_limit'] ?? '0'), (string) $item['offer_quantity'], 0);
                        echo '<div class="shop-offer-packs input-group input-group-sm" dir="ltr">';
                        echo form_input(['name' => 'quantity', 'type' => 'number', 'min' => '1', 'max' => (string) $max_count, 'step' => '1', 'inputmode' => 'numeric', 'class' => 'form-control', 'value' => (string) $box_count, 'tabindex' => ++$tabindex, 'onClick' => 'this.select();', 'form' => "cart_{$line}"]);
                        echo '<span class="input-group-addon">× ' . esc((string) (int) $item['offer_quantity']) . '</span></div>';
                    } elseif ($offer_line) {
                        echo ($item['box_kind'] ?? null) !== null
                            ? '<bdi dir="auto">' . esc(sale_line_display_quantity($item)) . '</bdi>'
                            : '<span dir="ltr">' . esc(sale_line_display_quantity($item)) . '</span>';
                    } elseif ($restaurant_till && ! $item['is_serialized']) {
                        echo view('sales/restaurant_quantity_cell', ['item' => $item, 'line' => $line, 'tabindex' => ++$tabindex]);
                    } elseif ($item['is_serialized']) {
                        echo to_quantity_decimals($item['quantity']);
                        echo form_input(['type' => 'hidden', 'name' => 'quantity', 'value' => $item['quantity'], 'form' => "cart_{$line}"]);
                    } else {
                        echo form_input(['name' => 'quantity', 'class' => 'form-control input-sm', 'value' => to_quantity_decimals($item['quantity']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();', 'form' => "cart_{$line}"]);
                    }
                    ?>
                            </td>
                            <?php if ($restaurant_till) { ?>
                                <?= view('sales/restaurant_discount_cell', ['config' => $config, 'item' => $item, 'line' => $line, 'tabindex' => ++$tabindex, 'give_discount' => $give_discount, 'locked' => ! empty($item['return_sale_id']), 'discount_limit' => $discount_limit, 'discount_limit_exempt' => $discount_limit_exempt]) ?>
                            <?php } else { ?>
                                <?php
                                // Show the customer-paid unit only when a line discount changes it from the base price.
                                // The label stays as a tooltip and for screen readers.
                                $unit_hint = (float) ($item['discount'] ?? 0) > 0 && $customer_paid_unit_differs
                                    ? '<div class="small text-muted cart-unit-hint" title="' . esc(lang('Sales.customer_paid_unit'), 'attr') . '"><span class="sr-only">' . esc(lang('Sales.customer_paid_unit')) . ': </span><span dir="ltr">' . esc(format_lbp($lbp_line['customer_unit_lbp'])) . ' · ' . to_currency($lbp_line['customer_unit_usd']) . '</span></div>'
                                    : '';
                                ?>
                                <?= view('sales/shop_discount_cell', ['config' => $config, 'item' => $item, 'line' => $line, 'tabindex' => ++$tabindex, 'give_discount' => $give_discount, 'locked' => ! empty($item['return_sale_id']), 'unit_hint' => $unit_hint]) ?>
                            <?php } ?>
                            <td>
                                <?php
                    if ((int) $item['item_type'] === ITEM_AMOUNT_ENTRY && empty($item['return_sale_id'])) {
                        echo form_input(['name' => 'discounted_total', 'class' => 'form-control input-sm', 'dir' => 'ltr', 'value' => format_lbp_input($lbp_line['line_total_lbp']), 'tabindex' => ++$tabindex, 'onClick' => 'this.select();', 'form' => "cart_{$line}"]);
                        echo '<small class="text-muted" dir="ltr">' . to_till_line_currency($lbp_line['line_total_usd'], $item['quantity']) . '</small>';
                    } else {
                        echo '<strong class="till-line-total" dir="ltr">' . esc(format_lbp($lbp_line['line_total_lbp'])) . '</strong>';
                        echo '<small class="text-muted" dir="ltr">' . to_till_line_currency($lbp_line['line_total_usd'], $item['quantity']) . '</small>';
                    }
                    ?>
                            </td>

                            <td class="cart-delete-cell">
                                <?php if ($restaurant_till) { ?>
                                    <?= anchor("{$controller_name}/deleteItem/{$line}", '<span class="glyphicon glyphicon-trash" aria-hidden="true"></span>', ['class' => 'cart-delete-button', 'title' => lang('Common.delete'), 'aria-label' => lang('Common.delete') . ': ' . $item['name']]) ?>
                                <?php } else { ?>
                                    <button type="button" class="cart-delete-button" title="<?= esc(lang('Common.delete'), 'attr') ?>" aria-label="<?= esc(lang('Common.delete') . ': ' . $item['name'], 'attr') ?>" data-remove-url="<?= esc(site_url("{$controller_name}/deleteItem/{$line}"), 'attr') ?>" data-item-name="<?= esc($item['name'], 'attr') ?>"><span class="glyphicon glyphicon-trash" aria-hidden="true"></span></button>
                                <?php } ?>
                            </td>
                        </tr>
                        <tr<?= (int) $item['allow_alt_description'] === 0 && (int) $item['item_type'] !== ITEM_TEMP && (string) $item['description'] === '' && ! $item['is_serialized'] ? ' class="cart-description-empty"' : '' ?>>
                            <td colspan="<?= $restaurant_till ? 7 : 6 ?>" class="cart-description-cell">
                                <?php if ((int) $item['item_type'] === ITEM_TEMP) { ?>
                                    <?= form_input(['name' => 'item_description', 'id' => 'item_description', 'class' => 'form-control input-sm', 'value' => $item['description'], 'tabindex' => ++$tabindex, 'form' => "cart_{$line}"]) ?>
                                <?php } else { ?>
                                    <?php if ($item['allow_alt_description']) { ?>
                                        <span class="cart-description-label"><?= lang(ucfirst($controller_name) . '.description_abbrv') ?></span>
                                        <?= form_input(['name' => 'description', 'class' => 'form-control input-sm', 'value' => $item['description'], 'onClick' => 'this.select();', 'form' => "cart_{$line}"]) ?>
                                    <?php } elseif ((string) $item['description'] !== '') { ?>
                                        <span class="cart-description-value"><?= esc($item['description']) ?></span>
                                        <?= form_input(['type' => 'hidden', 'name' => 'description', 'value' => $item['description'], 'form' => "cart_{$line}"]) ?>
                                    <?php } else { ?>
                                        <?= form_input(['type' => 'hidden', 'name' => 'description', 'value' => '', 'form' => "cart_{$line}"]) ?>
                                    <?php } ?>
                                    <?php if ($item['is_serialized']) { ?>
                                        <span class="cart-serial-label"><?= lang(ucfirst($controller_name) . '.serial') ?></span>
                                        <?= form_input(['name' => 'serialnumber', 'class' => 'form-control input-sm', 'value' => $item['serialnumber'], 'onClick' => 'this.select();', 'form' => "cart_{$line}"]) ?>
                                    <?php } else { ?>
                                        <?= form_input(['type' => 'hidden', 'name' => 'serialnumber', 'value' => '', 'form' => "cart_{$line}"]) ?>
                                    <?php } ?>
                                <?php } ?>
                            </td>
                        </tr>
                    <?= form_close() ?>
            <?php
                }
            }
?>
        </tbody>
    </table></div>
</div>

<!-- Overall Sale -->

<div id="overall_sale" class="panel panel-default<?= $return_mode ? ' register-return-mode' : '' ?>" data-change-helper-pounds-total="<?= esc((string) $lbp_total, 'attr') ?>" data-change-helper-rate="<?= esc((string) (float) $lbp_rate, 'attr') ?>">
    <div class="panel-body">
        <?php if (! $restaurant_till) { ?>
            <section class="shop-sale-box shop-discount-box">
            <?= view('sales/shop_sale_discount', [
                'config'                      => $config,
                'sale_discount_value'         => $sale_discount_value,
                'sale_discount_type'          => $sale_discount_type,
                'sale_discount_share_total'   => $sale_discount_share_total,
                'sale_discount_dollar_total'  => $sale_discount_dollar_total,
                'sale_discount_lbp_reduction' => $sale_discount_lbp_reduction,
                'sale_discount_before_total'  => $sale_discount_before_total,
                'discount_limit'              => $discount_limit,
                'discount_limit_exempt'       => $discount_limit_exempt,
                'lbp_total'                   => $lbp_total,
                'give_discount'               => $give_discount,
                'allow_edit'                  => $mode !== 'return',
                'controller_name'             => $controller_name,
            ]) ?>
            </section>
        <?php } ?>
        <section class="shop-sale-box shop-totals-box">
        <table class="sales_table_100" id="sale_totals">
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.quantity_of_items', [$item_count]) ?></th>
                <th style="width: 45%; text-align: right;"><?= $total_units ?></th>
            </tr>
            <tr>
                <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.sub_total') ?></th>
                <th style="width: 45%; text-align: right;"><?= to_currency($subtotal) ?></th>
            </tr>
            <?php foreach ($taxes as $tax_group_index => $tax) { ?>
                <tr>
                    <th style="width: 55%;"><?= (float) $tax['tax_rate'] . '% ' . esc(format_tax_group_label($tax['tax_group'])) ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency_tax($tax['sale_tax_amount']) ?></th>
                </tr>
            <?php } ?>
            <tr>
                <th style="width: 55%; font-size: 150%"><?= lang('Sales.total_to_pay') ?></th>
                <th style="width: 45%; font-size: 150%; text-align: right;"><span id="sale_total"><?= to_currency($total) ?></span></th>
            </tr>
            <tr>
                <th style="width: 55%;"></th>
                <th style="width: 45%; text-align: right;"><span dir="ltr" id="sale_total_lbp"><?= esc(format_lbp($lbp_total)) ?></span></th>
            </tr>
        </table>
        </section>

        <?php if (count($cart) > 0) { // Only show this part if there are Items already in the register?>
            <section class="shop-sale-box shop-payment-box">
            <table class="sales_table_100" id="payment_totals">
                <tr>
                    <th style="width: 55%;"><?= lang(ucfirst($controller_name) . '.payments_total') ?></th>
                    <th style="width: 45%; text-align: right;"><?= to_currency($payments_total) ?></th>
                </tr>
                <tr>
                    <th style="width: 55%; font-size: 120%"><?= lang(ucfirst($controller_name) . '.amount_due') ?></th>
                    <th style="width: 45%; font-size: 120%; text-align: right;"><span id="sale_amount_due"><?= to_currency($amount_due) ?></span></th>
                </tr>
                <tr>
                    <th style="width: 55%;"><?= lang('Sales.amount_due_lbp') ?></th>
                    <th style="width: 45%; text-align: right;"><span dir="ltr" id="sale_amount_due_lbp"><?= esc(format_lbp($lbp_amount_due)) ?></span></th>
                </tr>
            </table>

            <?php if (! $restaurant_till) { ?>
                <div class="shop-change-box">
                    <table class="sales_table_100" id="change_helper">
                        <tr><th colspan="2"><?= lang('Sales.change_helper') ?></th></tr>
                        <tr>
                            <td><?= lang('Sales.change_helper_currency') ?></td>
                            <td><select id="change_helper_currency" class="form-control input-sm"><option value="usd"><?= lang('Sales.dollars') ?></option><option value="lbp"><?= lang('Sales.pounds') ?></option></select></td>
                        </tr>
                        <tr><td><?= lang('Sales.change_helper_tendered') ?></td><td><input type="number" id="change_helper_amount" class="form-control input-sm" min="0" step="any" inputmode="decimal" value=""></td></tr>
                        <tr><td><?= lang('Sales.change_helper_dollars') ?></td><td style="text-align: right;"><span dir="ltr" id="change_helper_dollars"><?= to_currency('0') ?></span></td></tr>
                        <tr><td><?= lang('Sales.change_helper_pounds') ?></td><td style="text-align: right;"><span dir="ltr" id="change_helper_pounds"><?= esc(format_lbp('0')) ?></span></td></tr>
                    </table>
                </div>
            <?php } ?>

            <div id="payment_details">
                <?php if ($payments_cover_total) { // Show Complete sale button instead of Add Payment if there is no amount due left?>
                    <?php if ($restaurant_till) { ?>
                        <?= form_open("{$controller_name}/addPayment", ['id' => 'add_payment_form', 'class' => 'form-horizontal']) ?>
                            <table class="sales_table_100">
                                <tr>
                                    <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                    <td>
                                        <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm disabled', 'disabled' => 'disabled', 'value' => '0', 'size' => '5', 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                    </td>
                                </tr>
                            </table>
                        <?= form_close() ?>
                    <?php } ?>

                    <?php
                    // Only show this part if in sale or return mode
                    if ($pos_mode) {
                        ?>
                            <button type="button" class="btn btn-sm btn-success pull-right" id="finish_sale_button" tabindex="<?= ++$tabindex ?>">
                                <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_sale') ?> <span dir="ltr">(F12)</span>
                            </button>
                    <?php
                    }
                    ?>
                <?php } else { ?>
                    <?php if ($pos_mode) { ?>
                        <?= form_open("{$controller_name}/addPaymentAndComplete", ['id' => 'complete_sale_form', 'class' => 'form-horizontal']) ?>
                            <?php if ($restaurant_till) { ?>
                                <table class="sales_table_100">
                                    <tr>
                                        <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                        <td>
                                            <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm', 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                        </td>
                                    </tr>
                                </table>
                            <?php } else { ?>
                                <?= form_input(['type' => 'hidden', 'name' => 'amount_tendered', 'id' => 'amount_tendered', 'value' => to_currency_no_money($amount_due)]) ?>
                            <?php } ?>
                            <button type="submit" class="btn btn-sm btn-success pull-right" id="complete_sale_button" tabindex="<?= ++$tabindex ?>">
                                <span class="glyphicon glyphicon-ok">&nbsp;</span><?= lang(ucfirst($controller_name) . '.complete_sale') ?> <span dir="ltr">(F12)</span>
                            </button>
                        <?= form_close() ?>
                    <?php } else { ?>
                        <?= form_open("{$controller_name}/addPayment", ['id' => 'add_payment_form', 'class' => 'form-horizontal']) ?>
                            <?php if ($restaurant_till) { ?>
                                <table class="sales_table_100">
                                    <tr>
                                        <td><span id="amount_tendered_label"><?= lang(ucfirst($controller_name) . '.amount_tendered') ?></span></td>
                                        <td>
                                            <?= form_input(['name' => 'amount_tendered', 'id' => 'amount_tendered', 'class' => 'form-control input-sm', 'value' => to_currency_no_money($amount_due), 'size' => '5', 'tabindex' => ++$tabindex, 'onClick' => 'this.select();']) ?>
                                        </td>
                                    </tr>
                                </table>
                            <?php } else { ?>
                                <?= form_input(['type' => 'hidden', 'name' => 'amount_tendered', 'id' => 'amount_tendered', 'value' => to_currency_no_money($amount_due)]) ?>
                            <?php } ?>
                            <button type="submit" class="btn btn-sm btn-success pull-right" id="add_payment_button" tabindex="<?= ++$tabindex ?>">
                                <span class="glyphicon glyphicon-credit-card">&nbsp;</span><?= lang(ucfirst($controller_name) . '.add_payment') ?>
                            </button>
                        <?= form_close() ?>
                    <?php } ?>
                <?php } ?>

                <?php if (count($payments) > 0) { // Only show this part if there is at least one payment entered.?>
                    <table class="sales_table_100" id="register">
                        <thead>
                            <tr>
                                <th style="width: 10%;"><?= lang('Common.delete') ?></th>
                                <th style="width: 60%;"><?= lang(ucfirst($controller_name) . '.payment_type') ?></th>
                                <th style="width: 20%;"><?= lang(ucfirst($controller_name) . '.payment_amount') ?></th>
                            </tr>
                        </thead>

                        <tbody id="payment_contents">
                            <?php foreach ($payments as $payment_id => $payment) { ?>
                                <tr>
                                    <td><?= anchor("{$controller_name}/deletePayment/" . encode_payment_id($payment_id), '<span class="glyphicon glyphicon-trash"></span>') ?></td>
                                    <td><?= $payment['payment_type'] ?></td>
                                    <td style="text-align: right;"><?= to_currency($payment['payment_amount']) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                <?php } ?>
            </div>
            <?= form_open("{$controller_name}/cancel", ['id' => 'buttons_form']) ?>
            <div class="form-group" id="buttons_sale">
                <div class="btn btn-sm btn-default pull-left" id="suspend_sale_button"><span class="glyphicon glyphicon-align-justify">&nbsp;</span><?= lang(ucfirst($controller_name) . '.suspend_sale') ?></div>
                <?php if (! $pos_mode) { // Quote mode does not require payment details.?>
                    <div class="btn btn-sm btn-success" id="finish_invoice_button"><span class="glyphicon glyphicon-ok">&nbsp;</span><?= esc($mode_label) ?></div>
                <?php } ?>

                <div class="btn btn-sm btn-danger pull-right" id="cancel_sale_button"><span class="glyphicon glyphicon-remove">&nbsp;</span><?= lang(ucfirst($controller_name) . '.cancel_sale') ?></div>
            </div>
            <?= form_close() ?>
            </section>

            <?php if (count($cart) > 0) { // Show comments and print settings whenever the cart has items.?>
                <section class="shop-sale-box shop-extra-box container-fluid">
                    <div class="no-gutter row">
                        <div class="form-group form-group-sm">
                            <div class="col-xs-12">
                                <?= form_label(lang('Common.comments'), 'comments', ['class' => 'control-label', 'id' => 'comment_label', 'for' => 'comment']) ?>
                                <?= form_textarea(['name' => 'comment', 'id' => 'comment', 'class' => 'form-control input-sm', 'value' => $comment, 'rows' => '2']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="form-group form-group-sm">
                            <div class="col-xs-6">
                                <label for="sales_print_after_sale" class="control-label checkbox">
                                    <?= form_checkbox(['name' => 'sales_print_after_sale', 'id' => 'sales_print_after_sale', 'value' => 1, 'checked' => $print_after_sale]) ?>
                                    <?= lang(ucfirst($controller_name) . '.print_after_sale') ?>
                                </label>
                            </div>

                        </div>
                    </div>
                    <?php if (($mode === 'sale_invoice') && $config['invoice_enable']) { ?>
                        <div class="row">
                            <div class="form-group form-group-sm">
                                <div class="col-xs-6">
                                    <label for="sales_invoice_number" class="control-label checkbox">
                                        <?= lang(ucfirst($controller_name) . '.invoice_enable') ?>
                                    </label>
                                </div>

                                <div class="col-xs-6">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-addon input-sm">#</span>
                                        <?= form_input(['name' => 'sales_invoice_number', 'id' => 'sales_invoice_number', 'class' => 'form-control input-sm', 'value' => $invoice_number]) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                </section>
        <?php
            }
        }
?>
    </div>
</div></div><?= $restaurant_till ? '' : view('sales/quick_categories', ['quick_category_items' => $quick_category_items, 'quick_offers' => $quick_offers ?? [], 'quick_boxes' => $quick_boxes ?? [], 'cart' => $cart, 'config' => $config]) ?><?= $restaurant_till ? '' : view('sales/remove_line_question') ?>

<script type="text/javascript">
    $(document).ready(function() {
        let saleCompletionStarted = false;

        const redirect = function() {
            window.location.href = "<?= site_url('sales'); ?>";
        };

        let addItemInFlight = false;
        const pendingItemScans = [];
        const maxPendingItemScans = 20;
        const registerRecoveryNoticeKey = 'ospos_register_recovery_notice';
        let registerRecoveryInProgress = false;
        const itemAddFailureMessage = <?= json_encode(lang(ucfirst($controller_name) . '.unable_to_add_item')) ?>;
        const registerReloadedMessage = <?= json_encode(lang(ucfirst($controller_name) . '.register_reloaded_scan_again')) ?>;
        const queuedScansMessageTemplate = <?= json_encode(lang(ucfirst($controller_name) . '.queued_scans_not_submitted')) ?>;

        /**
         * Reloads the register after an uncertain add and tells the cashier which queued scans were dropped.
         */
        const recoverRegister = function(message, additionalDiscardedScans = 0) {
            if (registerRecoveryInProgress) {
                return;
            }

            registerRecoveryInProgress = true;
            const discardedScanCount = pendingItemScans.length + additionalDiscardedScans;
            pendingItemScans.length = 0;
            const queuedScanMessage = discardedScanCount > 0
                ? ` ${queuedScansMessageTemplate.replace('{0}', discardedScanCount)}`
                : '';
            const recoveryMessage = `${message} ${registerReloadedMessage}${queuedScanMessage}`;

            try {
                sessionStorage.setItem(registerRecoveryNoticeKey, recoveryMessage);
            } catch (error) {
                // The visible notification below still warns the cashier if storage is unavailable.
            }

            $.notify({ message: recoveryMessage }, { type: 'danger' });
            window.location.replace("<?= site_url('sales'); ?>");
        };

        /**
         * Shows the recovery warning saved before the last authoritative register reload.
         */
        const showRecoveryNotice = function() {
            let recoveryMessage = null;

            try {
                recoveryMessage = sessionStorage.getItem(registerRecoveryNoticeKey);
                sessionStorage.removeItem(registerRecoveryNoticeKey);
            } catch (error) {
                return;
            }

            if (recoveryMessage) {
                $.notify({ message: recoveryMessage }, { type: 'danger' });
            }
        };

        /**
         * Validates the response, removes the old pickers, replaces the register, sets up its pickers again, keeps the entered tender, and refreshes the helper from the LL sale total.
         */
        const renderAddItemResponse = function(response) {
            if (typeof response !== 'string') {
                recoverRegister(itemAddFailureMessage);

                return false;
            }

            const scanBuffer = $('#item').val();
            const responseDocument = document.implementation.createHTMLDocument('register-response');
            responseDocument.documentElement.innerHTML = response;
            const $response = $(responseDocument);
            const $register = $response.find('#register_wrapper');
            const $sale = $response.find('#overall_sale');
            const $messages = $response.find('.alert-danger, .alert-warning, .alert-success');
            const $message = $messages.first();<?= $restaurant_till ? '' : '$(document).trigger("register:add-item-message", [$messages.clone(), $response]);' ?>
            const poundsTotalValue = $sale.attr('data-change-helper-pounds-total');
            const responsePoundsTotal = Number(poundsTotalValue);

            if (
                $register.length !== 1 ||
                $sale.length !== 1 ||
                poundsTotalValue === undefined ||
                poundsTotalValue.trim() === '' ||
                !Number.isFinite(responsePoundsTotal)
            ) {
                recoverRegister(itemAddFailureMessage);

                return false;
            }

            const preservedValues = capturePendingRegisterValues();

            const changeHelperAmount = $('#change_helper_amount').val();
            const changeHelperCurrency = $('#change_helper_currency').val();

            $('#register_wrapper').prevAll('.alert').remove();
            <?= $restaurant_till ? 'if ($message.length) { $("#register_wrapper").before($message.clone()); }' : '$register.find("#till_notice").empty().append($messages.clone());' ?>
            $('#register_wrapper .selectpicker').selectpicker('destroy');
            $('#register_wrapper').replaceWith($register);
            $('#register_wrapper .selectpicker').selectpicker();
            $('#overall_sale').replaceWith($sale);
            restorePendingRegisterValues(preservedValues);
            changeHelperPoundsTotal = responsePoundsTotal;
            changeHelperRate = Number($sale.attr('data-change-helper-rate'));
            if (changeHelperAmount !== undefined) {
                $('#change_helper_amount').val(changeHelperAmount);
                $('#change_helper_currency').val(changeHelperCurrency);
            }

            bindRegisterHandlers();
            $('#item').val(scanBuffer);
            if (!preservedValues.wholeSale || !preservedValues.wholeSale.hadFocus) {
                $('#item').focus();
            }

            return true;
        };

        /**
         * Queues an item add from scanner input or a newly created item through the register AJAX path.
         */
        const submitItemScan = function(item, scanBuffer = '') {
            const itemValue = String(item).trim();
            if (itemValue === '') {
                return;
            }

            if (addItemInFlight) {
                if (pendingItemScans.length >= maxPendingItemScans) {
                    recoverRegister(itemAddFailureMessage, 1);

                    return;
                }

                pendingItemScans.push(itemValue);
                const dirtyForm = unsavedForm();
                if (dirtyForm) {
                    saveLine(dirtyForm, false);
                }
                $('#item').val('');

                return;
            }

            const dirtyForm = unsavedForm();
            if (dirtyForm) {
                pendingItemScans.push(itemValue);
                $('#item').val(scanBuffer);
                saveLine(dirtyForm, false);

                return;
            }

            addItemInFlight = true;
            const $form = $('#add_item_form');
            const $input = $('#item');
            $input.val(itemValue);
            $form.ajaxSubmit({
                dataType: 'html',
                timeout: 10000,
                beforeSubmit: function() {
                    $input.val(scanBuffer);
                },
                success: function(response) {
                    renderAddItemResponse(response);
                },
                error: function() {
                    recoverRegister(itemAddFailureMessage);
                },
                complete: function() {
                    if (registerRecoveryInProgress) {
                        return;
                    }

                    continueAfterRegisterRequest();
                }
            });
        };<?= $restaurant_till ? '' : view('sales/quick_categories_script') . view('sales/change_helper_keep_script') . view('sales/remove_line_question_script') ?>

        const f12ShortcutEnabled = <?= $pos_mode ? 'true' : 'false' ?>;
        <?= view('sales/cart_line_save_script', ['restaurant_till' => $restaurant_till]) ?>

        const updateShopNameFades = function() {
            if (restaurantTill) {
                return;
            }

            document.querySelectorAll('#register .shop-item-name, #register .shop-item-number').forEach(function(element) {
                element.classList.toggle('mk-fade', element.scrollWidth > element.clientWidth);
            });
        };

        /**
         * Rebinds controls after an AJAX response replaces the register fragments.
         */
        const bindRegisterHandlers = function() {
            $(".delete_item_button").off('click.register').on('click.register', function() {
                const item_id = $(this).data('item-id');
                $.post("<?= site_url('sales/deleteItem/'); ?>" + item_id, redirect);
            });

            $(".delete_payment_button").off('click.register').on('click.register', function() {
                const item_id = $(this).data('payment-id');
                $.post("<?= site_url('sales/deletePayment/'); ?>" + item_id, redirect);
            });

            $("input[name='item_number']").each(function() {
                $(this).data('saved-item-number', $(this).val());
            });

            $("input[name='item_number']").off('change.register').on('change.register', function() {
                var $input              = $(this);
                var item_id             = $input.parents('tr').find("input[name='item_id']").val();
                var item_number         = $input.val();
                var previous_item_number = $input.data('saved-item-number');
                $.ajax({
                    url: "<?= site_url('sales/changeItemNumber') ?>",
                    method: 'post',
                    data: {
                        'item_id': item_id,
                        'item_number': item_number,
                    },
                    dataType: 'json',
                    success: function(response) {
                        $.notify({
                            message: $('<div>').text(response.message || '').html()
                        }, {
                            type: response.success ? 'success' : 'danger'
                        });

                        if (response.success && response.barcode_notice) {
                            $.notify($('<div>').text(response.barcode_notice).html(), {type: 'warning', delay: 10000});
                        }

                        if (response.success) {
                            $input.val(response.item_number);
                            $input.data('saved-item-number', response.item_number);
                        } else {
                            $input.val(previous_item_number);
                        }
                    },
                    error: function() {
                        $input.val(previous_item_number);
                    }
                });
            });

            $("input[name='name']").off('change.register').on('change.register', function() {
                var $input = $(this);
                var item_id = $input.parents('tr').find("input[name='item_id']").val();
                var item_name = $input.val();
                var previous_item_name = $input.data('saved-item-name');

                if (previous_item_name === undefined) {
                    previous_item_name = $input[0].defaultValue;
                }

                $.ajax({
                    url: "<?= site_url('sales/changeItemName') ?>",
                    method: 'post',
                    dataType: 'json',
                    data: {
                        'item_id': item_id,
                        'item_name': item_name,
                    },
                    success: function(response) {
                        if (response.success) {
                            $input.data('saved-item-name', item_name);
                        } else {
                            $.notify({
                                message: response.message
                            }, {
                                type: 'danger'
                            });
                            $input.val(previous_item_name);
                        }
                    },
                    error: function() {
                        $input.val(previous_item_name);
                    }
                });
            });

            $("input[name='item_description']").off('change.register').on('change.register', function() {
                // The description sits in the line's second row; its item_id is found through the line's form.
                var item_id = $("input[name='item_id'][form='" + $(this).attr('form') + "']").val();
                var item_description = $(this).val();
                $.ajax({
                    url: "<?= site_url('sales/changeItemDescription') ?>",
                    method: 'post',
                    data: {
                        'item_id': item_id,
                        'item_description': item_description,
                    },
                    dataType: 'json'
                });
            });

            $('#add_item_form').off('submit.register').on('submit.register', function(event) {
                event.preventDefault();
                submitItemScan($('#item').val());

                return false;
            });

            $('#item').autocomplete({
                source: "<?= esc("{$controller_name}/itemSearch") ?>",
                minLength: 1,
                autoFocus: false,
                delay: 500,
                select: function(a, ui) {
                    $(this).val(ui.item.value);
                    submitItemScan($(this).val());

                    return false;
                }
            });

            $('#item').off('keypress.register').on('keypress.register', function(event) {
                if (event.which == 13) {
                    submitItemScan($(this).val());

                    return false;
                }
            });

            $('#item').off('dblclick.register').on('dblclick.register', function() {
                $(this).autocomplete('search');
            });

            /**
             * Saves the comment, print and invoice settings shown on the register before the sale completes,
             * so a change made just before Complete is not lost to a request that is still in flight.
             */
            const saveSaleSettings = function() {
                const requests = [];

                if ($('#comment').length) {
                    requests.push($.post("<?= esc(site_url("{$controller_name}/setComment")) ?>", {
                        comment: $('#comment').val()
                    }));
                }

                if ($('#sales_print_after_sale').length) {
                    requests.push($.post("<?= esc(site_url("{$controller_name}/setPrintAfterSale")) ?>", {
                        sales_print_after_sale: $('#sales_print_after_sale').is(':checked')
                    }));
                }

                if ($('#sales_invoice_number').length) {
                    requests.push($.post("<?= esc(site_url("{$controller_name}/setInvoiceNumber")) ?>", {
                        sales_invoice_number: $('#sales_invoice_number').val()
                    }));
                }

                return $.when.apply($, requests);
            };

            $('#comment').off('keyup.register').on('keyup.register', function() {
                $.post("<?= esc(site_url("{$controller_name}/setComment")) ?>", {
                    comment: $('#comment').val()
                });
            });

            <?php if ($config['invoice_enable']) { ?>
                $('#sales_invoice_number').off('keyup.register').on('keyup.register', function() {
                    $.post("<?= esc(site_url("{$controller_name}/setInvoiceNumber")) ?>", {
                        sales_invoice_number: $('#sales_invoice_number').val()
                    });
                });

            <?php } ?>

            $('#sales_print_after_sale').off('change.register').on('change.register', function() {
                $.post("<?= esc(site_url("{$controller_name}/setPrintAfterSale")) ?>", {
                    sales_print_after_sale: $(this).is(':checked')
                });
            });

            $('#finish_sale_button').off('click.register').on('click.register', function() {
                if (saleCompletionStarted) {
                    return false;
                }

                saleCompletionStarted = true;
                $(this).prop('disabled', true).addClass('disabled').attr('aria-disabled', 'true');
                saveSaleSettings().always(function() {
                    setup_csrf_token();
                    $('#buttons_form').attr('action', "<?= "{$controller_name}/complete" ?>");
                    $('#buttons_form').submit();
                });
            });

            $('#complete_sale_form').off('submit.register').on('submit.register', function(event) {
                event.preventDefault();

                if (saleCompletionStarted) {
                    return false;
                }

                saleCompletionStarted = true;
                $('#complete_sale_button').prop('disabled', true).attr('aria-disabled', 'true');

                const form = this;
                saveSaleSettings().always(function() {
                    setup_csrf_token();
                    form.submit();
                });

                return false;
            });

            $('#finish_invoice_button').off('click.register').on('click.register', function() {
                $('#buttons_form').attr('action', "<?= "{$controller_name}/complete" ?>");
                $('#buttons_form').submit();
            });

            $('#suspend_sale_button').off('click.register').on('click.register', function() {
                $('#buttons_form').attr('action', "<?= site_url("{$controller_name}/suspend") ?>");
                $('#buttons_form').submit();
            });

            $('#cancel_sale_button').off('click.register').on('click.register', function() {
                if (confirm("<?= lang(ucfirst($controller_name) . '.confirm_cancel_sale') ?>")) {
                    $('#buttons_form').attr('action', "<?= site_url("{$controller_name}/cancel") ?>");
                    $('#buttons_form').submit();
                }
            });

            $('#change_helper_amount, #change_helper_currency')
                .off('input.register change.register')
                .on('input.register change.register', updateChangeHelper);
            updateChangeHelper();
            updateShopNameFades();
            dialog_support.init('a.modal-dlg, button.modal-dlg');
        };

        /**
         * Adds a newly created item through the same queued register path as scanner input.
         */
        table_support.handle_submit = function(resource, response, stay_open) {
            $.notify({
                message: response.message
            }, {
                type: response.success ? 'success' : 'danger'
            });

            if (response.success) {
                var $stock_location = $("select[name='stock_location']").val();
                $('#item_location').val($stock_location);
                submitItemScan(response.id, $('#item').val());
            }
        };

        showRecoveryNotice();
        showCartLineSuccessNotice();
        bindRegisterHandlers();
        $(window).off('resize.registerNameFade').on('resize.registerNameFade', updateShopNameFades);
        $('#item').focus();
    });

    let changeHelperPoundsTotal = <?= json_encode((int) $lbp_total) ?>;
    let changeHelperRate = <?= json_encode((float) $lbp_rate) ?>;

    /**
     * Updates both change figures from the rounded LBP sale total, so they are worth the same apart from rounding, or shows zero when the rate is invalid.
     * The pound change is rounded to 1,000 LL because the shop gives no smaller notes.
     */
    function updateChangeHelper() {
        const rate = changeHelperRate;

        if (!Number.isFinite(rate) || rate <= 0) {
            $('#change_helper_dollars').text(formatChangeDollars(0));
            $('#change_helper_pounds').text(formatChangePounds(0));

            return;
        }

        const enteredAmount = $('#change_helper_amount').val();

        if (enteredAmount === '') {
            $('#change_helper_dollars').text(formatChangeDollars(0));
            $('#change_helper_pounds').text(formatChangePounds(0));

            return;
        }

        const amount = Number(enteredAmount);

        if (!Number.isFinite(amount)) {
            $('#change_helper_dollars').text(formatChangeDollars(0));
            $('#change_helper_pounds').text(formatChangePounds(0));

            return;
        }

        const isPoundTender = $('#change_helper_currency').val() === 'lbp';
        const tenderedPounds = isPoundTender ? amount : Math.round(amount * rate);
        const changePounds = tenderedPounds - changeHelperPoundsTotal;
        const changeDollars = changePounds / rate;

        $('#change_helper_dollars').text(formatChangeDollars(changeDollars));
        $('#change_helper_pounds').text(formatChangePounds(roundPoundsToThousand(changePounds)));
    }

    /**
     * Rounds pounds to the nearest 1,000 LL with 500 away from zero, like round_lbp_to_thousand() in currency_helper.php.
     */
    function roundPoundsToThousand(amount) {
        const magnitude = Math.round(Math.abs(amount));
        const rounded = Math.floor((magnitude + 500) / 1000) * 1000;

        return amount < 0 && rounded > 0 ? -rounded : rounded;
    }

    /**
     * Formats a dollar amount using the register's configured symbol and decimals, without a minus sign on zero.
     */
    function formatChangeDollars(amount) {
        const formatter = new Intl.NumberFormat(<?= json_encode(str_replace('_', '-', $config['number_locale'])) ?>, {
            minimumFractionDigits: <?= (int) $config['currency_decimals'] ?>,
            maximumFractionDigits: <?= (int) $config['currency_decimals'] ?>,
            useGrouping: <?= json_encode($config['thousands_separator'] !== '0') ?>
        });
        const roundsToZero = Math.abs(amount) < 0.5 * 10 ** -<?= (int) $config['currency_decimals'] ?>;
        const value = formatter.format(roundsToZero ? 0 : amount);
        const symbol = <?= json_encode($config['currency_symbol']) ?>;

        return <?= json_encode(is_right_side_currency_symbol()) ?> ? value + symbol : symbol + value;
    }

    /**
     * Formats a Lebanese pound amount with grouping and the LL marker.
     */
    function formatChangePounds(amount) {
        return new Intl.NumberFormat(<?= json_encode(str_replace('_', '-', $config['number_locale'])) ?>, {
            maximumFractionDigits: 0,
            useGrouping: true
        }).format(amount) + ' LL';
    }

    // Add Keyboard Shortcuts/Hotkeys to Sale Register
    document.body.onkeyup = function(e) {
        if ($(e.target).is('[data-whole-sale-discount-field]')) {
            return;
        }

        switch (e.altKey && e.keyCode) {
            case 49: // Alt + 1 Items Seach
                $("#item").focus();
                $("#item").select();
                break;
            case 51: // Alt + 3 Suspend Current Sale
                document.getElementById('suspend_sale_button')?.click();
                break;
            case 52: // Alt + 4 Check Suspended
                document.getElementById('show_suspended_sales_button')?.click();
                break;
            case 53: // Alt + 5 Focus the till's cash entry
                $("#<?= $restaurant_till ? 'amount_tendered' : 'change_helper_amount' ?>").focus();
                $("#<?= $restaurant_till ? 'amount_tendered' : 'change_helper_amount' ?>").select();
                break;
            case 54: // Alt + 6 Complete payment or sale
                (document.getElementById('complete_sale_button') || document.getElementById('finish_sale_button'))?.click();
                break;
            case 56: // Alt + 8 Finish Invoice without payment
                document.getElementById('finish_invoice_button')?.click();
                break;
        }

        switch (event.keyCode) {
            case 27: // ESC Cancel Current Sale
                $("#cancel_sale_button").click();
                break;
        }
    }
</script>

<?= view('partial/footer') ?>
