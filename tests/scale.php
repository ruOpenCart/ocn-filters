<?php
// Disposable, fresh MySQL 8.4 + catalog.sql. Copies only test rows, never alters core tables.
use Opencart\System\Engine\{Registry, Config};
use Opencart\Catalog\Model\Extension\OcnFilters\Module\Filters;
if (PHP_SAPI !== 'cli' || __DIR__ !== '/tmp' || getenv('OCF_DISPOSABLE') !== '1') exit(2);
require '/var/www/html/config.php';
foreach (['registry', 'config', 'model'] as $class) require DIR_SYSTEM . "engine/$class.php";
require DIR_EXTENSION . 'ocn_filters/catalog/model/module/filters.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$sql = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$sql->set_charset('utf8mb4');
$sql->query("SET SESSION sql_mode=''");
$sql->query("SET SESSION cte_max_recursion_depth=101000");
$sql->query("SET SESSION information_schema_stats_expiry=0");
$tables = ['product','product_option','product_option_value','product_filter','product_attribute'];
$db = new class($sql, $tables) {
	public int $calls = 0;
	public function __construct(private mysqli $sql, private array $tables) {}
	public function query(string $query): object {
		$this->calls++;
		foreach ($this->tables as $name) {
			$query = preg_replace('/\boc_' . $name . '\b/', 'bench_' . $name, $query);
		}
		return (object)['rows'=>$this->sql->query($query)->fetch_all(MYSQLI_ASSOC)];
	}
};
$registry = new Registry();
$config = new Config();
$config->set('config_language_id', 1);
$registry->set('config', $config);
$registry->set('db', $db);
$model = new Filters($registry);
// --compare uses the same 1.20 baseline as compare.php --groups.
if (in_array('--compare', $argv, true)) {
	require '/tmp/baseline.php';
	$old = new Opencart\Catalog\Model\Extension\OcnFilters\Module\Baseline($registry);
}
$flags = array_fill_keys(['price','stock','brand','options','attributes','native','offers','variants'], true);
$selection = ['brand'=>['8101'], 'stock'=>1, 'o804'=>['8201']];
$variants = isset($old) && in_array('--variants', $argv, true);
foreach ($variants ? [12000, 12001] : [1500, 10000, 50000, 100000] as $size) {
	foreach ($tables as $name) $sql->query("CREATE TABLE bench_$name LIKE oc_$name");
	try {
		$sql->query("CREATE TEMPORARY TABLE seq (i INT PRIMARY KEY)");
		$sql->query("INSERT INTO seq WITH RECURSIVE s(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM s WHERE i<$size) SELECT i FROM s");
		$sql->query("INSERT INTO bench_product(product_id,quantity,minimum,manufacturer_id,master_id,variant,`override`) SELECT i,MOD(i,5),1,8101+MOD(i,3),0,'','' FROM seq");
		$sql->query("INSERT INTO bench_product_option(product_option_id,product_id,option_id,value,required) SELECT i,i,804,'',1 FROM seq");
		$sql->query("INSERT INTO bench_product_option_value(product_option_id,product_id,option_id,option_value_id,quantity,subtract) SELECT i,i,804,8201+MOD(i,4),10,0 FROM seq");
		foreach ([811,821] as $id) $sql->query("INSERT INTO bench_product_filter(product_id,filter_id) SELECT i,$id+MOD(i,2) FROM seq");
		$sql->query("INSERT INTO bench_product_attribute(product_id,attribute_id,language_id,text) SELECT i,805,1,IF(MOD(i,7)=0,'Silk','Cotton') FROM seq");
		// Inactive children suppress their parent. Exercise the sparse map and the 5001-master fallback.
		$parents = !$variants ? 0 : ($size === 12000 ? 12 : 5001);
		if ($parents) $sql->query("INSERT INTO bench_product(product_id,master_id,status,variant,`override`) SELECT 200000+i,i,0,'','' FROM seq WHERE i<=$parents");
		$prices = $deals = $expected = [];
		for ($i=1; $i<=$size; $i++) {
			// Omit real, matching rows from the source while keeping them in MySQL.
			if (isset($old) && in_array('--gaps', $argv, true) && $i % 492 === 0) continue;
			$prices[$i] = $i;
			if ($i%6 === 0) $deals[$i] = true;
			if ($i > $parents && $i%12 === 0 && $i%5) $expected[] = $i;
		}
		if (isset($old)) {
			$models = ['1.20'=>$old, '1.21'=>$model];
			$samples = [];
			for ($j = 0; $j <= ($variants ? 1 : 5); $j++) {
				$models = array_reverse($models, true);
				$before = null;
				foreach ($models as $version => $candidate) {
					$start = hrtime(true);
					$result = $candidate->facets($prices, $selection, $flags, $deals);
					if ($j) $samples[$version][] = (hrtime(true) - $start) / 1e6;
					if ($result['ids'] !== $expected || ($before !== null && $before !== $result)) throw new RuntimeException("Mismatch $size $version");
					$before = $result;
				}
			}
			foreach ($samples as $version => $values) {
				sort($values);
				printf("%d %s median %.1f ms %d IDs\n", $size, $version, $values[$variants ? 0 : 2], count($expected));
			}
			continue;
		}
		$reference = null;
		foreach (['batch','index'] as $mode) {
			$build = 0;
			if ($mode === 'index') {
				$start = hrtime(true);
				$sql->query("CREATE INDEX ocf_product ON bench_product_option(product_id,option_id,required)");
				$sql->query("CREATE INDEX ocf_value ON bench_product_option_value(product_id,product_option_id,option_value_id,subtract,quantity)");
				$build = (hrtime(true)-$start)/1e6;
			}
			$sql->query("ANALYZE TABLE bench_product_option, bench_product_option_value");
			$bytes = $sql->query("SELECT SUM(index_length) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('bench_product_option','bench_product_option_value')")->fetch_row()[0];
			$times = [];
			$peak = 0;
			for ($j=0; $j<=30; $j++) {
				memory_reset_peak_usage();
				$db->calls = 0;
				$start = hrtime(true);
				$data = $model->facets($prices, $selection, $flags, $deals);
				$counts = ['ocf_stock:1'=>$data['stock_count']];
				foreach ($data['groups'] as $group) foreach ($group['values'] as $value) {
					$counts['ocf_' . $group['key'] . '[]:' . $value['id']] = $value['count'];
				}
				ksort($counts);
				$json = json_encode(['total'=>count($data['ids']),'counts'=>$counts]);
				$times[] = (hrtime(true)-$start)/1e6;
				$peak = max($peak, memory_get_peak_usage());
				$reference ??= $json;
				if ($json !== $reference || $data['ids'] !== $expected) throw new RuntimeException("Mismatch $size $mode");
				if (!$j) echo "$size $mode first $times[0] ms\n";
				unset($data);
			}
			$first = array_shift($times);
			sort($times);
			$sql->begin_transaction();
			$start = hrtime(true);
			$sql->query("UPDATE bench_product_option_value SET quantity=quantity-1 WHERE product_option_value_id<=1000");
			$update = (hrtime(true)-$start)/1e6;
			$sql->rollback();
			printf("%d %s first %.1f median %.1f p95 %.1f peak %d SQL %d JSON %d index %d build %.1f update1000 %.1f\n",
				$size,$mode,$first,($times[14]+$times[15])/2,$times[28],$peak,$db->calls,strlen($json),$bytes,$build,$update);
		}
	} finally {
		foreach ($tables as $name) $sql->query("DROP TABLE bench_$name");
		$sql->query("DROP TEMPORARY TABLE IF EXISTS seq");
	}
}
