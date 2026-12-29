<?php
namespace OcnFilters;

final class Collections {
	public const ROUTE = 'extension/ocn_filters/module/landing';

	public static function code(int $store): string {
		return 'ocfl' . $store;
	}

	// Store only stable facet keys and values, never the supplied URL or its host.
	public static function parse(string $source, int $category): array {
		if (strlen($source) > 4096) return [];
		parse_str(explode('#', explode('?', $source, 2)[1] ?? ltrim($source, '?'))[0], $args);
		if (isset($args['path']) && (!is_string($args['path']) || (int)basename(str_replace('_','/',$args['path'])) !== $category)) return [];
		if (isset($args['filter']) && $args['filter'] !== '') return [];
		if (isset($args['route']) && $args['route'] !== 'product/category') return [];
		$filters = [];
		foreach ($args as $key => $value) {
			if (!str_starts_with($key, 'ocf_')) continue;
			if (!is_string($value) || strlen($value) > 512) return [];
			$name = substr($key, 4);
			if (preg_match('/^(min|max|(a[1-9]\d{0,9}|weight|length|width|height)_(from|to))$/D', $name)) {
				if (!preg_match('/^-?\d{1,14}([.,]\d{1,8})?$/D', $value)) return [];
				$number = (float)str_replace(',', '.', $value);
				if (in_array($name, ['min','max'], true) && $number < 0) return [];
				$filters[$key] = Rules::decimal($number);
				continue;
			}
			$pattern = match (true) {
				in_array($name, ['stock','fresh','reviews','deal'], true) => '/^1$/D',
				$name === 'rating' => '/^[1-5]$/D',
				(bool)preg_match('/^(tag|a[1-9]\d{0,9})$/D',$name) => '/^[a-f0-9]{16}$/D',
				(bool)preg_match('/^(brand|category|warehouse|[fo][1-9]\d{0,9})$/D',$name) => '/^[1-9]\d{0,9}$/D',
				default => null
			};
			if (!$pattern) return [];
			$values = array_unique(explode(',', $value));
			foreach ($values as $v) if (!preg_match($pattern, $v)) return [];
			sort($values, SORT_STRING);
			$filters[$key] = implode(',', $values);
		}
		foreach ($filters as $key => $value) {
			$end = $key === 'ocf_min' ? 'ocf_max' : (str_ends_with($key, '_from') ? substr($key, 0, -5) . '_to' : '');
			if (isset($filters[$end]) && $value > $filters[$end]) [$filters[$key],$filters[$end]] = [$filters[$end],$value];
		}
		ksort($filters);
		return $filters;
	}

	public static function published(object $config): array {
		if (!$config->get('module_filters_status')) return [];
		$key = self::code((int)$config->get('config_store_id'));
		$pages = $config->get($key);
		return is_array($pages) ? array_filter($pages, static fn($p) => $p['live'] && $p['language'] === (int)$config->get('config_language_id')) : [];
	}

	public static function url(object $registry, array $page, int $number = 1): string {
		$args = ['language'=>$registry->get('config')->get('config_language'), 'oc_pick'=>$page['slug']];
		if ($number > 1) $args['page'] = $number;
		return $registry->get('url')->link(self::ROUTE, $args);
	}

	public static function filters(object $registry, array $page): array {
		$params = $page['filters'];
		ksort($params);
		$base = $registry->get('config')->get('config_currency');
		$current = $registry->get('session')->data['currency'];
		foreach (['ocf_min','ocf_max'] as $key) {
			if (isset($params[$key]) && $current !== $base) {
				// The facet model compares rounded display prices. Use the same
				// precision at the boundary so an exact match survives a currency switch.
				$params[$key] = Rules::decimal((float)$registry->get('currency')->format((float)$params[$key], $current, 0, false));
			}
		}
		return $params;
	}

	public static function query(array $selection): array {
		$out = [];
		foreach ($selection as $key => $values) {
			if (is_array($values)) sort($values, SORT_STRING);
			$out['ocf_' . $key] = is_array($values) ? implode(',', $values) : (string)$values;
		}
		ksort($out);
		return $out;
	}
}
