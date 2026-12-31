-- Handover reset: removes test data and test users, keeps the shop settings (issue #354).
-- Run only through ./shop handover-reset, which takes a backup first and asks for a typed confirmation.
-- Every table name is written as `ospos_<name>`; ./shop replaces the prefix when the shop uses another one.
-- The deletes run in one transaction. The counter resets after COMMIT cannot be in a transaction.
-- If anything fails, ./shop keeps the shop stopped: restore the backup it names, then run the reset again.

SET FOREIGN_KEY_CHECKS = 1;
START TRANSACTION;

SET @admin_id := (SELECT `person_id` FROM `ospos_employees` WHERE `username` = 'admin' AND `deleted` = 0);
-- Stop with an error (subquery returns more than one row) when there is no active admin to keep.
SET @admin_check := (SELECT IF(@admin_id IS NULL, (SELECT 1 UNION SELECT 2), 0));

-- Custom item fields: keep the definitions and their dropdown lists, remove values on items, sales and receivings.
DELETE FROM `ospos_attribute_links` WHERE `item_id` IS NOT NULL OR `sale_id` IS NOT NULL OR `receiving_id` IS NOT NULL;
DELETE FROM `ospos_attribute_values`
    WHERE `attribute_id` NOT IN (SELECT `attribute_id` FROM `ospos_attribute_links` WHERE `attribute_id` IS NOT NULL);

-- Sales, including returns, held sales, quotes and work orders.
DELETE FROM `ospos_sales_items_taxes`;
DELETE FROM `ospos_sales_taxes`;
DELETE FROM `ospos_sales_payments`;
DELETE FROM `ospos_sales_reward_points`;
DELETE FROM `ospos_customers_points`;
DELETE FROM `ospos_sales_items`;
DELETE FROM `ospos_sales`;

-- Restaurant tables stay, but none is taken by an order any more.
UPDATE `ospos_dinner_tables` SET `status` = 0;

-- Receivings and supplier returns.
DELETE FROM `ospos_receivings_items`;
DELETE FROM `ospos_receivings`;

-- Items, kits, offers and stock history. Item categories live on the items.
DELETE FROM `ospos_inventory`;
DELETE FROM `ospos_item_quantities`;
DELETE FROM `ospos_items_taxes`;
DELETE FROM `ospos_item_kit_items`;
DELETE FROM `ospos_item_kits`;
DELETE FROM `ospos_item_offers`;
DELETE FROM `ospos_item_barcodes`;
DELETE FROM `ospos_items`;

-- Other records.
DELETE FROM `ospos_expenses`;
DELETE FROM `ospos_giftcards`;
DELETE FROM `ospos_cash_up`;
DELETE FROM `ospos_audit_log`;
DELETE FROM `ospos_sessions`;

-- People: customers, suppliers and every employee except admin.
DELETE FROM `ospos_customers`;
DELETE FROM `ospos_suppliers`;
DELETE FROM `ospos_grants` WHERE `person_id` <> @admin_id;
DELETE FROM `ospos_employees` WHERE `person_id` <> @admin_id;
DELETE FROM `ospos_people` WHERE `person_id` <> @admin_id;
UPDATE `ospos_employees` SET `active_login` = NULL WHERE `person_id` = @admin_id;

-- Counters kept in settings go back to their fresh-install values.
UPDATE `ospos_app_config` SET `value` = '0'
    WHERE `key` IN ('last_used_invoice_number', 'last_used_quote_number', 'last_used_work_order_number', 'return_link_sale_id_at_update');
UPDATE `ospos_app_config` SET `value` = '' WHERE `key` = 'return_link_sale_time_at_update';

COMMIT;

-- Restart numbering: MariaDB sets each counter to the highest remaining id + 1.
ALTER TABLE `ospos_attribute_values` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_sales` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_sales_payments` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_sales_taxes` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_sales_reward_points` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_customers_points` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_receivings` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_inventory` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_item_kits` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_item_offers` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_item_barcodes` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_items` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_expenses` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_giftcards` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_cash_up` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_audit_log` AUTO_INCREMENT = 1;
ALTER TABLE `ospos_people` AUTO_INCREMENT = 1;

SELECT 'handover-reset-complete' AS `result`;
