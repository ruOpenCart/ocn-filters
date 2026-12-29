<?php
namespace OcnFilters;

// One aggregate per day and combination. Never persist a URL, query text, session or customer.
final class Stats {
	public static function code(int $store): string {
		return 'ocfstat' . $store;
	}

	public static function setup(object $db): void {
		$db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_filters_stats (
			store_id INT NOT NULL, day DATE NOT NULL, signature CHAR(64) NOT NULL,
			selection TEXT NOT NULL, hits BIGINT UNSIGNED NOT NULL, misses BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY(store_id,day,signature)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public static function record(object $db, int $store, array $state): void {
		$choice = Collections::query($state['selection']);
		if (!$choice || count($choice)>30) return;
		// Collapse free numeric input to the type of bound. Keep only catalog value IDs.
		foreach ($choice as $key=>$value) {
			if (preg_match('/^ocf_(min|max)$|_(from|to)$/D',$key)) $choice[$key] = '*';
		}
		$selection = json_encode($choice,JSON_THROW_ON_ERROR);
		if (strlen($selection)>2048) return;
		// Keep the existing CHAR(64) primary key. Legacy hashes contain no colon.
		$category = $state['page'] === 'product/category' ? (int)($state['query']['filter_category_id'] ?? 0) : 0;
		$hash = substr('c' . $category . ':' . hash('sha256',$selection),0,64);
		$miss = (int)!$state['facets']['ids'];
		$table = DB_PREFIX . 'ocn_filters_stats';
		$db->query("INSERT INTO $table (store_id,day,signature,selection,hits,misses)
			VALUES ($store,CURRENT_DATE,'$hash','" . $db->escape($selection) . "',1,$miss)
			ON DUPLICATE KEY UPDATE hits=hits+1,misses=misses+$miss");
		if ($db->countAffected() === 1) {
			$db->query("DELETE FROM $table WHERE store_id=$store AND day < CURRENT_DATE - INTERVAL 29 DAY LIMIT 100");
		}
	}

	public static function report(object $db, int $store, int $days = 30, int $category = 0): array {
		$offset = $days - 1;
		$table = DB_PREFIX . 'ocn_filters_stats';
		$where = "store_id=$store AND day BETWEEN CURRENT_DATE - INTERVAL $offset DAY AND CURRENT_DATE";
		if ($category > 0) $where .= " AND signature LIKE 'c$category:%'";
		if ($category === -1) $where .= " AND signature NOT LIKE '%:%'";
		if ($category === -2) $where .= " AND signature LIKE 'c0:%'";
		$data = ['popular'=>[], 'pairs'=>[], 'empty'=>[], 'hits'=>0, 'misses'=>0];
		// Paginate the daily counters so the number of combinations does not determine peak PHP memory.
		$after = '';
		do {
			$rows = $db->query("SELECT day,signature,selection,hits,misses FROM $table WHERE $where $after ORDER BY day,signature LIMIT 500")->rows;
			foreach ($rows as $row) {
				$data['hits'] += (int)$row['hits'];
				$data['misses'] += (int)$row['misses'];
				$keys = [];
				foreach (json_decode($row['selection'],true) as $key=>$_) {
					$name = preg_replace('/_(from|to)$/D','',substr($key,4));
					$keys[in_array($name,['min','max'],true) ? 'price' : $name] = true;
				}
				foreach ($keys as $key=>$_) $data['popular'][$key] = ($data['popular'][$key] ?? 0) + $row['hits'];
			}
			if ($rows) $after = "AND (day,signature)>('" . $db->escape($row['day']) . "','" . $db->escape($row['signature']) . "')";
		} while (count($rows) === 500);
		arsort($data['popular']);
		$data['popular'] = array_slice($data['popular'],0,20,true);
		foreach (['pairs'=>'hits','empty'=>'misses'] as $key=>$metric) {
			$condition = $key === 'pairs' ? ' AND JSON_LENGTH(selection)>1' : '';
			$rows = $db->query("SELECT MIN(selection) AS selection,SUM($metric) AS total FROM $table
				WHERE $where $condition GROUP BY SHA2(selection,256) HAVING SUM($metric)>0 ORDER BY total DESC,MIN(signature) LIMIT 20")->rows;
			foreach ($rows as $row) $data[$key][urldecode(http_build_query(json_decode($row['selection'],true),'',' & '))] = (int)$row['total'];
		}
		return $data;
	}
	// Resolve only values in the displayed rows, in one query per value type.
	public static function labels(object $db, int $language, array $report): array {
		$tables = [
			'brand'=>['manufacturer','manufacturer_id'],
			'o'=>['option_value_description','option_value_id'],
			'f'=>['filter_description','filter_id'],
			'category'=>['category_description','category_id'],
			'warehouse'=>['stock_status','stock_status_id']
		];
		$wanted = $labels = [];
		foreach ($report['pairs'] + $report['empty'] as $choice=>$_) {
			foreach (explode(' & ', $choice) as $part) {
				if (!preg_match('/^ocf_(brand|category|warehouse|[of]\d+)=([\d,]+)$/D',$part,$m)) continue;
				$type = preg_replace('/\d+$/','',$m[1]);
				foreach (explode(',',$m[2]) as $id) $wanted[$type][(int)$id] = true;
			}
		}
		foreach ($wanted as $type=>$ids) {
			[$table,$key] = $tables[$type];
			$where = $type === 'brand' ? '' : " AND language_id=$language";
			$list = implode(',',array_keys($ids));
			foreach ($db->query("SELECT $key,name FROM " . DB_PREFIX . "$table WHERE $key IN ($list)$where")->rows as $row) {
				$labels[$type][$row[$key]] = Rules::text($row['name']);
			}
		}
		return $labels;
	}
}
