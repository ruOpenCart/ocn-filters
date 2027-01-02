<?php
namespace Opencart\Admin\Controller\Extension\OcnFilters\Module;

use OcnFilters\Rules;
require_once dirname(__DIR__, 3) . '/system/library/rules.php';

class Filters extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_filters/module/filters';
	private const GROUP = 'module_filters';
	private const HISTORY = ['type' => 'setting', 'group' => self::GROUP, 'stores' => true];
	private const EVENTS = [
		'ocn_filters_menu_style' => ['admin/controller/common/header/before', 'menuStyle'],
		'ocn_filters_card' => ['catalog/view/product/product/before', 'card'],
		'ocn_filters_map' => ['catalog/controller/extension/ocn_seo/other/sitemap/after', 'map'],
		'ocn_filters_specials' => ['catalog/model/catalog/product.getSpecials/after', 'products'],
		'ocn_filters_special_total' => ['catalog/model/catalog/product.getTotalSpecials/after', 'total'],
		'ocn_filters_special_view' => ['catalog/view/product/special/before', 'links'],
		'ocn_filters_manufacturer' => ['catalog/view/product/manufacturer_info/before', 'links'],
		'ocn_filters_products' => ['catalog/model/catalog/product.getProducts/after', 'products'],
		'ocn_filters_total'    => ['catalog/model/catalog/product.getTotalProducts/after', 'total'],
		'ocn_filters_category' => ['catalog/view/product/category/before', 'links'],
		'ocn_filters_search'   => ['catalog/view/product/search/before', 'links']
	];
	private const DEFAULTS = [
		'module_filters_status'     => '0',
		'module_filters_price'      => '1',
		'module_filters_stock'      => '1',
		'module_filters_brand'      => '1',
		'module_filters_options'    => '1',
		'module_filters_attributes' => '1',
		'module_filters_native'     => '0',
		'module_filters_offers'     => '0',
		'module_filters_category' => '0',
		'module_filters_warehouse' => '0',
		'module_filters_fresh' => '0',
		'module_filters_rating' => '0',
		'module_filters_reviews' => '0',
		'module_filters_tag' => '0',
		'module_filters_weight' => '0',
		'module_filters_length' => '0',
		'module_filters_width' => '0',
		'module_filters_height' => '0',
		'module_filters_counts'     => '1'
	];

	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->load->model('extension/ocn_filters/kit/setup');
			$this->model_extension_ocn_filters_kit_setup->install();
			$this->registerEvents();
			$this->settings(true);
		}
	}

	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/module')) {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "setting` WHERE code='ocf_access' OR code REGEXP '^ocfp[0-9]+_(c[0-9]+|search|special|manufacturer)$'");
			$this->load->model('extension/ocn_filters/module/landing');
			$this->model_extension_ocn_filters_module_landing->detach();
			$this->load->model('setting/event');
			foreach (array_keys(self::EVENTS) as $code) {
				$this->model_setting_event->deleteEventByCode($code);
			}
			$this->load->model('extension/ocn_filters/kit/setup');
			$this->model_extension_ocn_filters_kit_setup->uninstall();
		}
	}

	private function registerEvents(): void {
		$this->load->model('setting/event');
		foreach (self::EVENTS as $code => [$trigger, $method]) {
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Filters (' . $method . ')',
					'trigger'     => $trigger,
					'action'      => 'extension/ocn_filters/event/filters.' . $method,
					'status'      => 1,
					'sort_order'  => 999
				]);
			}
		}
	}

	private function store(): int {
		$id = filter_var($this->request->get['store_id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range'=>0]]);
		if ($id === false || ($id && !$this->db->query("SELECT store_id FROM `" . DB_PREFIX . "store` WHERE store_id=" . $id)->num_rows)) return -1;
		return $id;
	}

	private function manager(): bool {
		return $this->user->hasPermission('modify', 'user/user_permission') && $this->user->hasPermission('modify', self::ROUTE);
	}

	private function allowed(array $acl, string $scope): bool {
		if (!$this->user->hasPermission('modify', self::ROUTE)) return false;
		if ($this->manager()) return true;
		foreach (['store', $scope] as $key) {
			if (!empty($acl[$key]) && !in_array((int)$this->user->getGroupId(), $acl[$key], true)) return false;
		}
		return true;
	}

	private function settings(bool $ensure, int $store = 0): array {
		$this->load->model('setting/setting');
		$stored = $this->model_setting_setting->getSetting(self::GROUP, $store);
		$defaults = $store ? array_intersect_key($this->model_setting_setting->getSetting(self::GROUP, 0), self::DEFAULTS) : [];
		$settings = $stored + $defaults + self::DEFAULTS;

		if ($ensure && !$store && $settings !== $stored) {
			$this->model_setting_setting->editSetting(self::GROUP, $settings, $store);
		}

		return $settings;
	}

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_filters/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		$store = $this->store();
		if ($store < 0) {
			$this->response->redirect($this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token']));
			return;
		}
		$this->load->model('setting/setting');
		$this->load->model('setting/store');
		$this->load->model('extension/ocn_filters/module/filters');
		$model = $this->model_extension_ocn_filters_module_filters;
		$scopes = $model->scopes($store);
		$acl = $this->model_setting_setting->getSetting('ocf_access', $store)['ocf_access'] ?? [];
		$data['manager'] = $this->manager();
		$data['can_modify'] = $this->allowed($acl, 'store');
		$data['can_default'] = $this->allowed($acl, 'default');
		$data['locked'] = json_encode(array_values(array_filter($scopes, fn($s) => !$this->allowed($acl, $s))));
		if ($data['manager']) {
			$this->load->model('user/user_group');
			$data['user_groups'] = $this->model_user_user_group->getUserGroups();
			$data['access_rules'] = json_encode((object)$acl);
		}
		if ($data['can_modify']) {
			$this->load->model('extension/ocn_filters/kit/setup');
			$this->model_extension_ocn_filters_kit_setup->ensure();
			$this->registerEvents();
		}

		$token = 'user_token=' . $this->session->data['user_token'];
		$data['store_id'] = $store;
		$data['stores'] = array_merge([['store_id'=>0, 'name'=>$this->config->get('config_name')]], $this->model_setting_store->getStores());
		foreach ($data['stores'] as &$item) $item['href'] = $this->url->link(self::ROUTE, $token . '&store_id=' . (int)$item['store_id']);
		unset($item);
		$token .= '&store_id=' . $store;
		$data['settings'] = $this->settings($data['can_default'], $store);
		$this->load->model('catalog/category');
		$available = array_flip($scopes);
		$data['categories'] = array_filter($this->model_catalog_category->getCategories(), static fn($cat) => isset($available['c' . $cat['category_id']]));
		if ($data['manager']) $data['collections'] = $this->url->link(self::ROUTE . '.collections',$token);
		$data['catalog_groups'] = $this->model_extension_ocn_filters_module_filters->groups();
		$profiles = $model->profiles($store) + ($data['settings']['module_filters_profiles'] ?? []);
		$data['profiles'] = json_encode((object)array_intersect_key($profiles, $available));
		$data['values_url'] = $this->url->link(self::ROUTE . '.values', $token);
		$data['preview_url'] = $this->url->link(self::ROUTE . '.preview', $token);
		$data['revision'] = $this->revision($data['settings'], $profiles, $acl);
		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['layouts'] = $this->user->hasPermission('access', 'design/layout') ? $this->url->link('design/layout', $token) : '';
		$data['parents'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module', true)]
		];

		$this->load->model('extension/ocn_filters/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_filters_kit_version->panel(self::ROUTE);
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$view = dirname(__DIR__, 2) . '/view/';
		foreach (['filters', 'kit/settings-history'] as $file) {
			$this->document->addStyle('../extension/ocn_filters/admin/view/stylesheet/' . $file . '.css?v=' . filemtime($view . 'stylesheet/' . $file . '.css'));
		}
		$data['script_revision'] = filemtime($view . 'javascript/filters.js');
		$data['settings_history_revision'] = filemtime($view . 'javascript/kit/settings-history.js');

		$data['ocn_notice'] = $this->notice();
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$kit = 'extension/ocn_filters/kit/';
		$data['editor_actions'] = $this->load->view($kit . 'ui_actions', [
			'form' => 'form-module',
			'leading' => $this->load->view('extension/ocn_filters/module/filters_status', $data),
			'actions' => $this->load->view('extension/ocn_filters/module/filters_actions', $data),
			'save' => $data['can_modify'] ? $this->language->get('button_save') : '',
			'save_close' => $data['can_modify'] ? $this->language->get('button_save_close') : ''
		]);
		$data['content_id'] = 'ocn-filters-editor';
		$data['panel'] = $this->load->view(self::ROUTE, $data);
		$data['back'] = '';
		$this->response->setOutput($this->load->view($kit . 'ui_page', $data));
	}

	private function revision(array $settings, array $profiles, array $acl): string {
		ksort($settings);
		ksort($profiles);
		return hash('sha256', json_encode([$settings,$profiles,$acl]));
	}

	public function values(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput('{}');
		$store = $this->store();
		$key = $this->request->get['group'] ?? '';
		$scope = $this->request->get['scope'] ?? '';
		if ($store < 0 || !is_string($key) || !is_string($scope) || !$this->user->hasPermission('access', self::ROUTE)) return;
		$this->load->model('setting/setting');
		$acl = $this->model_setting_setting->getSetting('ocf_access', $store)['ocf_access'] ?? [];
		$this->load->model('extension/ocn_filters/module/filters');
		$model = $this->model_extension_ocn_filters_module_filters;
		if (!$this->allowed($acl, $scope) || !in_array($scope, $model->scopes($store), true)) return;
		$rule = $this->posted('rule') ?? [];
		if (array_diff_key($rule, array_flip(Rules::FIELDS)) ||
			!$this->valid(self::DEFAULTS + ['module_filters_profiles'=>[$scope=>array_combine(
				array_map(static fn($k) => $key . '.' . $k, array_keys($rule)), $rule)]])) return;
		$this->response->setOutput(json_encode($model->choices($store, $key, $rule)));
	}

	public function preview(): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput('{}');
		$store = $this->store();
		$category = (int)($this->request->get['category_id'] ?? 0);
		if ($store < 0 || !$category || !$this->user->hasPermission('access', self::ROUTE)) return;
		$this->load->model('extension/ocn_filters/module/filters');
		$model = $this->model_extension_ocn_filters_module_filters;
		if (!in_array('c' . $category, $model->scopes($store), true)) return;
		$this->load->model('setting/setting');
		$group = $this->model_setting_setting->getSetting('config', $store)['config_customer_group_id'] ?? $this->config->get('config_customer_group_id');
		$this->response->setOutput(json_encode($model->preview($store, $category, (int)$group)));
	}

	private function valid(array $settings): bool {
		$profiles = array_key_exists('module_filters_profiles', $settings) ? $settings['module_filters_profiles'] : [];
		unset($settings['module_filters_profiles']);
		if (!is_array($profiles) || count($profiles) > 500) return false;
		foreach ($profiles as $scope => $fields) {
			if (!preg_match('/^(search|manufacturer|special|c[1-9][0-9]{0,9})$/D', $scope) || !is_array($fields)) return false;
			foreach ($fields as $key => $value) {
				if (preg_match('/^(brand|deal|category|warehouse|fresh|rating|reviews|tag|weight|length|width|height|[afo][1-9][0-9]{0,9})[.](ru-ru|en-gb|order|visible|requires|mode|pins|items|separator|aliases|numeric|convert|unit|days)$/D', $key, $match)) {
					if (!is_string($value) || !match ($match[2]) {
						'mode' => in_array($value, ['multi','single','search','color','logo','range','tiles','image'], true)
							&& ($value !== 'logo' || $match[1] === 'brand') && ($value !== 'range' || $match[1][0] === 'a'),
						'items' => Rules::validItems($value),
						'pins' => mb_strlen($value) <= 400 && !preg_match('/[<>[:cntrl:]]/u', $value),
						'days' => $match[1] === 'fresh' && preg_match('/^[1-9]\d{0,3}$/D', $value),
						'separator' => $match[1][0] === 'a' && in_array($value, ['none',',',';','|','line'], true),
						'convert','numeric' => $match[1][0] === 'a' && in_array($value,['1','0'],true),
						'unit' => $match[1][0] === 'a' && mb_strlen($value)<=20 && !preg_match('/[<>[:cntrl:]]/u',$value),
						'aliases' => $match[1][0] === 'a' && mb_strlen($value)<=2000 && !preg_match('/[<>\x00-\x09\x0B\x0C\x0E-\x1F]/u',$value)
							&& Rules::dictionary($value) !== null,
						'order' => preg_match('/^[0-9]{1,3}$/D', $value),
						'requires' => preg_match('/^(none|brand|deal|category|warehouse|fresh|rating|reviews|tag|weight|length|width|height|[afo][1-9][0-9]{0,9})$/D',$value),
						'visible' => in_array($value, ['1','0'], true),
						default => trim($value) !== '' && mb_strlen($value) <= 80 && !preg_match('/[<>[:cntrl:]]/u', $value)
					}) return false;
					continue;
				}
				if (!in_array($key, ['price','stock','brand','options','attributes','counts','native','offers','category','warehouse','fresh','rating','reviews','tag','weight','length','width','height'], true)
					|| !in_array($value, ['1','0'], true)) return false;
			}
		}
		if (count($settings) !== count(self::DEFAULTS)) {
			return false;
		}

		foreach (self::DEFAULTS as $key => $default) {
			if (!in_array($settings[$key] ?? null, ['0', '1'], true)) {
				return false;
			}
		}

		return true;
	}

	private function fail(string $key): void {
		$this->response->setOutput(json_encode(['error'=>['warning'=>$this->language->get($key)]]));
	}

	private function posted(string $key): ?array {
		$raw = $this->request->post[$key] ?? null;
		if (!is_string($raw) || strlen($raw) > 1000000) return null;
		$data = json_decode(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'), true, 5);
		return is_array($data) ? $data : null;
	}

	private function write(string $kind, int $store, string $group, array $values): void {
		$source = ['group'=>$group] + self::HISTORY;
		$history = $this->model_extension_ocn_filters_kit_settings_history;
		$before = $history->read($kind, $store, $source);
		if ($before === $values) return;
		$this->model_setting_setting->editSetting($group, $values, $store);
		$history->record($kind, $store, $before, $source);
	}

	public function collections(): void {
		$this->load->language(self::ROUTE);
		$store = $this->store();
		if ($store < 0 || !$this->manager() || !$this->user->hasPermission('access',self::ROUTE)) {
			$this->response->redirect($this->url->link(self::ROUTE,'user_token=' . $this->session->data['user_token']));
			return;
		}
		$this->load->model('extension/ocn_filters/module/landing');
		$this->load->model('setting/store');
		$this->load->model('catalog/category');
		$this->load->model('localisation/language');
		$pages = $this->model_extension_ocn_filters_module_landing->pages($store);
		$token = 'user_token=' . $this->session->data['user_token'] . '&store_id=' . $store;
		$route = self::ROUTE . '.collections';
		$data = [
			'route'=>$route, 'user_token'=>$this->session->data['user_token'], 'store_id'=>$store,
			'stores'=>array_merge([['store_id'=>0,'name'=>$this->config->get('config_name')]],$this->model_setting_store->getStores()),
			'back'=>$this->url->link(self::ROUTE,$token), 'reset'=>$this->url->link($route,$token),
			'page_revision'=>hash('sha256',json_encode($pages)),
			'page_languages'=>$this->model_localisation_language->getLanguages(),
			'page_action'=>$this->url->link(self::ROUTE . '.collection',$token),
			'batch_action'=>$this->url->link(self::ROUTE . '.batch',$token),
			'batch_products'=>$this->user->hasPermission('modify','catalog/product')
		];
		$available = array_column($this->db->query("SELECT category_id FROM " . DB_PREFIX . "category_to_store WHERE store_id=$store")->rows,'category_id','category_id');
		$data['categories'] = array_filter($this->model_catalog_category->getCategories(),static fn($c)=>isset($available[$c['category_id']]));
		$names = array_column($data['categories'],'name','category_id');
		$languages = array_column($data['page_languages'],'code','language_id');
		$base = $store ? $this->model_setting_store->getStore($store)['url'] : HTTP_CATALOG;
		$decorate = static function(array $entry) use ($base,$names,$languages): array {
			$entry['category_name'] = $names[$entry['category']] ?? '#' . $entry['category'];
			$entry['locale'] = $languages[$entry['language']] ?? '#' . $entry['language'];
			if ($entry['live'] && isset($languages[$entry['language']]) && preg_match('~^https?://~i',$base)) {
				$entry['url'] = rtrim($base,'/') . '/index.php?route=extension/ocn_filters/module/landing&' .
					http_build_query(['language'=>$entry['locale'],'oc_pick'=>$entry['slug']]);
			}
			return $entry;
		};
		$get = array_filter($this->request->get,'is_string');
		$filters = [
			'q'=>oc_substr(trim(html_entity_decode($get['q'] ?? '',ENT_QUOTES,'UTF-8')),0,120),
			'category'=>max(0,(int)($get['category'] ?? 0)),
			'locale'=>max(0,(int)($get['locale'] ?? 0)),
			'state'=>in_array($get['state'] ?? '',['live','draft'],true) ? $get['state'] : '',
			'tile'=>in_array($get['tile'] ?? '',['yes','no'],true) ? $get['tile'] : ''
		];
		$data['filters'] = $filters;
		$query = $token . '&' . http_build_query(array_filter($filters,static fn($v)=>$v!=='' && $v!==0),'','&');
		$query = rtrim($query,'&');
		$needle = oc_strtolower($filters['q']);
		$matches = array_filter($pages,static function($page) use ($filters,$needle) {
			if ($filters['category'] && $page['category'] !== $filters['category']) return false;
			if ($filters['locale'] && $page['language'] !== $filters['locale']) return false;
			if ($filters['state'] && $page['live'] !== ($filters['state']==='live')) return false;
			if ($filters['tile'] && $page['popular'] !== ($filters['tile']==='yes')) return false;
			return $needle==='' || str_contains(oc_strtolower(implode(' ',[$page['h1'],$page['title'],$page['slug'],$page['source'],...$page['aliases']])),$needle);
		});
		$data['total'] = count($pages);
		$data['found'] = count($matches);
		$last = max(1,(int)ceil(count($matches)/20));
		$current = max(1,min($last,(int)($get['page'] ?? 1)));
		$data['current'] = $current;
		$data['last'] = $last;
		$data['navigation'] = [];
		if ($last>1) {
			foreach (array_unique([1,...range(max(1,$current-2),min($last,$current+2)),$last]) as $i) {
				$data['navigation'][$i] = $this->url->link($route,$query . '&page=' . $i);
			}
		}
		$query .= '&page=' . $current;
		$data['list'] = $this->url->link($route,$query);
		$data['new'] = $this->url->link($route,$query . '&edit=new');
		$id = $get['edit'] ?? '';
		$data['editing'] = $id==='new' || isset($pages[$id]);
		$data['page_items'] = [];
		if ($data['editing']) {
			$data['item'] = isset($pages[$id]) ? $decorate($pages[$id]) : [];
			$data['page_id'] = $id==='new' ? '' : $id;
		} else {
			foreach (array_slice(array_reverse($matches,true),($current-1)*20,20,true) as $key=>$entry) {
				$data['page_items'][$key] = $decorate($entry) + ['edit'=>$this->url->link($route,$query . '&edit=' . $key)];
			}
		}
		if (($get['fragment'] ?? '') === 'editor') {
			$this->response->addHeader('Cache-Control: no-store');
			$this->response->setOutput(isset($pages[$id]) ? $this->load->view('extension/ocn_filters/module/collection_editor', $data) : '');
			return;
		}
		$view = dirname(__DIR__,2) . '/view/';
		$this->load->model('extension/ocn_filters/module/filters');
		$data['rule_groups'] = $this->model_extension_ocn_filters_module_filters->groups();
		$data['page_script'] = filemtime($view . 'javascript/landing.js');
		$data['batch_script'] = filemtime($view . 'javascript/batch.js');
		$this->document->addStyle('../extension/ocn_filters/admin/view/stylesheet/filters.css?v=' . filemtime($view . 'stylesheet/filters.css'));
		$this->document->setTitle($this->language->get('pick_pages'));
		$data['ocn_notice'] = $this->notice();
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$kit = 'extension/ocn_filters/kit/';
		$views = 'extension/ocn_filters/module/';
		$data['header'] .= $this->load->view($kit . 'ui_assets');
		$data['parents'] = [['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token, true)]];
		$data['heading_title'] = $this->language->get('pick_pages');
		$data['content_id'] = 'ocn-filters-editor';
		$data['collection_editor'] = $this->load->view($views . 'collection_editor', $data);
		if ($data['editing']) {
			$data['back'] = $this->url->link($route, $query, true);
			$data['text_back'] = $this->language->get('pick_list');
		} else {
			$data['back'] = $this->url->link(self::ROUTE, $token, true);
			$data['text_back'] = $this->language->get('button_editor_back');
			$data['collection_toolbar'] = $this->load->view($kit . 'ui_actions', [
				'actions' => $this->load->view($views . 'collections_actions', $data)
			]);
			$data['dialogs'] = $this->load->view($kit . 'ui_dialog', [
				'id' => 'ocf-create',
				'title' => $this->language->get('pick_new'),
				'size' => 'mobile',
				'close_label' => $this->language->get('pick_close'),
				'cancel_label' => $this->language->get('button_cancel'),
				'body' => $this->load->view($views . 'collection_dialog', $data)
			]);
		}
		$data['panel'] = $this->load->view($views . 'collections', $data);
		$this->response->setOutput($this->load->view($kit . 'ui_page', $data));
	}

	public function batch(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->addHeader('Content-Type: application/json');
		$store = $this->store();
		if ($store < 0 || !$this->manager() || !$this->user->hasPermission('access',self::ROUTE)
			|| $this->request->server['REQUEST_METHOD'] !== 'POST') {
			$this->fail('error_permission');
			return;
		}
		try {
			$post = $this->request->post;
			foreach ($post as $key=>$value) {
				if (!is_string($value) || strlen($value)>($key==='csv' ? 2097152 : 12000)) throw new \InvalidArgumentException('batch_format');
				$post[$key] = html_entity_decode($value,ENT_QUOTES,'UTF-8');
			}
			$kind = $post['kind'] ?? '';
			$this->load->model('extension/ocn_filters/module/batch');
			$batch = $this->model_extension_ocn_filters_module_batch;
			if ($kind === 'stats' || $kind === 'stats_toggle') {
				require_once DIR_EXTENSION . 'ocn_filters/system/library/stats.php';
				$this->load->model('setting/setting');
				$days = $post['days'] ?? '30';
				$category = $post['category'] ?? '0';
				if (!in_array($days,['1','7','14','30'],true) || !preg_match('/^(?:-1|-2|0|[1-9]\d{0,9})$/D',$category)) {
					throw new \InvalidArgumentException('batch_format');
				}
				$code = \OcnFilters\Stats::code($store);
				$active = !empty($this->model_setting_setting->getSetting($code,$store)[$code]);
				if ($kind === 'stats_toggle') {
					if (!in_array($post['enabled'] ?? '', ['0','1'], true)) throw new \InvalidArgumentException('batch_format');
					$active = $post['enabled'] === '1';
					if ($active) \OcnFilters\Stats::setup($this->db);
					$this->model_setting_setting->editSetting($code, $active ? [$code=>'1'] : [], $store);
				}
				$result = ['enabled'=>$active, 'report'=>$active ? \OcnFilters\Stats::report($this->db,$store,(int)$days,(int)$category) : []];
				if ($active) $result['labels'] = \OcnFilters\Stats::labels($this->db,(int)$this->config->get('config_language_id'),$result['report']);
			} elseif ($kind === 'inspect') {
				$this->load->model('extension/ocn_filters/module/diagnostics');
				$result = $this->model_extension_ocn_filters_module_diagnostics->inspect($store,$post['page'] ?? '');
			} elseif (in_array($kind,['map_options','map_values'],true)) {
				$result = $batch->mapping($store,$post);
			} elseif ($kind === 'history') {
				$result = ['history'=>$batch->history($store)];
				foreach ($result['history'] as &$item) $item['label'] = $this->language->get('batch_' . $item['kind']);
				unset($item);
			} elseif ($kind === 'export') {
				$result = ['csv'=>$batch->export($store)];
			} else {
				$result = $batch->run($store,$post);
			}
			foreach ($result['rows'] ?? [] as $i=>$row) $result['rows'][$i][] = $this->language->get($row[0]);
			$this->response->setOutput(json_encode($result,JSON_THROW_ON_ERROR));
		} catch (\InvalidArgumentException $e) {
			$this->fail($e->getMessage());
		} catch (\Throwable $e) {
			$this->log->write('OCN Filters batch ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
			$this->fail('error_request');
		}
	}

	public function collection(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$store = $this->store();
		if (!$this->manager() || !$this->user->hasPermission('access',self::ROUTE) || $store < 0 || $this->request->server['REQUEST_METHOD'] !== 'POST') {
			$this->fail('error_permission');
			return;
		}
		$this->load->model('extension/ocn_filters/module/landing');
		$error = $this->model_extension_ocn_filters_module_landing->savePage($store, $this->request->post);
		if ($error) $this->fail($error);
		else {
			$id = $this->request->post['id'] ?? '';
			if (!$id) {
				foreach ($this->model_extension_ocn_filters_module_landing->pages($store) as $key=>$entry) {
					if ($entry['slug'] === trim($this->request->post['slug'] ?? '')) $id = $key;
				}
			}
			$this->response->setOutput(json_encode(['success'=>true,'id'=>$id]));
		}
	}

	public function save(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$store = $this->store();
		if ($store < 0 || $this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('modify', self::ROUTE)) {
			$this->fail('error_permission');
			return;
		}
		$this->load->model('extension/ocn_filters/module/filters');
		$this->load->model('extension/ocn_filters/kit/settings_history');
		$model = $this->model_extension_ocn_filters_module_filters;
		$current = $this->settings(false, $store);
		$existing = $model->profiles($store);
		$old = $existing + ($current['module_filters_profiles'] ?? []);
		$acl = $this->model_setting_setting->getSetting('ocf_access', $store)['ocf_access'] ?? [];
		if (($this->request->post['revision'] ?? '') !== $this->revision($current, $old, $acl)) {
			$this->fail('error_conflict');
			return;
		}
		$scopes = array_flip($model->scopes($store));
		$profiles = $this->posted('profiles');
		$defaults = array_intersect_key($current, self::DEFAULTS);
		$settings = array_intersect_key($this->request->post, self::DEFAULTS);
		if (!$this->allowed($acl, 'default') && !$settings) $settings = $defaults;
		if (!$this->allowed($acl,'store') || ($settings !== $defaults && !$this->allowed($acl,'default'))) {
			$this->fail('error_permission');
			return;
		}
		if ($profiles === null || array_diff_key($profiles, $scopes) || !$this->valid($settings + ['module_filters_profiles'=>$profiles])) {
			$this->fail('error_settings');
			return;
		}
		$profiles += array_diff_key($old, $scopes);
		foreach ($profiles + $old as $scope => $_) {
			if (($profiles[$scope] ?? []) !== ($old[$scope] ?? []) && !$this->allowed($acl, $scope)) {
				$this->fail('error_permission');
				return;
			}
		}
		if (!$model->validDependencies($profiles)) {
			$this->fail('error_dependency');
			return;
		}
		$rules = $acl;
		if (isset($this->request->post['access_rules'])) {
			$rules = $this->posted('access_rules');
			if (!$this->manager() || $rules === null || array_diff_key($rules, $scopes + ['store'=>1,'default'=>1], $acl)) {
				$this->fail('error_permission');
				return;
			}
			$this->load->model('user/user_group');
			$groups = array_map('intval', array_column($this->model_user_user_group->getUserGroups(), 'user_group_id'));
			foreach ($rules as $ids) {
				if (!is_array($ids) || !array_is_list($ids)) { $this->fail('error_settings'); return; }
				foreach ($ids as $id) {
					if (!in_array($id, $groups, true)) { $this->fail('error_settings'); return; }
				}
			}
		}
		// Validate changed attribute rules on actual values before writing any part of the form.
		$changes = [];
		foreach ($profiles + $old as $scope => $_) {
			$fields = $profiles[$scope] ?? [];
			$before = $old[$scope] ?? [];
			foreach ($fields + $before as $key => $_value) {
				if (($fields[$key] ?? null) === ($before[$key] ?? null) || !preg_match('/^(a[1-9][0-9]*)[.](aliases|numeric|convert|unit|separator)$/D',$key,$m)) continue;
				$changes[$scope][$m[1]] = true;
			}
		}
		if ($changes) {
			$review = $model->review($store, $changes, $profiles);
			$digest = hash('sha256', json_encode([$profiles,$review]));
			if (($this->request->post['review'] ?? '') !== $digest) {
				$this->response->setOutput(json_encode(['review'=>$digest,'examples'=>$review]));
				return;
			}
		}
		foreach ($profiles + $old as $scope => $_) {
			$group = 'ocfp' . $store . '_' . $scope;
			$values = $profiles[$scope] ?? [];
			if ($values !== ($existing[$scope] ?? [])) {
				$this->write('filters_' . $scope, $store, $group, $values ? [$group=>$values] : []);
			}
		}
		if ($settings !== $defaults || isset($current['module_filters_profiles']) || ($store && !$this->model_setting_setting->getSetting(self::GROUP, $store) && $this->allowed($acl,'default'))) {
			$this->write('filters', $store, self::GROUP, $settings);
		}
		if ($rules !== $acl) $this->model_setting_setting->editSetting('ocf_access', ['ocf_access'=>$rules], $store);
		$this->response->setOutput(json_encode(['success'=>$this->language->get('text_success'),
			'revision'=>$this->revision($this->settings(false, $store), $model->profiles($store), $rules)]));
	}

	public function settingsHistory(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$store = $this->store();
		$kind = $this->request->post['kind'] ?? '';
		$scope = is_string($kind) && str_starts_with($kind, 'filters_') ? substr($kind, 8) : 'default';
		$this->load->model('setting/setting');
		$this->load->model('extension/ocn_filters/module/filters');
		if ($store < 0 || (string)$store !== ($this->request->post['id'] ?? '') ||
			($kind !== 'filters' && (!is_string($kind) || !str_starts_with($kind, 'filters_') || !in_array($scope, $this->model_extension_ocn_filters_module_filters->scopes($store), true))) ||
			!$this->allowed($this->model_setting_setting->getSetting('ocf_access', $store)['ocf_access'] ?? [], $scope)) {
			$this->response->setOutput(json_encode(['error'=>$this->language->get('error_permission')]));
			return;
		}
		$this->load->model('extension/ocn_filters/kit/settings_history');
		$group = $kind === 'filters' ? self::GROUP : 'ocfp' . $store . '_' . $scope;
		$this->model_extension_ocn_filters_kit_settings_history->handle($kind, [
			'group'=>$group,
			'validate'=>function(array $data) use ($group, $scope, $store): array {
				if ($scope === 'default') {
					$valid = (!$data && $store) || (!array_diff_key($data, self::DEFAULTS) &&
						$this->valid($data + array_diff_key(self::DEFAULTS, array_flip(['module_filters_status','module_filters_price','module_filters_stock','module_filters_brand','module_filters_options','module_filters_attributes','module_filters_counts']))));
				} else {
					$valid = !$data || (array_keys($data) === [$group] && $this->valid(self::DEFAULTS + ['module_filters_profiles'=>[$scope=>$data[$group]]]));
				}
				if ($valid && $scope !== 'default') {
					$model = $this->model_extension_ocn_filters_module_filters;
					$profiles = $model->profiles($store);
					$profiles[$scope] = $data[$group] ?? [];
					if (!$model->validDependencies($profiles)) return [$this->language->get('error_dependency')];
				}
				return $valid ? [] : [$this->language->get('error_settings')];
			}
		] + self::HISTORY);
	}

	private function notice(): string {
		$render = require DIR_EXTENSION . 'ocn_filters/system/library/kit/notice.php';
		return $render((string)$this->config->get('config_language_admin'), $this->registry, self::ROUTE);
	}

	public function noticePreference(): void {
		require_once DIR_EXTENSION . 'ocn_filters/system/library/kit/notice_preference.php';
		\Opencart\System\Library\Extension\OcnFilters\Kit\NoticePreference::respond($this->registry, self::ROUTE);
	}

	public function release(): void {
		$this->load->model('extension/ocn_filters/kit/version');
		$this->model_extension_ocn_filters_kit_version->endpoint(self::ROUTE);
	}
}
