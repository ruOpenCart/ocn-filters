<?php
namespace OcnFilters;

final class Rules {
	public const EXTRA = ['category','warehouse','fresh','rating','reviews','tag','weight','length','width','height'];
	public const MEASURES = ['weight','length','width','height'];
	public const FIELDS = ['separator','aliases','unit','numeric'];

	public static function text(string $raw): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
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
				if (!preg_match('/^([+-]?\d{1,14}(?:[.,]\d{1,8})?)\s*(.*?)$/uD', $name, $m)
					|| ($m[2] !== '' && mb_strtolower($m[2]) !== mb_strtolower($unit))) {
					$issues[] = $name;
					continue;
				}
				$number = (float)str_replace(',', '.', $m[1]);
				$name = self::decimal($number) . ($unit === '' ? '' : ' ' . $unit);
			}
			$result[] = [$name, $number];
		}
		return [$result, $issues];
	}

	public static function decimal(float $value): string {
		return rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
	}

	public static function range(string $key, array $rule): bool {
		return in_array($key, self::MEASURES, true)
			|| ($key[0] === 'a' && ($rule['numeric'] ?? '') === '1' && ($rule['mode'] ?? '') === 'range');
	}
}
