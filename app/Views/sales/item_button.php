<?php $item_lbp_price = round_lbp_to_thousand((float) $restaurant_menu_item['unit_price'] * $lbp_rate); ?><button
                            type="<?= $button_type ?>"
                            class="<?= $button_class ?>"
                            name="item"
                            value="<?= (int) $restaurant_menu_item['item_id'] ?>"
                        >
                            <span class="restaurant-menu-item-name"><?= esc($restaurant_menu_item['name']) ?></span>
                            <span class="restaurant-menu-item-price" dir="ltr">
                                <?= esc(format_lbp($item_lbp_price)) ?>
                                <small><?= to_currency($restaurant_menu_item['unit_price']) ?></small>
                            </span>
                        </button>
