-- Run once on a disposable catalog.sql database, after the update comparison.
SET SESSION sql_mode='';
CREATE TEMPORARY TABLE guard14(n INT CHECK(n=1500));
INSERT INTO guard14 SELECT COUNT(*) FROM oc_product WHERE @ocf_disposable=1 AND product_id BETWEEN 10001 AND 11500;
START TRANSACTION;
INSERT INTO oc_category_filter(category_id,filter_id) VALUES (8003,811),(8003,812),(8003,821),(8003,822);
INSERT INTO oc_product_code(product_id,code,value)
SELECT product_id,'SKU',CONCAT('ABC-NEEDLE-',product_id) FROM oc_product WHERE product_id BETWEEN 10001 AND 10060;
INSERT INTO oc_layout(layout_id,name) VALUES(8014,'Filters campaign');
INSERT INTO oc_layout_route(layout_id,store_id,route) VALUES(8014,0,'extension/ocn_promotions/module/promotions.info');
INSERT INTO oc_layout_module(layout_id,code,position,sort_order) VALUES(8014,'ocn_filters.filters','content_top',1);
-- 10030 is sold out, 10001 has no deal, 10002 only has a deal in a different group.
INSERT INTO oc_product_discount(product_id,customer_group_id,quantity,priority,price,type,special,date_start,date_end)
VALUES(10002,2,1,1,1,'F',1,'2020-01-01','2099-01-01');
SET @campaign=JSON_OBJECT('module_id',8014,'name','Test','status',1,'store_id',0,'date_start','2020-01-01','date_end','2099-01-01',
'description',JSON_OBJECT('1',JSON_OBJECT('title','OCF Campaign','terms','Test only')),
'product_ids',JSON_ARRAY(10024,10006,10001,10030,10018,10002,10012,10024,10042));
INSERT INTO oc_module(module_id,name,code,setting) VALUES
(8014,'Active','ocn_promotions.promotions',@campaign),
(8015,'Expired','ocn_promotions.promotions',JSON_SET(@campaign,'$.module_id',8015,'$.date_end','2020-03-01')),
(8016,'Elsewhere','ocn_promotions.promotions',JSON_SET(@campaign,'$.module_id',8016,'$.store_id',7)),
(8017,'Off','ocn_promotions.promotions',JSON_SET(@campaign,'$.module_id',8017,'$.status',0)),
(8018,'Future','ocn_promotions.promotions',JSON_SET(@campaign,'$.module_id',8018,'$.date_start','2098-01-01'));
COMMIT;
