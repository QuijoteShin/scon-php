<?php
# ext/tests/limits.php
# Run: php -d extension=<built .so> -d memory_limit=128M ext/tests/limits.php
# Each of these once ended the PHP process (abort, kill by memory) or ran for seconds. Now: an exception, fast.

$laughs = "s:a0 {x:1,y:2}\n";
$marked = "s:a0 {x:1,y:2}\n";
$chain = "s:a0 {x:1}\n";
for ($i = 1; $i <= 40; $i++) {
    $p = $i - 1;
    $laughs .= "s:a$i {a:@s:a$p,b:@s:a$p}\n";
    $marked .= "s:a$i {a:{\"@ref\":{type:s,name:a$p}},b:{\"@ref\":{type:s,name:a$p}}}\n";
}
for ($i = 1; $i <= 60000; $i++) $chain .= "s:a$i {a:@s:a" . ($i - 1) . "}\n";

$refused = [
    'indentation 3000 deep' => implode('', array_map(fn($d) => str_repeat(' ', $d) . "k:\n", range(0, 3000))) . 'x: 1',
    'minified 300000 deep' => str_repeat('a:;', 300000) . 'v: 1',
    'inline braces 100000 deep' => 's:x ' . str_repeat('{a:', 100000) . '1' . str_repeat('}', 100000) . "\nv: @s:x",
    'inline brackets 200000 deep' => 's:x ' . str_repeat('[', 200000) . str_repeat(']', 200000) . "\nv: @s:x",
    'references doubling 40 times' => $laughs . 'v: @s:a40',
    'reference markers doubling 40 times' => $marked . 'v: @s:a40',
    'chain of 60000 definitions' => $chain . 'v: @s:a60000',
    'rows padded to 20000 fields' => 'rows[200000]{' . implode(',', array_map(fn($i) => "f$i", range(0, 19999))) . "}:\n" . str_repeat(" 1\n", 200000),
];

$failed = 0;
foreach ($refused as $name => $text) {
    $started = hrtime(true);
    try {
        scon_decode($text);
        $failed++;
        echo "FAIL $name: decoded\n";
    } catch (Exception $e) {
        $ms = (hrtime(true) - $started) / 1e6;
        if (!preg_match('/depth|node limit/', $e->getMessage()) || $ms > 2000) {
            $failed++;
            echo "FAIL $name: {$e->getMessage()} in $ms ms\n";
        }
    }
}

# A count in a header is a claim, never a reservation
if (scon_decode("a[99999999999]:\n - 1") !== ['a' => [1]]) { $failed++; echo "FAIL header count\n"; }
# Limits are arguments: null keeps the default
try { scon_decode("a:\n b:\n  c: 1", 1); $failed++; echo "FAIL max_depth ignored\n"; } catch (Exception $e) {}
try { scon_decode("s:A {a:1, b:[1, 2, 3]}\nk: @s:A", null, 2); $failed++; echo "FAIL max_nodes ignored\n"; } catch (Exception $e) {}
# What cannot be written is refused, not dropped or fatal
foreach ([["\xff" => 1], ["k" => "\xff"], fopen('php://memory', 'r')] as $unwritable) {
    try { scon_encode($unwritable); $failed++; echo "FAIL encoded what cannot be written\n"; } catch (Exception $e) {}
}
# A key may hold a NUL byte
if (scon_decode("\"a\0b\": 1") !== ["a\0b" => 1]) { $failed++; echo "FAIL NUL key\n"; }

echo $failed ? "$failed failed\n" : "limits OK, peak " . round(memory_get_peak_usage(true) / 1048576) . " MB\n";
exit($failed ? 1 : 0);
