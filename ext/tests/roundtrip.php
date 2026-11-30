<?php # ext/tests/roundtrip.php
# Run: cargo build --release && php -d extension=<target>/release/libscon_php_ext.so tests/roundtrip.php
if (!function_exists('scon_encode')) { fwrite(STDERR, "load the extension with -d extension=...\n"); exit(2); }

mt_srand(20261129);
$keys = ['a', 'b', 'name', 's', 'r', 'sec', '9:16', 'a[b', 'with space', 'x,y', 'q"uote', 'k', "nl\nkey"];
$scalars = [null, true, false, 0, 7, -3, 1.5, '', 'plain', 'two words', 'a:b', 'x;y', '12', '-', 'true', 'q"uote', 'back\\slash', "line\nbreak", "dGVzdA==\nZm9v", "cr\rx", '{}', '[]', '@ref', '#hash', PHP_INT_MAX, PHP_INT_MIN + 1, '9223372036854775808'];
function value(int $depth, array $keys, array $scalars): mixed {
    $kind = $depth > 3 ? 0 : mt_rand(0, 4);
    if ($kind === 3) { $list = []; for ($i = mt_rand(0, 3); $i > 0; $i--) $list[] = value($depth + 1, $keys, $scalars); return $list; }
    if ($kind === 4) { $map = []; for ($i = mt_rand(0, 3); $i > 0; $i--) $map[$keys[mt_rand(0, count($keys) - 1)]] = value($depth + 1, $keys, $scalars); return $map; }
    return $scalars[mt_rand(0, count($scalars) - 1)];
}

$cases = [
    ['matrix' => [[1, 2], [3, [4, 5]]]],
    ['list' => [['rows' => [[1], [2]], 'id' => 1]]],
    ['list' => [['items' => [['a' => 1], ['b' => 2]]]]],
    ['list' => [[['a' => 1]], []]],
    [[[]], [[1, 2], ['s' => 'x', 'r' => 'y']]],
    ['path' => 'C:\\new\\temp', 'rule' => 'FREQ=WEEKLY;BYDAY=MO'],
];
for ($i = 0; $i < 5000; $i++) $cases[] = ['root' => value(0, $keys, $scalars), 'items' => [value(1, $keys, $scalars), value(1, $keys, $scalars)]];

# What cannot be written is refused, never turned into null
$self = []; $self['me'] = &$self;
foreach (['not utf-8' => ['a' => "\xff"], 'object of a class' => ['a' => new ArrayObject([1])], 'self reference' => $self] as $label => $bad) {
    try { scon_encode($bad); echo "FAIL accepted {$label}\n"; exit(1); } catch (\Exception $e) {}
}
if (scon_decode(scon_encode(['007' => 1, '200' => 2, '-5' => 3])) !== ['007' => 1, 200 => 2, -5 => 3]) { echo "FAIL numeric keys\n"; exit(1); }

if (scon_decode(scon_encode(['e' => new stdClass(), 'o' => (object)['a' => 1], 'l' => [new stdClass(), (object)['b' => 2]]])) !== ['e' => [], 'o' => ['a' => 1], 'l' => [[], ['b' => 2]]] || !str_contains(scon_encode(['e' => new stdClass()]), 'e: {}')) { echo "FAIL stdClass\n"; exit(1); }

$decoders = [
    'decode' => fn(string $t) => scon_decode($t),
    'minified' => fn(string $t) => scon_decode(scon_minify($t)),
    'expanded' => fn(string $t) => scon_decode(scon_expand(scon_minify($t), 1)),
];
$failures = [];
foreach ($cases as $input) {
    $text = scon_encode($input);
    foreach ($decoders as $name => $decode) {
        try { $same = $decode($text) === $input; } catch (\Throwable $e) { $same = false; }
        if (!$same) $failures[$name][] = var_export($input, true);
    }
}
foreach ($failures as $name => $list) {
    usort($list, fn($a, $b) => strlen($a) <=> strlen($b));
    echo "FAIL {$name}: " . count($list) . ' of ' . count($cases) . ', shortest ' . preg_replace('/\s+/', ' ', $list[0]) . "\n";
}
echo count($cases) . ' cases x ' . count($decoders) . ' decoders, ' . ($failures ? 'FAILED' : 'OK') . "\n";
exit($failures ? 1 : 0);
