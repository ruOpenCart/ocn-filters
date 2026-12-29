<?php
namespace Opencart\Catalog\Controller\Extension\OcnFilters\Module;

use OcnFilters\Collections;
use Opencart\System\Engine\Action;
require_once dirname(__DIR__, 3) . '/system/library/rules.php';
require_once dirname(__DIR__, 3) . '/system/library/collections.php';

class Landing extends \Opencart\System\Engine\Controller {
	public function index(): ?Action {
		$get = $this->request->get;
		$slug = $get['oc_pick'] ?? '';
		$number = filter_var($get['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>1000000]]);
		if (!$number || !is_string($slug)) return new Action('error/not_found');
		$pages = Collections::published($this->config);
		foreach ($pages as $page) {
			if ($page['slug'] !== $slug && !in_array($slug,$page['aliases'],true)) continue;
			$this->load->model('catalog/category');
			if (!$this->model_catalog_category->getCategory($page['category'])) break;
			$path = $this->db->query("SELECT path_id FROM " . DB_PREFIX . "category_path WHERE category_id=" . $page['category'] . " ORDER BY level")->rows;
			if (!$path) break;
			$params = ['route'=>'product/category','language'=>$this->config->get('config_language'),'path'=>implode('_',array_column($path,'path_id'))];
			$filters = Collections::filters($this->registry, $page);
			$extra = [];
			foreach ($get as $key=>$value) {
				if (str_starts_with($key,'ocf_') || in_array($key,['sort','order','limit','filter'],true)) {
					if (!is_string($value)) return new Action('error/not_found');
					$extra[$key] = $value;
				}
			}
			if ($number > 1) $params['page'] = (string)$number;
			if ($extra) {
				unset($params['route']);
				$this->response->redirect($this->url->link('product/category', $params + $extra + $filters));
			}
			$link = Collections::url($this->registry,$page,$number);
			if ($slug !== $page['slug'] || ($number === 1 && isset($get['page']))) $this->response->redirect($link,301);
			// The category controller supplies stock ordering, pricing, theme and layout.
			// Keep the fixed conditions out of the SEO provider's query parameters.
			$this->request->get = $params;
			$this->config->set('ocf_landing', $page);
			$this->config->set('ocf_fixed', $filters);
			$this->load->controller('product/category');
			$state = $this->config->get('ocf_listing');
			if (!$state || Collections::query($state['selection']) !== $filters
				|| ($number > 1 && $state['query']['start'] >= count($state['facets']['ids']))) {
				$this->config->set('ocf_listing','');
				$this->config->set('ocf_landing','');
				break;
			}
			return null;
		}
		return new Action('error/not_found');
	}

	public function sitemap(): void {
		$this->response->addHeader('Content-Type: application/xml; charset=utf-8');
		$this->response->addHeader('X-Robots-Tag: noindex');
		$xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
		$this->load->model('catalog/category');
		foreach (Collections::published($this->config) as $page) {
			if (empty($page['noindex']) && $this->model_catalog_category->getCategory($page['category'])) {
				$xml .= '<url><loc>' . Collections::url($this->registry,$page) . '</loc></url>';
			}
		}
		$this->response->setOutput($xml . '</urlset>');
	}
}
