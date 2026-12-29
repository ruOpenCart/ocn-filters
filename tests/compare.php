<?php
// Requires a disposable shop populated with catalog.sql, extended.sql and timing.sql.
// --groups compares 1.20 and 1.21 on catalog.sql + extended.sql.
// Supply the 1.20 model in /tmp/baseline.php, renaming Filters to Baseline
// and pointing its rules.php include at the installed module.
use Opencart\System\Engine\{Registry, Config};
use Opencart\Catalog\Model\Extension\OcnFilters\Module\{Filters, Baseline};
if (PHP_SAPI !== 'cli' || __DIR__ !== '/tmp' || getenv('OCF_DISPOSABLE') !== '1') exit(2);
require '/var/www/html/config.php';
foreach (['registry','config','model'] as $class) require DIR_SYSTEM . "engine/$class.php";
require DIR_EXTENSION . 'ocn_filters/catalog/model/module/filters.php';
require '/tmp/baseline.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$sql = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$sql->set_charset('utf8mb4');
$db = new class($sql) {
	public int $queries = 0;
	public int $bytes = 0;
	public int $ranges = 0;
	public function __construct(private mysqli $sql) {}
	public function query(string $query): object {
		$this->queries++;
		$this->bytes += strlen($query);
		if (preg_match('/(?:product_id|master_id) BETWEEN [0-9]+ AND [0-9]+/', $query)) $this->ranges++;
		return (object)['rows'=>$this->sql->query($query)->fetch_all(MYSQLI_ASSOC)];
	}
};
$registry = new Registry();
$config = new Config();
$config->set('config_language_id', (int)$sql->query("SELECT language_id FROM oc_language WHERE status=1 ORDER BY language_id LIMIT 1")->fetch_row()[0]);
foreach (['weight_class_id','length_class_id'] as $setting) $config->set('config_' . $setting, 1);
$registry->set('config', $config);
$registry->set('db', $db);
$old = new Baseline($registry);
$new = new Filters($registry);
$flags = array_fill_keys(['price','stock','brand','options','attributes','native','offers','variants'],true);
$all = $flags + ['parent'=>8006] + array_fill_keys(OcnFilters\Rules::EXTRA,true);
$selection = ['brand'=>['8101'],'stock'=>1,'o804'=>['8201']];
$prices = $deals = $expected = [];
for ($i=1500;$i>=1;$i--) {
	$prices[10000+$i] = $i;
	if ($i%6 === 0) $deals[10000+$i] = true;
	if ($i%12 === 0 && $i%5) $expected[] = 10000+$i;
}
$groups = in_array('--groups',$argv,true);
$versions = $groups ? ['1.20','1.21'] : ['1.2','1.3','1.3+'];
if ($groups) {
	foreach ([[], $selection, ['brand'=>['8101','8102']], ['o804'=>['8201','8203'],'stock'=>1,'min'=>44], ['f801'=>['811'],'deal'=>['1']],['brand'=>['999999']], ['min'=>100,'max'=>500]] as $choice) {
		foreach ([$flags,$all] as $profile) {
			if ($old->facets($prices,$choice,$profile,$deals) !== $new->facets($prices,$choice,$profile,$deals)) throw new RuntimeException('Facets differ');
		}
	}
	$gap = $prices;
	unset($gap[10744]);
	$eight = array_diff_key($prices, array_flip([10012,10024,10036,10048,10072,10084,10096]));
	$nine = array_diff_key($eight, [10108=>true]);
	$isolated = array_diff_key($prices, array_flip([10002,10107,10109,11499]));
	$unordered = array_filter($eight, static fn($p) => $p % 2) + $eight;
	$predicate = new ReflectionMethod($new, 'idPredicate');
	$cases = [$gap, array_slice($prices, 0, 63, true), array_slice($prices, 0, 64, true),
		array_reverse($prices, true), array_filter($prices, static fn($p) => $p % 3), $eight, $nine, $isolated, $unordered];
	foreach ($cases as $i => $sample) {
		$where = $predicate->invoke($new, $sample);
		$rows = $sql->query("SELECT product_id FROM oc_product p WHERE {$where('p.product_id')} ORDER BY product_id")->fetch_all();
		$wanted = array_keys($sample);
		sort($wanted);
		if (array_map('intval', array_column($rows, 0)) !== $wanted) throw new RuntimeException("SQL mismatch $i");
		foreach ([$flags, $all] as $profile) {
			$before = $old->facets($sample, $selection, $profile, $deals);
			$db->ranges = 0;
			if ($before !== $new->facets($sample, $selection, $profile, $deals)) throw new RuntimeException('Subset differs');
			if (($db->ranges > 0) !== in_array($i, [0,2,3,5,7,8], true)) throw new RuntimeException('Unexpected range');
		}
	}
	echo "32 complete results identical\n";
	if (in_array('--gaps', $argv, true)) {
		$prices = $eight;
		$expected = array_values(array_filter($expected, static fn($id) => isset($prices[$id])));
	}
}
for ($j=0;$j<=30;$j++) {
	foreach (array_keys($versions) as $offset) {
		$k = ($j+$offset)%count($versions);
		$db->queries = $db->bytes = 0;
		memory_reset_peak_usage();
		$start = hrtime(true);
		$result = ($k ? $new : $old)->facets($prices,$selection,$k === 2 ? $all : $flags,$deals);
		$times[$k][] = (hrtime(true)-$start)/1e6;
		$peak[$k] = max($peak[$k] ?? 0,memory_get_peak_usage());
		$calls[$k] = $db->queries;
		$bytes[$k] = $db->bytes;
		if ($result['ids'] !== $expected) throw new RuntimeException('Unexpected product IDs');
		unset($result);
	}
}
foreach ($versions as $k=>$name) {
	$first = array_shift($times[$k]);
	sort($times[$k]);
	printf("%s first %.1f median %.1f p95 %.1f peak %d SQL %d bytes %d\n",$name,$first,($times[$k][14]+$times[$k][15])/2,$times[$k][28],$peak[$k],$calls[$k],$bytes[$k]);
}
