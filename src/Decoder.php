<?php
# src/Decoder.php
namespace Scon;

use RuntimeException;
# Imported by name: an unqualified call inside a namespace is looked up on every call and never
# compiled to the engine's own instructions (strlen, count, is_array...)
use function array_combine, count, explode, intval, is_array, is_numeric, ltrim, max, preg_match, str_contains,
    str_replace, str_starts_with, strcspn, strlen, strpos, strspn, strtr, substr, substr_compare, substr_count, trim;

class Decoder {

    const COMMA = ',';
    const TAB = "\t";
    const PIPE = '|';
    const DOUBLE_QUOTE = '"';
    const COLON = ':';
    const OPEN_BRACKET = '[';
    const CLOSE_BRACKET = ']';
    const OPEN_BRACE = '{';
    const CLOSE_BRACE = '}';
    const LIST_ITEM_PREFIX = '- ';
    const NULL_LITERAL = 'null';
    const TRUE_LITERAL = 'true';
    const FALSE_LITERAL = 'false';
    const BACKSLASH = '\\';
    const SEMICOLON = ';';

    # What classify() finds at the start of a line or of a list item
    private const NOT_A_FIELD = 0;
    private const KEYED_HEADER = 1;
    private const PAIR = 2;
    private const QUOTED_PAIR = 3;
    private const BARE_HEADER = 4;

    # The characters trim() removes
    private const BLANK = [' ' => 1, "\t" => 1, "\n" => 1, "\r" => 1, "\0" => 1, "\x0B" => 1];
    private const BLANKS = " \t\n\r\0\x0B";
    # The characters PCRE's \s matches
    private const SPACES = " \t\n\v\f\r";
    # First character of a value: 1 blank, 2 quoted, 3 may be a number, 4 may be a literal; none of these is plain text
    private const VALUE_START = [
        ' ' => 1, "\t" => 1, "\n" => 1, "\r" => 1, "\0" => 1, "\x0B" => 1,
        '"' => 2,
        '0' => 3, '1' => 3, '2' => 3, '3' => 3, '4' => 3, '5' => 3, '6' => 3, '7' => 3, '8' => 3, '9' => 3, '+' => 3, '-' => 3, '.' => 3,
        't' => 4, 'f' => 4, 'n' => 4, '[' => 4, '{' => 4,
    ];
    # First character of a line that may be something else than a body line starting with its key
    private const LINE_START = ['#' => 1, '@' => 1, 's' => 1, 'r' => 1, "\t" => 1, "\r" => 1, "\0" => 1, "\x0B" => 1];

    private int $indent;
    private bool $indentAutoDetect;
    private bool $strict;
    private bool $associative; # true=arrays (default, like json_decode(...,true)), false=stdClass for objects
    private int $maxDepth;
    private ?int $maxNodes;
    private SchemaRegistry $registry;
    private array $directives;

    # Body lines as parallel arrays: one array per line costs more than the parsing itself
    private array $depths = [];
    private array $contents = [];
    private int $lineCount = 0;
    # Index of the first line a decode* method left unread, so no caller walks its lines again
    private int $pos = 0;
    private int $nodes = 0;
    # The inline text being read, with the offset of the closer of each of its { and [, and for the few
    # openers whose span leaves the other kind unbalanced, by how much
    private string $text = '';
    private array $partner = [];
    private array $skew = [];
    # Resolved references of this document by their text: the same @s:name comes back hundreds of times
    private array $resolved = [];

    public function __construct(array $options = []) {
        # Si indent no se provee explícitamente, auto-detectar del documento
        $this->indentAutoDetect = !isset($options['indent']);
        $this->indent = $options['indent'] ?? 1;
        $this->strict = $options['strict'] ?? true;
        $this->associative = $options['associative'] ?? true;
        # The input may be an HTTP body nobody verified. 128 is serde_json's recursion limit
        $this->maxDepth = $options['maxDepth'] ?? 128;
        $this->maxNodes = $options['maxNodes'] ?? null;
        $this->registry = new SchemaRegistry();
        $this->directives = [];
    }

    public function getRegistry(): SchemaRegistry {
        return $this->registry;
    }

    public function getDirectives(): array {
        return $this->directives;
    }

    # Decode SCON string to PHP array (or mixed when associative=false)
    public function decode(string $sconString): array|object {
        # Charged only where the format amplifies its input (resolved references, padded tabular rows):
        # everything else yields at most a few values per input byte
        $this->nodes = $this->maxNodes ?? max(1048576, 16 * strlen($sconString));
        $this->registry->limit($this->nodes, $this->maxDepth);
        $this->resolved = [];

        # Expand if minified
        $levels = null;
        $unit = 1;
        if ($this->isMinified($sconString)) {
            # Straight to lines and levels: the indented text grows with the square of the nesting
            $lines = Minifier::expandLines($sconString, $levels);
            $unit = $this->indent;
            # Auto-detect indent: buscar primera línea que empiece con espacios
            if ($this->indentAutoDetect) {
                foreach ($levels as $n => $level) {
                    if ($n > 0 && $level > 0) {
                        $this->indent = $level * $unit;
                        break;
                    }
                }
                $this->indentAutoDetect = false;
            }
        } else {
            # Auto-detect indent: buscar primera línea que empiece con espacios
            if ($this->indentAutoDetect) {
                if (preg_match('/\n( +)\S/', $sconString, $m)) {
                    $this->indent = strlen($m[1]);
                }
                $this->indentAutoDetect = false;
            }
            $lines = explode("\n", $sconString);
        }

        $indent = $this->indent;
        $maxDepth = $this->maxDepth;
        $depths = [];
        $contents = [];

        # First pass: extract header, directives, and definitions
        foreach ($lines as $lineNum => $line) {
            if ($levels === null) {
                $indented = $line;
                $line = ltrim($line, ' ');
                $spaces = strlen($indented) - strlen($line);
                if ($line === '') continue;
            } else {
                $spaces = $levels[$lineNum] * $unit;
            }

            if (isset(self::LINE_START[$line[0]])) {
                $trimmed = trim($line);

                # Skip empty lines and comments
                if ($trimmed === '') continue;
                $first = $trimmed[0];
                if ($first === '#') continue;

                if ($first === '@') {
                    # Directives (@@)
                    if (str_starts_with($trimmed, '@@')) {
                        $this->parseDirective($trimmed);
                        continue;
                    }
                    # @use import (deferred - store for later)
                    if (str_starts_with($trimmed, '@use ')) {
                        $this->directives['imports'][] = $trimmed;
                        continue;
                    }
                } elseif (($first === 's' || $first === 'r') && (($trimmed[1] ?? '') === ':' || str_starts_with($trimmed, 'sec:'))
                    && preg_match('/^(s|r|sec):(\S+)\s+/', $trimmed, $m)) {
                    $defStr = substr($trimmed, strlen($m[0]));
                    if ($m[1] === 'r') {
                        # Response group definition (r:name ...)
                        $def = $this->parseResponseGroup($defStr);
                    } else {
                        # Schema definition (s:name ...) or security group definition (sec:name ...)
                        $def = $this->parseInlineText($defStr, 1);
                        if (!is_array($def)) $def = [];
                    }
                    $this->registry->register($m[1], $m[2], $def);
                    $this->resolved = [];
                    continue;
                }

                if ($levels === null) {
                    if ($line[0] === "\t") {
                        throw new RuntimeException("Tabs not allowed for indentation");
                    }
                    $line = ltrim($line);
                }
            }

            # Body line - parse normally
            if ($indent === 1) {
                $depth = $spaces;
            } else {
                if ($indent > 0 && $spaces % $indent !== 0) {
                    throw new RuntimeException("Invalid indentation: $spaces spaces (indent=$indent)");
                }
                $depth = $indent > 0 ? $spaces / $indent : 0;
            }
            if ($depth > $maxDepth) {
                throw new RuntimeException("Maximum nesting depth exceeded ($maxDepth)");
            }
            $depths[] = $depth;
            $contents[] = $line;
        }

        $this->depths = $depths;
        $this->contents = $contents;
        $this->lineCount = count($contents);

        try {
            return $this->decodeBody();
        } finally {
            $this->depths = [];
            $this->contents = [];
            $this->resolved = [];
        }
    }

    private function decodeBody(): array|object {
        if ($this->lineCount === 0) {
            return [];
        }

        # Second pass: parse body with ref resolution
        $first = $this->contents[0];
        $kind = $this->classify($first, $at);

        if ($kind === self::BARE_HEADER) {
            return $this->decodeArray(0, $this->depths[0], $this->parseArrayHeader($first, 0));
        }
        # A header with a key prefix (e.g. tags[3]:) is a field of the root object. Read here too:
        # a first line indented deeper than the root is skipped below, and its header must still be well formed
        if ($kind === self::KEYED_HEADER) {
            $this->parseArrayHeader($first, $at);
        }

        # Explicit empty object marker
        if ($this->lineCount === 1 && $first === '{}') {
            return $this->associative ? [] : new \stdClass();
        }

        if ($this->lineCount === 1 && $kind === self::NOT_A_FIELD) {
            $val = $this->parsePrimitive($first);
            return is_array($val) ? $val : [$val];
        }

        $result = $this->decodeObject(0, 0);
        return $this->associative ? $result : (object)$result;
    }

    # Parse @@ directive
    private function parseDirective(string $line): void {
        $directive = substr($line, 2); # remove @@
        if (str_starts_with($directive, 'enforce(') && str_ends_with($directive, ')')) {
            $spec = substr($directive, 8, -1);
            $this->directives['enforce'] = $spec;
        } else {
            $this->directives['mode'] = $directive; # loose, warn, strict
        }
    }


    # Parse response group inline: {200:"desc" @s:ok, 400:"desc" @s:err}
    private function parseResponseGroup(string $input): array {
        $input = trim($input);
        if ($input[0] !== self::OPEN_BRACE) return [];

        $saved = $this->openInline($input);
        try {
            $result = [];
            $close = $this->partner[0] ?? 0;
            $bounds = $close > 0 ? $this->splitTopLevel(1, $close) : [];

            for ($k = 0, $count = count($bounds); $k < $count; $k += 2) {
                $from = $bounds[$k];
                $to = $bounds[$k + 1];
                $from += strspn($input, self::BLANKS, $from, $to - $from);
                while ($to > $from && isset(self::BLANK[$input[$to - 1]])) $to--;
                $part = substr($input, $from, $to - $from);
                # Pattern: 200:"description" @s:schemaName {overrides}
                if (preg_match('/^(\d+):("(?:[^"\\\\]|\\\\.)*")\s*(?:@s:(\S+))?\s*(.*)$/', $part, $m)) {
                    $code = $m[1];
                    $desc = $this->parseStringLiteral($m[2]);
                    $entry = ['description' => $desc];
                    if (!empty($m[3])) {
                        $entry['schemaRef'] = $m[3];
                    }
                    if (!empty($m[4])) {
                        $at = $to - strlen($m[4]);
                        $at += strspn($input, self::BLANKS, $at, $to - $at);
                        if ($at < $to && $input[$at] === self::OPEN_BRACE) {
                            # The overrides sit two objects down: the group, then the entry of this code
                            $entry['overrides'] = str_contains($m[3], self::DOUBLE_QUOTE)
                                ? $this->parseDetached($at, $to, 3)
                                : $this->parseInlineValue($at, $to, 3);
                        }
                    }
                    $result[$code] = $entry;
                }
            }

            return $result;
        } finally {
            [$this->text, $this->partner, $this->skew] = $saved;
        }
    }

    # Parse inline value: {key:val, key2:val2} or [a, b, c] or primitive
    # $depth is the nesting the value would have as an object or a list
    private function parseInlineText(string $input, int $depth): mixed {
        $saved = $this->openInline($input);
        try {
            return $this->parseInlineValue(0, strlen($input), $depth);
        } finally {
            [$this->text, $this->partner, $this->skew] = $saved;
        }
    }

    # Inline values are read in place, by offsets into the one text, and the closer of every { and [ is
    # found once for all of it: a copy and a scan per level of nesting cost the depth times the input
    private function openInline(string $text): array {
        $saved = [$this->text, $this->partner, $this->skew];
        $partner = [];
        $skew = [];
        # Each kind is matched without looking at the other, as the readers below count them
        $braces = [];
        $brackets = [];
        $braceTop = 0;
        $bracketTop = 0;
        $braceCount = 0;
        $bracketCount = 0;
        $len = strlen($text);
        $i = 0;

        while (true) {
            $i += strcspn($text, '"{}[]', $i);
            if ($i >= $len) break;
            $char = $text[$i];
            if ($char === self::DOUBLE_QUOTE) {
                $close = $this->findClosingQuote($text, $i);
                if ($close === -1) break;
                $i = $close + 1;
                continue;
            }
            if ($char === self::OPEN_BRACE) {
                $braces[$braceTop++] = $i;
                $braces[$braceTop++] = $bracketCount;
                $braceCount++;
            } elseif ($char === self::OPEN_BRACKET) {
                $brackets[$bracketTop++] = $i;
                $brackets[$bracketTop++] = $braceCount;
                $bracketCount++;
            } elseif ($char === self::CLOSE_BRACE) {
                $braceCount--;
                if ($braceTop > 0) {
                    $drift = $bracketCount - $braces[--$braceTop];
                    $open = $braces[--$braceTop];
                    $partner[$open] = $i;
                    if ($drift !== 0) $skew[$open] = $drift;
                }
            } else {
                $bracketCount--;
                if ($bracketTop > 0) {
                    $drift = $braceCount - $brackets[--$bracketTop];
                    $open = $brackets[--$bracketTop];
                    $partner[$open] = $i;
                    if ($drift !== 0) $skew[$open] = $drift;
                }
            }
            $i++;
        }

        $this->text = $text;
        $this->partner = $partner;
        $this->skew = $skew;
        return $saved;
    }

    # A quote before this span was plain text to the reader that got here and an opening quote when the
    # closers were matched, so the span is read as a text of its own. Charged, since it reads input twice
    private function parseDetached(int $from, int $to, int $depth): mixed {
        $this->charge(32 * ($to - $from));
        return $this->parseInlineText(substr($this->text, $from, $to - $from), $depth);
    }

    private function parseInlineValue(int $from, int $to, int $depth): mixed {
        $text = $this->text;
        $from += strspn($text, self::BLANKS, $from, $to - $from);
        while ($to > $from && isset(self::BLANK[$text[$to - 1]])) $to--;
        if ($from >= $to) return '';
        $char = $text[$from];

        # Object
        if ($char === self::OPEN_BRACE) {
            $this->checkDepth($depth);
            $close = $this->partner[$from] ?? $to;
            return $close < $to ? $this->parseInlineObject($from + 1, $close, $depth) : [];
        }

        # Array
        if ($char === self::OPEN_BRACKET) {
            $close = $this->partner[$from] ?? $to;
            if ($close < $to) {
                $this->checkDepth($depth);
                $bounds = $this->splitTopLevel($from + 1, $close);
                $items = [];
                for ($k = 0, $count = count($bounds); $k < $count; $k += 2) {
                    $items[] = $this->parseInlineValue($bounds[$k], $bounds[$k + 1], $depth + 1);
                }
                return $items;
            }
        }

        # Reference
        if ($char === '@' && $this->referenceType($from, $to) !== null) {
            $value = $this->resolveReferenceAt($from, $to, $depth);
            return is_array($value) ? $this->admit([$value, count($value, COUNT_RECURSIVE), self::depthOf($value)], $depth) : $value;
        }

        return $this->parsePrimitive(substr($text, $from, $to - $from));
    }

    # Parse inline object: key:val, key2:val2
    private function parseInlineObject(int $from, int $to, int $depth): array {
        $text = $this->text;
        $result = [];
        $bounds = $this->splitTopLevel($from, $to);

        for ($k = 0, $count = count($bounds); $k < $count; $k += 2) {
            $start = $bounds[$k];
            $end = $bounds[$k + 1];
            $start += strspn($text, self::BLANKS, $start, $end - $start);
            if ($start >= $end) continue;

            # Find the key:value separator
            $colonPos = $this->findKeyColon($start, $end);
            if ($colonPos === -1) continue;

            # Unquote key if needed
            $key = $this->parseStringLiteral(substr($text, $start, $colonPos - $start));

            # Dot-notation key: expand to nested structure
            if (str_contains($key, '.')) {
                # Every dot is one more object: a key made of dots alone would nest without end
                $steps = substr_count($key, '.');
                $this->checkDepth($depth + $steps);
                $this->setDotPath($result, $key, $this->parseInlineValue($colonPos + 1, $end, $depth + $steps + 1));
            } else {
                $result[$key] = $this->parseInlineValue($colonPos + 1, $end, $depth + 1);
            }
        }

        return $result;
    }

    private function checkDepth(int $depth): void {
        if ($depth > $this->maxDepth) {
            throw new RuntimeException("Maximum nesting depth exceeded ($this->maxDepth)");
        }
    }

    private function charge(int $nodes): void {
        if (($this->nodes -= $nodes) < 0) {
            throw new RuntimeException('Document expands beyond the node limit');
        }
    }

    # Resolve @type:name reference, optionally with overrides
    # $depth is the nesting the resolved value takes, as in parseInlineValue
    private function resolveReference(string $refStr, int $depth): mixed {
        $hit = $this->resolved[$refStr] ?? null;
        if ($hit === null) {
            $saved = $this->openInline($refStr);
            try {
                $value = $this->resolveReferenceAt(0, strlen($refStr), $depth);
            } finally {
                [$this->text, $this->partner, $this->skew] = $saved;
            }
            if (!is_array($value)) return $value;
            $hit = [$value, count($value, COUNT_RECURSIVE), self::depthOf($value)];
            $this->resolved[$refStr] = $hit;
        }

        return $this->admit($hit, $depth);
    }

    # $hit is a resolved value, the number of values in it and its depth
    private function admit(array $hit, int $depth): array {
        # This is where a short document becomes a huge one: a chain of schemas that each use the previous twice
        $this->charge($hit[1]);
        $this->checkDepth($depth + $hit[2] - 1);
        return $hit[0];
    }

    # s, r or sec when the span starts with @s: @r: or @sec:
    private function referenceType(int $from, int $to): ?string {
        $text = $this->text;
        $second = $text[$from + 1] ?? '';
        if ($second === 'r') $type = 'r';
        elseif ($second !== 's') return null;
        elseif (($text[$from + 2] ?? '') === 'e') $type = 'sec';
        else $type = 's';
        $prefix = "@$type:";
        return $from + strlen($prefix) <= $to && substr_compare($text, $prefix, $from, strlen($prefix)) === 0 ? $type : null;
    }

    private function resolveReferenceAt(int $from, int $to, int $depth): mixed {
        $text = $this->text;

        # Parse: @type:name {overrides} or @s:a | @s:b (polymorphic)
        if (substr_count($text, ' | ', $from, $to - $from) > 0) {
            $refs = [];
            foreach (explode(' | ', substr($text, $from, $to - $from)) as $r) {
                $r = trim($r);
                if (preg_match('/^@(s|r|sec):(\S+)/', $r, $m)) {
                    $refs[] = ['type' => $m[1], 'name' => $m[2]];
                }
            }
            return $this->registry->resolvePolymorphic($refs);
        }

        $type = $this->referenceType($from, $to);
        if ($type !== null) {
            $nameAt = $from + strlen($type) + 2;
            $nameEnd = $nameAt + strcspn($text, self::SPACES, $nameAt, $to - $nameAt);
        }
        if ($type === null || $nameEnd === $nameAt) {
            return substr($text, $from, $to - $from);
        }

        $name = substr($text, $nameAt, $nameEnd - $nameAt);
        $rest = $nameEnd + strspn($text, self::SPACES, $nameEnd, $to - $nameEnd);
        $rest += strspn($text, self::BLANKS, $rest, $to - $rest);

        if ($rest < $to && $text[$rest] === self::OPEN_BRACE) {
            $overrides = str_contains($name, self::DOUBLE_QUOTE)
                ? $this->parseDetached($rest, $to, $depth)
                : $this->parseInlineValue($rest, $to, $depth);
            return $this->registry->resolveWithOverride($type, $name, is_array($overrides) ? $overrides : []);
        }

        return $this->registry->resolve($type, $name);
    }

    private static function depthOf(array $value): int {
        $deepest = 0;
        foreach ($value as $child) {
            if (is_array($child)) {
                $d = self::depthOf($child);
                if ($d > $deepest) $deepest = $d;
            }
        }
        return $deepest + 1;
    }

    # Check if string is minified (contains ; but no newlines in non-quoted areas)
    private function isMinified(string $str): bool {
        return !str_contains($str, "\n") && str_contains($str, self::SEMICOLON);
    }

    # --- TOON-compatible body parsing ---

    # $item is the text of a list item after its "- ": the first field of an object whose other fields
    # follow on the lines below at $baseDepth (same indent as content after "- "), up to the next item
    private function decodeObject(int $baseDepth, int $i, ?string $item = null): array {
        $depths = $this->depths;
        $contents = $this->contents;
        $n = $this->lineCount;
        $result = [];
        $content = $item;
        $first = $item !== null;

        while (true) {
            if ($content === null) {
                if ($i >= $n) break;
                $depth = $depths[$i];
                if ($depth < $baseDepth) break;
                if ($depth > $baseDepth) { $i++; continue; }
                $content = $contents[$i];
                if ($item !== null && $content[0] === '-' && ($content[1] ?? '') === ' ') break;
            }

            $kind = $this->classify($content, $at);

            if ($kind === self::KEYED_HEADER) {
                # Array header
                # As first value of a list item (- k[2]: 1, 2 / - k[2]{a}: rows / - k[2]: dash items) its rows
                # sit at $baseDepth, the same depth as the sibling fields, so resume after the rows by count
                $header = $this->parseArrayHeader($content, $at);
                $result[$header[0]] = $this->decodeArray($i, $first ? $baseDepth - 1 : $baseDepth, $header);
                $i = $this->pos;
                while ($i < $n && $depths[$i] > $baseDepth) $i++;
            } elseif ($kind !== self::NOT_A_FIELD) {
                # Key-value
                if ($kind === self::QUOTED_PAIR) {
                    $key = $this->unescapeString(substr($content, 1, $at - 2));
                    $rest = substr($content, $at + 1);
                } else {
                    if (($content[$at + 1] ?? '') === ' ') {
                        # The encoder writes one space after the colon: both sides in one call, and they seldom need a trim
                        [$key, $rest] = explode(': ', $content, 2);
                    } else {
                        $key = substr($content, 0, $at);
                        $rest = substr($content, $at + 1);
                    }
                    if ($key !== '' && (isset(self::BLANK[$key[0]]) || isset(self::BLANK[$key[-1]]))) $key = trim($key);
                }
                if ($rest !== '' && (isset(self::BLANK[$rest[0]]) || isset(self::BLANK[$rest[-1]]))) $rest = trim($rest);
                $i++;

                if ($rest !== '') {
                    # Check for reference value
                    $result[$key] = $rest[0] === '@' ? $this->resolveReference($rest, $baseDepth + 1) : $this->parsePrimitive($rest);
                } elseif ($i < $n && $depths[$i] > $baseDepth) {
                    # Nested object
                    # Under the first field of a list item the encoder writes it one level below the sibling fields
                    $result[$key] = $this->decodeObject($baseDepth + 1, $i);
                    $i = $this->pos;
                } else {
                    $result[$key] = [];
                }
            } else {
                $i++;
            }

            $content = null;
            $first = false;
        }

        $this->pos = $i;
        return $result;
    }

    # $baseDepth is the depth of the header line: rows and items sit one level below it
    private function decodeArray(int $index, int $baseDepth, array $header): array {
        [, $length, $delimiter, $fields, $inlineValues] = $header;
        $this->pos = $index + 1;

        if ($length === 0) return [];

        if ($inlineValues !== null && $fields === null) {
            return $this->parseDelimitedValues($inlineValues, $delimiter);
        }

        if ($fields !== null) {
            return $this->decodeTabularArray($index + 1, $baseDepth + 1, $length, $fields, $delimiter);
        }

        return $this->decodeExpandedArray($index + 1, $baseDepth + 1, $length);
    }

    private function decodeTabularArray(int $i, int $rowDepth, int $expected, array $fields, string $delim): array {
        $depths = $this->depths;
        $contents = $this->contents;
        $n = $this->lineCount;
        $width = count($fields);
        $result = [];

        while ($i < $n && count($result) < $expected) {
            if ($depths[$i] !== $rowDepth) break;
            # A short row is padded with nulls: many fields times many two-byte rows grows with the square of the input
            # A field the row is too short to hold costs 16 nodes (a cell takes at least its delimiter): the encoder
            # never writes a short row, so padding in bulk is a document asking for far more memory than it sent
            $padded = $width - strlen($contents[$i]) - 1;
            $this->charge($padded > 0 ? $width + 15 * $padded : $width);
            $values = $this->parseDelimitedValues($contents[$i], $delim);
            if (count($values) === $width) {
                $result[] = array_combine($fields, $values);
            } else {
                $row = [];
                foreach ($fields as $j => $field) {
                    $row[$field] = $values[$j] ?? null;
                }
                $result[] = $row;
            }
            $i++;
        }

        $this->pos = $i;
        return $result;
    }

    private function decodeExpandedArray(int $i, int $itemDepth, int $expected): array {
        $depths = $this->depths;
        $contents = $this->contents;
        $n = $this->lineCount;
        $result = [];

        while ($i < $n && count($result) < $expected) {
            if ($depths[$i] !== $itemDepth) break;
            $content = $contents[$i];

            if ($content[0] !== '-' || ($content[1] ?? '') !== ' ') {
                $i++;
                continue;
            }
            $itemContent = substr($content, 2);

            # Schema/response/security reference as list item (e.g. - @s:name)
            if (($itemContent[0] ?? '') === '@' && (str_starts_with($itemContent, '@s:') || str_starts_with($itemContent, '@r:') || str_starts_with($itemContent, '@sec:'))) {
                $result[] = $this->resolveReference($itemContent, $itemDepth + 1);
                $i++;
                continue;
            }

            $kind = $this->classify($itemContent, $at);

            # Nested primitive list (- [2]: 1, 2) before the key-value test: its colon is a header colon
            if ($kind === self::BARE_HEADER) {
                $itemHeader = $this->parseArrayHeader($itemContent, 0);
                if ($itemHeader[4] !== null && $itemHeader[3] === null) {
                    $result[] = $this->parseDelimitedValues($itemHeader[4], $itemHeader[2]);
                    $i++;
                } else {
                    # A list inside the list: its own items sit one level deeper
                    $result[] = $this->decodeArray($i, $itemDepth, $itemHeader);
                    $i = $this->pos;
                }
                continue;
            }

            if ($kind !== self::NOT_A_FIELD) {
                # continuation fields are 2 levels deeper than array header
                $result[] = $this->decodeObject($itemDepth + 1, $i, $itemContent);
                $i = $this->pos;
                while ($i < $n && $depths[$i] > $itemDepth) $i++;
                continue;
            }

            $result[] = $this->parsePrimitive($itemContent);
            $i++;
        }

        $this->pos = $i;
        return $result;
    }

    # --- Parsing helpers ---

    # One look at the start of a line or list item for the three questions every line asks: is it an
    # array header, does it have a key, where does the key end. $at gets the [ of a keyed header, else the colon
    private function classify(string $content, ?int &$at): int {
        # Skip a quoted key first: its content may hold [ { : that are not structural
        $scanFrom = 0;
        $quoted = $content !== '' && $content[0] === self::DOUBLE_QUOTE;
        if ($quoted) {
            $scanFrom = $this->findClosingQuote($content, 0) + 1;
        }

        $p = $scanFrom + strcspn($content, ':[', $scanFrom);
        if (!isset($content[$p])) return self::NOT_A_FIELD;

        if ($content[$p] === self::COLON) {
            if (!$quoted) {
                $at = $p;
                return self::PAIR;
            }
            if ($scanFrom === 0) throw new RuntimeException("Unterminated quoted key");
            # A quoted key must be followed by its colon or an array header (a lone "a:b" is a string, not a pair)
            if ($p !== $scanFrom) return self::NOT_A_FIELD;
            $at = $p;
            return self::QUOTED_PAIR;
        }

        # [N]: pattern requires bracket BEFORE colon (e.g. tags[3]: not key: [])
        $colon = strpos($content, self::COLON, $p);
        if ($colon === false) return self::NOT_A_FIELD;
        if ($p > 0) {
            $at = $p;
            return self::KEYED_HEADER;
        }
        # Refused wherever it stands, also where the line ends up read as a plain pair
        if (strpos($content, self::CLOSE_BRACKET) === false) {
            throw new RuntimeException("Invalid array header: missing ]");
        }
        $at = $colon;
        return self::BARE_HEADER;
    }

    # Returns [key, length, delimiter, fields, inlineValues]
    private function parseArrayHeader(string $content, int $bracketStart): array {
        $key = null;

        if ($bracketStart > 0) {
            $rawKey = trim(substr($content, 0, $bracketStart));
            $key = $this->parseStringLiteral($rawKey);
        }

        $bracketEnd = strpos($content, self::CLOSE_BRACKET, $bracketStart);
        if ($bracketEnd === false) {
            throw new RuntimeException("Invalid array header: missing ]");
        }

        $bracketContent = substr($content, $bracketStart + 1, $bracketEnd - $bracketStart - 1);

        $delimiter = self::COMMA;
        if (substr($bracketContent, -1) === self::TAB) {
            $delimiter = self::TAB;
            $bracketContent = substr($bracketContent, 0, -1);
        } elseif (substr($bracketContent, -1) === self::PIPE) {
            $delimiter = self::PIPE;
            $bracketContent = substr($bracketContent, 0, -1);
        }

        $length = intval($bracketContent);
        $fields = null;
        $braceStart = strpos($content, self::OPEN_BRACE, $bracketEnd);
        $colonIndex = strpos($content, self::COLON, $bracketEnd);

        if ($braceStart !== false && ($colonIndex === false || $braceStart < $colonIndex)) {
            $braceEnd = $this->findFieldsEnd($content, $braceStart);
            if ($braceEnd !== false) {
                $fieldsContent = substr($content, $braceStart + 1, $braceEnd - $braceStart - 1);
                $fields = $this->parseDelimitedValues($fieldsContent, $delimiter, true);
                $colonIndex = strpos($content, self::COLON, $braceEnd);
            }
        }

        $inlineValues = null;
        if ($colonIndex !== false) {
            $afterColon = trim(substr($content, $colonIndex + 1));
            if ($afterColon !== '') {
                $inlineValues = $afterColon;
            }
        }

        return [$key, $length, $delimiter, $fields, $inlineValues];
    }

    # A column name is always text: read as a value, one called "true" or "null" would stop being its own name
    private function parseFieldName(string $token): string {
        return $token !== '' && $token[0] === self::DOUBLE_QUOTE ? $this->parseStringLiteral($token) : $token;
    }

    private function parseDelimitedValues(string $input, string $delimiter, bool $fieldNames = false): array {
        if ($input === '') return [];

        if (strcspn($input, '"{}') === strlen($input)) {
            # The space the encoder writes after each delimiter goes in one call, not in a trim per value
            $tokens = explode($delimiter, $delimiter === self::TAB ? $input : str_replace($delimiter . ' ', $delimiter, $input));
        } else {
            $tokens = [];
            $braceDepth = 0;
            $len = strlen($input);
            $stops = '"{}' . $delimiter;
            $start = 0;
            $i = 0;

            while (true) {
                $i += strcspn($input, $stops, $i);
                if ($i >= $len) break;
                $char = $input[$i];

                if ($char === self::DOUBLE_QUOTE) {
                    $close = $this->findClosingQuote($input, $i);
                    if ($close === -1) break;
                    $i = $close + 1;
                    continue;
                }

                if ($char === self::OPEN_BRACE) {
                    $braceDepth++;
                } elseif ($char === self::CLOSE_BRACE) {
                    $braceDepth--;
                } elseif ($braceDepth === 0) {
                    $tokens[] = substr($input, $start, $i - $start);
                    $start = $i + 1;
                }
                $i++;
            }

            if ($start < $len || count($tokens) > 0) {
                $tokens[] = substr($input, $start);
            }
        }

        $values = [];
        if ($fieldNames) {
            foreach ($tokens as $token) $values[] = $this->parseFieldName(trim($token));
        } else {
            foreach ($tokens as $token) $values[] = $this->parsePrimitive($token);
        }
        return $values;
    }

    private function parsePrimitive(string $token): mixed {
        if ($token === '') return '';
        $start = self::VALUE_START[$token[0]] ?? 0;
        if ($start === 1 || isset(self::BLANK[$token[-1]])) {
            $token = trim($token);
            if ($token === '') return '';
            $start = self::VALUE_START[$token[0]] ?? 0;
        }
        if ($start === 0) return $token;
        $trimmed = $token;

        if ($start === 2) {
            return $this->parseStringLiteral($trimmed);
        }

        if ($start === 3) {
            # The usual shapes are told by a cast that writes back the same text, with no call at all
            $integer = (int)$trimmed;
            if ((string)$integer === $trimmed) return $integer;
            if ($integer !== PHP_INT_MAX && $integer !== PHP_INT_MIN) {
                $num = (float)$trimmed;
                if ($num !== 0.0 && (string)$num === $trimmed) return $num;
            }

            if (is_numeric($trimmed)) {
                if (strcspn($trimmed, '.eE') !== strlen($trimmed)) {
                    $num = (float)$trimmed;
                    # Negative zero by sign, not 1/$num: PHP 8 throws DivisionByZeroError on 1/0.0
                    return ($num === 0.0 && $trimmed[0] === '-') ? 0 : $num;
                }
                # intval stops at the largest integer without a word: a longer one stays the text it was
                if (($integer === PHP_INT_MAX || $integer === PHP_INT_MIN) && ltrim($trimmed, '+') !== (string)$integer) return $trimmed;
                return $integer;
            }
            return $trimmed;
        }

        if ($trimmed === self::TRUE_LITERAL) return true;
        if ($trimmed === self::FALSE_LITERAL) return false;
        if ($trimmed === self::NULL_LITERAL) return null;
        if ($trimmed === '[]') return [];
        if ($trimmed === '{}') return $this->associative ? [] : new \stdClass();

        return $trimmed;
    }

    private function parseStringLiteral(string $token): string {
        $trimmed = $token !== '' && (isset(self::BLANK[$token[0]]) || isset(self::BLANK[$token[-1]])) ? trim($token) : $token;
        if ($trimmed === '' || $trimmed[0] !== self::DOUBLE_QUOTE) return $trimmed;

        # A quote met before any backslash is the closing one and leaves nothing to unescape
        $closingQuote = 1 + strcspn($trimmed, '"\\', 1);
        if (($trimmed[$closingQuote] ?? '') === self::DOUBLE_QUOTE) {
            return substr($trimmed, 1, $closingQuote - 1);
        }

        $closingQuote = $this->findClosingQuote($trimmed, 0);
        if ($closingQuote === -1) {
            throw new RuntimeException("Unterminated string");
        }

        return $this->unescapeString(substr($trimmed, 1, $closingQuote - 1));
    }

    private function findClosingQuote(string $str, int $start): int {
        $len = strlen($str);
        $i = $start + 1;
        while ($i < $len) {
            $i += strcspn($str, '"\\', $i);
            if ($i >= $len) break;
            if ($str[$i] === self::DOUBLE_QUOTE) return $i;
            $i += 2;
        }
        return -1;
    }

    private function unescapeString(string $str): string {
        if (!str_contains($str, self::BACKSLASH)) return $str;
        return strtr($str, ['\\\\' => '\\', '\\"' => '"', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\;' => ';']);
    }

    # First colon of the span that is not inside braces, -1 when there is none
    private function findKeyColon(int $from, int $to): int {
        $text = $this->text;
        $braceDepth = 0;
        $i = $from;

        while (true) {
            # Inside braces a colon decides nothing, so it is not worth a stop
            $i += strcspn($text, $braceDepth === 0 ? '"{}:' : '"{}', $i, $to - $i);
            if ($i >= $to) return -1;
            $char = $text[$i];
            if ($char === self::DOUBLE_QUOTE) {
                $close = $this->findClosingQuote($text, $i);
                if ($close === -1 || $close >= $to) return -1;
                $i = $close + 1;
                continue;
            }
            if ($char === self::OPEN_BRACE) {
                # Stepped over whole, unless a stray } before it makes its inside the top level
                $close = $braceDepth >= 0 ? $this->partner[$i] ?? $to : $to;
                if ($close < $to) {
                    $i = $close + 1;
                    continue;
                }
                $braceDepth++;
            } elseif ($char === self::CLOSE_BRACE) {
                $braceDepth--;
            } else {
                return $i;
            }
            $i++;
        }
    }

    # Split the span at top-level commas (respecting quotes and braces): start and end offset of each part, flat
    private function splitTopLevel(int $from, int $to): array {
        $text = $this->text;
        $bounds = [];
        $braceDepth = 0;
        $bracketDepth = 0;
        $start = $from;
        $i = $from;

        while (true) {
            # Inside braces or brackets a comma decides nothing, so it is not worth a stop
            $i += strcspn($text, $braceDepth === 0 && $bracketDepth === 0 ? '"{}[],' : '"{}[]', $i, $to - $i);
            if ($i >= $to) break;
            $char = $text[$i];
            if ($char === self::DOUBLE_QUOTE) {
                $close = $this->findClosingQuote($text, $i);
                if ($close === -1 || $close >= $to) break;
                $i = $close + 1;
                continue;
            }
            if ($char === self::OPEN_BRACE) {
                # Stepped over whole, unless a stray } before it makes its inside the top level;
                # what it leaves open of the other kind still counts
                $close = $braceDepth >= 0 ? $this->partner[$i] ?? $to : $to;
                if ($close < $to) {
                    $bracketDepth += $this->skew[$i] ?? 0;
                    $i = $close + 1;
                    continue;
                }
                $braceDepth++;
            } elseif ($char === self::OPEN_BRACKET) {
                $close = $bracketDepth >= 0 ? $this->partner[$i] ?? $to : $to;
                if ($close < $to) {
                    $braceDepth += $this->skew[$i] ?? 0;
                    $i = $close + 1;
                    continue;
                }
                $bracketDepth++;
            } elseif ($char === self::CLOSE_BRACE) {
                $braceDepth--;
            } elseif ($char === self::CLOSE_BRACKET) {
                $bracketDepth--;
            } else {
                $bounds[] = $start;
                $bounds[] = $i;
                $start = $i + 1;
            }
            $i++;
        }

        if ($start < $to) {
            $bounds[] = $start;
            $bounds[] = $to;
        }
        return $bounds;
    }

    # Closing } of a tabular field list, ignoring braces inside quoted field names
    private function findFieldsEnd(string $str, int $start): int|false {
        $len = strlen($str);
        $i = $start + 1;
        while (true) {
            $i += strcspn($str, '"}', $i);
            if ($i >= $len) return false;
            if ($str[$i] === self::CLOSE_BRACE) return $i;
            $close = $this->findClosingQuote($str, $i);
            if ($close === -1) return false;
            $i = $close + 1;
        }
    }

    # Set value at dot-notation path in array
    private function setDotPath(array &$arr, string $path, mixed $val): void {
        $keys = explode('.', $path);
        $ref = &$arr;
        foreach ($keys as $i => $key) {
            if ($i === count($keys) - 1) {
                $ref[$key] = $val;
            } else {
                if (!isset($ref[$key]) || !is_array($ref[$key])) $ref[$key] = [];
                $ref = &$ref[$key];
            }
        }
    }
}
