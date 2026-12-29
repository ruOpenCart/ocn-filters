<?php
namespace Opencart\Admin\Model\Extension\OcnFilters\Module;

require_once __DIR__ . '/landing.php';

final class Batch extends Landing {
	private const HEADER = ['category','language','slug','source','h1','title','meta','body','image','popular'];
	private const LIMIT = 50;

	public function export(int $store): string {
		$file = fopen('php://temp','w+');
		fputcsv($file,self::HEADER,';','"','');
		foreach ($this->pages($store) as $page) {
			$row = [];
			foreach (self::HEADER as $key) {
				$value = $key === 'popular' ? (string)(int)$page[$key] : (string)$page[$key];
				// Protect spreadsheet users and reversibly escape leading apostrophes.
				$row[] = preg_match("/^[\\s\\pZ]*[=+@'\\-]/u",$value) ? "'" . $value : $value;
			}
			fputcsv($file,$row,';','"','');
		}
		rewind($file);
		return "\xEF\xBB\xBF" . stream_get_contents($file);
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
		if (fgetcsv($file,0,';','"','') !== $header) throw new \InvalidArgumentException('batch_format');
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

	private function pair(int $store, int $product, int $filter): ?bool {
		$p = DB_PREFIX;
		// Native links are global. A shared product would affect another shop.
		$row = $this->db->query("SELECT EXISTS(SELECT 1 FROM {$p}product_filter WHERE product_id=$product AND filter_id=$filter) AS linked
			FROM {$p}product_to_store s JOIN {$p}product pr ON pr.product_id=s.product_id JOIN {$p}filter f ON f.filter_id=$filter
			WHERE s.product_id=$product AND s.store_id=$store AND NOT EXISTS
			(SELECT 1 FROM {$p}product_to_store t WHERE t.product_id=s.product_id AND t.store_id<>$store) FOR UPDATE")->row;
		return $row ? (bool)$row['linked'] : null;
	}

	public function run(int $store, array $data): array {
		$kind = $data['kind'] ?? '';
		if (!in_array($kind,['assign','import','generate','undo'],true)) throw new \InvalidArgumentException('batch_format');
		$assign = $kind === 'assign';
		if ($assign && !$this->user->hasPermission('modify','catalog/product')) throw new \InvalidArgumentException('error_permission');
		$apply = !empty($data['ticket']);
		if ($apply && ($data['ack'] ?? '') !== '1') throw new \InvalidArgumentException('batch_risk');
		$rows = match ($kind) {
			'generate'=>$this->generate($data),
			'undo'=>[],
			default=>$this->csv($data['csv'] ?? '',$assign)
		};
		if (!$rows && $kind !== 'undo') throw new \InvalidArgumentException('batch_format');
		if ($apply || $kind === 'undo') $this->setup();
		$p = DB_PREFIX;
		$lock = 'ocf_pages_' . $store;
		if (!$this->db->query("SELECT GET_LOCK('$lock',3) AS ok")->row['ok']) throw new \InvalidArgumentException('error_conflict');
		try {
			$this->db->query('START TRANSACTION');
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
				foreach ($changes as $key=>$value) {
					if ($assign) {
						if (!$this->pair($store,...$value)) throw new \InvalidArgumentException('error_conflict');
						$name = implode(' → ',$value);
					} else {
						if (($pages[$key] ?? null) !== $value || $value['live']) throw new \InvalidArgumentException('error_conflict');
						$name = $value['slug'];
						unset($pages[$key]);
					}
					$report[] = ['batch_remove',$name];
				}
			}
			foreach ($rows as $line=>$row) {
				$label = "#$line ";
				if (!$row || !$this->validIds($row,$assign)) {
					$report[] = ['batch_invalid',$label];
					continue;
				}
				if ($assign) {
					$pair = [(int)$row['product_id'],(int)$row['filter_id']];
					$key = implode(' → ',$pair);
					$has = $this->pair($store,...$pair);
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
				$input = array_map(static fn($v)=>htmlspecialchars($v,ENT_QUOTES,'UTF-8'),$row);
				$error = $this->change($store,$pages,['operation'=>'save'] + $input);
				if (!$error) {
					$key = array_key_last($pages);
					$changes[$key] = $pages[$key];
				}
				$report[] = [$error ?: 'batch_draft',$label];
			}
			// Newly generated page keys are random. Bind the review to content and the current state.
			$digest = hash('sha256',json_encode([$store,$kind,$undo,$revision,$rows,$report,array_values($changes)],JSON_THROW_ON_ERROR));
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
				foreach ($changes as [$product,$filter]) {
					$sql = $kind === 'undo' ? "DELETE FROM {$p}product_filter WHERE product_id=$product AND filter_id=$filter"
						: "INSERT INTO {$p}product_filter (product_id,filter_id) VALUES ($product,$filter)";
					$this->db->query($sql);
				}
			} else {
				$this->writePages($store,$pages);
			}
			if ($kind === 'undo') {
				$this->db->query("UPDATE {$p}ocn_filters_batch SET undone=NOW() WHERE id=$undo");
			} else {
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
		return in_array($row['popular'] ?? '0',['0','1'],true);
	}
}
