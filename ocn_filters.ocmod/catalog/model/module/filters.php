<?php
namespace Opencart\Catalog\Model\Extension\OcnFilters\Module;

class Filters extends \Opencart\System\Engine\Model {
	/**
	 * The catalog supplies product IDs in listing order and prices in the display currency.
	 * Keep only a batch of product memberships in memory, even on large categories.
	 */
	public function facets(array $products, array $selected, array $enabled): array {
		$groups = [];
		$filters = [];
		$ids = [];
		$stock_count = 0;
		$min = !empty($enabled['price']) ? ($selected['min'] ?? null) : null;
		$max = !empty($enabled['price']) ? ($selected['max'] ?? null) : null;
		$stock_only = !empty($enabled['stock']) && !empty($selected['stock']);

		foreach ($selected as $key => $values) {
			if (!is_array($values) || !$values) {
				continue;
			}

			if (($key === 'brand' && !empty($enabled['brand']))
				|| (preg_match('/^o[1-9]\d*$/D', $key) && !empty($enabled['options']))
				|| (preg_match('/^a[1-9]\d*$/D', $key) && !empty($enabled['attributes']))) {
				$filters[$key] = array_fill_keys($values, true);
			}
		}

		foreach (array_chunk($products, 500, true) as $batch) {
			$members = [];
			$stock = [];
			$in = implode(',', array_map('intval', array_keys($batch)));
			$this->collect($in, $enabled, $groups, $members, $stock);

			foreach ($batch as $id => $price) {
				if (($min !== null && $price < $min) || ($max !== null && $price > $max)) {
					continue;
				}

				// One unmet group still contributes to its own counts. Two unmet groups
				// cannot contribute anywhere, even when one of them is removed.
				$miss = null;
				$values = $members[$id] ?? [];

				foreach ($filters as $key => $wanted) {
					if (!array_intersect_key($values[$key] ?? [], $wanted)) {
						if ($miss !== null) {
							continue 2;
						}

						$miss = $key;
					}
				}

				if ($miss === null && !empty($stock[$id])) {
					$stock_count++;
				}

				if ($stock_only && empty($stock[$id])) {
					continue;
				}

				if ($miss === null) {
					$ids[] = (int)$id;
				}

				foreach ($values as $key => $matches) {
					if ($miss === null || $miss === $key) {
						foreach ($matches as $value => $_) {
							$groups[$key]['values'][$value]['count']++;
						}
					}
				}
			}
		}

		// Keep stale choices removable even after the last matching product disappeared.
		foreach ($filters as $key => $wanted) {
			foreach ($wanted as $value => $_) {
				$this->register($groups, $key, '', (string)$value, '#' . $value);
				$groups[$key]['values'][$value]['selected'] = true;
			}
		}

		foreach ($groups as &$group) {
			$group['values'] = array_values($group['values']);
			usort($group['values'], static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		}
		unset($group);

		return [
			'ids'         => $ids,
			'groups'      => array_values($groups),
			'stock_count' => $stock_count,
			'min'         => $products && !empty($enabled['price']) ? (float)min($products) : 0.0,
			'max'         => $products && !empty($enabled['price']) ? (float)max($products) : 0.0
		];
	}

	private function register(array &$groups, string $key, string $title, string $id, string $name): void {
		$groups[$key] ??= ['key' => $key, 'name' => $title, 'values' => []];
		$groups[$key]['values'][$id] ??= ['id' => $id, 'name' => $name, 'count' => 0, 'selected' => false];
	}

	private function text(string $value): string {
		$value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
	}

	private function collect(string $in, array $enabled, array &$groups, array &$members, array &$stock): void {
		$language = (int)$this->config->get('config_language_id');
		$store = (int)$this->config->get('config_store_id');
		$variants = [];

		if (!empty($enabled['brand']) || !empty($enabled['stock']) || !empty($enabled['options'])) {
			$query = $this->db->query("SELECT p.product_id, p.quantity, p.minimum, p.variant, p.`override`, m.manufacturer_id, m.name
				FROM `" . DB_PREFIX . "product` p
				LEFT JOIN `" . DB_PREFIX . "manufacturer_to_store` ms ON ms.manufacturer_id = p.manufacturer_id AND ms.store_id = " . $store . "
				LEFT JOIN `" . DB_PREFIX . "manufacturer` m ON m.manufacturer_id = ms.manufacturer_id
				WHERE p.product_id IN (" . $in . ")");

			foreach ($query->rows as $row) {
				$id = (int)$row['product_id'];
				$stock[$id] = (int)$row['quantity'] >= max(1, (int)$row['minimum']);

				if (!empty($row['override'])) {
					$overrides = json_decode($row['override'], true)['variant'] ?? [];
					$variant = json_decode($row['variant'] ?? '', true) ?? [];

					foreach ($overrides as $option => $fixed) {
						if ($fixed) {
							$variants[$id][$option] = (array)($variant[$option] ?? []);
						}
					}
				}

				if (!empty($enabled['brand']) && !empty($row['manufacturer_id'])) {
					$value = (string)$row['manufacturer_id'];
					$this->register($groups, 'brand', '', $value, $this->text($row['name']));
					$members[$id]['brand'][$value] = true;
				}
			}
		}

		if (!empty($enabled['options']) || !empty($enabled['stock'])) {
			// Keep required options with no available values in the result (LEFT JOIN).
			$query = $this->db->query("SELECT p.product_id, po.product_option_id, po.option_id, po.required, od.name AS title,
					pv.product_option_value_id, pv.option_value_id, vd.name
				FROM `" . DB_PREFIX . "product` p
				JOIN `" . DB_PREFIX . "product_option` po ON po.product_id = IF(p.master_id, p.master_id, p.product_id)
				JOIN `" . DB_PREFIX . "option` o ON o.option_id = po.option_id AND o.type IN ('select','radio','checkbox')
				JOIN `" . DB_PREFIX . "option_description` od ON od.option_id = po.option_id AND od.language_id = " . $language . "
				LEFT JOIN `" . DB_PREFIX . "product_option_value` pv ON pv.product_option_id = po.product_option_id
					AND pv.product_id = po.product_id AND (pv.subtract = 0 OR pv.quantity >= GREATEST(1, p.minimum))
				LEFT JOIN `" . DB_PREFIX . "option_value_description` vd ON vd.option_value_id = pv.option_value_id
					AND vd.option_id = po.option_id AND vd.language_id = " . $language . "
				WHERE p.product_id IN (" . $in . ") ORDER BY o.sort_order, po.option_id");

			$required = [];

			foreach ($query->rows as $row) {
				$id = (int)$row['product_id'];
				$option = (int)$row['product_option_id'];
				$fixed = $variants[$id][$option] ?? null;

				if ($row['required']) {
					$required[$id][$option] ??= false;
				}

				if (!$row['option_value_id'] || $row['name'] === null || ($fixed !== null && !in_array($row['product_option_value_id'], $fixed))) {
					continue;
				}

				if ($row['required']) {
					$required[$id][$option] = true;
				}

				if (!empty($enabled['options'])) {
					$key = 'o' . $row['option_id'];
					$value = (string)$row['option_value_id'];
					$this->register($groups, $key, $this->text($row['title']), $value, $this->text($row['name']));
					$members[$id][$key][$value] = true;
				}
			}

			foreach ($required as $id => $options) {
				if (in_array(false, $options, true)) {
					$stock[$id] = false;
				}
			}
		}

		if (!empty($enabled['attributes'])) {
			$query = $this->db->query("SELECT pa.product_id, pa.attribute_id, ad.name, pa.text
				FROM `" . DB_PREFIX . "product_attribute` pa
				JOIN `" . DB_PREFIX . "attribute_description` ad ON ad.attribute_id = pa.attribute_id AND ad.language_id = pa.language_id
				WHERE pa.language_id = " . $language . " AND pa.product_id IN (" . $in . ") ORDER BY pa.attribute_id");

			foreach ($query->rows as $row) {
				$name = $this->text($row['text']);

				if ($name !== '') {
					$key = 'a' . $row['attribute_id'];
					$value = substr(hash('sha256', mb_strtolower($name, 'UTF-8')), 0, 16);
					$this->register($groups, $key, $this->text($row['name']), $value, $name);
					$members[(int)$row['product_id']][$key][$value] = true;
				}
			}
		}
	}
}
