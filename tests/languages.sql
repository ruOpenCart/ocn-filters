-- Second storefront language for the three disposable integration.sql shops.
-- Install ru-ru in catalog/language on stock shops first. RE already has en-gb.
SET NAMES utf8mb4;
CREATE TEMPORARY TABLE guard_lang(n INT CHECK(n=1));
INSERT INTO guard_lang SELECT COUNT(*) FROM oc_language WHERE @ocf_disposable=1;
START TRANSACTION;
SET @src=(SELECT language_id FROM oc_language);
SET @dst=3-@src;
INSERT INTO oc_language(language_id,name,code,locale,extension,sort_order,status)
VALUES(@dst,IF(@dst=1,'English','Русский'),IF(@dst=1,'en-gb','ru-ru'),IF(@dst=1,'en-gb,en','ru-ru,ru'),'',2,1);
INSERT INTO oc_category_description SELECT category_id,@dst,name,description,meta_title,meta_description,meta_keyword FROM oc_category_description WHERE category_id>=8001;
INSERT INTO oc_product_description SELECT product_id,@dst,name,description,tag,meta_title,meta_description,meta_keyword FROM oc_product_description WHERE product_id>=10001;
INSERT INTO oc_attribute_description SELECT attribute_id,@dst,name FROM oc_attribute_description WHERE attribute_id>=805;
INSERT INTO oc_product_attribute SELECT product_id,attribute_id,@dst,text FROM oc_product_attribute WHERE product_id>=10001;
INSERT INTO oc_option_description SELECT option_id,@dst,name FROM oc_option_description WHERE option_id>=804;
INSERT INTO oc_option_value_description SELECT option_value_id,@dst,option_id,name FROM oc_option_value_description WHERE option_value_id>=8201;
INSERT INTO oc_filter_group_description SELECT filter_group_id,@dst,name FROM oc_filter_group_description WHERE filter_group_id>=801;
INSERT INTO oc_filter_description SELECT filter_id,@dst,name FROM oc_filter_description WHERE filter_id>=811;
COMMIT;
