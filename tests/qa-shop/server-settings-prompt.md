Read-only job on this SERVER. Print a fixed list of OSPOS settings so that a test shop on another computer can copy them. Change nothing.

Rules:
- Run only the one command below, once, in Git Bash. Do not write your own query and do not read the whole settings table.
- Never open, print, copy or list the folders `secrets` or `https\private` under C:\OSPOS\Client. The command uses the database login that is already inside the database container and never shows it.
- Do not print environment variables. Do not run any ./shop command. Do not change, restart, update, restore or delete anything.
- If the command fails or prints anything unexpected, stop and report the error text only. Do not try another way.

Command:

```bash
db=$(docker ps --filter label=com.docker.compose.service=mysql --format '{{.Names}}'); [ "$(printf '%s\n' "$db" | grep -c .)" = 1 ] || { echo "STOP: expected one database container"; false; } && docker exec -i "$db" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mariadb -u"$MYSQL_USER" --default-character-set=utf8mb4 --batch --skip-column-names "$MYSQL_DATABASE"' <<'SQL'
START TRANSACTION READ ONLY;
SELECT CONCAT('SETTING ', `key`, '=', value) FROM ospos_app_config WHERE `key` IN (
'till_layout','till_click_sound','idle_sign_out_minutes','theme','language','language_code','timezone','dateformat','timeformat','date_or_time_format','number_locale','thousands_separator',
'currency_symbol','currency_code','currency_decimals','cash_decimals','cash_rounding_code','tax_decimals','quantity_decimals','lbp_exchange_rate','payment_options_order',
'default_tax_1_name','default_tax_1_rate','default_tax_2_name','default_tax_2_rate','tax_included','use_destination_based_tax',
'default_sales_discount','default_sales_discount_type','max_discount_percent','default_receivings_discount','default_receivings_discount_type','receiving_calculate_average_price','receiving_cost_includes_vat',
'barcode_type','barcode_content','barcode_formats','barcode_generate_if_empty','allow_duplicate_barcodes','barcode_width','barcode_height','barcode_font','barcode_font_size','barcode_first_row','barcode_second_row','barcode_third_row','barcode_num_in_row','barcode_page_width','barcode_page_cellspacing',
'receipt_template','receipt_font_size','receipt_show_company_name','receipt_show_taxes','receipt_show_tax_ind','receipt_show_total_discount','receipt_show_description','receipt_show_serialnumber','print_receipt_check_behaviour','print_delay_autoreturn','print_silently','print_header','print_footer','print_top_margin','print_left_margin','print_bottom_margin','print_right_margin',
'derive_sale_quantity','multi_pack_enabled','include_hsn','category_dropdown','item_form_alt_description','suggestions_first_column','suggestions_second_column','suggestions_third_column','lines_per_page','notify_horizontal_position','notify_vertical_position','invoice_enable','work_order_enable','dinner_table_enable','customer_reward_enable','enforce_privacy') ORDER BY `key`;
SELECT CONCAT('SETTING_FILLED return_policy=', IF(COUNT(*) > 0, 'yes', 'no')) FROM ospos_app_config WHERE `key`='return_policy' AND value<>'';
SELECT CONCAT('STOCK_LOCATIONS ', COUNT(*)) FROM ospos_stock_locations WHERE deleted=0;
SELECT CONCAT('USERS_BESIDES_ADMIN ', COUNT(*)) FROM ospos_employees WHERE deleted=0 AND username<>'admin';
SELECT CONCAT('ADMIN_LANGUAGE ', IFNULL(NULLIF(language_code,''),'shop language')) FROM ospos_employees WHERE username='admin' AND deleted=0;
SELECT CONCAT('USER_KIND ', COUNT(*), ' user(s), language ', lang, ', permissions: ', perms) FROM (
  SELECT e.person_id, IFNULL(NULLIF(e.language_code,''),'shop language') lang, GROUP_CONCAT(g.permission_id ORDER BY g.permission_id SEPARATOR ' ') perms
  FROM ospos_employees e JOIN ospos_grants g ON g.person_id=e.person_id WHERE e.deleted=0 AND e.username<>'admin' GROUP BY e.person_id) k GROUP BY lang, perms;
COMMIT;
SQL
```

Report: paste the printed lines exactly as they are in one code block, then one line: "Nothing was changed." Print no names of users, customers or merchants, no phone numbers and no passwords.
