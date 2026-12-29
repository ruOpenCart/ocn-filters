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
		$this->config->set('ocf_rendered', true);
		$route = 'extension/ocn_filters/module/filters';
		$this->load->language($route, 'ocf');
		$data = $state;
		foreach ([...Rules::EXTRA,'counting','loading','days','less','any','deal', 'sale', 'find', 'title', 'histogram', 'price', 'from', 'to', 'stock', 'brand', 'apply', 'clear', 'close', 'found', 'more', 'empty', 'remove'] as $name) {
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
		foreach (['min' => 'from', 'max' => 'to', 'stock' => 'stock'] as $key => $label) {
			if (isset($selected[$key])) {
				$text = $data[$label] . ($key === 'stock' ? '' : ' ' . $this->currency->format($selected[$key], $state['currency'], 1));
				$data['chips'][] = ['text' => $text, 'href' => $link(array_diff_key($selected, [$key => true]))];
			}
		}
		foreach ($data['facets']['groups'] as &$group) {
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
			$logos = [];
			if ($key === 'brand' && $group['mode'] === 'logo') {
				$this->load->model('tool/image');
				$store = (int)$this->config->get('config_store_id');
				$sql = "SELECT m.manufacturer_id,m.image FROM " . DB_PREFIX . "manufacturer m JOIN " . DB_PREFIX . "manufacturer_to_store s
					ON s.manufacturer_id=m.manufacturer_id AND s.store_id=$store WHERE m.image<>''";
				$logos = array_column($this->db->query($sql)->rows,'image','manufacturer_id');
			}
			foreach ($group['values'] as $i => $value) {
				$image = $logos[$value['id']] ?? '';
				if ($image && is_file(DIR_IMAGE . $image)) $group['values'][$i]['logo'] = $this->model_tool_image->resize($image,48,24);
				$group['values'][$i]['color'] = match (mb_strtolower($value['name'])) {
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
		if (!$state['enabled']['price'] && !$state['enabled']['stock'] && !$data['facets']['groups']) {
			return '';
		}
		$this->document->addStyle('extension/ocn_filters/catalog/view/stylesheet/filters.css');
		$this->document->addScript('extension/ocn_filters/catalog/view/javascript/filters.js', 'footer');
		return $this->load->view($route, $data);
	}
}
