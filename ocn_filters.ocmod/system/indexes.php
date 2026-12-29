<?php
// Optional maintenance, outside the installer. Run from the shop root.
if (PHP_SAPI !== 'cli') exit;
$mode = $argv[1] ?? 'status';
if (!in_array($mode, ['status', 'enable', 'rebuild', 'disable'], true)) exit(2);
if ($mode !== 'status') {
	fwrite(STDERR, "Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности\n"
		. "Проверьте на тестовом магазине и сделайте независимую резервную копию. Изменение индексов может блокировать запись заказов и импорт. Отключение удаляет только два индекса OCN.\n"
		. "You use this software at your own risk. The author accepts no liability whatsoever.\n"
		. "Test on a staging shop first and take an independent backup. Index changes may block orders and imports. Disabling drops only the two OCN indexes.\n"
		. "Proceed only if you understand the consequences / Продолжайте только при понимании последствий. --tested-and-backed-up\n");
	if (($argv[2] ?? '') !== '--tested-and-backed-up') exit(2);
}
require dirname(__DIR__, 3) . '/config.php';
if (DB_DRIVER !== 'mysqli' || !preg_match('/^[a-zA-Z0-9_]*$/D', DB_PREFIX)) exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$plans = [
	'product_option' => ['ocf_product', 'product_id,option_id,required'],
	'product_option_value' => ['ocf_value', 'product_id,product_option_id,option_value_id,subtract,quantity']
];
try {
	$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
	$db->query('SET SESSION lock_wait_timeout=5');
	$exists = [];
	foreach ($plans as $table => [$name, $fields]) {
		$rows = $db->query("SHOW INDEX FROM `" . DB_PREFIX . "$table` WHERE Key_name='$name'")->fetch_all(MYSQLI_ASSOC);
		usort($rows, static fn($a, $b) => $a['Seq_in_index'] <=> $b['Seq_in_index']);
		if ($rows && (implode(',', array_column($rows, 'Column_name')) !== $fields
			|| array_filter($rows, static fn($r) => !$r['Non_unique'] || $r['Sub_part'] !== null || $r['Index_type'] !== 'BTREE'))) {
			fwrite(STDERR, "Conflict: $name\n");
			exit(1);
		}
		$exists[$table] = (bool)$rows;
	}
	$i = 0;
	foreach ($plans as $table => [$name, $fields]) {
		$changes = [];
		if ($exists[$table] && in_array($mode, ['rebuild', 'disable'], true)) $changes[] = "DROP INDEX `$name`";
		if ($mode === 'rebuild' || ($mode === 'enable' && !$exists[$table])) $changes[] = "ADD INDEX `$name` ($fields)";
		echo ++$i . "/2 $table $name ";
		if ($changes) {
			echo "$mode ... ";
			$db->query("ALTER TABLE `" . DB_PREFIX . "$table` " . implode(', ', $changes));
			$exists[$table] = $mode !== 'disable';
		}
		echo $exists[$table] ? "ON\n" : "OFF\n";
	}
} catch (mysqli_sql_exception $e) {
	fwrite(STDERR, "MySQL error " . $e->getCode() . ". Check status before retrying.\n");
	exit(1);
}
