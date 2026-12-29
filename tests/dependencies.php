<?php
use OcnFilters\Rules;
require_once __DIR__ . '/../ocn_filters.ocmod/system/library/rules.php';

$keys = ['o804','brand','a805','f801','tag'];
foreach ([
	[[], $keys],
	[['o804'=>'none'], $keys],
	[['o804'=>'warehouse'], $keys],
	[['o804'=>'brand'], ['brand','o804','a805','f801','tag']],
	[['o804'=>'a805','a805'=>'brand','f801'=>'a805'], ['brand','a805','o804','f801','tag']],
	[['brand'=>'brand'], null],
	[['o804'=>'brand','brand'=>'tag','tag'=>'o804'], null]
] as [$parents,$expected]) {
	if (Rules::dependencyOrder($keys,$parents) !== $expected) throw new RuntimeException(json_encode($parents));
}
echo "PASS seven dependency graphs\n";
