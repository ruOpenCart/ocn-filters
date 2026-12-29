<?php
// php tests/listing.php [OpenCart upload directory] — no store credentials or persistent DB.
use Opencart\System\Engine\{Registry, Config};
use Opencart\Catalog\Controller\Extension\OcnFilters\Event\Filters as Listing;
use Opencart\Catalog\Model\Extension\OcnFilters\Module\Filters as Facets;

error_reporting(E_ALL);
set_error_handler(static function ($level, $message, $file, $line) {
	throw new ErrorException($message, 0, $level, $file, $line);
});
$core = $argv[1] ?? dirname(__DIR__, 3) . '/upload';
foreach (['registry', 'config', 'model', 'controller'] as $class) {
	require "$core/system/engine/$class.php";
}
require __DIR__ . '/../ocn_filters.ocmod/catalog/controller/event/filters.php';
require __DIR__ . '/../ocn_filters.ocmod/catalog/controller/module/filters.php';
require __DIR__ . '/../ocn_filters.ocmod/catalog/model/module/filters.php';
const DB_PREFIX = 'test_';

function check(bool $ok, string $context): void {
	if (!$ok) throw new RuntimeException($context);
}

$db = new class {
	public PDO $pdo;
	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->sqliteCreateFunction('NOW', static fn() => '2026-01-01', 0);
		$this->pdo->sqliteCreateFunction('IF', static fn($a, $b, $c) => $a ? $b : $c, 3);
		$this->pdo->sqliteCreateFunction('GREATEST', 'max', 2);
	}
	public function query(string $sql): object {
		$rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		return (object)['rows' => $rows, 'num_rows' => count($rows)];
	}
};
$db->pdo->exec(<<<'SQL'
CREATE TABLE test_product_to_store(product_id,store_id);
CREATE TABLE test_product_description(product_id,language_id);
CREATE TABLE test_layout_module(layout_id, code);
INSERT INTO test_layout_module VALUES(1,'ocn_filters.filters');
CREATE TABLE test_category_path(category_id,path_id,level);
INSERT INTO test_category_path VALUES(2,1,0),(2,2,1),(3,1,0),(3,3,1);
CREATE TABLE test_product(product_id INTEGER PRIMARY KEY, quantity, minimum, variant, override, manufacturer_id, master_id, status, date_available);
CREATE TABLE test_manufacturer(manufacturer_id,name);
CREATE TABLE test_manufacturer_to_store(manufacturer_id,store_id);
INSERT INTO test_manufacturer VALUES(1,'A'),(2,'B'),(3,'C');
INSERT INTO test_manufacturer_to_store VALUES(1,0),(2,0),(3,0);
CREATE TABLE test_product_option(product_id,product_option_id,option_id,required);
CREATE TABLE test_option(option_id,type,sort_order);
CREATE TABLE test_option_description(option_id,language_id,name);
CREATE TABLE test_product_option_value(product_option_value_id,product_id,product_option_id,option_value_id,subtract,quantity);
CREATE TABLE test_option_value_description(option_value_id,option_id,language_id,name);
INSERT INTO test_option VALUES(4,'select',1);
INSERT INTO test_option_description VALUES(4,1,'Colour');
INSERT INTO test_option_value_description VALUES(1,4,1,'Red'),(2,4,1,'Blue'),(3,4,1,'Green'),(4,4,1,'Black');
CREATE TABLE test_product_filter(product_id,filter_id);
CREATE TABLE test_filter(filter_id,filter_group_id);
CREATE TABLE test_filter_description(filter_id,language_id,name);
CREATE TABLE test_filter_group_description(filter_group_id,language_id,name);
INSERT INTO test_filter VALUES(11,1),(12,1),(21,2),(22,2);
INSERT INTO test_filter_description VALUES(11,1,'S'),(12,1,'M'),(21,1,'A'),(22,1,'B');
INSERT INTO test_filter_group_description VALUES(1,1,'Size'),(2,1,'Series');
CREATE TABLE test_product_attribute(product_id,attribute_id,language_id,text);
CREATE TABLE test_attribute_description(attribute_id,language_id,name);
INSERT INTO test_attribute_description VALUES(5,1,'Fabric');
WITH RECURSIVE ids(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM ids WHERE i<3201)
INSERT INTO test_product SELECT i,i%5,1,'','',1+i%3,0,1,'2020-01-01' FROM ids;
INSERT INTO test_product_option SELECT product_id,product_id,4,1 FROM test_product;
INSERT INTO test_product_option_value SELECT product_id,product_id,product_id,1+product_id%4,0,0 FROM test_product;
INSERT INTO test_product_filter SELECT product_id,11+product_id%2 FROM test_product;
INSERT INTO test_product_filter SELECT product_id,21+(product_id/4)%2 FROM test_product;
INSERT INTO test_product_attribute SELECT product_id,5,1,CASE WHEN product_id%7=0 THEN 'Silk' ELSE 'Cotton' END FROM test_product;
SQL);

$registry = new Registry();
$config = new Config();
$request = new stdClass();
$stub = new class {
	public function model($route) {}
	public function getLayoutId($id) { return 1; }
	public function getLayout($route) { return 1; }
	public function calculate($price, $class, $tax) { return $price; }
	public function format($price, $currency, $value, $format) { return $price; }
	public function isLogged() { return false; }
};
foreach (['load','model_catalog_category','model_catalog_manufacturer','model_design_layout','customer','tax','currency'] as $key) {
	$registry->set($key, $stub);
}
$source = new class {
	public array $rows;
	public ?Listing $previewEvent = null;
	public function getProducts($query) {
		$output = array_slice($this->rows, $query['start'], $query['limit']);
		if ($this->previewEvent) {
			$route = 'catalog/product.getProducts';
			$args = [$query];
			$this->previewEvent->products($route, $args, $output);
		}
		return $output;
	}
	public function getSpecials($query) { return $this->getProducts($query); }
};
$registry->set('model_catalog_product', $source);
$registry->set('model_extension_ocn_filters_module_filters', new Facets($registry));
$registry->set('session', (object)['data' => ['currency' => 'USD']]);
foreach (compact('request','config','db') as $key => $object) $registry->set($key, $object);
$event = new Listing($registry);
$config->set('config_language_id', 1);
foreach (['status','price','stock','brand','options','attributes','counts'] as $flag) $config->set('module_filters_' . $flag, '1');
$extended = ['native'=>'1','offers'=>'1'];
$config->set('module_filters_profiles', ['c1'=>$extended,'c3'=>['native'=>'0'],'search'=>$extended,'manufacturer'=>$extended,'special'=>$extended]);
$pages = $cases = 0;
function listing(string $name, array $params, callable $matches, string $page = 'product/category', int $category = 2, int $size = 1500): array {
	global $source, $event, $config, $request, $pages, $cases;
	$special = $page === 'product/special';
	$request->get = ['route'=>$page,'path'=>"1_$category",'manufacturer_id'=>'2'] + $params;
	$query = ['sort'=>'p.model','order'=>'DESC','limit'=>10] + match ($page) {
		'product/category' => ['filter_category_id'=>$category,'filter_filter'=>''],
		'product/search' => ['filter_search'=>'demo'],
		'product/manufacturer.info' => ['filter_manufacturer_id'=>2],
		'product/special' => []
	};
	$source->rows = $expected = [];
	foreach (range($size, 1) as $i) {
		if (($special && $i%6) || ($page === 'product/manufacturer.info' && $i%3 !== 1)
			|| ($page === 'product/search' && $i%11)) continue;
		$source->rows[] = ['product_id'=>$i,'price'=>$i,'special'=>$i%6 ? null : $i/2,'tax_class_id'=>0];
		if ($matches($i)) $expected[] = $i;
	}
	$route = 'catalog/product.' . ($special ? 'getSpecials' : 'getProducts');
	$totalRoute = 'catalog/product.' . ($special ? 'getTotalSpecials' : 'getTotalProducts');
	for ($start = 0; $start < max(1,count($expected)); $start += 10) {
		$config->set('ocf_listing', '');
		$args = [['start'=>$start] + $query];
		$output = $source->getProducts($args[0]);
		$event->products($route, $args, $output);
		$total = count($source->rows);
		$totalArgs = $special ? [] : $args;
		$event->total($totalRoute, $totalArgs, $total);
		$state = $config->get('ocf_listing');
		check($total === count($expected), "$name total $total expected " . count($expected));
		check($state['facets']['ids'] === $expected, "$name IDs");
		check(array_column($output,'product_id') === array_slice($expected,$start,10), "$name page offset $start");
		$pages++;
	}
	$cases++;
	echo "$name " . count($expected) . PHP_EOL;
	return $state['facets'];
}

$brand = ['ocf_brand'=>'1'];
$stock = $brand + ['ocf_stock'=>'1'];
listing('brand', $brand, fn($i)=>$i%3===0);
$facets = listing('stock', $stock, fn($i)=>$i%3===0 && $i%5);
check($facets['stock_count'] === 400, 'stock counter');
foreach ($facets['groups'] as $group) {
	if ($group['key'] === 'o4') check(array_column($group['values'],'count') === [100,100,100,100], 'colour counters');
}
listing('colour', $stock + ['ocf_o4'=>'1'], fn($i)=>$i%3===0 && $i%5 && $i%4===0);
$response = new class {
	public string $body;
	public function addHeader($header) {}
	public function setOutput($body) { $this->body = $body; }
};
$registry->set('response', $response);
$registry->get('session')->data['ocf_sources']['demo'] = [
	'store'=>0, 'language'=>1, 'params'=>['path'=>'1_2'], 'page'=>'product/category',
	'query'=>$config->get('ocf_listing')['query']
];
$preview = new Opencart\Catalog\Controller\Extension\OcnFilters\Module\Filters($registry);
$request->get = ['source'=>'demo','ocf_o4'=>'1'] + $stock;
$config->set('ocf_listing', '');
$config->set('config_store_id', 1);
$preview->preview();
check($response->body === '{}', 'cross-store preview');
$config->set('config_store_id', 0);
$source->previewEvent = $event;
$preview->preview();
$json = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
check($json['total'] === 100 && $json['counts']['ocf_stock:1'] === 100, 'preview total and stock');
foreach (range(1,4) as $id) check($json['counts']['ocf_o4[]:' . $id] === 100, 'preview colour');
$source->previewEvent = null;
$config->set('ocf_preview', false);
listing('OR + AND', ['ocf_brand'=>['1','2'],'ocf_f1'=>'11,12','ocf_f2'=>'21','ocf_o4'=>'2,3'],
	fn($i)=>$i%3!==2 && $i%8<4 && in_array($i%4,[1,2]));
listing('attribute + native', ['ocf_a5'=>substr(hash('sha256','silk'),0,16),'ocf_f1'=>'12'],fn($i)=>$i%7===0 && $i%2);
listing('reversed price + deals', ['ocf_min'=>'60,0','ocf_max'=>'30','ocf_deal'=>'1'],fn($i)=>!($i%6) && $i>=60 && $i<=120);
listing('empty', ['ocf_f1'=>'11','ocf_o4'=>'2'],fn($i)=>false);
listing('search', $stock,fn($i)=>!($i%3) && $i%5,'product/search');
listing('manufacturer', ['ocf_f1'=>'12'],fn($i)=>$i%2,'product/manufacturer.info');
listing('manufacturer reset', [],fn($i)=>true,'product/manufacturer.info');
listing('special', ['ocf_stock'=>'1','ocf_max'=>'100'],fn($i)=>$i%5 && $i<=200,'product/special');
listing('special reset', [],fn($i)=>true,'product/special');
listing('child override', ['ocf_f1'=>'12','ocf_max'=>'30'],fn($i)=>($i%6 ? $i : $i/2)<=30,'product/category',3);
listing('invalid deal', ['ocf_deal'=>'2','ocf_max'=>'30'],fn($i)=>($i%6 ? $i : $i/2)<=30);
foreach ([1201,1601] as $edge) {
	listing("batch boundary $edge", ['ocf_min'=>(string)($edge-8),'ocf_max'=>(string)($edge+8),'ocf_stock'=>'1'],
		fn($i)=>$i%5 && abs(($i%6 ? $i : $i/2)-$edge)<=8, size:3201);
}
$config->set('module_filters_profiles', []);
$config->set('module_filters_native', '1');
$config->set('module_filters_offers', '1');
listing('global defaults', ['ocf_deal'=>'1','ocf_f2'=>'22'],fn($i)=>!($i%6) && $i%8>=4);
$config->set('config_customer_price', 1);
listing('hidden guest prices', ['ocf_max'=>'1','ocf_deal'=>'1'],fn($i)=>!($i%6),'product/search');
$config->set('module_filters_status', '0');
$config->set('ocf_listing', '');
$args = [['filter_search'=>'demo','limit'=>10,'start'=>0,'sort'=>'p.model','order'=>'DESC']];
$route = 'catalog/product.getProducts';
$original = $output = $source->getProducts($args[0]);
$event->products($route, $args, $output);
check($output === $original && $config->get('ocf_listing') === '', 'disabled module');
echo "PASS $cases cases, $pages pages\n";
