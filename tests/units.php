<?php
require_once __DIR__ . '/../ocn_filters.ocmod/system/library/rules.php';

foreach ([
    ['1000 г;1 kg;1', 'кг', '1 кг'],
    ['1500 мл;1,5 л;1.5 L', 'л', '1.5 л'],
    ['100 см;1000 mm;0.001 km', 'м', '1 м'],
    ['1 TB;1000000 МБ', 'ГБ', '1000 ГБ'],
    ['1 GiB;1024 MiB', 'MiB', '1024 MiB']
] as [$raw,$unit,$expected]) {
    $rule = ['separator'=>';','numeric'=>'1','unit'=>$unit,'convert'=>'1'];
    [$items,$issues] = OcnFilters\Rules::parse($raw . ';1 s', $rule);
    if (array_column($items,0) !== [$expected] || $issues !== ['1 s']) throw new RuntimeException($raw);
}
echo "Units OK\n";
