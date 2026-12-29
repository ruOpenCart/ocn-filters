-- Only on a disposable catalog.sql database. Keep this category separate from the original series.
SET NAMES utf8mb4;
SET SESSION sql_mode='';
CREATE TEMPORARY TABLE series13(i INT PRIMARY KEY);
INSERT INTO series13 WITH RECURSIVE ids(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM ids WHERE i<16)
SELECT i FROM ids WHERE @ocf_disposable=1;
CREATE TEMPORARY TABLE guard13(n INT CHECK(n=16));
INSERT INTO guard13 SELECT COUNT(*) FROM series13;
START TRANSACTION;
INSERT INTO oc_category(category_id,parent_id,status) VALUES(8004,0,1),(8005,8004,1);
INSERT INTO oc_category_description(category_id,language_id,name,meta_title,description,meta_description,meta_keyword)
SELECT category_id,language_id,CONCAT('Test',category_id),'Lab','','','' FROM oc_category CROSS JOIN oc_language WHERE category_id IN (8004,8005);
INSERT INTO oc_category_path VALUES(8004,8004,0),(8005,8004,0),(8005,8005,1);
INSERT INTO oc_category_to_store(category_id,store_id) VALUES(8004,0),(8005,0);
INSERT INTO oc_manufacturer(manufacturer_id,name,image) VALUES(8104,'Brand13','catalog/demo/palm_logo.jpg');
INSERT INTO oc_manufacturer_to_store VALUES(8104,0);
INSERT INTO oc_product(product_id,model,quantity,minimum,price,status,date_available,date_added,manufacturer_id,sort_order,stock_status_id,tax_class_id,image,master_id,variant,`override`,weight,weight_class_id,length,width,height,length_class_id,rating)
SELECT 20000+i,CONCAT('Lab',LPAD(i,2,'0')),IF(i=16,0,2),1,i*10,1,'2020-01-01',NOW()-INTERVAL i DAY,8104,i,IF(MOD(i,2)=0,6,5),0,'',IF(i>12,20001,0),
CASE i WHEN 13 THEN '{"21001":"23001","21002":"23003"}' WHEN 14 THEN '{"21001":"23002","21002":"23004"}' WHEN 15 THEN '{"21001":"23001","21002":"23003"}' WHEN 16 THEN '{"21001":"23001","21002":"23004"}' ELSE '' END,
IF(i>12,'{"variant":{"21001":1,"21002":1}}',''),IF(MOD(i,2),i,i*1000),IF(MOD(i,2),1,2),10*i,20*i,30*i,2,1+MOD(i,5) FROM series13;
INSERT INTO oc_product_description(product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
SELECT 20000+i,language_id,CONCAT('Lab',LPAD(i,2,'0')),'',IF(MOD(i,3)=0,'lab, linen','lab'),'','','' FROM series13 CROSS JOIN oc_language;
INSERT INTO oc_product_to_store(product_id,store_id) SELECT 20000+i,0 FROM series13;
INSERT INTO oc_product_to_category(product_id,category_id) SELECT 20000+i,8004 FROM series13 WHERE i<=12;
INSERT INTO oc_product_to_category(product_id,category_id) SELECT 20000+i,8005 FROM series13 WHERE i<=12 AND MOD(i,2)=0;
INSERT INTO oc_review(product_id,customer_id,author,text,rating,status) SELECT 20000+i,0,'QA','Lab',1+MOD(i,5),MOD(i,2) FROM series13;
INSERT INTO oc_option(option_id,type,sort_order) VALUES(806,'select',2);
INSERT INTO oc_option_description(option_id,language_id,name) SELECT 806,language_id,'Size' FROM oc_language;
INSERT INTO oc_option_value(option_value_id,option_id,sort_order) VALUES(8301,806,1),(8302,806,2);
INSERT INTO oc_option_value_description(option_value_id,option_id,language_id,name)
SELECT 8300+i,806,language_id,IF(i=1,'M','L') FROM series13 CROSS JOIN oc_language WHERE i<=2;
INSERT INTO oc_product_option(product_option_id,product_id,option_id,value,required) VALUES(21001,20001,804,'',1),(21002,20001,806,'',1);
INSERT INTO oc_product_option_value(product_option_value_id,product_option_id,product_id,option_id,option_value_id,quantity,subtract)
VALUES(23001,21001,20001,804,8201,10,1),(23002,21001,20001,804,8202,10,1),(23003,21002,20001,806,8301,10,1),(23004,21002,20001,806,8302,10,1);
INSERT INTO oc_attribute(attribute_id,attribute_group_id,sort_order) VALUES(806,1,2),(807,1,3),(808,1,4);
INSERT INTO oc_attribute_description(attribute_id,language_id,name) SELECT 805+i,language_id,ELT(i,'Volume','Fabric13','Sizes') FROM series13 CROSS JOIN oc_language WHERE i<=3;
INSERT INTO oc_product_attribute(product_id,attribute_id,language_id,text)
SELECT 20000+i,806,language_id,CASE i WHEN 1 THEN '1,5 л' WHEN 2 THEN '1.5 л' WHEN 3 THEN '500 мл' ELSE CONCAT(i,' л') END FROM series13 CROSS JOIN oc_language;
INSERT INTO oc_product_attribute(product_id,attribute_id,language_id,text)
SELECT 20000+i,807,language_id,CASE i WHEN 1 THEN 'хлопок, лён' WHEN 2 THEN 'х/б' ELSE 'silk' END FROM series13 CROSS JOIN oc_language;
INSERT INTO oc_product_attribute(product_id,attribute_id,language_id,text)
SELECT 20000+i,808,language_id,ELT(i,'8','10','42','45','50','55','60','61','62','63','64','65') FROM series13 CROSS JOIN oc_language WHERE i<=12;
COMMIT;
