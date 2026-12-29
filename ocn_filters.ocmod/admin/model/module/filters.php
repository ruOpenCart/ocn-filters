<?php
namespace Opencart\Admin\Model\Extension\OcnFilters\Module;

use OcnFilters\Rules;
require_once dirname(__DIR__, 3) . '/system/library/rules.php';

class Filters extends \Opencart\System\Engine\Model {
	public function profiles(int $store): array {
		$prefix = 'ocfp' . $store . '_';
		$profiles = [];
		$rows = $this->db->query("SELECT `code`, `value` FROM `" . DB_PREFIX . "setting`
			WHERE store_id = " . $store . " AND LEFT(code, " . strlen($prefix) . ") = '" . $prefix . "' AND `key` = code")->rows;
		foreach ($rows as $row) {
			$profiles[substr($row['code'], strlen($prefix))] = json_decode($row['value'], true, 8, JSON_THROW_ON_ERROR);
		}
		return $profiles;
	}

	public function validDependencies(array $profiles): bool {
		$rules = $categories = $paths = [];
		foreach ($profiles as $scope=>$fields) {
			foreach ($fields as $key=>$value) {
				if (!str_ends_with($key,'.requires')) continue;
				$rules[$scope][explode('.',$key)[0]] = $value;
				if ($scope[0] === 'c') $categories[$scope] = (int)substr($scope,1);
			}
		}
		if ($categories) {
			$ids = implode(',', $categories);
			foreach ($this->db->query("SELECT category_id,path_id FROM " . DB_PREFIX . "category_path WHERE category_id IN ($ids) ORDER BY level")->rows as $row) {
				$paths['c'.$row['category_id']][] = 'c'.$row['path_id'];
			}
		}
		foreach ($rules as $scope=>$fields) {
			$parents = [];
			foreach ($paths[$scope] ?? [$scope] as $id) $parents = ($rules[$id] ?? []) + $parents;
			if (Rules::dependencyOrder(array_keys($parents),$parents) === null) return false;
		}
		return true;
	}

	public function scopes(int $store): array {
		$ids = $this->db->query("SELECT category_id FROM `" . DB_PREFIX . "category_to_store` WHERE store_id = " . $store)->rows;
		$scopes = ['search', 'manufacturer', 'special'];
		foreach ($ids as $row) $scopes[] = 'c' . $row['category_id'];
		return $scopes;
	}

	// Only published products assigned directly to this category, as in the core category listing.
	public function preview(int $store, int $category, int $customer_group): array {
		require_once DIR_EXTENSION . 'ocn_filters/catalog/model/module/filters.php';
		$model = new \Opencart\Catalog\Model\Extension\OcnFilters\Module\Filters($this->registry);
		$language = (int)$this->config->get('config_language_id');
		$rows = $this->db->query("SELECT p.product_id, p.price, EXISTS(SELECT 1 FROM `" . DB_PREFIX . "product_discount` d
			WHERE d.product_id=p.product_id AND d.customer_group_id=" . $customer_group . " AND d.quantity=1 AND d.special=1
			AND (d.date_start='0000-00-00' OR d.date_start<NOW()) AND (d.date_end='0000-00-00' OR d.date_end>NOW())) AS deal
			FROM `" . DB_PREFIX . "product_to_category` c
			JOIN `" . DB_PREFIX . "product` p ON p.product_id=c.product_id AND p.status=1 AND p.date_available<=NOW()
			JOIN `" . DB_PREFIX . "product_to_store` s ON s.product_id=p.product_id AND s.store_id=" . $store . "
			JOIN `" . DB_PREFIX . "product_description` pd ON pd.product_id=p.product_id AND pd.language_id=" . $language . "
			WHERE c.category_id=" . $category . " ORDER BY p.sort_order,p.product_id")->rows;
		$prices = array_column($rows, 'price', 'product_id');
		$deals = array_filter(array_column($rows, 'deal', 'product_id'));
		$enabled = array_fill_keys(['native','options','attributes','stock','brand','offers',...Rules::EXTRA], true);
		$enabled['parent'] = $category;
		$enabled['variants'] = true;
		$facets = $model->facets($prices, [], $enabled, $deals, $store);
		$examples = [];
		foreach ($facets['groups'] as $group) {
			$examples[$group['key']] = array_slice(array_column($group['values'],'name'),0,3);
		}
		return ['total' => count($prices), 'groups' => array_column($facets['groups'], 'key'), 'examples'=>$examples];
	}

	public function review(int $store, array $changes, array $profiles): array {
		$p = DB_PREFIX;
		$examples = $samples = $seen = [];
		foreach ($changes as $scope => $groups) {
			$scopes = [$scope];
			if ($scope[0] === 'c') {
				$path = $this->db->query("SELECT path_id FROM {$p}category_path WHERE category_id=" . (int)substr($scope,1) . " ORDER BY level")->rows;
				$scopes = array_map(static fn($row) => 'c' . $row['path_id'], $path);
			}
			foreach (array_keys($groups) as $key) {
				$rule = [];
				foreach ($scopes as $id) {
					foreach (Rules::FIELDS as $field) {
						if (isset($profiles[$id][$key . '.' . $field])) $rule[$field] = $profiles[$id][$key . '.' . $field];
					}
				}
				$hash = $key . json_encode($rule);
				if (isset($seen[$hash])) continue;
				$seen[$hash] = true;
				$attribute = (int)substr($key,1);
				$samples[$key] ??= $this->db->query("SELECT DISTINCT a.text FROM {$p}product_attribute a
					JOIN {$p}product_to_store s ON s.product_id=a.product_id AND s.store_id=$store
					WHERE a.attribute_id=$attribute ORDER BY a.text LIMIT 501")->rows;
				$ok = $bad = [];
				foreach (array_slice($samples[$key],0,500) as $row) {
					[$parts, $issues] = Rules::parse($row['text'], $rule);
					$line = mb_substr(Rules::text($row['text']),0,80) . ' → ' . mb_substr(implode(' · ',array_column($parts,0)),0,120);
					if ($issues) $bad[] = $line . ' ⚠ ' . mb_substr(implode(', ',$issues),0,80);
					else $ok[] = $line;
				}
				$examples[] = $scope . ' / ' . $key . ' (⚠ ' . count($bad) . (count($samples[$key]) > 500 ? ', 500+' : '') . ")\n"
					. implode("\n",array_merge(array_slice($bad,0,5),array_slice($ok,0,3)));
			}
		}
		return $examples;
	}

	public function choices(int $store, string $key, array $rule): array {
		$p = DB_PREFIX;
		$lang = (int)$this->config->get('config_language_id');
		$id = (int)substr($key, 1);
		$sql = match (true) {
			$key === 'brand' => "SELECT m.manufacturer_id AS id,m.name FROM {$p}manufacturer m JOIN {$p}manufacturer_to_store s ON m.manufacturer_id=s.manufacturer_id WHERE s.store_id=$store",
			$key === 'category' => "SELECT d.category_id AS id,d.name FROM {$p}category_description d JOIN {$p}category_to_store s ON d.category_id=s.category_id WHERE d.language_id=$lang AND s.store_id=$store",
			$key === 'warehouse' => "SELECT stock_status_id AS id,name FROM {$p}stock_status WHERE language_id=$lang",
			$key === 'tag' => "SELECT DISTINCT 0 AS id,d.tag AS name FROM {$p}product_description d JOIN {$p}product_to_store s ON d.product_id=s.product_id WHERE d.language_id=$lang AND s.store_id=$store AND d.tag<>''",
			(bool)preg_match('/^o[1-9][0-9]{0,9}$/D', $key) => "SELECT option_value_id AS id,name FROM {$p}option_value_description WHERE option_id=$id AND language_id=$lang",
			(bool)preg_match('/^f[1-9][0-9]{0,9}$/D', $key) => "SELECT d.filter_id AS id,d.name FROM {$p}filter_description d JOIN {$p}filter f ON f.filter_id=d.filter_id WHERE f.filter_group_id=$id AND d.language_id=$lang",
			(bool)preg_match('/^a[1-9][0-9]{0,9}$/D', $key) => "SELECT DISTINCT 0 AS id,a.text AS name FROM {$p}product_attribute a JOIN {$p}product_to_store s ON a.product_id=s.product_id WHERE a.attribute_id=$id AND a.language_id=$lang AND s.store_id=$store",
			default => ''
		};
		$rows = $sql ? $this->db->query($sql . ' ORDER BY name,id LIMIT 501')->rows : [];
		$list = [];
		if ($key === 'rating') foreach (range(1,5) as $i) $list[$i] = "$i ★";
		if (in_array($key, ['fresh','reviews','deal'], true)) $list[1] = $this->language->get('entry_' . ($key === 'deal' ? 'offers' : $key));
		foreach ($rows as $row) {
			if ($row['id']) {
				$list[$row['id']] = Rules::text($row['name']);
				continue;
			}
			$parts = $key === 'tag' ? array_map([Rules::class,'text'], explode(',', $row['name'])) :
				array_column(Rules::parse($row['name'], $rule)[0], 0);
			foreach ($parts as $name) {
				if ($name !== '') $list[substr(hash('sha256', mb_strtolower($name, 'UTF-8')), 0, 16)] = $name;
				if (count($list) > 500) break 2;
			}
		}
		natcasesort($list);
		$values = [];
		foreach (array_slice($list, 0, 500, true) as $value => $name) $values[] = ['id'=>(string)$value,'name'=>$name];
		return ['values'=>$values,'limited'=>count($list)>500 || count($rows)>500];
	}

	public function groups(): array {
		$groups = [];
		foreach (['o' => 'option', 'a' => 'attribute', 'f' => 'filter_group'] as $prefix => $name) {
			$sql = "SELECT `" . $name . "_id` AS id, name FROM `" . DB_PREFIX . $name . "_description`
				WHERE language_id = " . (int)$this->config->get('config_language_id') . " ORDER BY name, id";
			foreach ($this->db->query($sql)->rows as $row) {
				$groups[$prefix . $row['id']] = $row['name'];
			}
		}
		return $groups;
	}
}
