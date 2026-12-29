<?php
namespace Opencart\Catalog\Controller\Extension\OcnFilters\Event;

use OcnFilters\Rules;
use OcnFilters\Collections;
require_once dirname(__DIR__, 3) . '/system/library/collections.php';
require_once dirname(__DIR__, 3) . '/system/library/rules.php';

require_once dirname(__DIR__, 3) . '/system/library/selection.php';

class Filters extends \Opencart\System\Engine\Controller {
	use \OcnFilters\Selection;

	private const BATCH = 1600;

	// The core hashes SQL containing NOW(), so the same cache key can outlive a sale.
	// Scope only raw product rows. Counts, tax and currency are evaluated on every request.
	private function sourceCache(object $cache): object {
		$group = (int)$this->config->get('config_customer_group_id');
		$window = $this->db->query("SELECT CURRENT_DATE AS day_key, COUNT(*) AS active,
			MAX(date_start) AS last_start, MIN(NULLIF(date_end, '0000-00-00')) AS next_end
			FROM `" . DB_PREFIX . "product_discount` WHERE customer_group_id = " . $group . " AND quantity = 1
			AND (date_start = '0000-00-00' OR date_start < NOW())
			AND (date_end = '0000-00-00' OR date_end > NOW())")->row;
		$scope = hash('sha256', json_encode([$window, $group, $this->config->get('config_store_id'),
			$this->config->get('config_language_id'), $this->session->data['currency'],
			$this->config->get('config_tax'), $this->config->get('config_tax_default'),
			$this->session->data['shipping_address']['zone_id'] ?? null,
			$this->session->data['payment_address']['zone_id'] ?? null]));
		return new class($cache, $scope) {
			public function __construct(private object $cache, private string $scope) {}
			public function __call(string $method, array $args): mixed {
				if (in_array($method, ['get', 'set'], true) && str_starts_with($args[0], 'product.')) {
					$args[0] = 'product.ocf.' . $this->scope . '.' . substr($args[0], 8);
				}
				return $this->cache->{$method}(...$args);
			}
		};
	}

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
		} elseif ($route === 'product/manufacturer.info' && !empty($query['filter_manufacturer_id'])) {
			$id = (int)$query['filter_manufacturer_id'];
			if ($id !== (int)($this->request->get['manufacturer_id'] ?? 0)) return false;
			$this->load->model('catalog/manufacturer');
			$layout = $this->model_catalog_manufacturer->getLayoutId($id);
		} elseif ($route === 'product/special') {
			return $this->placed($route, 0);
		} elseif ($route !== 'product/search' || !isset($query['filter_search'])) {
			return false;
		}

		return $this->placed($route, $layout);
	}

	private function placed(string $route, int $layout): bool {
		$this->load->model('design/layout');
		$layout = $layout ?: $this->model_design_layout->getLayout($route) ?: $this->config->get('config_layout_id');
		return (bool)$this->db->query("SELECT 1 FROM " . DB_PREFIX . "layout_module WHERE layout_id = " . (int)$layout . " AND code = 'ocn_filters.filters' LIMIT 1")->num_rows;
	}

	public const PROMOTION = 'extension/ocn_promotions/module/promotions.info';

	// Promotions builds the cards before loading the layout. Opt in only on a
	// dedicated route, and bind the view handler for this request alone.
	public function promotion(): void {
		$page = self::PROMOTION;
		if (!$this->config->get('module_filters_status') || ($this->request->get['route'] ?? '') !== $page
			|| !class_exists(\Opencart\Catalog\Model\Extension\OcnPromotions\Module\Promotions::class)) return;
		$id = filter_var($this->request->get['module_id'] ?? '', FILTER_VALIDATE_INT);
		if ($id < 1 || !$this->db->query("SELECT 1 FROM " . DB_PREFIX . "layout_route r
			JOIN " . DB_PREFIX . "layout_module m ON m.layout_id = r.layout_id
			WHERE r.store_id = " . (int)$this->config->get('config_store_id') . " AND r.route = '" . $page . "'
			AND m.code = 'ocn_filters.filters' LIMIT 1")->num_rows) return;

		// Never replay a saved list of IDs. The store, dates, stock, customer
		// group and the price available in the cart can change between requests.
		$this->load->model('extension/ocn_promotions/module/promotions');
		$model = $this->model_extension_ocn_promotions_module_promotions;
		$setting = $model->getPromotion($id);
		if (!$setting || !($rows = $model->getOffers($setting['product_ids']))) return;
		$query = ['module_id' => $id, 'start' => 0, 'limit' => count($rows) + 1];
		$ids = array_column($rows, 'product_id');
		$this->calculate($page, $query, '', true, $rows, false);
		if (!$this->config->get('ocf_preview')) {
			$this->config->set('ocf_offer_ids', $ids);
			$this->event->register('view/extension/ocn_promotions/module/promotions_info/before',
				new \Opencart\System\Engine\Action('extension/ocn_filters/event/filters.offerCards'), 999);
		}
	}

	public function offerCards(string &$route, array &$data): void {
		$state = $this->config->get('ocf_listing');
		if (empty($state['selection']) || $state['page'] !== self::PROMOTION
			|| $state['query']['module_id'] !== ($data['module_id'] ?? null)) return;
		$ids = $this->config->get('ocf_offer_ids');
		$allowed = array_flip($state['facets']['ids']);
		$cards = [];
		foreach ($data['products'] as $index => $card) {
			// Prefer the actual card ID if stock changed during rendering.
			$id = preg_match('/name="product_id"\s+value="(\d+)"/', $card, $match)
				? (int)$match[1] : (count($ids) === count($data['products']) ? $ids[$index] : 0);
			if (isset($allowed[$id])) $cards[] = $card;
		}
		$data['products'] = $cards;
		$data['count'] = count($cards);
	}


	// Reuse the exact product source (including OCN Search and native filters).
	// Keep only ids, prices and batch offsets between reads of a large listing.
	public function products(string &$route, array &$args, array &$output): void {
		$query = $args[0] ?? [];
		$page = $this->request->get['route'] ?? '';
		$special = $page === 'product/special';
		if ($special !== str_ends_with($route, 'getSpecials')) return;
		$method = $special ? 'getSpecials' : 'getProducts';
		if ($this->config->get('ocf_listing') !== '' || !$this->assigned($page, $query)) {
			return;
		}
		$this->config->set('ocf_listing', []);
		$cache = $this->registry->get('cache');
		try {
			if ($cache) $this->registry->set('cache', $this->sourceCache($cache));
			$this->calculate($page, $query, $method, $special, $output, (bool)$cache);
		} finally {
			if ($cache) $this->registry->set('cache', $cache);
		}
	}


	private function calculate(string $page, array $query, string $method, bool $special, array &$output, bool $scoped): void {
		$start = getenv('OCN_FILTERS_TIMING') === '1' ? hrtime(true) : null;
		$enabled = $this->options($page, $query);
		$display = $enabled['display'];
		$fixed = $this->config->get('ocf_fixed');
		$selection = $this->selection($enabled, is_array($fixed) ? $fixed : null);
		$currency = $this->session->data['currency'];
		$prices = $offsets = $deals = [];
		$preview = (bool)$this->config->get('ocf_preview');
		$tax = $this->config->get('config_tax');
		$complete = !$scoped && !$query['start'] && count($output) < $query['limit'];
		$batch = $query;
		$batch['limit'] = self::BATCH;
		$batch['start'] = 0;
		$first = [];
		do {
			$rows = $complete ? $output : $this->model_catalog_product->{$method}($batch);
			if (!$batch['start'] && !$preview) $first = $rows;
			foreach ($rows as $row) {
				$id = (int)$row['product_id'];
				$price = (float)$row['special'] ?: (float)$row['price'];
				$price = $this->tax->calculate($price, $row['tax_class_id'], $tax);
				$prices[$id] = (float)$this->currency->format($price, $currency, 0, false);
				if (!$preview) $offsets[$id] = $batch['start'];
				if ($enabled['offers'] && ($special || (float)$row['special'] > 0)) $deals[$id] = true;
			}
			$batch['start'] += self::BATCH;
		} while (!$complete && count($rows) === self::BATCH);

		$this->load->model('extension/ocn_filters/module/filters');
		if ($start !== null) $loaded = hrtime(true);
		$facets = $this->model_extension_ocn_filters_module_filters->facets($prices, $selection, $enabled, $deals);
		$facets['groups'] = array_values(array_filter($facets['groups'],
			static fn($group) => ($display[$group['key']]['visible'] ?? '1') !== '0'));
		usort($facets['groups'], static fn($a, $b) =>
			(int)($display[$a['key']]['order'] ?? 500) <=> (int)($display[$b['key']]['order'] ?? 500));
		if ($page !== self::PROMOTION && ($selection || $scoped) && !$preview) {
			$wanted = array_slice($facets['ids'], max(0, $query['start']), max(1, $query['limit']));
			$found = [];
			foreach (array_unique(array_intersect_key($offsets, array_flip($wanted))) as $offset) {
				$batch['start'] = $offset;
				foreach (!$offset ? $first : $this->model_catalog_product->{$method}($batch) as $row) {
					if (in_array((int)$row['product_id'], $wanted, true)) {
						$found[$row['product_id']] = $row;
					}
				}
			}
			$output = array_values($found);
		}
		if ($start !== null) {
			$this->config->set('ocf_durations', [
				'source' => $loaded - $start,
				'match' => hrtime(true) - $loaded
			]);
		}
		$this->config->set('ocf_listing', compact('facets', 'selection', 'enabled', 'query', 'currency', 'page', 'display'));
	}

	public function total(string &$route, array &$args, int &$output): void {
		$state = $this->config->get('ocf_listing');
		if (!empty($state['selection']) && ($state['page'] === 'product/special' ? str_ends_with($route, 'getTotalSpecials') : ($args[0] ?? []) == $state['query'])) {
			$output = count($state['facets']['ids']);
		}
	}

	// Apply the final head once, after the theme and OCN SEO have built the category.
	private function metadata(array &$data, array $state, array $page): void {
		$head = $data['header'] ?? '';
		$number = max(1, (int)($this->request->get['page'] ?? 1));
		$index = $page && empty($page['noindex']) && $state['facets']['ids'];
		if (!$index) {
			if (!preg_match('~<meta\b[^>]*\bname=["\']robots["\'][^>]*noindex~i', $head)) {
				$head = preg_replace('~<meta\b[^>]*\bname=["\']robots["\'][^>]*>~i', '', $head);
				$head = str_ireplace('</head>', '<meta name="robots" content="noindex, follow"></head>', $head);
			}
			$this->response->addHeader('X-Robots-Tag: noindex, follow');
		}
		if ($page) {
			$escape = static fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
			$data['heading_title'] = $escape($page['h1']);
			$data['description'] = $number === 1 ? nl2br($escape($page['body'])) : '';
			$data['image'] = '';
			if ($number === 1 && $page['image'] && is_file(DIR_IMAGE . $page['image'])) {
				$this->load->model('tool/image');
				$data['image'] = $this->model_tool_image->resize($page['image'], (int)$this->config->get('config_image_category_width'), (int)$this->config->get('config_image_category_height'));
			}
			$data['categories'] = [];
			$canonical = Collections::url($this->registry, $page, $number);
			$data['breadcrumbs'][] = ['text'=>$data['heading_title'],'href'=>$canonical];
			$title = $escape($page['title']) . ($number > 1 ? ' · ' . $number : '');
			$description = $escape($page['meta']);
			$head = preg_replace('~<title\b[^>]*>.*?</title>|<link\b[^>]*\brel=["\'](?:canonical|prev|next|alternate)["\'][^>]*>|<meta\b[^>]*(?:name=["\'](?:description|keywords)["\']|property=["\']og:(?:title|url|description|image)["\'])[^>]*>~is', '', $head);
			$tags = '<title>' . $title . '</title><meta name="description" content="' . $description . '">'
				. '<link rel="canonical" href="' . $canonical . '"><meta property="og:url" content="' . $canonical . '">'
				. '<meta property="og:title" content="' . $title . '"><meta property="og:description" content="' . $description . '">';
			if ($data['image']) $tags .= '<meta property="og:image" content="' . $escape($data['image']) . '">';
			$head = str_ireplace('</head>', $tags . '</head>', $head);
		}
		$data['header'] = $head;
	}

	private function tiles(array $pages): string {
		if (!$pages) return '';
		$items = [];
		foreach ($pages as $p) $items[] = ['href'=>Collections::url($this->registry,$p),'title'=>$p['h1']];
		return $this->load->view('extension/ocn_filters/module/tiles', ['items'=>$items]);
	}

	public function card(string &$route, array &$data): void {
		$pages = Collections::published($this->config);
		$id = (int)($this->request->get['product_id'] ?? 0);
		if (!$pages || !$id) return;
		$this->load->model('catalog/product');
		$row = $this->model_catalog_product->getProduct($id);
		if (!$row) return;
		$price = $this->tax->calculate((float)$row['special'] ?: (float)$row['price'], $row['tax_class_id'], $this->config->get('config_tax'));
		$prices = [$id=>(float)$this->currency->format($price, $this->session->data['currency'],0,false)];
		$deals = (float)$row['special'] > 0 ? [$id=>true] : [];
		$categories = array_column($this->db->query("SELECT category_id FROM " . DB_PREFIX . "product_to_category WHERE product_id=$id")->rows,'category_id');
		$this->load->model('extension/ocn_filters/module/filters');
		$this->load->model('catalog/category');
		$links = $profiles = [];
		foreach ($pages as $p) {
			$category = $p['category'];
			if (!in_array($category,$categories) || !$this->model_catalog_category->getCategory($category)) continue;
			$enabled = $profiles[$category] ??= $this->options('product/category',['filter_category_id'=>$category]);
			$params = Collections::filters($this->registry,$p);
			$choice = $this->selection($enabled,$params);
			if (Collections::query($choice) !== $params) continue;
			if ($this->model_extension_ocn_filters_module_filters->facets($prices,$choice,$enabled,$deals)['ids']) $links[] = $p;
			if (count($links) === 8) break;
		}
		if ($links) $data['content_bottom'] = $this->tiles($links) . ($data['content_bottom'] ?? '');
	}

	public function map(): void {
		$xml = $this->response->getOutput();
		if (!$this->config->get('module_filters_status') || !str_contains($xml, '</sitemapindex>')) return;
		$pages = $this->config->get(Collections::code((int)$this->config->get('config_store_id')));
		if (!is_array($pages)) return;
		$this->load->model('localisation/language');
		$languages = array_column($this->model_localisation_language->getLanguages(),'code','language_id');
		$parts = [];
		foreach ($pages as $p) {
			$lang = $languages[$p['language']] ?? '';
			if ($lang && $p['live'] && empty($p['noindex'])) {
				$href = $this->url->link(Collections::ROUTE . '.sitemap',['language'=>$lang]);
				$parts[$lang] = '<sitemap><loc>' . $href . '</loc></sitemap>';
			}
		}
		$this->response->setOutput(str_replace('</sitemapindex>', implode('', $parts) . '</sitemapindex>', $xml));
	}

	public function links(string &$route, array &$data): void {
		$state = $this->config->get('ocf_listing');
		if ($state && $this->config->get('ocf_rendered')) {
			$data['content_bottom'] = '<template data-ocf-end></template>' . ($data['content_bottom'] ?? '');
		}
		$landing = $this->config->get('ocf_landing') ?: [];
		if ($state && $state['page'] === 'product/category' && !$landing) {
			$tiles = array_filter(Collections::published($this->config), static fn($p) =>
				$p['popular'] && $p['category'] === (int)$state['query']['filter_category_id']);
			if ($tiles) $data['content_top'] = $this->tiles($tiles) . ($data['content_top'] ?? '');
		}
		if (empty($state['selection'])) {
			return;
		}
		$store = (int)$this->config->get('config_store_id');
		if (!$landing && isset($data['header']) && empty($state['query']['start']) && !$this->config->get('ocf_preview')
			&& !$this->config->get('ocf_recorded') && $this->config->get('ocfstat' . $store)
			&& ($this->request->server['REQUEST_METHOD'] ?? '') === 'GET') {
			$this->config->set('ocf_recorded', true);
			require_once DIR_EXTENSION . 'ocn_filters/system/library/stats.php';
			try {
				\OcnFilters\Stats::record($this->db, $store, $state);
			} catch (\Throwable $e) {
				$this->log->write('OCN Filters statistics unavailable');
			}
		}
		if (isset($data['header'])) $this->metadata($data,$state,$landing);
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
		if ($landing) {
			$append = function(string $url) use ($landing): string {
				parse_str(parse_url(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY) ?? '', $args);
				return Collections::url($this->registry, $landing, (int)($args['page'] ?? 1));
			};
		}
		$data['pagination'] = preg_replace_callback('/href="([^"]+)"/', static fn($m) => 'href="' . $append($m[1]) . '"', $data['pagination'] ?? '');
	}
}
