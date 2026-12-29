<?php
namespace OcnFilters;

final class Rules {
	public const EXTRA = ['category','warehouse','fresh','rating','reviews','tag','weight','length','width','height'];
	public const MEASURES = ['weight','length','width','height'];
	public const FIELDS = ['separator','aliases','unit','numeric','convert'];

	public static function text(string $raw): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
	}

	public static function validItems(string $json): bool {
		if (strlen($json) > 48000) return false;
		$items = json_decode($json, true, 4);
		if (!is_array($items) || count($items) > 500) return false;
		foreach ($items as $id => $props) {
			if (!preg_match('/^(?:[1-9]\d{0,9}|[a-f0-9]{16})$/D', (string)$id) || !is_array($props)) return false;
			foreach ($props as $name => $value) {
				if (!is_string($value) || !match ($name) {
					'ru-ru', 'en-gb' => trim($value) !== '' && mb_strlen($value) <= 80 && !preg_match('/[<>[:cntrl:]]/u', $value),
					'hidden' => $value === '1',
					'rank' => preg_match('/^\d{1,3}$/D', $value),
					'color' => preg_match('/^#[a-fA-F0-9]{6}$/D', $value),
					'image' => strlen($value) <= 240 && preg_match('~^catalog/(?:[\pL\pN _-]+/)*[\pL\pN _.-]+\.(png|jpe?g|webp|gif)$~iuD', $value),
					default => false
				}) return false;
			}
		}
		return true;
	}

	public static function dictionary(string $input): ?array {
		$map = [];
		foreach (preg_split('/[\r\n]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) as $line) {
			$parts = array_map('trim', explode('=', $line));
			if (count($parts) !== 2 || in_array('', $parts, true)) return null;
			$key = mb_strtolower($parts[0], 'UTF-8');
			if (isset($map[$key]) && $map[$key] !== $parts[1]) return null;
			$map[$key] = $parts[1];
		}
		return $map;
	}

	// Factors are relative to the base unit of each family. Never infer a family from a bare number.
	private const UNITS = [
		'mm'=>['length',1], 'мм'=>['length',1], 'cm'=>['length',10], 'см'=>['length',10],
		'm'=>['length',1000], 'м'=>['length',1000], 'km'=>['length',1000000], 'км'=>['length',1000000],
		'mg'=>['mass',1], 'мг'=>['mass',1], 'g'=>['mass',1000], 'г'=>['mass',1000],
		'kg'=>['mass',1000000], 'кг'=>['mass',1000000],
		'ml'=>['volume',1], 'мл'=>['volume',1], 'l'=>['volume',1000], 'л'=>['volume',1000],
		'mb'=>['storage',1], 'мб'=>['storage',1], 'gb'=>['storage',1000], 'гб'=>['storage',1000],
		'tb'=>['storage',1000000], 'тб'=>['storage',1000000],
		'mib'=>['binary',1], 'gib'=>['binary',1024], 'tib'=>['binary',1048576]
	];

	// A decimal comma between digits is never a list separator.
	public static function parse(string $raw, array $rule): array {
		if (empty($rule['separator']) && empty($rule['aliases']) && empty($rule['numeric'])) {
			$text = self::text($raw);
			return [$text === '' ? [] : [[$text,null]], []];
		}
		$sep = $rule['separator'] ?? '';
		$parts = match ($sep) {
			',' => preg_split('/(?<!\d),|,(?!\d)/u', $raw),
			'line' => preg_split('/[\r\n]+/', $raw),
			';','|' => explode($sep, $raw),
			default => [$raw]
		};
		$map = self::dictionary($rule['aliases'] ?? '') ?? [];
		$unit = $rule['unit'] ?? '';
		$result = [];
		$issues = [];
		foreach ($parts as $part) {
			$name = self::text($part);
			if ($name === '') continue;
			$name = $map[mb_strtolower($name, 'UTF-8')] ?? $name;
			$number = null;
			if (($rule['numeric'] ?? '') === '1') {
				if (!preg_match('/^([+-]?\d{1,14}(?:[.,]\d{1,8})?)\s*(.*?)$/uD', $name, $m)) {
					$issues[] = $name;
					continue;
				}
				$number = (float)str_replace(',', '.', $m[1]);
				$from = mb_strtolower($m[2]);
				$to = mb_strtolower($unit);
				if ($from !== '' && $from !== $to) {
					if (($rule['convert'] ?? '') !== '1' || !isset(self::UNITS[$from], self::UNITS[$to])
						|| self::UNITS[$from][0] !== self::UNITS[$to][0]) {
						$issues[] = $name;
						continue;
					}
					$scaled = round($number * (self::UNITS[$from][1] / self::UNITS[$to][1]), 8);
					if (abs($scaled) >= 1e14 || ($scaled == 0 && $number != 0)) {
						$issues[] = $name;
						continue;
					}
					$number = $scaled;
				}
				$name = self::decimal($number) . ($unit === '' ? '' : ' ' . $unit);
			}
			$result[mb_strtolower($name)] ??= [$name, $number];
		}
		return [array_values($result), $issues];
	}

	public static function decimal(float $value): string {
		return rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
	}

	// Resolve the dependency order without changing the product selection.
	// A loop may appear after moving a category to a different parent.
	public static function dependencyOrder(array $keys, array $parents): ?array {
		$remaining = array_fill_keys($keys,true);
		$order = [];
		foreach ($keys as $key) {
			$path = [];
			while (isset($remaining[$key])) {
				if (isset($path[$key])) return null;
				$path[$key] = true;
				$key = $parents[$key] ?? '';
			}
			foreach (array_reverse(array_keys($path)) as $node) {
				unset($remaining[$node]);
				$order[] = $node;
			}
		}
		return $order;
	}

	public static function range(string $key, array $rule): bool {
		return in_array($key, self::MEASURES, true)
			|| ($key[0] === 'a' && ($rule['numeric'] ?? '') === '1' && ($rule['mode'] ?? '') === 'range');
	}
}
