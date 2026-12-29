-- Disposable fresh OpenCart 4.1.0.4 fixture only. Requires the session flag set by the test runner.
SET SESSION sql_mode='';
SET SESSION cte_max_recursion_depth=1600;
CREATE TEMPORARY TABLE fixture (i INT PRIMARY KEY);
INSERT INTO fixture WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<1500)
SELECT i FROM seq WHERE @ocf_disposable=1;
CREATE TEMPORARY TABLE fixture_guard (n INT CHECK(n=1500));
INSERT INTO fixture_guard SELECT COUNT(*) FROM fixture;
START TRANSACTION;
INSERT INTO oc_category(category_id,parent_id,status) VALUES(8001,0,1),(8002,8001,1),(8003,8001,1);
INSERT INTO oc_category_description(category_id,language_id,name,meta_title,description,meta_description,meta_keyword)
SELECT category_id,language_id,CONCAT('OCF',category_id),'Fixture','','','' FROM oc_category CROSS JOIN oc_language WHERE category_id IN (8001,8002,8003);
INSERT INTO oc_category_path VALUES(8001,8001,0),(8002,8001,0),(8002,8002,1),(8003,8001,0),(8003,8003,1);
INSERT INTO oc_category_to_store(category_id,store_id) VALUES(8001,0),(8002,0),(8003,0);
INSERT INTO oc_manufacturer(manufacturer_id,name) VALUES(8101,'OCF A'),(8102,'OCF B'),(8103,'OCF C');
INSERT INTO oc_manufacturer_to_store(manufacturer_id,store_id) VALUES(8101,0),(8102,0),(8103,0);
INSERT INTO oc_product(product_id,model,quantity,minimum,price,status,date_available,manufacturer_id,sort_order,stock_status_id,tax_class_id,image,master_id,variant,`override`)
SELECT 10000+i,CONCAT('OCF',LPAD(i,4,'0')),MOD(i,5),1,i,1,'2020-01-01',8101+MOD(i,3),i,5,0,'',0,'','' FROM fixture;
INSERT INTO oc_product_description(product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
SELECT 10000+i,language_id,CONCAT('OCF',LPAD(i,4,'0')), '',IF(MOD(i,11)=0,'ocftag',''),'','','' FROM fixture CROSS JOIN oc_language;
INSERT INTO oc_product_to_store(product_id,store_id) SELECT 10000+i,0 FROM fixture;
INSERT INTO oc_product_to_category(product_id,category_id) SELECT 10000+i,8002 FROM fixture;
INSERT INTO oc_product_to_category(product_id,category_id) SELECT 10000+i,8003 FROM fixture WHERE i<=40;
INSERT INTO oc_product_discount(product_id,customer_group_id,quantity,priority,price,type,special,date_start,date_end)
SELECT 10000+i,1,1,1,i/2,'F',1,'2020-01-01','2099-01-01' FROM fixture WHERE MOD(i,6)=0;
INSERT INTO oc_option(option_id,type,sort_order) VALUES(804,'select',1);
INSERT INTO oc_option_description(option_id,language_id,name) SELECT 804,language_id,'Colour' FROM oc_language;
INSERT INTO oc_option_value(option_value_id,option_id,sort_order) SELECT 8200+i,804,i FROM fixture WHERE i<=4;
INSERT INTO oc_option_value_description(option_value_id,option_id,language_id,name)
SELECT 8200+i,804,language_id,ELT(i,'Red','Blue','Green','Black') FROM fixture CROSS JOIN oc_language WHERE i<=4;
INSERT INTO oc_product_option(product_option_id,product_id,option_id,value,required) SELECT 10000+i,10000+i,804,'',1 FROM fixture;
INSERT INTO oc_product_option_value(product_option_id,product_id,option_id,option_value_id,quantity,subtract)
SELECT 10000+i,10000+i,804,8201+MOD(i,4),10,0 FROM fixture;
INSERT INTO oc_filter_group(filter_group_id,sort_order) VALUES(801,1),(802,2);
INSERT INTO oc_filter_group_description(filter_group_id,language_id,name) SELECT filter_group_id,language_id,CONCAT('Group',filter_group_id) FROM oc_filter_group CROSS JOIN oc_language WHERE filter_group_id IN(801,802);
INSERT INTO oc_filter(filter_id,filter_group_id) VALUES(811,801),(812,801),(821,802),(822,802);
INSERT INTO oc_filter_description(filter_id,language_id,name) SELECT filter_id,language_id,CONCAT('Value',filter_id) FROM oc_filter CROSS JOIN oc_language WHERE filter_group_id IN(801,802);
INSERT INTO oc_product_filter(product_id,filter_id) SELECT 10000+i,811+MOD(i,2) FROM fixture;
INSERT INTO oc_product_filter(product_id,filter_id) SELECT 10000+i,821+MOD(i DIV 4,2) FROM fixture;
INSERT INTO oc_attribute(attribute_id,attribute_group_id,sort_order) VALUES(805,1,1);
INSERT INTO oc_attribute_description(attribute_id,language_id,name) SELECT 805,language_id,'Fabric' FROM oc_language;
INSERT INTO oc_product_attribute(product_id,attribute_id,language_id,text) SELECT 10000+i,805,language_id,IF(MOD(i,7)=0,'Silk','Cotton') FROM fixture CROSS JOIN oc_language;
INSERT INTO oc_layout_module(layout_id,code,position,sort_order)
SELECT layout_id,'ocn_filters.filters','content_top',0 FROM oc_layout WHERE layout_id IN (3,4,5,13);
UPDATE oc_setting SET value='1' WHERE `key` IN ('module_filters_status','module_filters_native','module_filters_offers');
INSERT INTO oc_setting(store_id,code,`key`,value,serialized) VALUES
(0,'ocfp0_c8001','ocfp0_c8001','{"o804.en-gb":"OCF shades","o804.ru-ru":"OCF RU","o804.order":"1"}',1),
(0,'ocfp0_c8003','ocfp0_c8003','{"f801.visible":"0"}',1);
COMMIT;
SELECT VERSION(),COUNT(*) FROM oc_product WHERE product_id BETWEEN 10001 AND 11500;
SELECT `key`,value FROM oc_setting WHERE `key` IN ('config_theme','config_currency','config_language','module_filters_status');
