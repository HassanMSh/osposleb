-- Repeatable baseline data for a used shop on a migrated database.
SET NAMES utf8mb4;
-- One transaction: a load that stops part way leaves nothing behind.
START TRANSACTION;

-- Keep the shop in Arabic and the only administrator in English.
REPLACE INTO ospos_app_config(`key`,value) VALUES
 ('default_tax_1_name','VAT'),('default_tax_1_rate','11'),('tax_included','0'),('lbp_exchange_rate','89500'),
 ('timezone','Asia/Beirut'),('currency_symbol','$'),('currency_code','USD'),('currency_decimals','2'),
 ('language','arabic'),('language_code','ar-LB'),('barcode_generate_if_empty','1'),('company','OSPOS Test Shop'),('till_layout','shop');
UPDATE ospos_employees SET language='english',language_code='en' WHERE person_id=1;

-- Add staff people, suppliers, and a customer.
INSERT INTO ospos_people(first_name,last_name,email,phone_number,address_1,address_2,city,state,zip,country,comments) VALUES
 ('مدير','مبيعات','','','','','','','','',''),('كاشير','واحد','','','','','','','','',''),
 ('كاشير','اثنان','','','','','','','','',''),('أمين','مخزن','','','','','','','','',''),
 ('مورد','أول','','','','','','','','',''),('مورد','ثان','','','','','','','','',''),
 ('عميل','تجريبي','','','','','','','','','');
SET @manager=(SELECT person_id FROM ospos_people WHERE last_name='مبيعات' ORDER BY person_id DESC LIMIT 1);
SET @cashier1=(SELECT person_id FROM ospos_people WHERE last_name='واحد' ORDER BY person_id DESC LIMIT 1);
SET @cashier2=(SELECT person_id FROM ospos_people WHERE last_name='اثنان' ORDER BY person_id DESC LIMIT 1);
SET @stock=(SELECT person_id FROM ospos_people WHERE last_name='مخزن' ORDER BY person_id DESC LIMIT 1);
SET @supplier1=(SELECT person_id FROM ospos_people WHERE last_name='أول' ORDER BY person_id DESC LIMIT 1);
SET @supplier2=(SELECT person_id FROM ospos_people WHERE last_name='ثان' ORDER BY person_id DESC LIMIT 1);
SET @customer=(SELECT person_id FROM ospos_people WHERE last_name='تجريبي' ORDER BY person_id DESC LIMIT 1);
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT 'manager1',password,@manager,hash_version,'arabic','ar-LB' FROM ospos_employees WHERE person_id=1;
INSERT INTO ospos_employees(username,password,person_id,hash_version,language,language_code)
 SELECT CASE staff.person_id WHEN @cashier1 THEN 'cashier1' WHEN @cashier2 THEN 'cashier2' ELSE 'stock1' END,password,staff.person_id,hash_version,'arabic','ar-LB'
 FROM ospos_employees CROSS JOIN (SELECT @cashier1 person_id UNION ALL SELECT @cashier2 UNION ALL SELECT @stock) staff WHERE ospos_employees.person_id=1;
INSERT INTO ospos_grants(permission_id,person_id,menu_group)
 SELECT permission_id,@cashier1,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock');
INSERT INTO ospos_grants(permission_id,person_id,menu_group)
 SELECT permission_id,@cashier2,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock','sales_give_discount','sales_return_items');
INSERT INTO ospos_grants(permission_id,person_id,menu_group)
 SELECT permission_id,@stock,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','office','receivings','receivings_stock','items','items_stock','suppliers');
INSERT INTO ospos_grants(permission_id,person_id,menu_group)
 SELECT permission_id,@manager,menu_group FROM ospos_grants WHERE person_id=1 AND permission_id IN ('home','sales','sales_stock','items','items_stock','receivings','receivings_stock','suppliers','reports');
INSERT INTO ospos_suppliers(person_id,company_name,agency_name,account_number,category,deleted)
 VALUES (@supplier1,'مؤسسة الغذاء','',NULL,0,0),(@supplier2,'مورد المشروبات','',NULL,0,0);
INSERT INTO ospos_customers(person_id,company_name,account_number,taxable,tax_id,employee_id)
 VALUES (@customer,'عميل تجريبي',NULL,1,'',@manager);

-- Ten products use valid EAN-13 values; the first barcode begins with zero.
INSERT INTO ospos_items(name,category,supplier_id,item_number,description,cost_price,unit_price,reorder_level,receiving_quantity,allow_alt_description,is_serialized,deleted,stock_type,item_type,taxable,tax_exemption_reason,qty_per_pack,hsn_code,show_in_quick_categories) VALUES
 ('لبن كامل الدسم','ألبان',@supplier1,'0123456789012','',1.00,2.00,2,1,0,0,0,0,0,1,'',1,'',0),
 ('خبز عربي','مخبوزات',@supplier1,'6291041500213','',0.50,1.00,3,1,0,0,0,0,0,1,'',1,'',0),
 ('أرز فاخر','بقالة',@supplier1,'6291041500220','',3.00,5.00,2,1,0,0,0,0,0,1,'',1,'',0),
 ('مياه شرب','مشروبات',@supplier2,'6291041500237','',0.25,0.50,4,1,0,0,0,0,0,0,'exempt',1,'',0),
 ('عصير تفاح','مشروبات',@supplier2,'6291041500244','',0.75,1.50,2,1,0,0,0,0,0,1,'',1,'',0),
 ('زيت زيتون','بقالة',@supplier1,'6291041500251','',4.00,6.00,1,1,0,0,0,0,0,1,'',1,'',0),
 ('شوكولاتة','حلويات',@supplier2,'6291041500268','',0.40,1.00,2,1,0,0,0,0,0,1,'',1,'',0),
 ('مناديل ورقية','منزلية',@supplier2,'6291041500275','',0.60,1.25,2,1,0,0,0,0,0,1,'',1,'',0),
 ('ماء معفى من الضريبة','مشروبات',@supplier2,'6291041500282','',0.20,0.50,4,1,0,0,0,0,0,0,'exempt',1,'',0),
 ('قهوة عربية','بقالة',@supplier1,'6291041500299','',2.00,3.50,1,1,0,0,0,0,0,1,'',1,'',0);
SET @milk=(SELECT item_id FROM ospos_items WHERE item_number='0123456789012');
SET @bread=(SELECT item_id FROM ospos_items WHERE item_number='6291041500213');
SET @rice=(SELECT item_id FROM ospos_items WHERE item_number='6291041500220');
SET @water=(SELECT item_id FROM ospos_items WHERE item_number='6291041500237');
SET @juice=(SELECT item_id FROM ospos_items WHERE item_number='6291041500244');
SET @oil=(SELECT item_id FROM ospos_items WHERE item_number='6291041500251');
SET @choc=(SELECT item_id FROM ospos_items WHERE item_number='6291041500268');
SET @tissue=(SELECT item_id FROM ospos_items WHERE item_number='6291041500275');
SET @exempt=(SELECT item_id FROM ospos_items WHERE item_number='6291041500282');
SET @coffee=(SELECT item_id FROM ospos_items WHERE item_number='6291041500299');
INSERT INTO ospos_item_kits(item_kit_number,name,description,item_id,kit_discount,kit_discount_type,price_option,print_option)
 VALUES ('KIT-001','سلة فطور','حليب وخبز',0,0,0,0,0);
SET @kit=(SELECT item_kit_id FROM ospos_item_kits WHERE item_kit_number='KIT-001');
INSERT INTO ospos_item_kit_items(item_kit_id,item_id,quantity,kit_sequence) VALUES (@kit,@milk,1,1),(@kit,@bread,2,2);
INSERT INTO ospos_item_offers(item_id,box_kind,quantity,price,box_cost,offer_number,show_in_quick,deleted)
 VALUES (@choc,NULL,3,2.50,NULL,'OFFER-001',1,0),(@water,'box',12,NULL,3.00,'BOX-001',0,0);

-- Opening balances are inventory transactions; later receipts, sales, and returns adjust them.
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory)
 SELECT item_id,@stock,NOW() - INTERVAL 30 DAY,'Opening stock',1,20 FROM ospos_items WHERE item_number BETWEEN '0123456789012' AND '6291041500299';
INSERT INTO ospos_receivings(receiving_time,supplier_id,employee_id,comment,payment_type,reference,currency)
 VALUES (NOW() - INTERVAL 14 DAY,@supplier1,@stock,'شراء مواد غذائية','Cash','RCV-001','USD'),
        (NOW() - INTERVAL 7 DAY,@supplier2,@stock,'شراء مشروبات ومواد','Cash','RCV-002','USD');
SET @recv1=(SELECT receiving_id FROM ospos_receivings WHERE reference='RCV-001');
SET @recv2=(SELECT receiving_id FROM ospos_receivings WHERE reference='RCV-002');
INSERT INTO ospos_receivings_items(receiving_id,item_id,line,quantity_purchased,item_cost_price,item_unit_price,item_location,receiving_quantity)
 VALUES (@recv1,@rice,1,10,3,5,1,1),(@recv1,@bread,2,20,0.50,1,1,1),
        (@recv2,@water,1,24,0.25,0.50,1,1),(@recv2,@juice,2,10,0.75,1.50,1,1);
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory)
 VALUES (@rice,@stock,NOW() - INTERVAL 14 DAY,CONCAT('RECV ',@recv1),1,10),
        (@bread,@stock,NOW() - INTERVAL 14 DAY,CONCAT('RECV ',@recv1),1,20),
        (@water,@stock,NOW() - INTERVAL 7 DAY,CONCAT('RECV ',@recv2),1,24),
        (@juice,@stock,NOW() - INTERVAL 7 DAY,CONCAT('RECV ',@recv2),1,10);

-- Four completed sales, including a discount, an LL payment, and an exempt item.
INSERT INTO ospos_sales(sale_time,customer_id,employee_id,comment,invoice_number,sale_status,sale_type,sale_discount,sale_discount_type,lbp_total,lbp_exchange_rate)
 VALUES (NOW()-INTERVAL 5 DAY,@customer,@cashier1,'بيع نقدي','SEED-001',0,0,NULL,NULL,NULL,NULL),
        (NOW()-INTERVAL 4 DAY,@customer,@cashier2,'خصم على الخبز','SEED-002',0,0,NULL,NULL,NULL,NULL),
        (NOW()-INTERVAL 3 DAY,NULL,@cashier1,'دفع بالليرة اللبنانية','SEED-003',0,0,NULL,NULL,497000,89500),
        (NOW()-INTERVAL 2 DAY,@customer,@cashier2,'صنف معفى من الضريبة','SEED-004',0,0,NULL,NULL,NULL,NULL);
SET @sale1=(SELECT sale_id FROM ospos_sales WHERE invoice_number='SEED-001');
SET @sale2=(SELECT sale_id FROM ospos_sales WHERE invoice_number='SEED-002');
SET @sale3=(SELECT sale_id FROM ospos_sales WHERE invoice_number='SEED-003');
SET @sale4=(SELECT sale_id FROM ospos_sales WHERE invoice_number='SEED-004');
INSERT INTO ospos_sales_items(sale_id,item_id,line,quantity_purchased,item_cost_price,item_unit_price,discount,discount_type,sale_discount_share,item_location,print_option)
 VALUES (@sale1,@milk,1,2,1,2,0,0,0,1,0),(@sale2,@bread,1,2,0.50,1,0.25,1,0,1,0),
        (@sale3,@rice,1,1,3,5,0,0,0,1,0),(@sale4,@exempt,1,2,0.20,0.50,0,0,0,1,0);
INSERT INTO ospos_sales_items_taxes(sale_id,item_id,line,name,percent,tax_type,rounding_code,cascade_sequence,item_tax_amount)
 VALUES (@sale1,@milk,1,'VAT',11,1,0,0,0.4400),(@sale2,@bread,1,'VAT',11,1,0,0,0.1650),
        (@sale3,@rice,1,'VAT',11,1,0,0,0.5500),(@sale4,@exempt,1,'exempt',0,1,0,0,0.0000);
INSERT INTO ospos_sales_taxes(sale_id,tax_type,tax_group,sale_tax_basis,sale_tax_amount,name,tax_rate,print_sequence,rounding_code)
 VALUES (@sale1,1,'VAT',4.0000,0.4400,'VAT',11,1,0),(@sale2,1,'VAT',1.5000,0.1700,'VAT',11,1,0),
        (@sale3,1,'VAT',5.0000,0.5500,'VAT',11,1,0),
        (@sale4,1,'exempt',1.0000,0.0000,'exempt',0,1,0);
INSERT INTO ospos_sales_payments(sale_id,payment_type,payment_amount,employee_id,payment_time)
 VALUES (@sale1,'Cash',4.44,@cashier1,NOW()-INTERVAL 5 DAY),(@sale2,'Cash',1.67,@cashier2,NOW()-INTERVAL 4 DAY),
        (@sale3,'Cash',5.55,@cashier1,NOW()-INTERVAL 3 DAY),(@sale4,'Cash',1.00,@cashier2,NOW()-INTERVAL 2 DAY);
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory)
 VALUES (@milk,@cashier1,NOW()-INTERVAL 5 DAY,CONCAT('POS ',@sale1),1,-2),
        (@bread,@cashier2,NOW()-INTERVAL 4 DAY,CONCAT('POS ',@sale2),1,-2),
        (@rice,@cashier1,NOW()-INTERVAL 3 DAY,CONCAT('POS ',@sale3),1,-1),
        (@exempt,@cashier2,NOW()-INTERVAL 2 DAY,CONCAT('POS ',@sale4),1,-2);

-- The return points to the original sale line and restores one unit to stock.
INSERT INTO ospos_sales(sale_time,customer_id,employee_id,comment,invoice_number,sale_status,sale_type)
 VALUES (NOW()-INTERVAL 1 DAY,@customer,@cashier2,'إرجاع خبز','SEED-RETURN',0,4);
SET @return=(SELECT sale_id FROM ospos_sales WHERE invoice_number='SEED-RETURN');
INSERT INTO ospos_sales_items(sale_id,item_id,line,return_sale_id,return_line,quantity_purchased,item_cost_price,item_unit_price,discount,discount_type,item_location,print_option)
 VALUES (@return,@bread,1,@sale2,1,-1,0.50,1,0.25,1,1,0);
INSERT INTO ospos_sales_items_taxes(sale_id,item_id,line,name,percent,tax_type,rounding_code,cascade_sequence,item_tax_amount)
 VALUES (@return,@bread,1,'VAT',11,1,0,0,-0.0825);
INSERT INTO ospos_sales_taxes(sale_id,tax_type,tax_group,sale_tax_basis,sale_tax_amount,name,tax_rate,print_sequence,rounding_code)
 VALUES (@return,1,'VAT',-0.7500,-0.0800,'VAT',11,1,0);
INSERT INTO ospos_sales_payments(sale_id,payment_type,payment_amount,cash_refund,employee_id,payment_time)
 VALUES (@return,'Cash',0,0.83,@cashier2,NOW()-INTERVAL 1 DAY);
INSERT INTO ospos_inventory(trans_items,trans_user,trans_date,trans_comment,trans_location,trans_inventory)
 VALUES (@bread,@cashier2,NOW()-INTERVAL 1 DAY,CONCAT('POS ',@return),1,1);

-- A held sale is a normal sale row with the suspended status (1). It does not change stock.
INSERT INTO ospos_sales(sale_time,customer_id,employee_id,comment,sale_status,sale_type)
 VALUES (NOW()-INTERVAL 1 DAY,@customer,@cashier1,'طلب قيد الانتظار',1,0);
SET @held=LAST_INSERT_ID();
INSERT INTO ospos_sales_items(sale_id,item_id,line,quantity_purchased,item_cost_price,item_unit_price,discount,discount_type,item_location,print_option)
 VALUES (@held,@coffee,1,1,2,3.50,0,0,1,0);

-- Record two operating expenses.
INSERT INTO ospos_expense_categories(category_name,category_description,deleted) VALUES ('مصاريف المتجر','مصاريف تشغيلية',0);
SET @expense_category=(SELECT expense_category_id FROM ospos_expense_categories WHERE category_name='مصاريف المتجر');
INSERT INTO ospos_expenses(date,amount,payment_type,expense_category_id,description,employee_id,supplier_id)
 VALUES (NOW()-INTERVAL 6 DAY,15.00,'Cash',@expense_category,'تنظيف المتجر',@manager,NULL),
        (NOW()-INTERVAL 2 DAY,8.50,'Cash',@expense_category,'قرطاسية',@manager,@supplier1);

-- Derive on-hand quantity from the ledger so each item balance matches inventory.
INSERT INTO ospos_item_quantities(item_id,location_id,quantity)
 SELECT trans_items,trans_location,SUM(trans_inventory) FROM ospos_inventory GROUP BY trans_items,trans_location;

CREATE TEMPORARY TABLE seed_assert_not_null(value_not_null INT NOT NULL);
-- Stop the load (NULL in a NOT NULL column) if a completed sale's net payments differ from line totals plus saved tax.
INSERT INTO seed_assert_not_null(value_not_null)
 SELECT NULL FROM ospos_sales s
 JOIN (SELECT sale_id,SUM(payment_amount-cash_refund) paid FROM ospos_sales_payments GROUP BY sale_id) p ON p.sale_id=s.sale_id
 JOIN (SELECT sale_id,SUM(quantity_purchased*(item_unit_price-discount)+sale_discount_share) goods FROM ospos_sales_items GROUP BY sale_id) l ON l.sale_id=s.sale_id
 LEFT JOIN (SELECT sale_id,SUM(sale_tax_amount) tax FROM ospos_sales_taxes GROUP BY sale_id) t ON t.sale_id=s.sale_id
 WHERE s.sale_status=0 AND ABS(p.paid-(l.goods+COALESCE(t.tax,0)))>0.005;
DROP TEMPORARY TABLE seed_assert_not_null;
COMMIT;
