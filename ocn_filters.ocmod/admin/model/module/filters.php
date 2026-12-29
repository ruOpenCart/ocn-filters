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
		return ['total' => count($prices), 'groups' => array_column($facets['groups'], 'key')];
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
