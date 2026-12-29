<?php
namespace Opencart\Admin\Model\Extension\OcnFilters\Module;

require_once __DIR__ . '/landing.php';

final class Batch extends Landing {
	private const HEADER = ['category','language','slug','source','h1','title','meta','body','image','popular'];
	private const LIMIT = 50;

	public function export(int $store): string {
		$file = fopen('php://temp','w+');
		$pages = $this->pages($store);
		$header = self::HEADER;
		if (array_filter(array_column($pages,'noindex'))) $header[] = 'noindex';
		fputcsv($file,$header,';','"','');
		foreach ($pages as $page) {
			$row = [];
			foreach ($header as $key) {
				$value = in_array($key,['popular','noindex'],true) ? (string)(int)($page[$key] ?? 0) : (string)$page[$key];
				// Protect spreadsheet users and reversibly escape leading apostrophes.
				$row[] = preg_match("/^[\\s\\pZ]*[=+@'\\-]/u",$value) ? "'" . $value : $value;
			}
			fputcsv($file,$row,';','"','');
		}
		rewind($file);
		return "\xEF\xBB\xBF" . stream_get_contents($file);
	}

	private function slug(string $value): string {
		$value = strtr(mb_strtolower($value), array_combine(
			mb_str_split('абвгдеёжзийклмнопрстуфхцчшщъыьэюя'),
			['a','b','v','g','d','e','yo','zh','z','i','y','k','l','m','n','o','p','r','s','t','u','f','h','ts','ch','sh','sch','','y','','e','yu','ya']));
		return trim(preg_replace('/[^a-z0-9]+/', '-', $value), '-');
	}

	private function rules(int $store, array $data): array {
		$limit = (int)($data['limit'] ?? 0);
		$min = (int)($data['minimum'] ?? 1);
		if ($limit<1 || $limit>self::LIMIT || $min<1) throw new \InvalidArgumentException('batch_limit');
		require_once __DIR__ . '/diagnostics.php';
		$source = new Diagnostics($this->registry);
		$rows = [];
		foreach ($source->candidates($store,$data,$limit) as $i=>[$set,$category,$total]) {
			$vars = ['{id}'=>implode('-',array_column($set,0)), '{name}'=>implode(' · ',array_column($set,1)),
				'{category}'=>$category, '{count}'=>(string)$total];
			foreach ($set as $key=>$pair) $vars['{' . $key . '}'] = $pair[1];
			$row = ['category'=>$data['category'], 'language'=>$data['language'], 'matches'=>$total,
				'source'=>http_build_query(array_map(static fn($v)=>$v[0],$set),'','&'),
				'noindex'=>$data['noindex'] ?? '0'];
			foreach (['slug','h1','title','meta','body'] as $field) {
				$template = $data[$field] ?? '';
				if (strpbrk(strtr($template,array_fill_keys(array_keys($vars),'')),'{}') !== false) throw new \InvalidArgumentException('batch_bad_rule');
				$row[$field] = strtr($template, $vars);
			}
			$row['slug'] = $this->slug($row['slug']);
			if ($total < $min) $row['skip'] = $total ? 'batch_below' : 'batch_empty';
			$rows[$i+1] = $row;
		}
		return $rows;
	}

	private function generate(array $data): array {
		$limit = filter_var($data['limit'] ?? 0,FILTER_VALIDATE_INT);
		if (!$limit || $limit < 1 || $limit > self::LIMIT) throw new \InvalidArgumentException('batch_limit');
		$sets = [[]];
		$lines = preg_split('/\R/',trim($data['axes'] ?? ''));
		if (count($lines)>5) throw new \InvalidArgumentException('batch_limit');
		foreach ($lines as $line) {
			if (!preg_match('/^(ocf_[a-z0-9_]+)=(.+)$/D',trim($line),$m) || isset($sets[0][$m[1]])) throw new \InvalidArgumentException('batch_format');
			$next = [];
			foreach (explode(',',$m[2]) as $pair) {
				[$id,$label] = array_pad(explode(':',trim($pair),2),2,'');
				if (!preg_match('/^[a-z0-9]+$/D',$id)) throw new \InvalidArgumentException('batch_format');
				foreach ($sets as $set) {
					$next[] = $set + [$m[1]=>[$id,trim($label) ?: $id]];
					if (count($next)>$limit) throw new \InvalidArgumentException('batch_limit');
				}
			}
			$sets = $next;
		}
		$rows = [];
		foreach ($sets as $i=>$set) {
			$vars = ['{id}'=>implode('-',array_column($set,0)), '{name}'=>implode(' · ',array_column($set,1))];
			$row = ['source'=>http_build_query(array_map(static fn($v)=>$v[0],$set),'','&')];
			foreach (['category','language','slug','h1','title','meta','body'] as $key) $row[$key] = strtr($data[$key] ?? '',$vars);
			$rows[$i+1] = $row;
		}
		return $rows;
	}

	private function csv(string $text, bool $assign): array {
		$file = fopen('php://temp','w+');
		fwrite($file,preg_replace('/^\xEF\xBB\xBF/','',$text));
		rewind($file);
		$header = $assign ? ['product_id','filter_id'] : self::HEADER;
		$actual = fgetcsv($file,0,';','"','');
		if (!$assign && $actual === [...$header,'noindex']) $header[] = 'noindex';
		if ($actual !== $header) throw new \InvalidArgumentException('batch_format');
		$rows = [];
		$i = 1;
		while (($row = fgetcsv($file,0,';','"','')) !== false) {
			$i++;
			if ($row === [null]) continue;
			if (count($rows)>=self::LIMIT) throw new \InvalidArgumentException('batch_limit');
			$rows[$i] = count($header) === count($row) ? array_combine($header,array_map(static fn($v)=>preg_replace("/^'/",'',$v),$row)) : [];
		}
		return $rows;
	}

	// No per-request catalog settings or storefront events for the journal.
	private function setup(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_filters_batch (
			id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, kind VARCHAR(12) NOT NULL,
			created DATETIME NOT NULL, undone DATETIME NULL, payload MEDIUMTEXT NOT NULL,
			KEY history(store_id,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	}

	public function history(int $store): array {
		$this->setup();
		return $this->db->query("SELECT id,kind,created,undone FROM " . DB_PREFIX . "ocn_filters_batch
			WHERE store_id=$store ORDER BY id DESC LIMIT 20")->rows;
	}

	private function links(int $store, array $pairs): array {
		$p = DB_PREFIX;
		$groups = $result = [];
		foreach ($pairs as [$product,$filter]) $groups[(int)$filter][] = (int)$product;
		// Lock only the selected products. Native links are shared by all stores.
		foreach ($groups as $filter=>$products) {
			foreach (array_chunk($products,250) as $chunk) {
				$ids = implode(',',$chunk);
				$rows = $this->db->query("SELECT s.product_id, pf.filter_id AS linked
					FROM {$p}product_to_store s JOIN {$p}product pr ON pr.product_id=s.product_id
					JOIN {$p}filter f ON f.filter_id=$filter
					LEFT JOIN {$p}product_to_store t ON t.product_id=s.product_id AND t.store_id<>$store
					LEFT JOIN {$p}product_filter pf ON pf.product_id=s.product_id AND pf.filter_id=$filter
					WHERE s.product_id IN ($ids) AND s.store_id=$store AND t.product_id IS NULL FOR UPDATE")->rows;
				foreach ($rows as $row) $result[$row['product_id']][$filter] = $row['linked'] !== null;
			}
		}
		return $result;
	}

	// Only the exact category and language selected by the operator participate.
	public function mapping(int $store, array $data): array {
		if (!$this->user->hasPermission('modify','catalog/product')) throw new \InvalidArgumentException('error_permission');
		$p = DB_PREFIX;
		$fields = ['map_category','map_language'];
		if ($data['kind'] !== 'map_options') array_push($fields,'map_attribute','map_group');
		foreach ($fields as $field) {
			if (!is_scalar($data[$field] ?? null) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$data[$field])) throw new \InvalidArgumentException('batch_map_invalid');
		}
		$category = (int)($data['map_category'] ?? 0);
		$lang = (int)($data['map_language'] ?? 0);
		$attr = (int)($data['map_attribute'] ?? 0);
		$group = (int)($data['map_group'] ?? 0);
		if (!$category || !$lang || !$this->db->query("SELECT 1 FROM {$p}category_to_store c
			JOIN {$p}language l ON l.language_id=$lang AND l.status=1 WHERE c.store_id=$store AND c.category_id=$category")->num_rows) {
			throw new \InvalidArgumentException('batch_map_invalid');
		}
		$source = " FROM {$p}product_to_category c JOIN {$p}product_to_store s ON s.product_id=c.product_id AND s.store_id=$store
			JOIN {$p}product_attribute a ON a.product_id=c.product_id AND a.language_id=$lang
			JOIN {$p}attribute_description d ON d.attribute_id=a.attribute_id AND d.language_id=$lang
			WHERE c.category_id=$category AND TRIM(a.text)<>''";
		if ($data['kind'] === 'map_options') {
			$attributes = $this->db->query("SELECT DISTINCT a.attribute_id AS id,d.name $source ORDER BY d.name,id")->rows;
			$groups = $this->db->query("SELECT DISTINCT g.filter_group_id AS id,g.name FROM {$p}filter_group_description g
				JOIN {$p}filter f ON f.filter_group_id=g.filter_group_id WHERE g.language_id=$lang ORDER BY g.name,id")->rows;
			return compact('attributes','groups');
		}

		$lock = !empty($data['ticket']) ? ' FOR UPDATE' : '';
		$targets = $this->db->query("SELECT f.filter_id AS id,d.name FROM {$p}filter f
			JOIN {$p}filter_description d ON d.filter_id=f.filter_id AND d.language_id=$lang
			JOIN {$p}filter_group_description g ON g.filter_group_id=f.filter_group_id AND g.language_id=$lang
			WHERE f.filter_group_id=$group ORDER BY d.name,id LIMIT 201$lock")->rows;
		$products = $this->db->query("SELECT a.product_id,a.text $source AND a.attribute_id=$attr ORDER BY a.product_id LIMIT 2001$lock")->rows;
		if (!$products || !$targets) throw new \InvalidArgumentException('batch_map_invalid');
		if (count($products)>2000 || count($targets)>200) throw new \InvalidArgumentException('batch_map_limit');
		$names = [];
		foreach ($targets as &$target) {
			$target['name'] = \OcnFilters\Rules::text($target['name']);
			$names[mb_strtolower($target['name'])][] = $target['id'];
		}
		unset($target);
		$values = $pairs = [];
		$index = array_column($targets,'name','id');
		foreach ($products as $product) {
			$text = \OcnFilters\Rules::text($product['text']);
			if ($text === '') continue;
			$key = 'match_' . substr(hash('sha256',$text),0,24);
			$matches = $names[mb_strtolower($text)] ?? [];
			$values[$key] ??= ['key'=>$key,'name'=>$text,'count'=>0,'suggest'=>count($matches)===1 ? $matches[0] : ''];
			$values[$key]['count']++;
			if (count($values)>100) throw new \InvalidArgumentException('batch_map_limit');
			$id = $data[$key] ?? '';
			if ($id === '') continue;
			if (!is_scalar($id) || !isset($index[$id])) throw new \InvalidArgumentException('batch_map_invalid');
			$pairs[] = ['product_id'=>$product['product_id'],'filter_id'=>$id,'label'=>$text . ' → ' . $index[$id]];
		}
		if (!$values) throw new \InvalidArgumentException('batch_map_invalid');
		if ($data['kind'] === 'map_values') return ['targets'=>$targets,'values'=>array_values($values)];
		foreach ($data as $key=>$value) {
			if (str_starts_with((string)$key,'match_') && $value!=='' && !isset($values[$key])) throw new \InvalidArgumentException('error_conflict');
		}
		if (!$pairs) throw new \InvalidArgumentException('batch_map_invalid');
		return $pairs;
	}

	public function run(int $store, array $data): array {
		$kind = $data['kind'] ?? '';
		if (!in_array($kind,['assign','map','import','generate','rules','undo'],true)) throw new \InvalidArgumentException('batch_format');
		$assign = in_array($kind,['assign','map'],true);
		if ($assign && !$this->user->hasPermission('modify','catalog/product')) throw new \InvalidArgumentException('error_permission');
		$apply = !empty($data['ticket']);
		if ($apply && ($data['ack'] ?? '') !== '1') throw new \InvalidArgumentException('batch_risk');
		$rows = match ($kind) {
			'generate'=>$this->generate($data),
			'rules'=>$this->rules($store,$data),
			'undo','map'=>[],
			default=>$this->csv($data['csv'] ?? '',$assign)
		};
		if (!$rows && !in_array($kind,['map','undo'],true)) throw new \InvalidArgumentException('batch_format');
		if ($apply || $kind === 'undo') $this->setup();
		$p = DB_PREFIX;
		$lock = 'ocf_pages_' . $store;
		if (!$this->db->query("SELECT GET_LOCK('$lock',3) AS ok")->row['ok']) throw new \InvalidArgumentException('error_conflict');
		try {
			$this->db->query('START TRANSACTION');
			if ($kind === 'map') $rows = $this->mapping($store,$data);
			$pages = $this->pages($store);
			$revision = hash('sha256',json_encode($pages));
			$changes = $report = [];
			$undo = (int)($data['undo'] ?? 0);
			if ($kind === 'undo') {
				$item = $this->db->query("SELECT kind,payload FROM {$p}ocn_filters_batch WHERE id=$undo AND store_id=$store AND undone IS NULL FOR UPDATE")->row;
				if (!$item) throw new \InvalidArgumentException('error_conflict');
				$assign = $item['kind'] === 'assign';
				if ($assign && !$this->user->hasPermission('modify','catalog/product')) throw new \InvalidArgumentException('error_permission');
				$changes = json_decode($item['payload'],true,16,JSON_THROW_ON_ERROR);
				if ($assign) $links = $this->links($store,$changes);
				foreach ($changes as $key=>$value) {
					if ($assign) {
						if (empty($links[$value[0]][$value[1]])) throw new \InvalidArgumentException('error_conflict');
						$name = implode(' → ',$value);
					} else {
						if (($pages[$key] ?? null) !== $value || $value['live']) throw new \InvalidArgumentException('error_conflict');
						$name = $value['slug'];
						unset($pages[$key]);
					}
					$report[] = ['batch_remove',$name];
				}
			}
			if ($assign && $rows) {
				$pairs = [];
				foreach ($rows as $row) {
					if ($row && $this->validIds($row,true)) $pairs[] = [$row['product_id'],$row['filter_id']];
				}
				$links = $this->links($store,$pairs);
			}
			foreach ($rows as $line=>$row) {
				$label = $kind === 'map' ? $row['label'] . ' · ' : "#$line ";
				if (!$row || !$this->validIds($row,$assign)) {
					$report[] = ['batch_invalid',$label];
					continue;
				}
				if ($assign) {
					$pair = [(int)$row['product_id'],(int)$row['filter_id']];
					$key = implode(' → ',$pair);
					$has = $links[$pair[0]][$pair[1]] ?? null;
					if ($has === null) $status = 'batch_invalid';
					elseif ($has || isset($changes[$key])) $status = 'batch_skip';
					else {
						$status = 'batch_add';
						$changes[$key] = $pair;
					}
					$report[] = [$status,$label . $key];
					continue;
				}
				$label .= implode(' · ',array_unique([$row['h1'],'/picks/' . $row['slug'],'#' . $row['category'],
					$row['title'],$row['meta'],$row['source']]));
				if ($kind === 'rules') {
					$label .= ' · ' . $row['matches'];
					$skip = $row['skip'] ?? '';
					foreach ($pages as $existing) {
						if ($skip || $existing['language'] !== (int)$row['language']) continue;
						foreach (['h1','title'] as $field) {
							if (mb_strtolower(trim($existing[$field])) === mb_strtolower(trim($row[$field]))) $skip = 'batch_duplicate';
						}
					}
					if ($skip) {
						$report[] = [$skip,$label];
						continue;
					}
					unset($row['matches']);
				}
				$input = array_map(static fn($v)=>htmlspecialchars($v,ENT_QUOTES,'UTF-8'),$row);
				$error = $this->change($store,$pages,['operation'=>'save'] + $input);
				if (!$error) {
					$key = array_key_last($pages);
					$changes[$key] = $pages[$key];
				}
				$report[] = [$error ?: 'batch_draft',$label];
			}
			// Newly generated page keys are random. Bind the review to content and the current state.
			$scope = $kind === 'map' ? [$data['map_category'],$data['map_language'],$data['map_group'],$data['map_attribute']] : [];
			$digest = hash('sha256',json_encode([$store,$kind,$scope,$undo,$revision,$rows,$report,array_values($changes)],JSON_THROW_ON_ERROR));
			$review = 'ocf_batch_' . $store;
			if (!$apply) {
				$this->db->query('ROLLBACK');
				$ticket = bin2hex(random_bytes(16));
				$this->session->data[$review] = [$ticket,$digest,time()];
				return ['rows'=>$report,'count'=>count($changes),'ticket'=>$ticket];
			}
			[$ticket,$hash,$time] = $this->session->data[$review] ?? ['','',0];
			unset($this->session->data[$review]);
			if (!$changes || $ticket !== $data['ticket'] || $hash !== $digest || time()-$time>900) throw new \InvalidArgumentException('error_conflict');
			if ($assign) {
				foreach (array_chunk($changes,250) as $chunk) {
					$values = implode(',',array_map(static fn($pair)=>sprintf('(%d,%d)',...$pair),$chunk));
					$sql = $kind === 'undo' ? "DELETE FROM {$p}product_filter WHERE (product_id,filter_id) IN ($values)"
						: "INSERT INTO {$p}product_filter (product_id,filter_id) VALUES $values";
					$this->db->query($sql);
					if ($this->db->countAffected() !== count($chunk)) throw new \InvalidArgumentException('error_conflict');
				}
			} else {
				$this->writePages($store,$pages);
			}
			if ($kind === 'undo') {
				$this->db->query("UPDATE {$p}ocn_filters_batch SET undone=NOW() WHERE id=$undo");
			} else {
				// Keep the same journal format so older versions can undo these assignments.
				if ($kind === 'map') $kind = 'assign';
				$payload = $this->db->escape(json_encode($changes,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
				$this->db->query("INSERT INTO {$p}ocn_filters_batch SET store_id=$store,kind='$kind',created=NOW(),payload='$payload'");
			}
			$this->db->query('COMMIT');
			if ($assign) $this->cache->delete('product');
			return ['success'=>true,'count'=>count($changes)];
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}

	private function validIds(array $row, bool $assign): bool {
		foreach ($assign ? ['product_id','filter_id'] : ['category','language'] as $field) {
			if (!preg_match('/^[1-9]\d{0,9}$/D',$row[$field] ?? '')) return false;
		}
		return in_array($row['noindex'] ?? '0',['0','1'],true) && in_array($row['popular'] ?? '0',['0','1'],true);
	}
}
