<?php
namespace Opencart\Admin\Controller\Extension\OcnFilters\Module;

class Filters extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_filters/module/filters';
	private const GROUP = 'module_filters';
	private const HISTORY = ['type' => 'setting', 'group' => self::GROUP, 'stores' => false];
	private const EVENTS = [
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
					'description' => 'OCN: Advanced Filters (' . $method . ')',
					'trigger'     => $trigger,
					'action'      => 'extension/ocn_filters/event/filters.' . $method,
					'status'      => 1,
					'sort_order'  => 999
				]);
			}
		}
	}

	private function settings(bool $ensure): array {
		$this->load->model('setting/setting');
		$stored = $this->model_setting_setting->getSetting(self::GROUP, 0);
		$settings = $stored + self::DEFAULTS;

		if ($ensure && $settings !== $stored) {
			$this->model_setting_setting->editSetting(self::GROUP, $settings, 0);
		}

		return $settings;
	}

	public function index(): void {
		$this->load->language(self::ROUTE);
		$this->load->language('extension/ocn_filters/kit/settings_history');
		$this->document->setTitle($this->language->get('heading_title'));

		$data['can_modify'] = $this->user->hasPermission('modify', self::ROUTE);
		if ($data['can_modify']) {
			$this->load->model('extension/ocn_filters/kit/setup');
			$this->model_extension_ocn_filters_kit_setup->ensure();
			$this->registerEvents();
		}

		$token = 'user_token=' . $this->session->data['user_token'];
		$data['settings'] = $this->settings($data['can_modify']);
		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');
		$data['layouts'] = $this->user->hasPermission('access', 'design/layout') ? $this->url->link('design/layout', $token) : '';
		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $data['back']],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)]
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

		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_filters/system/library/kit/notice.php')((string)$this->config->get('config_language_admin'));
		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	private function valid(array $settings): bool {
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

	public function save(): void {
		$this->load->language(self::ROUTE);
		$this->response->addHeader('Content-Type: application/json');
		$settings = array_intersect_key($this->request->post, self::DEFAULTS);

		if ($this->request->server['REQUEST_METHOD'] !== 'POST' || !$this->user->hasPermission('modify', self::ROUTE)) {
			$json = ['error' => ['warning' => $this->language->get('error_permission')]];
		} elseif (!$this->valid($settings)) {
			$json = ['error' => ['warning' => $this->language->get('error_settings')]];
		} else {
			$this->load->model('setting/setting');
			$this->load->model('extension/ocn_filters/kit/settings_history');
			$history = $this->model_extension_ocn_filters_kit_settings_history;
			$before = $history->read('filters', 0, self::HISTORY);
			$this->model_setting_setting->editSetting(self::GROUP, $settings, 0);
			$history->record('filters', 0, $before, self::HISTORY);

			$json = ['success' => $this->language->get('text_success')];
		}

		$this->response->setOutput(json_encode($json));
	}

	public function settingsHistory(): void {
		$this->load->language(self::ROUTE);
		$this->load->model('extension/ocn_filters/kit/settings_history');
		$this->model_extension_ocn_filters_kit_settings_history->handle('filters', self::HISTORY + [
			'validate' => fn(array $settings, int $id): array => $this->valid($settings) ? [] : [$this->language->get('error_settings')]
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_filters/kit/version');
		$this->model_extension_ocn_filters_kit_version->endpoint(self::ROUTE);
	}
}
