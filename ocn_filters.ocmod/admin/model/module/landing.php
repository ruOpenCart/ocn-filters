<?php
namespace Opencart\Admin\Model\Extension\OcnFilters\Module;

use OcnFilters\Collections;
require_once dirname(__DIR__, 3) . '/system/library/rules.php';
require_once dirname(__DIR__, 3) . '/system/library/collections.php';

class Landing extends \Opencart\System\Engine\Model {
	public function pages(int $store): array {
		$this->load->model('setting/setting');
		$code = Collections::code($store);
		$pages = $this->model_setting_setting->getSetting($code, $store)[$code] ?? [];
		foreach ($pages as &$page) ksort($page['filters']);
		return $pages;
	}

	// Keep authored content as drafts on uninstall and free only its own keywords.
	public function detach(): void {
		$p = DB_PREFIX;
		foreach ($this->db->query("SELECT DISTINCT store_id FROM {$p}setting WHERE code REGEXP '^ocfl[0-9]+$'")->rows as $row) {
			$store = (int)$row['store_id'];
			$pages = $this->pages($store);
			if (!$pages) continue;
			foreach ($pages as $id=>$page) {
				$pages[$id]['live'] = false;
				foreach ([$page['slug'], ...$page['aliases']] as $slug) {
					$this->db->query("DELETE FROM {$p}seo_url WHERE store_id=$store AND language_id=" . (int)$page['language'] .
						" AND `key`='oc_pick' AND value=keyword AND keyword='" . $this->db->escape($slug) . "'");
				}
			}
			$this->db->query("DELETE FROM {$p}seo_url WHERE store_id=$store AND `key`='route' AND keyword='picks' AND value='" . Collections::ROUTE . "'");
			$code = Collections::code($store);
			$this->model_setting_setting->editSetting($code, [$code=>$pages], $store);
		}
	}

	public function savePage(int $store, array $post): string {
		$lock = 'ocf_pages_' . $store;
		if (!$this->db->query("SELECT GET_LOCK('$lock', 3) AS ok")->row['ok']) return 'error_conflict';
		try {
			$this->db->query('START TRANSACTION');
			$error = $this->saveLocked($store, $post);
			$this->db->query($error ? 'ROLLBACK' : 'COMMIT');
			return $error;
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('$lock')");
		}
	}

	private function saveLocked(int $store, array $post): string {
		$pages = $this->pages($store);
		if (($post['revision'] ?? '') !== hash('sha256', json_encode($pages))) return 'error_conflict';
		$error = $this->change($store, $pages, $post);
		if (!$error) $this->writePages($store, $pages);
		return $error;
	}

	protected function change(int $store, array &$pages, array $post): string {
		$id = (string)($post['id'] ?? '');
		$action = $post['operation'] ?? '';
		if (($id !== '' && !isset($pages[$id])) || !in_array($action, ['save','publish','withdraw'], true)) return 'error_page';
		$old = $pages[$id] ?? [];
		if ($action !== 'save' && !$old) return 'error_page';
		if ($action === 'withdraw') {
			$pages[$id]['live'] = false;
		} else {
			$page = $old;
			if ($action === 'save') {
				$page = ['live'=>false, 'aliases'=>$old['aliases'] ?? []];
				foreach (['slug'=>80,'h1'=>180,'title'=>180,'meta'=>320,'body'=>4000,'image'=>250,'source'=>4096] as $key=>$max) {
					if (!is_string($post[$key] ?? '')) return 'error_page';
					$text = trim(html_entity_decode($post[$key] ?? '', ENT_QUOTES, 'UTF-8'));
					if (oc_strlen($text)>$max || ($text === '' && !in_array($key,['body','image'],true))) return 'error_page';
					$page[$key] = $text;
				}
				$page['category'] = (int)($post['category'] ?? 0);
				$page['language'] = (int)($post['language'] ?? 0);
				$page['popular'] = !empty($post['popular']);
				if (!empty($post['noindex'])) $page['noindex'] = true;
				$page['filters'] = Collections::parse($page['source'], $page['category']);
				if (!$page['filters'] || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $page['slug']) || $page['slug']==='picks') return 'error_page';
				if ($page['image'] !== '' && (!preg_match('~^catalog/[\pL\pN._ /-]+\.(?:gif|jpe?g|png|webp)$~iuD', $page['image'])
					|| str_contains($page['image'],'..') || !is_file(DIR_IMAGE . $page['image']))) return 'error_page';
				$page['source'] = http_build_query($page['filters'], '', '&');
				if ($old && $old['language'] !== $page['language']) return 'error_page';
				if ($old && $old['slug'] !== $page['slug'] && !empty($old['published'])) $page['aliases'][] = $old['slug'];
				$page['aliases'] = array_values(array_diff(array_unique($page['aliases']), [$page['slug']]));
				$page['published'] = $old['published'] ?? false;
			}
			$language = (int)$page['language'];
			$category = (int)$page['category'];
			$p = DB_PREFIX;
			if (!$this->db->query("SELECT 1 FROM {$p}category c JOIN {$p}category_to_store s ON s.category_id=c.category_id
				JOIN {$p}category_description d ON d.category_id=c.category_id JOIN {$p}language l ON l.language_id=d.language_id
				WHERE c.category_id=$category AND s.store_id=$store AND c.status=1 AND l.language_id=$language AND l.status=1")->num_rows) return 'error_page';
			foreach ($pages as $otherId=>$other) {
				if ($id === (string)$otherId) continue;
				if (in_array($page['slug'], [$other['slug'], ...$other['aliases']], true)
					|| ($other['language']===$language && $other['category']===$category && $other['filters']===$page['filters'])) return 'error_page_conflict';
			}
			$live = $action === 'publish';
			if (!$this->keyword($store,$language,'route',Collections::ROUTE,'picks',5,$live)
				|| !$this->keyword($store,$language,'oc_pick',$page['slug'],$page['slug'],10,$live)) return 'error_page_conflict';
			foreach ($page['aliases'] as $alias) {
				if (!$this->keyword($store,$language,'oc_pick',$alias,$alias,10,$live)) return 'error_page_conflict';
			}
			$page['live'] = $live;
			if ($live) $page['published'] = true;
			$pages[$id ?: bin2hex(random_bytes(8))] = $page;
		}
		return '';
	}

	protected function writePages(int $store, array $pages): void {
		$code = Collections::code($store);
		$this->model_setting_setting->editSetting($code, [$code=>$pages], $store);
	}

	private function keyword(int $store, int $language, string $key, string $value, string $slug, int $order, bool $add): bool {
		if (!preg_match('/^[a-z0-9-]+$/D',$slug) || ($key === 'oc_pick' && $value !== $slug)) return false;
		$table = DB_PREFIX . 'seo_url';
		$exists = false;
		// Only constants and validated ASCII slugs reach this lookup.
		$rows = $this->db->query("SELECT * FROM $table WHERE store_id=$store AND
			(keyword='$slug' OR keyword LIKE '%/$slug' OR keyword='picks/$slug'
			OR (language_id=$language AND `key`='$key' AND value='$value'))")->rows;
		foreach ($rows as $row) {
			if ($row['key'] !== $key || $row['value'] !== $value || $row['keyword'] !== $slug) return false;
			if ((int)$row['language_id'] === $language) $exists = true;
		}
		if ($add && !$exists) $this->db->query("INSERT INTO $table (store_id,language_id,`key`,value,keyword,sort_order)
			VALUES ($store,$language,'$key','$value','$slug',$order)");
		return true;
	}
}
