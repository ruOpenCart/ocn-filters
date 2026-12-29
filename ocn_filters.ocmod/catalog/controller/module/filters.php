<?php
namespace Opencart\Catalog\Controller\Extension\OcnFilters\Module;

use OcnFilters\Rules;
use Opencart\Catalog\Controller\Extension\OcnFilters\Event\Filters as ListingEvent;
require_once dirname(__DIR__) . '/event/filters.php';
require_once dirname(__DIR__, 3) . '/system/library/rules.php';

class Filters extends \Opencart\System\Engine\Controller {
	// Replay only a server-generated source from this session, never a client-supplied model query.
	public function preview(): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: private, no-store');
		$this->response->setOutput('{}');
		$key = $this->request->get['source'] ?? '';
		$source = is_string($key) ? ($this->session->data['ocf_sources'][$key] ?? null) : null;
		if (!$source || $source['store'] !== (int)$this->config->get('config_store_id')
			|| $source['language'] !== (int)$this->config->get('config_language_id')) return;

		$this->request->get = $source['params'] + array_filter($this->request->get,
			static fn($name) => str_starts_with($name, 'ocf_'), ARRAY_FILTER_USE_KEY);
		$this->request->get['route'] = $source['page'];
		$this->config->set('ocf_preview', true);
		if ($source['page'] === ListingEvent::PROMOTION) {
			(new ListingEvent($this->registry))->promotion();
		} else {
			$this->load->model('catalog/product');
			$method = $source['page'] === 'product/special' ? 'getSpecials' : 'getProducts';
			$this->model_catalog_product->{$method}($source['query']);
		}
		$state = $this->config->get('ocf_listing');
		if (!$state) return;
		$this->timing();
		$counts = ['ocf_stock:1' => $state['facets']['stock_count']];
		foreach ($state['facets']['groups'] as $group) {
			foreach ($group['values'] as $value) {
				$counts['ocf_' . $group['key'] . '[]:' . $value['id']] = $value['count'];
			}
		}
		$this->response->setOutput(json_encode(['total' => count($state['facets']['ids']), 'counts' => $counts, 'bins' => $state['facets']['bins']]));
	}

	public function index(): string {
		if (($this->request->get['route'] ?? '') === ListingEvent::PROMOTION && !$this->config->get('ocf_listing')) {
			(new ListingEvent($this->registry))->promotion();
		}
		$state = $this->config->get('ocf_listing');
		if (!$state || $this->config->get('ocf_rendered') || (!$state['facets']['ids'] && !$state['selection'])) {
			return '';
		}
		$started = $this->config->get('ocf_durations') ? hrtime(true) : null;
		$this->config->set('ocf_rendered', true);
		$route = 'extension/ocn_filters/module/filters';
		$this->load->language($route, 'ocf');
		$data = $state;
		$data['basic_theme'] = in_array($this->config->get('config_theme'), ['basic', 'default'], true);
		foreach ([...Rules::EXTRA,'counting','loading','days','less','any','deal', 'sale', 'find', 'title', 'compact', 'quick', 'fold', 'unfold', 'lookup', 'no_groups', 'reset_group', 'share', 'copied', 'copy_manually', 'redo', 'undo', 'auto_apply', 'wizard', 'all_groups', 'previous', 'next', 'step', 'histogram', 'price', 'from', 'to', 'stock', 'brand', 'apply', 'clear', 'close', 'found', 'more', 'empty', 'remove'] as $name) {
			$data[$name] = $this->language->get('ocf_text_' . $name);
		}
		$symbol = trim($this->currency->getSymbolLeft($state['currency']) . $this->currency->getSymbolRight($state['currency']));
		$data['currency'] = $symbol ?: $state['currency'];
		$data['total'] = count($state['facets']['ids']);
		$data['params'] = ['language' => $this->config->get('config_language')];
		if ($state['page'] === ListingEvent::PROMOTION) {
			$data['params']['module_id'] = (string)$state['query']['module_id'];
		}
		foreach (['manufacturer_id', 'path', 'filter', 'search', 'tag', 'description', 'category_id', 'sub_category', 'sort', 'order', 'limit'] as $param) {
			$value = $this->request->get[$param] ?? null;
			if (is_string($value)) {
				$data['params'][$param] = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
			}
		}

		$source = [
			'store' => (int)$this->config->get('config_store_id'),
			'language' => (int)$this->config->get('config_language_id'),
			// Match the original OpenCart request encoding for Search's strict comparison.
			'page' => $state['page'], 'params' => array_intersect_key($this->request->get, $data['params']), 'query' => $state['query']
		];
		$key = substr(hash('sha256', json_encode($source)), 0, 24);
		$this->session->data['ocf_sources'] = [$key => $source] + array_slice($this->session->data['ocf_sources'] ?? [], 0, 11, true);
		$data['preview_url'] = $this->url->link($route . '.preview', ['language' => $this->config->get('config_language'), 'source' => $key]);
		$link = function(array $selected) use ($state, $data): string {
			$args = $data['params'];
			foreach ($selected as $key => $values) {
				if ($values !== []) {
					$args['ocf_' . $key] = is_array($values) ? implode(',', $values) : $values;
				}
			}
			return $this->url->link($state['page'], $args);
		};
		$data['reset'] = $link([]);
		$data['landing'] = (bool)$this->config->get('ocf_landing');
		// common/language.save decodes the URL once before parsing its query.
		$return = ['route' => $state['page']] + $data['params'];
		unset($return['language']);
		$page = (int)($this->request->get['page'] ?? 1);
		if ($page > 1) $return['page'] = $page;
		foreach ($state['selection'] as $key => $values) {
			$return['ocf_' . $key] = is_array($values) ? implode(',', $values) : $values;
		}
		$data['language_return'] = 'index.php?' . str_replace('%', '%25', http_build_query($return, '', '&', PHP_QUERY_RFC3986));
		$data['chips'] = [];
		$selected = $state['selection'];
		// Share only committed filters and known listing parameters. Never copy the request URL.
		if ($selected) {
			$public = $data['landing']
				? \OcnFilters\Collections::url($this->registry, $this->config->get('ocf_landing'))
				: $link($selected);
			$data['share_url'] = html_entity_decode($public, ENT_QUOTES, 'UTF-8');
		}
		foreach (['min' => 'from', 'max' => 'to', 'stock' => 'stock'] as $key => $label) {
			if (isset($selected[$key])) {
				$text = $data[$label] . ($key === 'stock' ? '' : ' ' . $this->currency->format($selected[$key], $state['currency'], 1));
				$data['chips'][] = ['text' => $text, 'href' => $link(array_diff_key($selected, [$key => true]))];
			}
		}
		foreach ($data['facets']['groups'] as $index => &$group) {
			$key = $group['key'];
			$group['name'] = $key === 'brand' ? $data['brand'] : ($group['name'] ?: $key);
			if (in_array($key, Rules::EXTRA, true)) {
				$group['name'] = $data[$key];
				if ($key === 'fresh') $group['values'][0]['name'] = sprintf($data['days'], (int)($state['display']['fresh']['days'] ?? 30));
				if ($key === 'reviews') $group['values'][0]['name'] = $data['reviews'];
			}
			if ($key === 'deal') {
				$group['name'] = $data['deal'];
				$group['values'][0]['name'] = $data['sale'];
			}
			$group['name'] = $state['display'][$key][$this->config->get('config_language')] ?? $group['name'];
			if (!empty($group['range'])) {
				foreach (['from','to'] as $side) {
					$field = $key . '_' . $side;
					if (!isset($selected[$field])) continue;
					$data['chips'][] = ['text'=>trim($group['name'] . ' · ' . $data[$side] . ' ' . $selected[$field] . ' ' . $group['unit']),
						'href'=>$link(array_diff_key($selected, [$field=>true]))];
				}
				continue;
			}
			$items = json_decode($state['display'][$key]['items'] ?? '{}', true) ?: [];
			if ($items) {
				// A hidden selection from a saved URL must remain removable.
				$group['values'] = array_values(array_filter($group['values'], static fn($v) =>
					$v['selected'] || empty($items[$v['id']]['hidden'])));
				if (!$group['values']) {
					unset($data['facets']['groups'][$index]);
					continue;
				}
				usort($group['values'], static fn($a, $b) =>
					(int)($items[$a['id']]['rank'] ?? 1000) <=> (int)($items[$b['id']]['rank'] ?? 1000));
			}
			$logos = [];
			if ($key === 'brand' && $group['mode'] === 'logo') {
				$this->load->model('tool/image');
				$store = (int)$this->config->get('config_store_id');
				$sql = "SELECT m.manufacturer_id,m.image FROM " . DB_PREFIX . "manufacturer m JOIN " . DB_PREFIX . "manufacturer_to_store s
					ON s.manufacturer_id=m.manufacturer_id AND s.store_id=$store WHERE m.image<>''";
				$logos = array_column($this->db->query($sql)->rows,'image','manufacturer_id');
			}
			foreach ($group['values'] as $i => $value) {
				$item = $items[$value['id']] ?? [];
				$value['name'] = $item[$this->config->get('config_language')] ?? $value['name'];
				$group['values'][$i]['name'] = $value['name'];
				$image = $logos[$value['id']] ?? '';
				if (in_array($group['mode'], ['image','tiles'], true) && !empty($item['image'])) {
					$path = realpath(DIR_IMAGE . $item['image']);
					if ($path && str_starts_with($path, realpath(DIR_IMAGE . 'catalog') . DIRECTORY_SEPARATOR) && is_file($path)) {
						$this->load->model('tool/image');
						$group['values'][$i]['picture'] = $this->model_tool_image->resize($item['image'],48,48);
					}
				}
				if ($image && is_file(DIR_IMAGE . $image)) $group['values'][$i]['logo'] = $this->model_tool_image->resize($image,48,24);
				$group['values'][$i]['color'] = $item['color'] ?? match (mb_strtolower($value['name'])) {
					'red', 'красный' => '#d23a42', 'blue', 'синий' => '#2563dc', 'green', 'зелёный', 'зеленый' => '#19945c',
					'white', 'белый' => '#ffffff', 'black', 'чёрный', 'черный' => '#181c25', 'grey', 'gray', 'серый' => '#8896aa',
					'yellow', 'жёлтый', 'желтый' => '#ffd13b', 'pink', 'розовый' => '#fb94bb', 'purple', 'фиолетовый' => '#8b55db',
					'orange', 'оранжевый' => '#f58224', 'gold', 'золотой' => '#cda33e', 'silver', 'серебристый' => '#c4ceda',
					default => ''
				};
				if ($value['selected']) {
					$rest = $selected;
					$rest[$key] = array_diff($selected[$key], [$value['id']]);
					$data['chips'][] = ['text' => $group['name'] . ' · ' . $value['name'], 'href' => $link($rest)];
				}
			}
		}
		unset($group);
		if (array_column($state['display'], 'requires')) {
			$groups = array_column($data['facets']['groups'],null,'key');
			$parents = [];
			foreach ($groups as $key=>$_) {
				$parent = $state['display'][$key]['requires'] ?? '';
				if (isset($groups[$parent])) $parents[$key] = $parent;
			}
			$order = Rules::dependencyOrder(array_keys($groups),$parents);
			if ($order !== null) {
				$data['facets']['groups'] = [];
				foreach ($order as $key) {
					$data['facets']['groups'][] = $groups[$key] + ['requires'=>$parents[$key] ?? ''];
				}
			}
		}
		if (!$state['enabled']['price'] && !$state['enabled']['stock'] && !$data['facets']['groups']) {
			return '';
		}
		$this->document->addStyle('extension/ocn_filters/catalog/view/stylesheet/filters.css?v=1.21.1');
		$this->document->addScript('extension/ocn_filters/catalog/view/javascript/filters.js?v=1.21.1', 'footer');
		$html = $this->load->view($route, $data);
		$this->timing($started);
		return $html;
	}

	private function timing(?float $started = null): void {
		$times = $this->config->get('ocf_durations');
		if (!$times) return;
		if ($started !== null) $times['panel'] = hrtime(true) - $started;
		$metrics = [];
		foreach ($times as $name => $ns) {
			$metrics[] = sprintf('ocf-%s;dur=%.2F', $name, $ns / 1e6);
		}
		$this->response->addHeader('Server-Timing: ' . implode(', ', $metrics));
	}
}
