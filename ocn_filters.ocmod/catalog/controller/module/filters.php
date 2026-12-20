<?php
namespace Opencart\Catalog\Controller\Extension\OcnFilters\Module;

class Filters extends \Opencart\System\Engine\Controller {
	public function index(): string {
		$state = $this->config->get('ocf_listing');
		if (!$state || $this->config->get('ocf_rendered') || (!$state['facets']['ids'] && !$state['selection'])) {
			return '';
		}
		$this->config->set('ocf_rendered', true);
		$route = 'extension/ocn_filters/module/filters';
		$this->load->language($route, 'ocf');
		$data = $state;
		foreach (['title', 'price', 'from', 'to', 'stock', 'brand', 'apply', 'clear', 'close', 'found', 'more', 'empty', 'remove'] as $name) {
			$data[$name] = $this->language->get('ocf_text_' . $name);
		}
		$symbol = trim($this->currency->getSymbolLeft($state['currency']) . $this->currency->getSymbolRight($state['currency']));
		$data['currency'] = $symbol ?: $state['currency'];
		$data['total'] = count($state['facets']['ids']);
		$data['params'] = ['language' => $this->config->get('config_language')];
		foreach (['path', 'filter', 'search', 'tag', 'description', 'category_id', 'sub_category', 'sort', 'order', 'limit'] as $param) {
			$value = $this->request->get[$param] ?? null;
			if (is_string($value)) {
				$data['params'][$param] = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
			}
		}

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
			foreach ($group['values'] as $value) {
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
