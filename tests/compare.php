<?php
// Requires a disposable shop populated with catalog.sql, extended.sql and timing.sql.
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
	public function __construct(private mysqli $sql) {}
	public function query(string $query): object {
		$this->queries++;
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
for ($j=0;$j<=30;$j++) {
	foreach ([0,1,2] as $offset) {
		$k = ($j+$offset)%3;
		$db->queries = 0;
		memory_reset_peak_usage();
		$start = hrtime(true);
		$result = ($k ? $new : $old)->facets($prices,$selection,$k === 2 ? $all : $flags,$deals);
		$times[$k][] = (hrtime(true)-$start)/1e6;
		$peak[$k] = max($peak[$k] ?? 0,memory_get_peak_usage());
		$calls[$k] = $db->queries;
		if ($result['ids'] !== $expected) throw new RuntimeException('Unexpected product IDs');
		unset($result);
	}
}
foreach (['1.2','1.3','1.3+'] as $k=>$name) {
	$first = array_shift($times[$k]);
	sort($times[$k]);
	printf("%s first %.1f median %.1f p95 %.1f peak %d SQL %d\n",$name,$first,($times[$k][14]+$times[$k][15])/2,$times[$k][28],$peak[$k],$calls[$k]);
}
