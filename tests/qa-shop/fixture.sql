-- Start data of every check. Rate 90,000. Prices are kept in dollars with two decimals, as the item form does.
-- Loaded once per lane after settings.tsv, then saved as the clean copy that every check starts from.
SET NAMES utf8mb4;
UPDATE ospos_employees SET language='english', language_code='en' WHERE person_id=1;
UPDATE ospos_people SET first_name='Admin', last_name='QA' WHERE person_id=1;
INSERT INTO ospos_people(person_id,first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES
 (11,'مالك','تجربة','','','','','','','','',''),(12,'كاشير','أول','','','','','','','','',''),(13,'كاشير','ثاني','','','','','','','','',''),
 (14,'كاشير','محدود','','','','','','','','',''),(15,'أمين','مخزن','','','','','','','','',''),(16,'Cashier','English','','','','','','','','',''),
 (21,'سمير','مورد','','','','','','','','',''),(22,'Dairy','Contact','','','','','','','','',''),(23,'Old','Merchant','','','','','','','','','');
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT u,password,p,hash_version,l,c FROM ospos_employees,
 (SELECT 'owner' u,11 p,'arabic' l,'ar-LB' c UNION ALL SELECT 'cashier1',12,'arabic','ar-LB' UNION ALL SELECT 'cashier2',13,'arabic','ar-LB'
  UNION ALL SELECT 'limited',14,'arabic','ar-LB' UNION ALL SELECT 'keeper',15,'arabic','ar-LB' UNION ALL SELECT 'english1',16,'english','en') n WHERE person_id=1;
-- owner: everything an administrator can give, with Employees. cashier1, cashier2, english1: till with discount and both returns, items and reports.
-- limited: only the till. keeper: receivings, items and merchants.
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,11,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id NOT IN ('config','taxes','attributes');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT g.permission_id,p.id,g.menu_group FROM ospos_grants g, (SELECT 12 id UNION SELECT 13 UNION SELECT 16) p
 WHERE g.person_id=1 AND g.permission_id IN ('home','sales','sales_stock','sales_give_discount','sales_return_items','sales_return_no_receipt','items','items_stock','reports','reports_sales');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,14,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock');
INSERT INTO ospos_grants(permission_id,person_id,menu_group) SELECT permission_id,15,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','receivings','receivings_stock','items','items_stock','suppliers');
INSERT INTO ospos_suppliers(person_id,company_name,agency_name,account_number,category,deleted) VALUES
 (21,'سوق الجملة','',NULL,0,0),(22,'Dairy Co','',NULL,0,0),(23,'Closed Merchant','',NULL,0,1);
INSERT INTO ospos_expense_categories(expense_category_id,category_name,category_description,deleted) VALUES (1,'كهرباء','',0),(2,'Cleaning','',0);
INSERT INTO ospos_items(item_id,name,category,item_number,description,cost_price,unit_price,reorder_level,receiving_quantity,allow_alt_description,is_serialized,deleted,stock_type,item_type,taxable,tax_exemption_reason,qty_per_pack,hsn_code,show_in_quick_categories,expiry_date,reminder_date) VALUES
 (101,'Pepsi 330ml','مشروبات','5280000000101','',0.30,0.50,0,1,0,0,0,0,0,1,'',1,'',1,NULL,NULL),
 (102,'حليب طازج 1L','ألبان','5280000000102','',1.00,1.50,0,1,0,0,0,0,0,0,'exempt',1,'',1,NULL,NULL),
 (103,'Rice 5kg','مونة','5280000000103','',3.50,5.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (104,'Gum','سكاكر','5280000000104','',0.05,0.11,0,1,0,0,0,0,0,1,'',1,'',1,NULL,NULL),
 (105,'شيبس Chips 50g','سكاكر','5280000000105','',0.40,0.72,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (106,'Whisky','مشروبات','5280000000106','',30.00,50.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (107,'جبنة منتهية','ألبان','5280000000107','',2.00,3.00,0,1,0,0,0,0,0,1,'',1,'',0,DATE_SUB(CURDATE(),INTERVAL 2 DAY),NULL),
 (108,'لبنة 500g','ألبان','5280000000108','',2.00,3.00,0,1,0,0,0,0,0,1,'',1,'',0,DATE_ADD(CURDATE(),INTERVAL 5 DAY),DATE_SUB(CURDATE(),INTERVAL 1 DAY)),
 (109,'Reduced rate item','مونة','5280000000109','',0.60,1.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (110,'هدية مجانية','متفرقات','5280000000110','',0.00,0.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (111,'Out of stock item','متفرقات','5280000000111','',0.60,1.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (112,'صنف قارب النفاد','متفرقات','5280000000112','',0.60,1.00,5,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (113,'Zero code item','متفرقات','0012345','',0.60,1.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (114,'Deleted item','متفرقات','5280000000114','',0.60,1.00,0,1,0,0,1,0,0,1,'',1,'',0,NULL,NULL),
 (115,'اسم طويل جداً لصنف من أصناف المتجر مع كلمات عربية وLatin words and numbers 12345 لاختبار العرض على الشاشة والإيصال','متفرقات','5280000000115','',0.60,1.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (116,'Machine','متفرقات','5280000000116','',800.00,1000.00,0,1,0,0,0,0,0,1,'',1,'',0,NULL,NULL),
 (117,'توصيل','خدمات','5280000000117','',0.00,1.00,0,1,0,0,0,1,0,1,'',1,'',0,NULL,NULL);
INSERT INTO ospos_items_taxes(item_id,name,percent) VALUES (109,'VAT',5);
INSERT INTO ospos_item_quantities(item_id,location_id,quantity) SELECT item_id,1,CASE item_id WHEN 111 THEN 0 WHEN 112 THEN 5 WHEN 117 THEN 0 ELSE 100 END FROM ospos_items;
-- Pepsi: olba of 6 with its own price (255,000 LL), box of 24 without one (1,080,000 LL), one offer (3 for 120,000 LL), two more barcodes. Rice: a box of 4, not shown in the quick window.
INSERT INTO ospos_item_offers(offer_id,item_id,box_kind,quantity,price,box_cost,offer_number,show_in_quick,deleted) VALUES
 (1,101,'olba',6,2.83,1.67,'5280000000606',1,0),(2,101,'box',24,NULL,6.67,'5280000000624',1,0),(3,101,NULL,3,1.33,NULL,'2200000000033',1,0),
 (4,103,'box',4,18.89,13.33,'5280000000634',0,0),(5,105,NULL,2,1.22,NULL,'2200000000055',0,1);
INSERT INTO ospos_item_barcodes(barcode_id,item_id,barcode) VALUES (1,101,'5280000001012'),(2,101,'PEPSI-B2');
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory) SELECT item_id,1,'2026-12-01 08:00:00','Start data',1,quantity FROM ospos_item_quantities WHERE location_id=1;
