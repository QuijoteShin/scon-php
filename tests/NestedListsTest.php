<?php # tests/NestedListsTest.php
# Lists with empty objects or other lists keep every element, and an integer out of range stays text: php tests/NestedListsTest.php

foreach (['TreeHash', 'Encoder', 'Decoder', 'Minifier', 'SchemaRegistry', 'Validator', 'Scon'] as $f) require_once __DIR__ . "/../src/$f.php";

use Scon\Scon;

$checks = 0;
$failed = 0;
$plain = function (mixed $v) use (&$plain): mixed {
    if ($v instanceof \stdClass) $v = (array)$v;
    return is_array($v) ? array_map($plain, $v) : $v;
};
$expect = function (string $name, mixed $want, mixed $got) use (&$checks, &$failed): void {
    $checks++;
    if ($want === $got) return;
    $failed++;
    echo "FAIL $name: " . json_encode($want) . ' -> ' . json_encode($got) . "\n";
};
$trip = fn(string $name, mixed $data) => $expect($name, $plain($data), $plain(Scon::decode(Scon::encode($data))));

$trip('empty object and empty list', ['l' => [new \stdClass, []]]);
$trip('lists inside a list', ['l' => [[1, 2], [[3], [4, 5]]]]);
$trip('objects in a list inside a list', ['l' => [[['a' => 1], ['a' => 2]]]]);
$trip('mixed items', ['l' => [1, new \stdClass, 'x', [[]]]]);
$trip('nested root list', [[[1], [2, [3]]]]);
$trip('object with data in a list', ['l' => [(object)['a' => 1]]]);
$trip('first field is an empty object', ['l' => [['a' => new \stdClass, 'b' => 1]]]);

# Another language must read the same type, so the text must say it is a list: PHP alone cannot tell a list from an object with the keys 0, 1, 2
$checks++;
if (preg_match('/^\s*0(\[|:)/m', Scon::encode(['l' => [['k' => [[1]]]]]))) {
    $failed++;
    echo "FAIL a list in the first field of an item is written as an object\n";
}

mt_srand(8785);
$random = function (int $depth) use (&$random): mixed {
    $kind = mt_rand(0, $depth > 3 ? 3 : 6);
    if ($kind === 0) return mt_rand(-1000, 1000);
    if ($kind === 1) return ['', 'x', 'a: b', 'true', '12', 'two words', '[x]', '{y}', '- z'][mt_rand(0, 8)];
    if ($kind === 2) return (bool)mt_rand(0, 1);
    if ($kind === 3) return null;
    $out = [];
    for ($i = 0, $n = mt_rand(0, 3); $i < $n; $i++) {
        if ($kind === 4) $out['k' . $i] = $random($depth + 1);
        else $out[] = $random($depth + 1);
    }
    return $out;
};
for ($i = 0; $i < 5000; $i++) $trip("random $i", ['r' => $random(0), 'l' => [$random(1), $random(1)]]);

foreach (['9223372036854775808', '-9223372036854775809', '123456789012345678901234567890'] as $big) $expect("integer $big stays text", $big, Scon::decode("v: $big")['v']);
$expect('largest integer stays integer', PHP_INT_MAX, Scon::decode('v: ' . PHP_INT_MAX)['v']);

echo $failed ? "$failed of $checks checks failed\n" : "OK $checks checks\n";
exit($failed ? 1 : 0);
