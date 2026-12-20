<?php
/**
 * @var array $quick_category_items
 * @var array $quick_offers
 * @var array $config
 */
$quick_offers ??= [];
$categories = [];
$lbp_rate   = $config['lbp_exchange_rate'] ?? 0;

foreach ($quick_category_items as $item) {
    $category_name                = trim((string) ($item['category'] ?? ''));
    $categories[$category_name][] = $item;
}
?>

<div id="quick_categories_modal" class="modal fade quick-category-modal" tabindex="-1" role="dialog" aria-labelledby="quick_categories_title" data-keyboard="false">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="quick_categories_title"><?= lang('Sales.quick_categories') ?></h4>
            </div>
            <div id="quick_categories_notice" class="quick-category-notice" role="status" aria-live="polite"></div>
            <div class="modal-body">
                <?php if ($categories === [] && $quick_offers === []) { ?>
                    <p class="quick-category-empty"><?= lang('Sales.quick_categories_empty') ?></p>
                <?php } else { ?>
                    <?php if ($quick_offers !== []) { ?>
                        <section class="quick-category-section quick-offers-section">
                            <h4><?= lang('Sales.quick_offers') ?></h4>
                            <div class="quick-category-grid">
                                <?php foreach ($quick_offers as $offer) { ?>
                                    <?php $offer_lbp_price = round_lbp_to_thousand((float) $offer['price'] * $lbp_rate); ?>
                                    <button type="button" class="btn btn-default quick-category-item quick-offer-item" name="item" value="<?= esc((string) $offer['offer_number'], 'attr') ?>">
                                        <span class="restaurant-menu-item-name"><?= esc($offer['name']) ?></span>
                                        <br><span class="quick-offer-quantity"><?= lang('Sales.quick_offer_pieces', [(int) $offer['quantity']]) ?></span>
                                        <span class="restaurant-menu-item-price" dir="ltr">
                                            <?= esc(format_lbp($offer_lbp_price)) ?>
                                            <small><?= to_currency((string) $offer['price']) ?></small>
                                        </span>
                                    </button>
                                <?php } ?>
                            </div>
                        </section>
                    <?php } ?>
                    <?php foreach ($categories as $category_name => $items) { ?>
                        <section class="quick-category-section">
                            <h4><?= $category_name === '' ? lang('Sales.uncategorized') : esc($category_name) ?></h4>
                            <div class="quick-category-grid">
                                <?php foreach ($items as $item) { ?>
                                    <?= view('sales/item_button', [
                                        'button_type'          => 'button',
                                        'button_class'         => 'btn btn-default quick-category-item',
                                        'restaurant_menu_item' => $item,
                                        'lbp_rate'             => $lbp_rate,
                                    ], ['debug' => false]) ?>
                                <?php } ?>
                            </div>
                        </section>
                    <?php } ?>
                <?php } ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?= lang('Common.close') ?></button>
            </div>
        </div>
    </div>
</div>
