<?php
declare(strict_types=1);
namespace OcnUpdater;

// Run only in a disposable Compose web container with the local Updater library and ZIP in /tmp.
if (PHP_SAPI !== 'cli' || __DIR__ !== '/tmp' || getenv('OCF_DISPOSABLE') !== '1') exit(2);
require '/var/www/html/config.php';
require DIR_SYSTEM . 'library/db.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
require '/tmp/ocf-updater/components.php';
define('VERSION','4.1.0.4');

// Local test transport. No requests to the release servers.
function curl_init(string $url): object {
	global $responses;
	return (object)['bytes'=>$responses[$url] ?? throw new \LogicException('Unexpected URL')];
}
function curl_setopt_array(object $ch, array $options): bool {
	$ch->write = $options[CURLOPT_WRITEFUNCTION];
	return true;
}
function curl_getinfo(object $ch, int $key): int|string { return $key === CURLINFO_HTTP_CODE ? 200 : ''; }
function curl_exec(object $ch): bool { return ($ch->write)($ch, $ch->bytes) === strlen($ch->bytes); }

$db = new \Opencart\System\Library\DB('mysqli', DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
$svc = new Components($db);
$svc->install();
(new Activity($db))->install();
$db->query("CREATE TABLE IF NOT EXISTS " . DB_PREFIX . "ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20)) ENGINE=InnoDB");
$code = 'ocn_filters';
$row = static fn() => array_column($svc->listing(), null, 'code')[$code];
if (($argv[1] ?? '') === 'restore') {
	$svc->restore($code, $row()['revision']);
	echo 'restored ', $row()['current'], PHP_EOL;
	exit;
}
if ($row()['current'] !== '1.21.0') throw new \LogicException('Expected 1.21.0');
$base = 'https://github.com/ruOpenCart/ocn-filters/releases';
$asset = $base . '/download/v1.21.1/ocn_filters.ocmod.zip';
$responses[$asset] = file_get_contents('/tmp/ocn_filters.ocmod.zip');
$sha = hash('sha256', $responses[$asset]);
$responses['https://api.github.com/repos/ruOpenCart/ocn-filters/releases/latest'] = json_encode([
	'draft'=>false,'prerelease'=>false,'tag_name'=>'v1.21.1','assets'=>[[
		'name'=>'ocn_filters.ocmod.zip','state'=>'uploaded','browser_download_url'=>$asset,
		'digest'=>'sha256:' . $sha,'size'=>strlen($responses[$asset])]]]);
$catalog = ['format'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),
	'packages'=>array_fill_keys((new Github())->sources(), ['error'=>'missing'])];
$catalog['packages'][$code] = ['version'=>'1.21.1','url'=>$base . '/tag/v1.21.1','asset'=>$asset,'sha256'=>$sha];
$responses['https://opencart.name/updates/v1.json'] = json_encode($catalog);
$svc->refresh($code);
$svc->preview($code, $row()['revision']);
$svc->update($code, $row()['revision']);
Tree::verify($code, new Package('/tmp/ocn_filters.ocmod.zip', $code, '1.21.1'));
if ($row()['current'] !== '1.21.1' || !$row()['can_restore'] || hash_file('sha256', Tree::archive($code)) !== $sha) {
	throw new \LogicException('Registry, recovery point or archive mismatch');
}
echo "PASS 1.21.0 -> 1.21.1 $sha\n";
