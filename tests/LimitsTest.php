<?php # tests/LimitsTest.php
# Input nobody verified ends in an exception, soon and within memory, and never in a crash: php tests/LimitsTest.php

foreach (['TreeHash', 'Encoder', 'Decoder', 'Minifier', 'SchemaRegistry', 'Validator', 'Scon'] as $f) require_once __DIR__ . "/../src/$f.php";

use Scon\Decoder;

const DEPTH = 'Maximum nesting depth exceeded (128)';
const NODES = 'Document expands beyond the node limit';
const SECONDS = 1.0;
const BYTES = 64 << 20;

$checks = 0;
$failed = 0;
$fail = function (string $name, string $why) use (&$failed): void {
    $failed++;
    echo "FAIL $name: $why\n";
};
# The decoder is the pure PHP one on purpose: the facade hands the text to the extension when it is loaded
$run = function (string $input, array $options = []): array {
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = hrtime(true);
    try {
        $outcome = ['value' => (new Decoder($options))->decode($input)];
    } catch (\Throwable $e) {
        $outcome = ['error' => $e->getMessage(), 'class' => get_class($e)];
    }
    return $outcome + ['seconds' => (hrtime(true) - $start) / 1e9, 'bytes' => memory_get_peak_usage() - $before];
};
$refused = function (string $name, string $message, string $input, array $options = []) use (&$checks, $fail, $run): void {
    $checks++;
    $got = $run($input, $options);
    if (!isset($got['error'])) $fail($name, 'decoded');
    elseif ($got['class'] !== \RuntimeException::class || $got['error'] !== $message) $fail($name, "$got[class]: $got[error]");
    elseif ($got['seconds'] > SECONDS) $fail($name, sprintf('%.2f s', $got['seconds']));
    elseif ($got['bytes'] > BYTES) $fail($name, sprintf('%d MB', $got['bytes'] >> 20));
};
$decoded = function (string $name, mixed $want, string $input, array $options = []) use (&$checks, $fail, $run): void {
    $checks++;
    $got = $run($input, $options);
    if (isset($got['error'])) $fail($name, "$got[class]: $got[error]");
    elseif ($got['value'] !== $want) $fail($name, 'decoded to ' . substr(json_encode($got['value']), 0, 120));
    elseif ($got['seconds'] > SECONDS) $fail($name, sprintf('%.2f s', $got['seconds']));
    elseif ($got['bytes'] > BYTES) $fail($name, sprintf('%d MB', $got['bytes'] >> 20));
};

# $levels objects one inside the other, as indented lines, and the value they decode to
$indented = function (int $levels): string {
    $text = '';
    for ($i = 0; $i < $levels; $i++) $text .= str_repeat(' ', $i) . "k:\n";
    return $text . str_repeat(' ', $levels) . 'v: 1';
};
$nested = function (int $levels): array {
    $value = ['v' => 1];
    for ($i = 0; $i < $levels; $i++) $value = ['k' => $value];
    return $value;
};

# Nesting by indentation
$decoded('100 levels of indentation', $nested(100), $indented(100));
$decoded('128 levels of indentation', $nested(128), $indented(128));
$refused('129 levels of indentation', DEPTH, $indented(129));
$refused('3000 levels of indentation', DEPTH, $indented(3000));
$decoded('200 levels when the limit is raised', $nested(200), $indented(200), ['maxDepth' => 200]);
$refused('a limit of 10', 'Maximum nesting depth exceeded (10)', $indented(11), ['maxDepth' => 10]);
$refused('list items nested 3000 deep', DEPTH, implode("\n", array_map(fn($i) => str_repeat(' ', $i) . '- [1]:', range(0, 3000))));

# The minified form reaches any depth with three bytes a level
$refused('minified, 300000 levels', DEPTH, str_repeat('a:;', 300000) . 'v: 1');
$decoded('minified, 100 levels', $nested(100), str_repeat('k:;', 100) . 'v: 1');

# Nesting inside a definition
$inline = fn(int $levels) => str_repeat('{k:', $levels) . '{v:1}' . str_repeat('}', $levels);
$decoded('100 levels inside a definition', ['d' => $nested(100)], 's:x ' . $inline(100) . "\nd: @s:x");
$refused('200 levels of {} inside a definition', DEPTH, 's:x ' . $inline(200) . "\nd: @s:x");
$refused('200000 levels of [] inside a definition', DEPTH, 's:x ' . str_repeat('[', 200000) . str_repeat(']', 200000) . "\nd: 1");
$refused('100000 levels of {} inside a definition', DEPTH, 's:x ' . str_repeat('{a:', 100000) . '1' . str_repeat('}', 100000) . "\nd: 1");
$refused('100000 levels of [{}] inside a definition', DEPTH, 's:x ' . str_repeat('[{a:', 100000) . '1' . str_repeat('}]', 100000) . "\nd: 1");
$refused('a key of 400000 dots', DEPTH, 's:x {' . str_repeat('a.', 400000) . "a: 1}\nd: 1");
$refused('overrides 200 levels deep', DEPTH, "s:x {a:1}\nd: @s:x " . $inline(200));
$refused('a response group with overrides 200 levels deep', DEPTH, "s:x {a:1}\nr:g {200:\"ok\" @s:x " . $inline(200) . "}\nd: 1");

# Each schema holds the previous one, so the last is as deep as there are schemas
$chain = "s:a0 {x:1}\n";
for ($i = 1; $i <= 60000; $i++) $chain .= "s:a$i {a:@s:a" . ($i - 1) . "}\n";
$refused('a chain of 60000 schemas', DEPTH, $chain . 'd: @s:a60000');
$markers = "s:a0 {x:1}\n";
for ($i = 1; $i <= 20000; $i++) $markers .= "s:a$i {a:{\"@ref\":{type:s,name:a" . ($i - 1) . "}}}\n";
$refused('a chain of 20000 schemas joined by markers', DEPTH, $markers . 'd: @s:a20000');

# Each schema holds the previous one twice: 40 lines stand for a million million values
$laughs = "s:a0 {x:1,y:2}\n";
for ($i = 1; $i <= 40; $i++) $laughs .= "s:a$i {a:@s:a" . ($i - 1) . ",b:@s:a" . ($i - 1) . "}\n";
$refused('schemas doubling 40 times', NODES, $laughs . 'd: @s:a40');
$markerLaughs = "s:a0 {x:1,y:2}\n";
for ($i = 1; $i <= 40; $i++) {
    $marker = '{"@ref":{type:s,name:a' . ($i - 1) . '}}';
    $markerLaughs .= "s:a$i {a:$marker,b:$marker}\n";
}
$refused('schemas doubling 40 times through markers', NODES, $markerLaughs . 'd: @s:a40');
$refused('one schema used past the limit', NODES, "s:x {a:1,b:2,c:3}\nl[9]:\n" . str_repeat(" - @s:x\n", 9), ['maxNodes' => 20]);
$decoded('one schema used within the limit', ['l' => array_fill(0, 5, ['a' => 1, 'b' => 2, 'c' => 3])], "s:x {a:1,b:2,c:3}\nl[5]:\n" . str_repeat(" - @s:x\n", 5), ['maxNodes' => 20]);

# Every two-byte row is padded to the width of the header
$wide = implode(',', array_map(fn($i) => "f$i", range(1, 2000)));
$refused('5000 short rows under 2000 fields', NODES, "rows[5000]{{$wide}}:\n" . str_repeat(" 1\n", 5000));
$refused('short rows as a list item', NODES, "l[1]:\n - [5000]{{$wide}}:\n" . str_repeat("  1\n", 5000));
$refused('a table past the limit', NODES, "rows[6]{a,b}:\n" . str_repeat(" 1,2\n", 6), ['maxNodes' => 10]);
$decoded('a table within the limit', ['rows' => array_fill(0, 5, ['a' => 1, 'b' => 2])], "rows[5]{a,b}:\n" . str_repeat(" 1,2\n", 5), ['maxNodes' => 10]);

# The length in a header promises items and reserves nothing: what the text holds is what comes back
$decoded('a header of 99999999999 dash items', ['l' => [1]], "l[99999999999]:\n - 1");
$decoded('a header of 99999999999 rows', ['l' => [['a' => 1, 'b' => 2]]], "l[99999999999]{a,b}:\n 1,2");
$decoded('a header of 99999999999 inline values', ['l' => [1, 2]], 'l[99999999999]: 1,2');
$decoded('a header of 99999999999 at the root', [1], "[99999999999]:\n - 1");
$decoded('a header longer than an integer', ['l' => [1]], "l[99999999999999999999999999]:\n - 1");

# Text that costs time or memory by its shape alone
$decoded('250000 empty objects 120 levels down', ['d' => 1], 's:x ' . str_repeat('{a:', 120) . str_repeat('{},', 250000) . str_repeat('}', 120) . "\nd: 1");

# Expanding is bounded too: this once asked for gigabytes of indentation
$checks++;
$expanded = \Scon\Minifier::expand(str_repeat('a:;', 40000) . 'v: 1');
if (strlen($expanded) > 16 * 1024 * 1024) { $failed++; echo "FAIL expand grew to " . strlen($expanded) . " bytes\n"; }
$checks++;
$small = "a:\n b:\n  c: 1\nd[2]: 1, 2";
if (\Scon\Minifier::expand(\Scon\Minifier::minify($small)) !== $small) { $failed++; echo "FAIL expand of a small document changed\n"; }

echo $failed ? "$failed of $checks checks failed\n" : "OK $checks checks\n";
exit($failed ? 1 : 0);
