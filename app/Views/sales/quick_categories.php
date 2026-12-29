<?php
/**
 * @var array $quick_category_items
 * @var array $quick_offers
 * @var array $quick_boxes
 * @var array $cart
 * @var array $config
 */
$quick_offers ??= [];
$quick_boxes ??= [];
$cart ??= [];
$categories   = [];
$item_counts  = [];
$offer_counts = [];
$lbp_rate     = $config['lbp_exchange_rate'] ?? 0;

foreach ($cart as $cart_line) {
    if (($cart_line['offer_id'] ?? null) !== null) {
        $offer_id                = (int) $cart_line['offer_id'];
        $offer_counts[$offer_id] = ($offer_counts[$offer_id] ?? 0) + (float) $cart_line['quantity'] / max((float) $cart_line['offer_quantity'], 1);
    } else {
        $item_id               = (int) ($cart_line['item_id'] ?? 0);
        $item_counts[$item_id] = ($item_counts[$item_id] ?? 0) + (float) ($cart_line['quantity'] ?? 0);
    }
}

foreach ($quick_category_items as $item) {
    $category_name                = trim((string) ($item['category'] ?? ''));
    $categories[$category_name][] = $item;
}
$section_ids = [];
?>

<div id="quick_categories_modal" class="modal fade quick-category-modal" tabindex="-1" role="dialog" aria-labelledby="quick_categories_title" data-keyboard="false">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="<?= esc(lang('Common.close'), 'attr') ?>"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="quick_categories_title"><?= lang('Sales.quick_categories') ?></h4>
            </div>
            <div class="modal-body">
                <?php if ($categories === [] && $quick_offers === [] && $quick_boxes === []) { ?>
                    <p class="quick-category-empty"><?= lang('Sales.quick_categories_empty') ?></p>
                <?php } else { ?>
                    <div class="quick-category-window">
                        <nav class="quick-category-nav" aria-label="<?= esc(lang('Sales.quick_categories'), 'attr') ?>">
                            <?php if ($quick_offers !== []) { ?>
                                <button type="button" class="quick-category-nav-link" data-section="quick-category-offers">
                                    <span><?= lang('Sales.quick_offers') ?></span><small><?= count($quick_offers) ?></small>
                                </button>
                            <?php } ?>
                            <?php if ($quick_boxes !== []) { ?>
                                <button type="button" class="quick-category-nav-link" data-section="quick-category-boxes">
                                    <span><?= lang('Sales.quick_boxes') ?></span><small><?= count($quick_boxes) ?></small>
                                </button>
                            <?php } ?>
                            <?php foreach ($categories as $category_index => $category_items) { ?>
                                <?php $section_id             = 'quick-category-section-' . $category_index;
                                $section_ids[$category_index] = $section_id;
                                ?>
                                <button type="button" class="quick-category-nav-link" data-section="<?= esc($section_id, 'attr') ?>">
                                    <span><?= $category_index === '' ? lang('Sales.uncategorized') : esc($category_index) ?></span><small><?= count($category_items) ?></small>
                                </button>
                            <?php } ?>
                        </nav>
                        <div class="quick-category-main">
                            <div class="quick-category-filter">
                                <input id="quick_category_filter" type="search" class="form-control" placeholder="<?= esc(lang('Sales.quick_category_filter'), 'attr') ?>" autocomplete="off" aria-label="<?= esc(lang('Sales.quick_category_filter'), 'attr') ?>">
                                <div id="quick_categories_notice" class="quick-category-notice" role="status" aria-live="polite"></div>
                            </div>
                            <div class="quick-category-scroll" tabindex="0">
                                <?php if ($quick_offers !== []) { ?>
                                    <section id="quick-category-offers" class="quick-category-section quick-offers-section">
                                        <h4><?= lang('Sales.quick_offers') ?></h4>
                                        <div class="quick-category-grid">
                                            <?php foreach ($quick_offers as $offer) { ?>
                                                <?php $offer_lbp_price = round_lbp_to_thousand((float) $offer['price'] * $lbp_rate);
                                                $offer_count           = $offer_counts[(int) $offer['offer_id']] ?? 0;
                                                ?>
                                                <button type="button" class="btn btn-default quick-category-item quick-offer-item" name="item" value="<?= esc((string) $offer['offer_number'], 'attr') ?>" data-search="<?= esc($offer['name'], 'attr') ?>">
                                                    <span class="quick-category-offer-tag"><?= lang('Sales.offer_tag') ?> · <?= lang('Sales.quick_offer_pieces', [(int) $offer['quantity']]) ?></span>
                                                    <span class="restaurant-menu-item-name" title="<?= esc($offer['name'], 'attr') ?>"><?= esc($offer['name']) ?></span>
                                                    <span class="restaurant-menu-item-price" dir="ltr">
                                                        <strong><?= esc(format_lbp($offer_lbp_price)) ?></strong>
                                                        <small><?= to_currency((string) $offer['price']) ?></small>
                                                    </span>
                                                    <span class="quick-category-count" dir="ltr"<?= $offer_count > 0 ? '' : ' hidden' ?>>× <?= esc(to_quantity_decimals((string) $offer_count)) ?></span>
                                                </button>
                                            <?php } ?>
                                        </div>
                                    </section>
                                <?php } ?>
                                <?php if ($quick_boxes !== []) { ?>
                                    <section id="quick-category-boxes" class="quick-category-section quick-offers-section">
                                        <h4><?= lang('Sales.quick_boxes') ?></h4>
                                        <div class="quick-category-grid">
                                            <?php foreach ($quick_boxes as $box) { ?>
                                                <?php $box_count = $offer_counts[(int) $box['offer_id']] ?? 0; ?>
                                                <button type="button" class="btn btn-default quick-category-item quick-offer-item" name="item" value="<?= esc((string) $box['offer_number'], 'attr') ?>" data-search="<?= esc($box['name'], 'attr') ?>">
                                                    <span class="quick-category-offer-tag"><?= esc(lang('Receivings.unit_' . (string) $box['box_kind'])) ?> · <?= lang('Sales.quick_offer_pieces', [(int) $box['quantity']]) ?></span>
                                                    <span class="restaurant-menu-item-name" title="<?= esc($box['name'], 'attr') ?>"><?= esc($box['name']) ?></span>
                                                    <?php if ($box['till_price'] !== null) { ?>
                                                        <span class="restaurant-menu-item-price" dir="ltr">
                                                            <?php if ($box['till_price']['price_lbp'] !== null) { ?><strong><?= esc(format_lbp($box['till_price']['price_lbp'])) ?></strong><?php } ?>
                                                            <small><?= to_currency($box['till_price']['price']) ?></small>
                                                        </span>
                                                    <?php } ?>
                                                    <span class="quick-category-count" dir="ltr"<?= $box_count > 0 ? '' : ' hidden' ?>>× <?= esc(to_quantity_decimals((string) $box_count)) ?></span>
                                                </button>
                                            <?php } ?>
                                        </div>
                                    </section>
                                <?php } ?>
                                <?php foreach ($categories as $category_name => $items) { ?>
                                    <?php $section_id = $section_ids[$category_name]; ?>
                                    <section id="<?= esc($section_id, 'attr') ?>" class="quick-category-section">
                                        <h4><?= $category_name === '' ? lang('Sales.uncategorized') : esc($category_name) ?></h4>
                                        <div class="quick-category-grid">
                                            <?php foreach ($items as $item) { ?>
                                                <?php
                                                $item_lbp_price = round_lbp_to_thousand((float) $item['unit_price'] * $lbp_rate);
                                                $item_count     = $item_counts[(int) $item['item_id']] ?? 0;
                                                ?>
                                                <button type="button" class="btn btn-default quick-category-item" name="item" value="<?= (int) $item['item_id'] ?>" data-search="<?= esc($item['name'], 'attr') ?>">
                                                    <span class="restaurant-menu-item-name" title="<?= esc($item['name'], 'attr') ?>"><?= esc($item['name']) ?></span>
                                                    <span class="restaurant-menu-item-price" dir="ltr"><strong><?= esc(format_lbp($item_lbp_price)) ?></strong><small><?= to_currency((string) $item['unit_price']) ?></small></span>
                                                    <span class="quick-category-count" dir="ltr"<?= $item_count > 0 ? '' : ' hidden' ?>>× <?= esc(to_quantity_decimals((string) $item_count)) ?></span>
                                                </button>
                                            <?php } ?>
                                        </div>
                                    </section>
                                <?php } ?>
                                <p class="quick-category-no-results" hidden><?= lang('Sales.quick_category_no_results') ?></p>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary quick-category-close" data-dismiss="modal"><?= lang('Common.close') ?></button>
            </div>
        </div>
    </div>
</div>
