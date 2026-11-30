<?php # tests/FieldNamesTest.php
# A column of a table keeps its name, whatever it looks like: php tests/FieldNamesTest.php

foreach (['TreeHash', 'Encoder', 'Decoder', 'Minifier', 'SchemaRegistry', 'Validator', 'Scon'] as $f) require_once __DIR__ . "/../src/$f.php";

use Scon\Scon;

$failed = 0;
$names = ['true', 'false', 'null', '12', '1.5', '007', '{}', '[]', 'with space', 'x,y', 'q"uote', 'back\\slash', 'plain'];
foreach ($names as $name) {
    $data = ['rows' => [[$name => 'a', 'z' => 1], [$name => 'b', 'z' => 2]], 'list' => [['k' => [[$name => 'c']]]]];
    foreach (['normal' => Scon::encode($data), 'minified' => Scon::minify(Scon::encode($data))] as $form => $text) {
        $back = Scon::decode($text);
        if ($back !== $data) { $failed++; echo "FAIL {$form} " . var_export($name, true) . ': ' . json_encode($back) . "\n"; }
    }
}
echo $failed ? "$failed failed\n" : 'OK ' . count($names) * 2 . " checks\n";
exit($failed ? 1 : 0);
