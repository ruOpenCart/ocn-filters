-- Dedicated shops only, after catalog.sql. Eight and nine runs of product IDs.
SET SESSION sql_mode='';
CREATE TEMPORARY TABLE guard_gaps (n INT CHECK(n=1500));
INSERT INTO guard_gaps SELECT COUNT(*) FROM oc_product_to_category WHERE category_id=8002 AND @ocf_disposable=1;
START TRANSACTION;
INSERT INTO oc_category(category_id,parent_id,status) VALUES(8094,0,1),(8095,0,1);
INSERT INTO oc_category_description(category_id,language_id,name,meta_title,description,meta_description,meta_keyword)
SELECT category_id,language_id,CONCAT('OCF',category_id),'Fixture','','','' FROM oc_category CROSS JOIN oc_language WHERE category_id IN (8094,8095);
INSERT INTO oc_category_path VALUES(8094,8094,0),(8095,8095,0);
INSERT INTO oc_category_to_store(category_id,store_id) VALUES(8094,0),(8095,0);
INSERT INTO oc_product_to_category(product_id,category_id)
SELECT product_id,8094 FROM oc_product_to_category WHERE category_id=8002 AND product_id NOT IN (10012,10024,10036,10048,10072,10084,10096);
INSERT INTO oc_product_to_category(product_id,category_id)
SELECT product_id,8095 FROM oc_product_to_category WHERE category_id=8094 AND product_id<>10108;
COMMIT;
