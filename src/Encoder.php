<?php
# src/Encoder.php
namespace Scon;

use Scon\TreeHash;
# Imported by name: an unqualified call inside a namespace is looked up on every call and never
# compiled to the engine's own instructions (strlen, count, is_array...)
use function array_is_list, array_key_exists, array_key_first, array_keys, array_map, count, implode, is_array, is_bool,
    is_float, is_int, is_numeric, is_scalar, is_string, json_encode, preg_match, str_contains, str_repeat, strcspn,
    strlen, strtr, strval, substr;

class Encoder {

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
    const SEMICOLON = ';';
    const HEADER = '#!scon/1.0';

    # Characters that force quotes: white space is the six bytes PCRE's \s matches
    private const VALUE_STOPS = " \t\n\v\f\r:\"\\;@#{[]}";
    private const KEY_STOPS = " \t\n\v\f\r:[]{}\"\\;@#,";

    private int $indent;
    private string $delimiter;
    private string $mode; # warn (default), loose, strict
    private ?string $enforce;
    private SchemaRegistry $registry;
    private array $extractedSchemas; # auto-detected schemas for dedup
    private bool $autoExtract;
    private bool $header;
    private array $warnings = [];
    private string $valueStops;
    private bool $delimiterIsStop;
    private array $schemas = []; # the registry's schemas while a body is being written
    private array $lines = [];
    private array $keys = []; # written form of each key seen
    private array $strings = []; # written form of short string values seen
    private array $pads = []; # indentation by depth

    public function __construct(array $options = []) {
        $this->indent = $options['indent'] ?? 1;
        $this->delimiter = $options['delimiter'] ?? self::COMMA;
        $this->mode = $options['mode'] ?? 'warn';
        $this->enforce = $options['enforce'] ?? null;
        $this->autoExtract = $options['autoExtract'] ?? false;
        $this->header = $options['header'] ?? false; # header off by default
        $this->registry = new SchemaRegistry();
        $this->extractedSchemas = [];
        $this->warnings = [];
        $this->delimiterIsStop = strlen($this->delimiter) === 1;
        $this->valueStops = self::VALUE_STOPS . ($this->delimiterIsStop ? $this->delimiter : '');
    }

    public function getRegistry(): SchemaRegistry {
        return $this->registry;
    }

    public function getWarnings(): array {
        return $this->warnings;
    }

    # Encode PHP data to SCON string
    public function encode(mixed $data, array $schemas = [], array $responses = [], array $security = []): string {
        # Register explicit schemas
        foreach ($schemas as $name => $def) {
            $this->registry->register('s', $name, $def);
        }
        foreach ($responses as $name => $def) {
            $this->registry->register('r', $name, $def);
        }
        foreach ($security as $name => $def) {
            $this->registry->register('sec', $name, $def);
        }

        # Auto-extract repeated schemas if enabled
        if ($this->autoExtract && is_array($data)) {
            $this->detectRepeatedSchemas($data);
        }

        $lines = [];

        # Header (optional, off by default)
        if ($this->header) {
            $lines[] = self::HEADER;
        }

        # Directives
        if ($this->mode !== 'warn') {
            $lines[] = "@@{$this->mode}";
        }
        if ($this->enforce !== null) {
            $lines[] = "@@enforce({$this->enforce})";
        }

        # Schema definitions
        $allSchemas = $this->registry->getAll('s');
        if (!empty($allSchemas)) {
            if (!empty($lines)) $lines[] = '';
            foreach ($allSchemas as $name => $def) {
                $lines[] = "s:$name " . $this->encodeInline($def);
            }
        }

        # Response group definitions
        $allResponses = $this->registry->getAll('r');
        if (!empty($allResponses)) {
            if (!empty($lines)) $lines[] = '';
            foreach ($allResponses as $name => $def) {
                $lines[] = "r:$name " . $this->encodeResponseGroup($def);
            }
        }

        # Security group definitions
        $allSecurity = $this->registry->getAll('sec');
        if (!empty($allSecurity)) {
            if (!empty($lines)) $lines[] = '';
            foreach ($allSecurity as $name => $def) {
                $lines[] = "sec:$name " . $this->encodeInline($def);
            }
        }

        # Body
        if (!empty($allSchemas) || !empty($allResponses) || !empty($allSecurity)) {
            $lines[] = '';
        }

        # Explicit {} for empty object — soporta (object)[] y stdClass
        if ($this->isEmptyObject($data)) {
            $lines[] = '{}';
        } else {
            # stdClass con datos → convertir a array para iterar
            if ($data instanceof \stdClass) {
                $data = (array)$data;
            }
            $this->schemas = $allSchemas;
            $this->lines = $lines;
            try {
                $this->encodeValue($data, 0);
                $lines = $this->lines;
            } finally {
                $this->lines = [];
            }
        }

        # Prune orphan schemas: defined but never referenced in the body
        if ($this->autoExtract && !empty($allSchemas)) {
            $body = implode("\n", $lines);
            $pruned = [];
            foreach ($lines as $line) {
                if (preg_match('/^s:(\S+)\s/', $line, $m)) {
                    if (strpos($body, '@s:' . $m[1]) === false) {
                        continue; # orphan — skip
                    }
                }
                $pruned[] = $line;
            }
            $lines = $pruned;
        }

        return implode("\n", $lines);
    }

    # Encode a response group definition
    private function encodeResponseGroup(array $group): string {
        $parts = [];
        foreach ($group as $code => $def) {
            $desc = $def['description'] ?? '';
            $schemaRef = $def['schemaRef'] ?? null;
            $part = "$code:" . $this->encodeString($desc);
            if ($schemaRef !== null) {
                $part .= " @s:$schemaRef";
                if (!empty($def['overrides'])) {
                    $part .= ' ' . $this->encodeInline($def['overrides']);
                }
            }
            $parts[] = $part;
        }
        return self::OPEN_BRACE . implode(', ', $parts) . self::CLOSE_BRACE;
    }

    # Encode data as inline single-line notation
    private function encodeInline(mixed $data): string {
        if ($data === null || is_scalar($data)) {
            return $this->encodePrimitive($data);
        }

        if ($data instanceof \stdClass) {
            if ($this->isEmptyObject($data)) return self::OPEN_BRACE . self::CLOSE_BRACE;
            $data = (array)$data;
        }

        if (is_array($data) && array_is_list($data)) {
            $items = array_map(fn($v) => $this->encodeInline($v), $data);
            return self::OPEN_BRACKET . implode(', ', $items) . self::CLOSE_BRACKET;
        }

        if (is_array($data)) {
            $parts = [];
            foreach ($data as $key => $val) {
                $encodedKey = $this->encodeKey($key);
                $encodedVal = $this->encodeInline($val);
                $parts[] = "$encodedKey:$encodedVal";
            }
            return self::OPEN_BRACE . implode(', ', $parts) . self::CLOSE_BRACE;
        }

        return '';
    }

    # Encode value with indentation (TOON-style body)
    private function encodeValue(mixed $value, int $depth): void {
        if ($value === null || is_scalar($value)) {
            $encoded = $this->encodePrimitive($value);
            if ($encoded !== '') {
                $this->lines[] = $encoded;
            }
            return;
        }

        # stdClass → treat as associative array
        if ($value instanceof \stdClass) {
            $value = (array)$value;
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                $this->encodeArray(null, $value, $depth);
            } else {
                $this->encodeObject($value, $depth);
            }
        }
    }

    private function encodeObject(array $obj, int $depth): void {
        $pad = $this->pads[$depth] ?? $this->pad($depth);

        foreach ($obj as $key => $val) {
            if ($val === null || is_scalar($val)) {
                $encodedKey = $this->keys[$key] ?? $this->encodeKey($key);
                $this->lines[] = "$pad$encodedKey: " . $this->encodePrimitive($val);
                continue;
            }
            if ($val instanceof \stdClass) {
                # Nested empty object: (object)[] or stdClass → key: {}
                if ($this->isEmptyObject($val)) {
                    $this->lines[] = $pad . $this->encodeKey($key) . ': {}';
                    continue;
                }
                # Normalize nested stdClass to array
                $val = (array)$val;
            }
            if (!is_array($val)) continue;

            if (array_is_list($val)) {
                $this->encodeArray($key, $val, $depth);
                continue;
            }

            $encodedKey = $this->keys[$key] ?? $this->encodeKey($key);
            # Check if value matches a registered schema
            $schemaRef = $this->schemas ? $this->findMatchingSchema($val) : null;
            if ($schemaRef !== null) {
                $this->lines[] = "$pad$encodedKey: @s:$schemaRef";
            } else {
                $this->lines[] = "$pad$encodedKey:";
                $this->encodeObject($val, $depth + 1);
            }
        }
    }

    private function encodeArray(?string $key, array $array, int $depth): void {
        $length = count($array);
        $pad = $this->pads[$depth] ?? $this->pad($depth);

        if ($length === 0) {
            if ($key !== null) {
                $this->lines[] = $pad . $this->encodeKey($key) . ': []';
            } else {
                $this->lines[] = $pad . '[]';
            }
            return;
        }

        # Array de primitivos
        if ($this->isArrayOfPrimitives($array)) {
            $header = $this->formatHeader($length, $key);
            $values = $this->encodeAndJoinPrimitives($array);
            $this->lines[] = "$pad$header $values";
            return;
        }

        # Array de objetos (tabular)
        if ($this->isArrayOfObjects($array)) {
            $fields = $this->extractTabularHeader($array);
            if ($fields !== null) {
                $this->encodeTabularArray($key, $array, $fields, $depth);
                return;
            }
        }

        # Array mixto / expandido
        $this->encodeMixedArray($key, $array, $depth);
    }

    private function encodeTabularArray(?string $key, array $rows, array $fields, int $depth): void {
        $length = count($rows);
        $header = $this->formatHeader($length, $key, $fields);
        $this->lines[] = ($this->pads[$depth] ?? $this->pad($depth)) . $header;
        $pad = $this->pads[$depth + 1] ?? $this->pad($depth + 1);

        $glue = $this->delimiter . ' ';
        foreach ($rows as $row) {
            $cells = [];
            foreach ($fields as $field) {
                $cells[] = $this->encodePrimitive($row[$field] ?? null);
            }
            $this->lines[] = $pad . implode($glue, $cells);
        }
    }

    private function encodeMixedArray(?string $key, array $items, int $depth): void {
        $header = $this->formatHeader(count($items), $key);
        $this->lines[] = ($this->pads[$depth] ?? $this->pad($depth)) . $header;

        foreach ($items as $item) {
            $this->encodeListItem($item, $depth + 1);
        }
    }

    # Every value has a form as a dash item: a value with none would leave the list shorter without a word
    private function encodeListItem(mixed $item, int $depth): void {
        $dash = ($this->pads[$depth] ?? $this->pad($depth)) . self::LIST_ITEM_PREFIX;

        if ($item instanceof \stdClass) {
            if ($this->isEmptyObject($item)) {
                $this->lines[] = $dash . '{}';
                return;
            }
            $item = (array)$item;
        }
        if ($item === null || is_scalar($item)) {
            $this->lines[] = $dash . $this->encodePrimitive($item);
        } elseif (!is_array($item)) {
            throw new \InvalidArgumentException('SCON cannot write a ' . get_debug_type($item));
        } elseif (!array_is_list($item)) {
            $schemaRef = $this->schemas ? $this->findMatchingSchema($item) : null;
            if ($schemaRef !== null) {
                $this->lines[] = "$dash@s:$schemaRef";
            } else {
                $this->encodeObjectAsListItem($item, $depth);
            }
        } elseif (empty($item)) {
            $this->lines[] = $dash . '[]';
        } elseif ($this->isArrayOfPrimitives($item)) {
            $subHeader = $this->formatHeader(count($item), null);
            $values = $this->encodeAndJoinPrimitives($item);
            $this->lines[] = "$dash$subHeader $values";
        } else {
            $this->lines[] = $dash . $this->formatHeader(count($item), null);
            foreach ($item as $nested) {
                $this->encodeListItem($nested, $depth + 1);
            }
        }
    }

    private function encodeObjectAsListItem(array $obj, int $depth): void {
        $dash = ($this->pads[$depth] ?? $this->pad($depth)) . self::LIST_ITEM_PREFIX;

        if (empty($obj)) {
            $this->lines[] = $dash;
            return;
        }

        $firstKey = array_key_first($obj);
        $firstVal = $obj[$firstKey];
        $rest = $obj;
        unset($rest[$firstKey]);

        $encodedKey = $this->encodeKey($firstKey);
        $emptyObject = $this->isEmptyObject($firstVal);
        if (!$emptyObject && $firstVal instanceof \stdClass) {
            $firstVal = (array)$firstVal;
        }

        if ($emptyObject) {
            $this->lines[] = "$dash$encodedKey: {}";
        } elseif ($firstVal === null || is_scalar($firstVal)) {
            $this->lines[] = "$dash$encodedKey: " . $this->encodePrimitive($firstVal);
        } elseif (is_array($firstVal) && array_is_list($firstVal)) {
            if (empty($firstVal)) {
                $this->lines[] = "$dash$encodedKey: []";
            } elseif ($this->isArrayOfPrimitives($firstVal)) {
                $hdr = $this->formatHeader(count($firstVal), null);
                $vals = $this->encodeAndJoinPrimitives($firstVal);
                $this->lines[] = "$dash$encodedKey$hdr $vals";
            } else {
                # Written as a list: as a block of keys, another language reads it back as an object with the keys 0, 1, 2
                $this->lines[] = $dash . $encodedKey . $this->formatHeader(count($firstVal), null);
                foreach ($firstVal as $nested) {
                    $this->encodeListItem($nested, $depth + 1);
                }
            }
        } elseif (is_array($firstVal)) {
            $this->lines[] = "$dash$encodedKey:";
            $this->encodeObject($firstVal, $depth + 2);
        }

        if (!empty($rest)) {
            $this->encodeObject($rest, $depth + 1);
        }
    }

    # Find a registered schema that matches this data exactly
    private function findMatchingSchema(array $data): ?string {
        foreach ($this->schemas as $name => $def) {
            if ($data === $def) {
                return $name;
            }
        }
        return null;
    }

    # Detect repeated sub-structures and extract as schemas via TreeHash
    private function detectRepeatedSchemas(array $data): void {
        $result = TreeHash::hashTree($data, '', 2, false);

        foreach ($result['index'] as $entry) {
            if ($entry['count'] >= 2) {
                $name = $this->generateSchemaName($entry['path']);
                $this->registry->register('s', $name, $entry['data']);
            }
        }
    }

    private function generateSchemaName(string $path): string {
        $parts = explode('.', trim($path, '.'));
        # Strip list indices ([$0], [$1]) from the end — not meaningful names
        while (!empty($parts) && preg_match('/^\[\d+\]$/', end($parts))) {
            array_pop($parts);
        }
        $last = end($parts) ?: '';
        # Clean up common path segments
        $last = str_replace(['properties', 'content', 'application/json', 'schema'], '', $last);
        $last = trim($last, '.');
        # The name is written bare after `s:` and `@s:`, so a key holding anything the grammar reads there
        # (space, newline, quote, separator, bracket) cannot be one: it would cut the definition in two
        if ($last === '' || $last === '0' || preg_match('/[\x00-\x20\x7f"\\\\;:,{}\[\]@#]/', $last)) {
            return 'auto_' . substr(hash('xxh128', $path), 0, 6);
        }
        return $last;
    }

    # --- Formatting helpers ---

    private function formatHeader(int $length, ?string $key = null, ?array $fields = null): string {
        $header = '';
        if ($key !== null) {
            $header .= $this->keys[$key] ?? $this->encodeKey($key);
        }

        $delimSuffix = ($this->delimiter !== self::COMMA) ? $this->delimiter : '';
        $header .= self::OPEN_BRACKET . $length . $delimSuffix . self::CLOSE_BRACKET;

        if ($fields !== null) {
            $qFields = [];
            foreach ($fields as $field) {
                $qFields[] = $this->keys[$field] ?? $this->encodeKey($field);
            }
            $header .= self::OPEN_BRACE . implode($this->delimiter, $qFields) . self::CLOSE_BRACE;
        }

        $header .= self::COLON;
        return $header;
    }

    private function extractTabularHeader(array $array): ?array {
        if (empty($array)) return null;

        $first = $array[0];
        if (!is_array($first) || array_is_list($first)) return null;

        $firstKeys = array_keys($first);
        if (empty($firstKeys)) return null;
        $width = count($firstKeys);

        foreach ($array as $row) {
            if (!is_array($row)) return null;
            if (count($row) !== $width) return null;
            foreach ($firstKeys as $fk) {
                $cell = $row[$fk] ?? null;
                if ($cell === null) {
                    if (!array_key_exists($fk, $row)) return null;
                } elseif (!is_scalar($cell)) {
                    return null;
                }
            }
        }

        return $firstKeys;
    }

    # --- Primitive encoding (same as TOON) ---

    private function encodePrimitive(mixed $value): string {
        if (is_string($value)) return $this->strings[$value] ?? $this->encodeString($value);
        if (is_int($value)) return (string)$value;
        if (is_float($value)) {
            # Shortest round-trip repr; strval() honors the 'precision' ini (14) and drops digits
            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            return $encoded !== false ? $encoded : strval($value);
        }
        if ($value === null) return self::NULL_LITERAL;
        if (is_bool($value)) return $value ? self::TRUE_LITERAL : self::FALSE_LITERAL;
        return '';
    }

    private function encodeString(string $value): string {
        if ($this->isSafeUnquoted($value)) {
            $encoded = $value;
        } else {
            # Warn on strings that look like incomplete structures
            if (isset($value[0]) && ($value[0] === '{' || $value[0] === '[')) {
                $this->warnings[] = "String starts with '{$value[0]}', possible incomplete structure: " . substr($value, 0, 60);
                return self::DOUBLE_QUOTE . $this->escapeString($value) . self::DOUBLE_QUOTE;
            }
            $encoded = self::DOUBLE_QUOTE . $this->escapeString($value) . self::DOUBLE_QUOTE;
        }
        # Short values repeat (types, units, states); one that warns is never kept, so that it warns every time
        if (strlen($value) <= 32 && count($this->strings) < 4096) $this->strings[$value] = $encoded;
        return $encoded;
    }

    private function encodeKey(string $key): string {
        $encoded = $this->isValidUnquotedKey($key) ? $key : self::DOUBLE_QUOTE . $this->escapeString($key) . self::DOUBLE_QUOTE;
        # The same few keys come back on every object of a document; capped for a map with a key per record
        if (count($this->keys) < 4096) $this->keys[$key] = $encoded;
        return $encoded;
    }

    private function escapeString(string $str): string {
        return strtr($str, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', ';' => '\\;']);
    }

    private function isSafeUnquoted(string $value): bool {
        if ($value === '') return false;
        if ($value === self::TRUE_LITERAL || $value === self::FALSE_LITERAL || $value === self::NULL_LITERAL) return false;
        if (strcspn($value, $this->valueStops) !== strlen($value)) return false;
        if (!$this->delimiterIsStop && str_contains($value, $this->delimiter)) return false;
        # A numeric string starts with a digit, a sign or a dot: white space before it was refused above
        $first = $value[0];
        if (($first <= '9' && $first >= '+') && is_numeric($value)) return false;
        return true;
    }

    private function isValidUnquotedKey(string $key): bool {
        if ($key === '') return false;
        return strcspn($key, self::KEY_STOPS) === strlen($key);
    }

    private function encodeAndJoinPrimitives(array $values): string {
        $encoded = [];
        foreach ($values as $value) {
            $encoded[] = $this->encodePrimitive($value);
        }
        return implode($this->delimiter . ' ', $encoded);
    }

    private function isArrayOfPrimitives(array $arr): bool {
        if (!array_is_list($arr)) return false;
        foreach ($arr as $item) {
            if ($item !== null && !is_scalar($item)) return false;
        }
        return true;
    }

    private function isArrayOfObjects(array $arr): bool {
        if (!array_is_list($arr)) return false;
        foreach ($arr as $item) {
            if (!is_array($item) || array_is_list($item)) return false;
        }
        return true;
    }

    private function pad(int $depth): string {
        return $this->pads[$depth] = str_repeat(' ', $this->indent * $depth);
    }

    # Detect empty object: stdClass or (object)[] cast
    private function isEmptyObject(mixed $val): bool {
        if ($val instanceof \stdClass) {
            return empty((array)$val);
        }
        return false;
    }

}
