<?php
namespace Opencart\Admin\Model\Extension\OcnFilters\Module;

use OcnFilters\Collections;
require_once __DIR__ . '/landing.php';
require_once DIR_EXTENSION . 'ocn_filters/system/library/selection.php';
require_once DIR_EXTENSION . 'ocn_filters/catalog/model/module/filters.php';
require_once DIR_CATALOG . 'model/catalog/product.php';

final class Diagnostics extends Landing {
	use \OcnFilters\Selection;

	public function inspect(int $store, string $id): array {
		$pages = $this->pages($store);
		if ($id === '') return $this->catalog($store) + ['ids'=>array_keys($pages)];
		if (!isset($pages[$id])) throw new \InvalidArgumentException('error_conflict');
		$page = $pages[$id];
		// Isolate the guest configuration and avoid reading stale product caches.
		$this->load->model('extension/ocn_filters/module/filters');
		$registry = clone $this->registry;
		$registry->set('config',clone $this->config);
		$registry->set('cache',new class {
			public function get($key) { return null; }
			public function set($key,$value) {}
		});
		$this->registry = $registry;
		foreach (array_unique([0,$store]) as $shop) {
			foreach (['config','module_filters'] as $code) {
				foreach ($this->model_setting_setting->getSetting($code,$shop) as $k=>$v) $this->config->set($k,$v);
			}
		}
		foreach ($this->model_extension_ocn_filters_module_filters->profiles($store) as $scope=>$profile) {
			$this->config->set("ocfp{$store}_$scope",$profile);
		}
		$this->config->set('config_store_id',$store);
		$this->config->set('config_language_id',$page['language']);
		$category = (int)$page['category'];
		$language = (int)$page['language'];
		$p = DB_PREFIX;
		$issues = [];
		$label = $page['slug'] . " · #$category";
		if (!$this->db->query("SELECT 1 FROM {$p}category c JOIN {$p}category_to_store s USING(category_id)
			JOIN {$p}category_description d USING(category_id) JOIN {$p}language l USING(language_id)
			WHERE c.category_id=$category AND s.store_id=$store AND c.status=1 AND l.language_id=$language AND l.status=1")->num_rows) {
			return ['rows'=>[['batch_missing',$label]]];
		}
		foreach (['title','h1'] as $field) {
			foreach ($pages as $other=>$entry) {
				if ($other != $id && $entry['language']===$language && oc_strtolower(trim($entry[$field]))===oc_strtolower(trim($page[$field]))) {
					$issues['batch_duplicate'][] = $field . ' (' . $entry['slug'] . ')';
					break;
				}
			}
		}
		$query = ['filter_category_id'=>$category];
		$enabled = $this->options('product/category',$query,true);
		$selected = $this->selection($enabled,$page['filters']);
		$actual = Collections::query($selected);
		foreach ($page['filters'] as $k=>$v) if (($actual[$k] ?? null) !== $v) $issues['batch_missing'][] = "$k=$v";
		$tax = new \Opencart\System\Library\Cart\Tax($registry);
		$address = [(int)$this->config->get('config_country_id'),(int)$this->config->get('config_zone_id')];
		$tax->setStoreAddress(...$address);
		if ($this->config->get('config_tax_default')==='shipping') $tax->setShippingAddress(...$address);
		if ($this->config->get('config_tax_default')==='payment') $tax->setPaymentAddress(...$address);
		$currency = new \Opencart\System\Library\Cart\Currency($registry);
		$products = new \Opencart\Catalog\Model\Catalog\Product($registry);
		$model = new \Opencart\Catalog\Model\Extension\OcnFilters\Module\Filters($registry);
		$prices = $deals = [];
		$start = 0;
		do {
			$items = $products->getProducts($query + ['start'=>$start,'limit'=>1600]);
			$start += count($items);
			foreach ($items as $row) {
				$key = (int)$row['product_id'];
				$price = $tax->calculate((float)$row['special'] ?: (float)$row['price'],$row['tax_class_id'],$this->config->get('config_tax'));
				$prices[$key] = (float)$currency->format($price,$this->config->get('config_currency'),0,false);
				if ($enabled['offers'] && (float)$row['special']>0) $deals[$key] = true;
			}
		} while (count($items)===1600);
		$facets = $model->facets($prices,$selected,$enabled,$deals,$store);
		foreach ($facets['groups'] as $group) {
			foreach ($group['values'] as $v) {
				if ($v['selected'] && $v['name']==='#' . $v['id']) $issues['batch_missing'][] = $group['key'] . '=' . $v['id'];
			}
		}
		if (!$facets['ids']) $issues['batch_empty'] = [];
		$rows = [];
		$ids = $facets['ids'] ?: array_keys($prices);
		$sample = count($facets['ids']) . '/' . count($prices) . ' · ID ' . implode(', ',array_slice($ids,0,10)) . (count($ids)>10 ? '…' : '');
		foreach ($issues ?: ['batch_ok'=>[]] as $status=>$values) {
			$rows[] = [$status,implode(' · ',array_filter([$label,implode(', ',$values),$sample]))];
		}
		return ['rows'=>$rows];
	}

	private function catalog(int $store): array {
		$p = DB_PREFIX;
		$rows = [];
		$lost = $this->db->query("SELECT pf.product_id,pf.filter_id,c.category_id FROM {$p}product_filter pf
			JOIN {$p}product_to_store s ON s.product_id=pf.product_id AND s.store_id=$store
			LEFT JOIN {$p}filter f ON f.filter_id=pf.filter_id
			LEFT JOIN {$p}product_to_category c ON c.product_id=pf.product_id
			WHERE f.filter_id IS NULL ORDER BY pf.product_id LIMIT 51")->rows;
		foreach (array_slice($lost,0,50) as $row) {
			$rows[] = ['batch_missing','#' . $row['category_id'] . ' · ID ' . $row['product_id'] . ' → ' . $row['filter_id']];
		}
		if (count($lost)>50) $rows[] = ['batch_more','50'];
		// Optional indexes are maintained synchronously. Look for a prolonged DDL
		// operation before touching either table, which may be metadata-locked.
		$busy = false;
		foreach ($this->db->query('SHOW FULL PROCESSLIST')->rows as $job) {
			if (($job['db'] ?? '') !== DB_DATABASE || (int)$job['Time']<60) continue;
			if (!preg_match('/^\s*ALTER\s+TABLE\s+[' . chr(96) . ']?' . preg_quote($p,'/') . '(product_option(?:_value)?)\b/i',$job['Info'] ?? '',$m)) continue;
			if (!preg_match('/\bocf_(product|value)\b/i',$job['Info'])) continue;
			$rows[] = ['batch_busy',$m[1] . ' · ' . (int)$job['Time'] . ' s'];
			$busy = true;
		}
		if (!$busy) $rows[] = ['batch_index',''];
		return ['rows'=>$rows,'busy'=>$busy];
	}
}
