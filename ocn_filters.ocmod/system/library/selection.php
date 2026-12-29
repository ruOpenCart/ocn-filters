<?php
namespace OcnFilters;

// Diagnostics and the storefront must resolve inheritance and selected values identically.
trait Selection {
	private function selection(array $enabled, ?array $params = null): array {
		$result = [];
		$get = $params ?? $this->request->get;
		foreach (['min', 'max'] as $field) {
			$value = $get['ocf_' . $field] ?? '';
			if ($enabled['price'] && is_string($value) && preg_match('/^\d{1,14}([.,]\d{1,8})?$/D', $value)) {
				$result[$field] = (float)str_replace(',', '.', $value);
			}
		}
		if (isset($result['min'], $result['max']) && $result['min'] > $result['max']) {
			[$result['min'], $result['max']] = [$result['max'], $result['min']];
		}
		if ($enabled['stock'] && ($get['ocf_stock'] ?? '') === '1') {
			$result['stock'] = 1;
		}
		$display = $enabled['display'];
		foreach (Rules::MEASURES as $key) {
			if ($enabled[$key]) $display[$key] ??= [];
		}
		foreach ($display as $key => $rule) {
			if (!Rules::range($key, $rule) || !$enabled[$key[0] === 'a' ? 'attributes' : $key] || ($rule['visible'] ?? '') === '0') continue;
			$from = $key . '_from';
			$to = $key . '_to';
			foreach ([$from,$to] as $field) {
				$value = $get['ocf_' . $field] ?? '';
				if (is_string($value) && preg_match('/^-?\d{1,14}([.,]\d{1,8})?$/D',$value)) {
					$result[$field] = Rules::decimal((float)str_replace(',', '.', $value));
				}
			}
			if (isset($result[$from],$result[$to]) && $result[$from] > $result[$to]) {
				[$result[$from],$result[$to]] = [$result[$to],$result[$from]];
			}
		}
		foreach ($get as $param => $values) {
			if (!preg_match('/^ocf_(brand|deal|category|warehouse|fresh|rating|reviews|tag|[foa][1-9]\d{0,9})$/D', $param, $m)) {
				continue;
			}
			$key = $m[1];
			$rule = $display[$key] ?? [];
			if (Rules::range($key, $rule)) continue;
			$type = in_array($key, Rules::EXTRA, true) ? $key : ['d' => 'offers', 'f' => 'native', 'b' => 'brand', 'a' => 'attributes', 'o' => 'options'][$key[0]];
			if (!$enabled[$type]) {
				continue;
			}
			$pattern = match ($type) {
				'rating' => '/^[1-5]$/D',
				'fresh','reviews','offers' => '/^1$/D',
				'tag','attributes' => '/^[a-f0-9]{16}$/D',
				default => '/^[1-9]\d{0,9}$/D'
			};
			foreach (is_array($values) ? $values : explode(',', $values) as $value) {
				if (is_string($value) && preg_match($pattern, $value) && !in_array($value, $result[$key] ?? [], true)) {
					$result[$key][] = $value;
					if (($rule['mode'] ?? '') === 'single') break;
				}
			}
		}
		foreach ($display as $group => $properties) {
			if (($properties['visible'] ?? '1') === '0') unset($result[$group]);
		}
		return $result;
	}

	private function options(string $page, array $query, bool $guest = false): array {
		$enabled = [];
		foreach (array_merge(Rules::EXTRA, ['price', 'stock', 'brand', 'options', 'attributes', 'counts', 'native', 'offers']) as $key) {
			$setting = 'module_filters_' . $key;
			$enabled[$key] = $this->config->has($setting) ? (bool)$this->config->get($setting) : !in_array($key, ['native', 'offers', ...Rules::EXTRA], true);
		}
		$store = (int)$this->config->get('config_store_id');
		$profiles = !$store ? (array)$this->config->get('module_filters_profiles') : [];
		if ($page === 'product/category') {
			$path = $this->db->query("SELECT path_id FROM " . DB_PREFIX . "category_path WHERE category_id = " . (int)$query['filter_category_id'] . " ORDER BY level")->rows;
			$scopes = array_map(static fn($row) => 'c' . $row['path_id'], $path);
		} else {
			$scopes = [match ($page) {
				'product/search' => 'search',
				'product/special', 'extension/ocn_promotions/module/promotions.info' => 'special',
				default => 'manufacturer'
			}];
		}
		$display = [];
		foreach ($scopes as $scope) {
			$profile = $this->config->get('ocfp' . $store . '_' . $scope);
			foreach (is_array($profile) ? $profile : ($profiles[$scope] ?? []) as $key => $value) {
				if (str_contains($key, '.')) {
					[$group, $property] = explode('.', $key, 2);
					$display[$group][$property] = $value;
				} else {
					$enabled[$key] = (bool)$value;
				}
			}
		}
		$enabled['price'] = $enabled['price'] && ((!$guest && $this->customer->isLogged()) || !$this->config->get('config_customer_price'));
		$enabled['display'] = $display;
		$enabled['variants'] = true;
		$enabled['parent'] = $page === 'product/category' ? (int)$query['filter_category_id'] : 0;
		return $enabled;
	}
}
