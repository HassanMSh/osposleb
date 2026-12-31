-- Shop settings as in Mislmani: USD main, LL second, 11% VAT added on top, Arabic shop, 10% maximum discount.
REPLACE INTO ospos_app_config(`key`,value) VALUES
 ('default_tax_1_name','VAT'),('default_tax_1_rate','11'),('tax_included','0'),('lbp_exchange_rate','89500'),
 ('timezone','Asia/Beirut'),('currency_symbol','$'),('currency_code','USD'),('currency_decimals','2'),
 ('language','arabic'),('language_code','ar-LB'),('barcode_generate_if_empty','1'),('company','Cheat Test 385'),
 ('till_layout','shop'),('max_discount_percent','10.00');
UPDATE ospos_employees SET language='english', language_code='en' WHERE person_id=1;
-- Four staff accounts, all in Arabic, password "pointofsale" (copied from admin).
INSERT INTO ospos_people(first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES
 ('كاشير','أدنى','','','','','','','','',''),('كاشير','حسومات','','','','','','','','',''),
 ('أمين','مخزن','','','','','','','','',''),('مدير','المحل','','','','','','','','','');
SET @c1=(SELECT person_id FROM ospos_people WHERE last_name='أدنى');
SET @c2=(SELECT person_id FROM ospos_people WHERE last_name='حسومات');
SET @k1=(SELECT person_id FROM ospos_people WHERE last_name='مخزن');
SET @m1=(SELECT person_id FROM ospos_people WHERE last_name='المحل');
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT u,password,p,hash_version,'arabic','ar-LB' FROM ospos_employees,
 (SELECT 'c1' u,@c1 p UNION SELECT 'c2',@c2 UNION SELECT 'k1',@k1 UNION SELECT 'm1',@m1) n WHERE person_id=1;
-- Role 1: sales only. Role 2: plus discount and return (with receipt). Role 3: stock keeper. Role 4: every grant admin has.
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@c1,menu_group FROM ospos_grants
 WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@c2,menu_group FROM ospos_grants
 WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock','sales_give_discount','sales_return_items');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@k1,menu_group FROM ospos_grants
 WHERE person_id=1 AND permission_id IN ('home','office','receivings','receivings_stock','items','items_stock','suppliers');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,@m1,menu_group FROM ospos_grants WHERE person_id=1;
-- Three items with stock 100: an expensive one, a cheap one and a middle one.
INSERT INTO ospos_items(name,category,item_number,description,cost_price,unit_price,reorder_level,receiving_quantity,allow_alt_description,is_serialized,deleted,stock_type,item_type,taxable,tax_exemption_reason,qty_per_pack,hsn_code,show_in_quick_categories)
 VALUES ('Whisky','Drinks','1111','',30,50,0,1,0,0,0,0,0,1,'',1,'',0),('Gum','Snacks','2222','',0.5,1,0,1,0,0,0,0,0,1,'',1,'',0),('Rice 5kg','Grocery','3333','',3,5,0,1,0,0,0,0,0,1,'',1,'',0);
INSERT INTO ospos_item_quantities(item_id,location_id,quantity) SELECT item_id,1,100 FROM ospos_items WHERE item_number IN ('1111','2222','3333');
INSERT INTO ospos_people(first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES ('Real','Supplier','','','','','','','','','');
INSERT INTO ospos_suppliers(person_id,company_name,agency_name,account_number,category,deleted) SELECT person_id,'Real Supplier','',NULL,0,0 FROM ospos_people WHERE last_name='Supplier';
INSERT INTO ospos_expense_categories(category_name,category_description,deleted) VALUES ('Shop','',0);
