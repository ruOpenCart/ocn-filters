<?php
namespace Opencart\Catalog\Model\Extension\OcnFilters\Module;

use OcnFilters\Rules;
require_once dirname(__DIR__, 3) . '/system/library/rules.php';

class Filters extends \Opencart\System\Engine\Model {
	/**
	 * The catalog supplies product IDs in listing order and prices in the display currency.
	 * Keep only a batch of product memberships in memory, even on large categories.
	 */
	public function facets(array $products, array $selected, array $enabled, array $deals = [], ?int $store = null): array {
		$display = $enabled['display'] ?? [];
		$store ??= (int)$this->config->get('config_store_id');
		$extra = array_intersect_key(array_filter($enabled),array_flip(Rules::EXTRA));
		$ranges = [];
		$groups = [];
		$filters = [];
		$ids = [];
		$stock_count = 0;
		$min = !empty($enabled['price']) ? ($selected['min'] ?? null) : null;
		$max = !empty($enabled['price']) ? ($selected['max'] ?? null) : null;
		$stock_only = !empty($enabled['stock']) && !empty($selected['stock']);

		foreach ($selected as $key => $values) {
			if (preg_match('/^(a[1-9]\d*|weight|length|width|height)_(from|to)$/D', $key, $m)) {
				$ranges[$m[1]][$m[2]] = $values;
				continue;
			}
			if (!is_array($values) || !$values) {
				continue;
			}

			if (isset($extra[$key]) || ($key === 'deal' && !empty($enabled['offers']))
				|| ($key[0] === 'f' && !empty($enabled['native']))
				|| ($key === 'brand' && !empty($enabled['brand']))
				|| (preg_match('/^o[1-9]\d*$/D', $key) && !empty($enabled['options']))
				|| (preg_match('/^a[1-9]\d*$/D', $key) && !empty($enabled['attributes']))) {
				$filters[$key] = array_fill_keys($values, true);
			}
		}

		$variants = !empty($enabled['variants']) && (!empty($enabled['options']) || !empty($enabled['stock']));
		$masters = null;
		// OpenCart has no default master_id index. Keep this lookup local to one
		// calculation and fall back to the full check for dense variant catalogs.
		if ($variants && count($products) > 10000) {
			$rows = $this->db->query("SELECT DISTINCT master_id FROM " . DB_PREFIX . "product WHERE master_id > 0 LIMIT 5001")->rows;
			if (count($rows) <= 5000) $masters = array_fill_keys(array_column($rows, 'master_id'), true);
			unset($rows);
		}
		// Larger batches amortize repeated scans of the unindexed option tables.
		$batchSize = count($products) >= 10000 ? 5000 : 2000;
		foreach (array_chunk($products, $batchSize, true) as $batch) {
			$members = $numbers = [];
			$stock = [];
			$in = $this->idPredicate($batch);
			$this->collect($in, $enabled, $groups, $members, $stock, $store, $numbers);
			if ($extra) $this->extra($in, $enabled, $groups, $members, $numbers, $store, (int)$this->config->get('config_language_id'));
			$sets = $variants && ($masters === null || array_intersect_key($batch, $masters))
				? $this->families($in, $enabled, $groups, $stock, $members, $store) : [];

			foreach ($batch as $id => $price) {
				if (isset($deals[$id])) {
					if (!isset($groups['deal'])) $this->register($groups, 'deal', '', '1', '');
					$members[$id]['deal'][1] = true;
				}
				if (($min !== null && $price < $min) || ($max !== null && $price > $max)) {
					continue;
				}

				$values = $members[$id] ?? [];
				foreach ($ranges as $key => $bounds) {
					foreach ($numbers[$id][$key] ?? [] as $n) {
						if ($n >= ($bounds['from'] ?? -INF) && $n <= ($bounds['to'] ?? INF)) continue 2;
					}
					continue 2;
				}
				$choices = empty($sets[$id]) ? [$values] : array_map(static fn($options) => $values + $options, $sets[$id]);
				if ($this->matchCard($choices, $filters, $groups, !empty($stock[$id]), $stock_only, $stock_count)) $ids[] = (int)$id;
			}
		}

		// Keep stale choices removable even after the last matching product disappeared.
		foreach ($filters as $key => $wanted) {
			foreach ($wanted as $value => $_) {
				$this->register($groups, $key, '', (string)$value, '#' . $value);
				$groups[$key]['values'][$value]['selected'] = true;
			}
		}

		foreach ($ranges as $key => $_) $groups[$key] ??= ['key'=>$key,'name'=>$key,'values'=>[]];
		foreach ($groups as $key => &$group) {
			$rule = $display[$key] ?? [];
			if (Rules::range($key, $rule)) {
				$group['range'] = true;
				$group['unit'] ??= $rule['unit'] ?? '';
				$group['min'] ??= 0;
				$group['max'] ??= 0;
				$group['values'] = [];
				continue;
			}
			$group['mode'] = $rule['mode'] ?? '';
			$pins = array_flip(array_map('trim', explode('|', $rule['pins'] ?? '')));
			$group['values'] = array_values($group['values']);
			usort($group['values'], static fn($a,$b) =>
				(($pins[$a['name']] ?? PHP_INT_MAX) <=> ($pins[$b['name']] ?? PHP_INT_MAX))
				?: (isset($a['number'],$b['number']) ? $a['number'] <=> $b['number'] : strnatcasecmp($a['name'],$b['name'])));
		}
		unset($group);

		$low = $products && !empty($enabled['price']) ? (float)min($products) : 0.0;
		$high = $products && !empty($enabled['price']) ? (float)max($products) : 0.0;
		$bins = [];
		if (!empty($enabled['counts']) && $high > $low) {
			// Keep the scale fixed while the customer changes the selection.
			$bins = array_fill(0, 10, ['count'=>0,'from'=>null,'to'=>null]);
			foreach ($ids as $id) {
				$price = $products[$id];
				$i = min(9, (int)(10 * ($price - $low) / ($high - $low)));
				$bins[$i]['count']++;
				$bins[$i]['from'] = min($bins[$i]['from'] ?? $price, $price);
				$bins[$i]['to'] = max($bins[$i]['to'] ?? $price, $price);
			}
		}

		return [
			'bins'        => $bins,
			'ids'         => $ids,
			'groups'      => array_values($groups),
			'stock_count' => $stock_count,
			'min'         => $low,
			'max'         => $high
		];
	}

	private function idPredicate(array $batch): \Closure {
		$ids = array_keys($batch);
		// Build the predicate once. The same IDs filter several tables with different aliases.
		if (count($ids) >= 64 && count(array_filter($ids, 'is_int')) === count($ids)) {
			$first = min($ids);
			$last = max($ids);
			if ($last - $first === count($ids) - 1) {
				return static fn(string $column) => "$column BETWEEN $first AND $last";
			}

			// A run starts exactly where the preceding ID is absent. Don't change listing order.
			$starts = [];
			foreach ($ids as $id) {
				if (!array_key_exists($id - 1, $batch)) {
					$starts[] = $id;
					if (count($starts) > 8) break;
				}
			}
			if (count($starts) <= 8) {
				sort($starts, SORT_NUMERIC);
				$parts = [];
				foreach ($starts as $start) {
					$end = $start;
					while ($end < $last && array_key_exists($end + 1, $batch)) $end++;
					$parts[] = $end === $start ? "{id} = $start" : "{id} BETWEEN $start AND $end";
				}
				$pattern = '(' . implode(' OR ', $parts) . ')';
				return static fn(string $column) => str_replace('{id}', $column, $pattern);
			}
		}
		$list = implode(',', array_map('intval', $ids));
		return static fn(string $column) => "$column IN ($list)";
	}

	// Numeric ranges need two extrema per group and only the current batch of product values.
	private function number(array &$groups, array &$numbers, int $id, string $key, string $title, float $value): void {
		$groups[$key] ??= ['key'=>$key,'name'=>$title,'values'=>[]];
		$groups[$key]['min'] = min($groups[$key]['min'] ?? $value, $value);
		$groups[$key]['max'] = max($groups[$key]['max'] ?? $value, $value);
		$numbers[$id][$key][] = $value;
	}

	private function extra(\Closure $in, array $enabled, array &$groups, array &$members, array &$numbers, int $store, int $language): void {
		$prefix = DB_PREFIX;
		$display = $enabled['display'] ?? [];
		$add = function(int $id, string $key, string $value, string $name) use (&$groups, &$members) {
			$this->register($groups, $key, '', $value, $name);
			$members[$id][$key][$value] = true;
		};
		if (!empty($enabled['category'])) {
			$parent = (int)($enabled['parent'] ?? 0);
			$join = $parent ? " JOIN {$prefix}category_path cp ON cp.category_id=pc.category_id
				JOIN {$prefix}category c ON c.category_id=cp.path_id AND c.parent_id=$parent" :
				" JOIN {$prefix}category c ON c.category_id=pc.category_id";
			$sql = "SELECT pc.product_id,c.category_id,d.name FROM {$prefix}product_to_category pc $join
				JOIN {$prefix}category_description d ON d.category_id=c.category_id AND d.language_id=$language
				JOIN {$prefix}category_to_store s ON s.category_id=c.category_id AND s.store_id=$store
				WHERE {$in('pc.product_id')} AND c.status=1";
			foreach ($this->db->query($sql)->rows as $row) {
				$add($row['product_id'], 'category', $row['category_id'], $this->text($row['name']));
			}
		}
		if (!empty($enabled['reviews'])) {
			foreach ($this->db->query("SELECT DISTINCT product_id FROM {$prefix}review WHERE status=1 AND {$in('product_id')}")->rows as $row) {
				$add($row['product_id'], 'reviews', '1', '');
			}
		}
		$units = [];
		foreach (['weight','length'] as $type) {
			if ($type === 'weight' ? empty($enabled['weight']) : empty($enabled['length']) && empty($enabled['width']) && empty($enabled['height'])) continue;
			$target = (int)$this->config->get('config_' . $type . '_class_id');
			$key = $type . '_class_id';
			$rows = $this->db->query("SELECT u.$key,u.value,d.unit FROM {$prefix}{$type}_class u
				LEFT JOIN {$prefix}{$type}_class_description d ON u.$key=d.$key AND d.language_id=$language")->rows;
			$units[$type] = [array_column($rows,'value',$key), $target, array_column($rows,'unit',$key)[$target] ?? ''];
		}
		$days = (int)($display['fresh']['days'] ?? 30);
		if (!$units && empty($enabled['warehouse']) && empty($enabled['fresh']) && empty($enabled['tag']) && empty($enabled['rating'])) return;
		$sql = "SELECT p.product_id, p.stock_status_id, ss.name, p.rating, d.tag, p.weight,p.weight_class_id,
			p.length,p.width,p.height,p.length_class_id, (p.date_added BETWEEN DATE_SUB(NOW(),INTERVAL $days DAY) AND NOW()) AS fresh
			FROM {$prefix}product p JOIN {$prefix}product_description d ON d.product_id=p.product_id AND d.language_id=$language
			LEFT JOIN {$prefix}stock_status ss ON ss.stock_status_id=p.stock_status_id AND ss.language_id=$language
			WHERE {$in('p.product_id')}";
		foreach ($this->db->query($sql)->rows as $row) {
			$id = (int)$row['product_id'];
			if (!empty($enabled['warehouse']) && $row['name'] !== null) $add($id,'warehouse',$row['stock_status_id'],$this->text($row['name']));
			if (!empty($enabled['fresh']) && $row['fresh']) $add($id,'fresh','1',(string)$days);
			if (!empty($enabled['rating']) && $row['rating'] > 0) $add($id,'rating',$row['rating'],$row['rating'] . ' ★');
			if (!empty($enabled['tag'])) {
				foreach (explode(',', $row['tag'] ?? '') as $tag) {
					$name = $this->text($tag);
					if ($name !== '') $add($id,'tag',substr(hash('sha256',mb_strtolower($name)),0,16),$name);
				}
			}
			foreach (Rules::MEASURES as $key) {
				if (empty($enabled[$key]) || (float)$row[$key] <= 0) continue;
				$type = $key === 'weight' ? 'weight' : 'length';
				[$factors,$target,$unit] = $units[$type];
				$source = (int)$row[$type . '_class_id'];
				if (empty($factors[$source]) || empty($factors[$target])) continue;
				$n = round($row[$key] * $factors[$target] / $factors[$source], 8);
				$this->number($groups,$numbers,$id,$key,'',$n);
				$groups[$key]['unit'] = $unit;
			}
		}
	}

	// Each returned set is one purchasable combination. Only the original card is counted.
	private function families(\Closure $in, array $enabled, array &$groups, array &$stock, array &$members, int $store): array {
		$language = (int)$this->config->get('config_language_id');
		$p = DB_PREFIX;
		$rows = $this->db->query("SELECT v.product_id, v.master_id, (v.status=1 AND v.date_available<=NOW() AND s.store_id IS NOT NULL AND d.language_id IS NOT NULL) AS active
			FROM {$p}product v LEFT JOIN {$p}product_to_store s ON s.product_id=v.product_id AND s.store_id=$store
			LEFT JOIN {$p}product_description d ON d.product_id=v.product_id AND d.language_id=$language
			WHERE {$in('v.master_id')}")->rows;
		$sets = $children = [];
		foreach ($rows as $row) {
			$master = (int)$row['master_id'];
			if (!isset($sets[$master])) {
				$sets[$master] = [];
				$stock[$master] = false;
				foreach (array_keys($members[$master] ?? []) as $key) {
					if ($key[0] === 'o') unset($members[$master][$key]);
				}
			}
			if ($row['active']) $children[(int)$row['product_id']] = $master;
		}
		foreach (array_chunk($children, 2000, true) as $batch) {
			$values = $available = [];
			$this->collect($this->idPredicate($batch), ['options'=>!empty($enabled['options']),'stock'=>true], $groups, $values, $available, $store);
			foreach ($batch as $child => $master) {
				if (empty($available[$child])) continue;
				$stock[$master] = true;
				$sets[$master][] = $values[$child] ?? [];
			}
		}
		return $sets;
	}

	private function matchCard(array $sets, array $filters, array &$groups, bool $available, bool $stock_only, int &$stock_count): bool {
		$hit = false;
		$seen = [];
		$multiple = count($sets) > 1;
		foreach ($sets as $values) {
			$miss = null;
			foreach ($filters as $key => $wanted) {
				// A single choice only needs a hash lookup.
				$matches = count($wanted) === 1
					? isset($values[$key][array_key_first($wanted)])
					: (bool)array_intersect_key($values[$key] ?? [], $wanted);
				if (!$matches) {
					if ($miss !== null) continue 2;
					$miss = $key;
				}
			}
			if ($miss === null) $hit = true;
			if ($stock_only && !$available) continue;
			foreach ($values as $key => $matches) {
				if ($miss !== null && $miss !== $key) continue;
				foreach ($matches as $value => $_) {
					if ($multiple && isset($seen[$key][$value])) continue;
					$groups[$key]['values'][$value]['count']++;
					if ($multiple) $seen[$key][$value] = true;
				}
			}
		}
		if ($hit && $available) $stock_count++;
		return $hit && (!$stock_only || $available);
	}

	private function register(array &$groups, string $key, string $title, string $id, string $name): void {
		$groups[$key] ??= ['key' => $key, 'name' => $title, 'values' => []];
		$groups[$key]['values'][$id] ??= ['id' => $id, 'name' => $name, 'count' => 0, 'selected' => false];
	}

	private function text(string $value): string {
		$value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
	}

	private function collect(\Closure $in, array $enabled, array &$groups, array &$members, array &$stock, ?int $store, array &$numbers = []): void {
		$language = (int)$this->config->get('config_language_id');
		$store ??= (int)$this->config->get('config_store_id');
		$variants = $children = [];

		if (!empty($enabled['brand']) || !empty($enabled['stock']) || !empty($enabled['options'])) {
			$query = $this->db->query("SELECT p.product_id, p.quantity, p.minimum, p.master_id, p.variant, p.`override`, m.manufacturer_id, m.name
				FROM `" . DB_PREFIX . "product` p
				LEFT JOIN `" . DB_PREFIX . "manufacturer_to_store` ms ON ms.manufacturer_id = p.manufacturer_id AND ms.store_id = " . $store . "
				LEFT JOIN `" . DB_PREFIX . "manufacturer` m ON m.manufacturer_id = ms.manufacturer_id
				WHERE {$in('p.product_id')}");

			foreach ($query->rows as $row) {
				$id = (int)$row['product_id'];
				$stock[$id] = (int)$row['quantity'] >= max(1, (int)$row['minimum']);

				if (!empty($row['master_id'])) $children[$id] = true;
				if (!empty($row['override'])) {
					$overrides = json_decode($row['override'], true)['variant'] ?? [];
					$variant = json_decode($row['variant'] ?? '', true) ?? [];

					foreach ($overrides as $option => $fixed) {
						if ($fixed) {
							$variants[$id][$option] = (array)($variant[$option] ?? []);
						}
					}
				}

				if (!empty($enabled['brand']) && !empty($row['manufacturer_id'])) {
					$value = (string)$row['manufacturer_id'];
					if (!isset($groups['brand']['values'][$value])) {
						$this->register($groups, 'brand', '', $value, $this->text($row['name']));
					}
					$members[$id]['brand'][$value] = true;
				}
			}
		}

		if (!empty($enabled['options']) || !empty($enabled['stock'])) {
			// Keep required options with no available values in the result (LEFT JOIN).
			$query = $this->db->query("SELECT p.product_id, po.product_option_id, po.option_id, po.required, od.name AS title,
					pv.product_option_value_id, pv.option_value_id, vd.name
				FROM `" . DB_PREFIX . "product` p
				JOIN `" . DB_PREFIX . "product_option` po ON po.product_id = IF(p.master_id, p.master_id, p.product_id)
				JOIN `" . DB_PREFIX . "option` o ON o.option_id = po.option_id AND o.type IN ('select','radio','checkbox')
				JOIN `" . DB_PREFIX . "option_description` od ON od.option_id = po.option_id AND od.language_id = " . $language . "
				LEFT JOIN `" . DB_PREFIX . "product_option_value` pv ON pv.product_option_id = po.product_option_id
					AND pv.product_id = po.product_id AND (pv.subtract = 0 OR pv.quantity >= GREATEST(1, p.minimum))
				LEFT JOIN `" . DB_PREFIX . "option_value_description` vd ON vd.option_value_id = pv.option_value_id
					AND vd.option_id = po.option_id AND vd.language_id = " . $language . "
				WHERE {$in('p.product_id')} ORDER BY o.sort_order, po.option_id");

			$required = [];

			foreach ($query->rows as $row) {
				$id = (int)$row['product_id'];
				$option = (int)$row['product_option_id'];
				$fixed = $variants[$id][$option] ?? null;

				if ($row['required']) {
					$required[$id][$option] ??= false;
				}

				if (!$row['option_value_id'] || $row['name'] === null || ($fixed !== null && !in_array($row['product_option_value_id'], $fixed))) {
					continue;
				}

				if ($row['required']) {
					$required[$id][$option] = true;
				}

				if (!empty($enabled['options'])) {
					$key = 'o' . $row['option_id'];
					$value = (string)$row['option_value_id'];
					if (!isset($groups[$key]['values'][$value])) {
						$this->register($groups, $key, $this->text($row['title']), $value, $this->text($row['name']));
					}
					$members[$id][$key][$value] = true;
				}
			}

			foreach ($required as $id => $options) {
				if (in_array(false, $options, true)) {
					$stock[$id] = false;
				}
			}
		}

		foreach ($children as $id => $_) {
			if (!empty($stock[$id])) continue;
			foreach (array_keys($members[$id] ?? []) as $key) {
				if ($key[0] === 'o') unset($members[$id][$key]);
			}
		}

		if (!empty($enabled['native'])) {
			$sql = "SELECT pf.product_id, pf.filter_id, fd.name, gd.name AS title, gd.filter_group_id
				FROM " . DB_PREFIX . "product_filter pf
				JOIN " . DB_PREFIX . "filter fl ON fl.filter_id = pf.filter_id
				JOIN " . DB_PREFIX . "filter_description fd ON fd.filter_id = pf.filter_id AND fd.language_id = " . $language . "
				JOIN " . DB_PREFIX . "filter_group_description gd ON gd.filter_group_id = fl.filter_group_id AND gd.language_id = fd.language_id
				WHERE {$in('pf.product_id')} ORDER BY gd.filter_group_id";
			foreach ($this->db->query($sql)->rows as $row) {
				$key = 'f' . $row['filter_group_id'];
				$value = (string)$row['filter_id'];
				if (!isset($groups[$key]['values'][$value])) {
					$this->register($groups, $key, $this->text($row['title']), $value, $this->text($row['name']));
				}
				$members[$row['product_id']][$key][$value] = true;
			}
		}

		if (!empty($enabled['attributes'])) {
			$query = $this->db->query("SELECT pa.product_id, pa.attribute_id, ad.name, pa.text
				FROM `" . DB_PREFIX . "product_attribute` pa
				JOIN `" . DB_PREFIX . "attribute_description` ad ON ad.attribute_id = pa.attribute_id AND ad.language_id = pa.language_id
				WHERE pa.language_id = " . $language . " AND {$in('pa.product_id')} ORDER BY pa.attribute_id");

			foreach ($query->rows as $row) {
				$key = 'a' . $row['attribute_id'];
				$rule = $enabled['display'][$key] ?? [];
				$raw = (string)$row['text'];
				$parts = $parsed[$key][$raw] ??= Rules::parse($raw, $rule)[0];
				foreach ($parts as [$name, $number]) {
					if ($number !== null && Rules::range($key, $rule)) {
						$this->number($groups,$numbers,$row['product_id'],$key,$groups[$key]['name'] ?? $this->text($row['name']),$number);
						continue;
					}
					$value = $hashes[$name] ??= substr(hash('sha256', mb_strtolower($name, 'UTF-8')), 0, 16);
					if (!isset($groups[$key]['values'][$value])) {
						$this->register($groups, $key, $this->text($row['name']), $value, $name);
					}
					if ($number !== null) $groups[$key]['values'][$value]['number'] = $number;
					$members[(int)$row['product_id']][$key][$value] = true;
				}
			}
		}
	}
}
