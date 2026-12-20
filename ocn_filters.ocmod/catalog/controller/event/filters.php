<?php
namespace Opencart\Catalog\Controller\Extension\OcnFilters\Event;

class Filters extends \Opencart\System\Engine\Controller {
	private const BATCH = 500;

	private function assigned(string $route, array $query): bool {
		if (!$this->config->get('module_filters_status') || !isset($query['start'], $query['limit'], $query['sort'], $query['order'])) {
			return false;
		}

		$layout = 0;
		if ($route === 'product/category' && isset($query['filter_filter'])) {
			$path = explode('_', (string)($this->request->get['path'] ?? ''));
			$id = (int)end($path);
			if (!$id || $id !== (int)$query['filter_category_id']) {
				return false;
			}
			$this->load->model('catalog/category');
			$layout = $this->model_catalog_category->getLayoutId($id);
		} elseif ($route !== 'product/search' || !isset($query['filter_search'])) {
			return false;
		}

		$this->load->model('design/layout');
		$layout = $layout ?: $this->model_design_layout->getLayout($route) ?: $this->config->get('config_layout_id');
		return (bool)$this->db->query("SELECT 1 FROM " . DB_PREFIX . "layout_module WHERE layout_id = " . (int)$layout . " AND code = 'ocn_filters.filters' LIMIT 1")->num_rows;
	}

	private function selection(array $enabled): array {
		$result = [];
		$get = $this->request->get;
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
		foreach ($get as $param => $values) {
			if (!preg_match('/^ocf_(brand|[oa][1-9]\d{0,9})$/D', $param, $m)) {
				continue;
			}
			$key = $m[1];
			$type = ['b' => 'brand', 'a' => 'attributes', 'o' => 'options'][$key[0]];
			if (!$enabled[$type]) {
				continue;
			}
			$pattern = $type === 'attributes' ? '/^[a-f0-9]{16}$/D' : '/^[1-9]\d{0,9}$/D';
			foreach (is_array($values) ? $values : explode(',', $values) as $value) {
				if (is_string($value) && preg_match($pattern, $value) && !in_array($value, $result[$key] ?? [], true)) {
					$result[$key][] = $value;
				}
			}
		}
		return $result;
	}

	// Reuse the exact product source (including OCN Search and native filters).
	// Keep only ids, prices and batch offsets between reads of a large listing.
	public function products(string &$route, array &$args, array &$output): void {
		$query = $args[0] ?? [];
		$page = $this->request->get['route'] ?? '';
		if ($this->config->get('ocf_listing') !== '' || !$this->assigned($page, $query)) {
			return;
		}
		$this->config->set('ocf_listing', []);
		$enabled = [];
		foreach (['price', 'stock', 'brand', 'options', 'attributes', 'counts'] as $key) {
			$enabled[$key] = (bool)($this->config->get('module_filters_' . $key) ?? true);
		}
		$enabled['price'] = $enabled['price'] && ($this->customer->isLogged() || !$this->config->get('config_customer_price'));
		$selection = $this->selection($enabled);
		$currency = $this->session->data['currency'];
		$prices = $offsets = [];
		$complete = !$query['start'] && count($output) < $query['limit'];
		$batch = $query;
		$batch['limit'] = self::BATCH;
		$batch['start'] = 0;
		do {
			$rows = $complete ? $output : $this->model_catalog_product->getProducts($batch);
			foreach ($rows as $row) {
				$id = (int)$row['product_id'];
				$price = (float)$row['special'] ?: (float)$row['price'];
				$price = $this->tax->calculate($price, $row['tax_class_id'], $this->config->get('config_tax'));
				$prices[$id] = (float)$this->currency->format($price, $currency, 0, false);
				$offsets[$id] = $batch['start'];
			}
			$batch['start'] += self::BATCH;
		} while (!$complete && count($rows) === self::BATCH);

		$this->load->model('extension/ocn_filters/module/filters');
		$facets = $this->model_extension_ocn_filters_module_filters->facets($prices, $selection, $enabled);
		if ($selection) {
			$wanted = array_slice($facets['ids'], max(0, $query['start']), max(1, $query['limit']));
			$found = [];
			foreach (array_unique(array_intersect_key($offsets, array_flip($wanted))) as $offset) {
				$batch['start'] = $offset;
				foreach ($complete ? $output : $this->model_catalog_product->getProducts($batch) as $row) {
					if (in_array((int)$row['product_id'], $wanted, true)) {
						$found[$row['product_id']] = $row;
					}
				}
			}
			$output = array_values($found);
		}
		$this->config->set('ocf_listing', compact('facets', 'selection', 'enabled', 'query', 'currency', 'page'));
	}

	public function total(string &$route, array &$args, int &$output): void {
		$state = $this->config->get('ocf_listing');
		if (!empty($state['selection']) && ($args[0] ?? []) == $state['query']) {
			$output = count($state['facets']['ids']);
		}
	}

	public function links(string &$route, array &$data): void {
		$state = $this->config->get('ocf_listing');
		if (empty($state['selection'])) {
			return;
		}
		$params = [];
		foreach ($state['selection'] as $key => $values) {
			$params['ocf_' . $key] = is_array($values) ? implode(',', $values) : $values;
		}
		$append = static fn(string $url): string => $url . (str_contains($url, '?') ? '&amp;' : '?') . http_build_query($params, '', '&amp;');
		foreach (['sorts', 'limits'] as $field) {
			foreach ($data[$field] ?? [] as $i => $entry) {
				$data[$field][$i]['href'] = $append($entry['href']);
			}
		}
		$data['pagination'] = preg_replace_callback('/href="([^"]+)"/', static fn($m) => 'href="' . $append($m[1]) . '"', $data['pagination'] ?? '');
	}
}
