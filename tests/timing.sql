-- After catalog.sql and extended.sql on disposable MySQL 8 only.
SET SESSION sql_mode='';
CREATE TEMPORARY TABLE guard_timing(n INT CHECK(n=1500));
INSERT INTO guard_timing SELECT COUNT(*) FROM oc_product_to_category WHERE category_id=8002 AND @ocf_disposable=1;
START TRANSACTION;
INSERT INTO oc_category(category_id,parent_id,status) VALUES(8006,0,1);
INSERT INTO oc_category_description(category_id,language_id,name,meta_title,description,meta_description,meta_keyword)
SELECT 8006,language_id,'Timing13','Lab','','','' FROM oc_language;
INSERT INTO oc_category_path VALUES(8006,8006,0);
INSERT INTO oc_category_to_store(category_id,store_id) VALUES(8006,0);
INSERT INTO oc_product_to_category(product_id,category_id) SELECT product_id,8006 FROM oc_product_to_category WHERE category_id=8002;
INSERT INTO oc_setting(store_id,code,`key`,value,serialized) VALUES(0,'ocfp0_c8006','ocfp0_c8006','{"category":"1","warehouse":"1","fresh":"1","rating":"1","reviews":"1","tag":"1","weight":"1","length":"1","width":"1","height":"1"}',1);
SELECT COUNT(*) FROM oc_product_to_category WHERE category_id=8006;
UPDATE oc_product SET weight=(product_id-10000)/10, weight_class_id=1, length=product_id-10000,
width=product_id-10000,height=product_id-10000,length_class_id=1,rating=1+MOD(product_id,5),date_added=NOW()
WHERE product_id BETWEEN 10001 AND 11500;
INSERT INTO oc_review(product_id,customer_id,author,text,rating,status)
SELECT product_id,0,'QA','Performance',rating,1 FROM oc_product WHERE product_id BETWEEN 10001 AND 11500 AND MOD(product_id,3)=0;
INSERT INTO oc_category(category_id,parent_id,status) VALUES(8007,8006,1);
INSERT INTO oc_category_description(category_id,language_id,name,meta_title,description,meta_description,meta_keyword)
SELECT 8007,language_id,'Timing13B','Lab','','','' FROM oc_language;
INSERT INTO oc_category_path VALUES(8007,8006,0),(8007,8007,1);
INSERT INTO oc_category_to_store(category_id,store_id) VALUES(8007,0);
INSERT INTO oc_product_to_category(product_id,category_id) SELECT product_id,8007 FROM oc_product_to_category WHERE category_id=8006 AND MOD(product_id,2)=0;
COMMIT;
