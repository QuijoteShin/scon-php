<?php
# tests/RoundtripTest.php
# Standalone round-trip suite (no PHPUnit): php tests/RoundtripTest.php

namespace Scon\Tests;

foreach (['TreeHash', 'Encoder', 'Decoder', 'Minifier', 'SchemaRegistry', 'Validator', 'Scon'] as $f) {
    require_once __DIR__ . "/../src/$f.php";
}

use Scon\Scon;

$passed = 0;
$failed = 0;

function check(string $name, callable $fn): void {
    global $passed, $failed;
    try {
        $fn();
        echo "  PASS: $name\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  FAIL: $name - " . $e->getMessage() . "\n";
        $failed++;
    }
}

# Structural equality: [] and {} equivalent, numbers compared with relative tolerance
function same(mixed $a, mixed $b, float $tol = 1e-12): bool {
    if ($a instanceof \stdClass) $a = (array)$a;
    if ($b instanceof \stdClass) $b = (array)$b;
    if (is_array($a) || is_array($b)) {
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) return false;
        foreach ($a as $k => $v) {
            if (!array_key_exists($k, $b) || !same($v, $b[$k], $tol)) return false;
        }
        return true;
    }
    if (is_numeric($a) && is_numeric($b) && !is_string($a) && !is_string($b)) {
        $d = abs($a - $b);
        return $d <= $tol * max(abs($a), abs($b), 1e-300) || $a == $b;
    }
    return $a === $b;
}

function roundtrip(mixed $data): void {
    $scon = Scon::encode($data);
    $back = Scon::decode($scon);
    if (!same($data, $back)) {
        throw new \RuntimeException("mismatch\nSCON:\n$scon\nIN:  " . json_encode($data) . "\nOUT: " . json_encode($back));
    }
}

echo "\n-- Quoted keys --\n";

# Keys that the encoder quotes: ':' '[' ']' '{' '}' '"' '\' space ';' '@' '#' ',' leading '#', empty
$keys = ['9:16', 'a[b', 'c:d', 'x]y', 'k{v}', 'q"b\\s', '', 'two words', '#x', '1', 'a;b', '@s', 'a,b', 'plain', 'tail[', ']['];
$values = [
    'tabular' => [['t' => 0, 'x' => 50], ['t' => 2, 'x' => 40]],
    'tabular quoted fields' => [['a:b' => 1, 'c}d' => 2], ['a:b' => 3, 'c}d' => 4]],
    'primitives' => [1, 2, 3],
    'mixed' => [1, ['a' => 1], 'z', [1, 2]],
    'nested object' => ['k' => [1, 2], 'm' => ['n' => true]],
    'empty array' => [],
    'string' => 'v:[1]',
];
foreach ($keys as $key) {
    foreach ($values as $label => $val) {
        check('key ' . json_encode($key) . " => $label", function () use ($key, $val) {
            roundtrip([$key => $val]);
            roundtrip(['first' => 1, $key => $val, 'last' => [9, 8]]);
            roundtrip(['outer' => [$key => $val]]);
            roundtrip([['z' => 1, $key => $val], ['z' => 2, $key => $val]]);
            roundtrip([[$key => 1, 'z' => $val], [$key => 2, 'z' => $val]]);
            # Key and array/object value as the FIRST field of a list item
            roundtrip([[$key => $val, 'z' => 1], [$key => $val, 'z' => 2]]);
            roundtrip(['items' => [[$key => [1, 2], 'z' => 1], ['y' => 2, $key => ['q' => [1, 2]]], ['y' => 2, $key => [['a' => 1], ['a' => 2]]]]]);
        });
    }
}

check('issue sample', function () {
    $d = json_decode('{"9:16":[{"t":0,"x":50},{"t":2,"x":40}],"a[b":[1,2],"c:d":{"k":[1,2]}}', true);
    roundtrip($d);
});
check('root array tabular', fn() => roundtrip([['t' => 0, 'x' => 50], ['t' => 2, 'x' => 40]]));
check('root array primitives', fn() => roundtrip([1, 'a:b', 'c[1]']));
check('root array empty', fn() => roundtrip([]));
check('root quoted string in list', fn() => roundtrip(['a: b', '[2]: x', '"q"']));
check('minified sample', function () {
    $d = ['9:16' => [['t' => 0, 'x' => 50]], 'a[b' => [1, 2]];
    $min = Scon::minify(Scon::encode($d));
    if (!same($d, Scon::decode($min))) throw new \RuntimeException("minified mismatch: $min");
});

echo "\n-- Floats --\n";
foreach ([1793085411.0363443, 48.01292210980191, 0.1 + 0.2, 1e-7, 1.0, 0.0, -2.5e20, 123456789.123456789] as $f) {
    check("float $f", function () use ($f) {
        $back = Scon::decode(Scon::encode(['v' => $f]))['v'];
        if ($back !== $f) throw new \RuntimeException(var_export($f, true) . ' -> ' . var_export($back, true));
    });
}

check('float zero forms', function () {
    # -0.0 is normalized to 0 by the decoder; 0.0 stays a float
    if (Scon::decode(Scon::encode(['v' => -0.0]))['v'] != 0) throw new \RuntimeException('-0.0');
    $back = Scon::decode("rows[1]{t,x}:\n 0.0, 44.78, 50.0, 1.0, false");
    if (!same([['t' => 0.0, 'x' => 44.78]], [['t' => $back['rows'][0]['t'], 'x' => $back['rows'][0]['x']]])) throw new \RuntimeException('0.0 row');
    foreach (['0.0', '-0.0', '0', '1e-7'] as $lit) {
        $v = Scon::decode("v: $lit")['v'];
        if ($v != 0 && $lit !== '1e-7') throw new \RuntimeException("$lit -> " . var_export($v, true));
    }
    if (!is_float(Scon::decode('v: 0.0')['v'])) throw new \RuntimeException('0.0 must stay float');
});
check('real row with 0.0', function () {
    roundtrip(json_decode('{"9:16":[{"t":0.0,"x":44.78391220009392,"y":50.0,"zoom":1.0,"fit":false},{"t":1.6,"x":30.6,"y":50.0,"zoom":1.0,"fit":false}]}', true));
});

echo "\n-- Fuzz --\n";
mt_srand(20260508);
$strs = ['', 'a b', 'x:y', '[1]', '@s:x', 'true', '123', 'a,b', 'q"uote', 'back\\slash', 'semi;colon', '#c', '-', 'plain', "tab\there", '{}', '[]'];
$prim = function () use ($strs) {
    switch (mt_rand(0, 6)) {
        case 0: return mt_rand(-1000, 1000);
        case 1: return mt_rand() / mt_rand(1, 9999) * (mt_rand(0, 1) ? 1 : 1e9);
        case 2: return (bool)mt_rand(0, 1);
        case 3: return null;
        default: return $strs[mt_rand(0, count($strs) - 1)];
    }
};
$gen = function (int $depth) use (&$gen, $prim, $keys) {
    $r = mt_rand(0, 5);
    if ($depth <= 0 || $r === 0) return $prim();
    $obj = function (array $o = []) use (&$gen, $depth, $keys) {
        for ($i = mt_rand(1, 4); $i > 0; $i--) $o[$keys[mt_rand(0, count($keys) - 1)]] = $gen($depth - 1);
        return $o;
    };
    if ($r <= 2) return $obj();
    $n = mt_rand(0, 4);
    $kind = mt_rand(0, 2);
    $list = [];
    for ($i = 0; $i < $n; $i++) {
        $list[] = $kind === 0 ? $prim() : ($kind === 1 ? ['a:b' => $prim(), 'c' => $prim()] : $obj());
    }
    return $list;
};
$fuzzFail = 0;
$firstFail = null;
for ($i = 0; $i < 400; $i++) {
    $x = $gen(4);
    if (!is_array($x)) $x = ['k' => $x];
    try {
        roundtrip($x);
        $min = Scon::decode(Scon::minify(Scon::encode($x)));
        if (!same($x, $min)) throw new \RuntimeException('minified mismatch: ' . Scon::minify(Scon::encode($x)));
    } catch (\Throwable $e) {
        $fuzzFail++;
        $firstFail ??= $e->getMessage();
    }
}
check("fuzz 400 structures ($fuzzFail failures)", function () use ($fuzzFail, $firstFail) {
    if ($fuzzFail > 0) throw new \RuntimeException($firstFail);
});

echo "\nResults: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
