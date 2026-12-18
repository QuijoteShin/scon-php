<?php
# src/Minifier.php
namespace Scon;

# Imported by name: an unqualified call inside a namespace is looked up on every call and never
# compiled to the engine's own instructions (strlen, count, is_array...)
use function explode, implode, max, preg_match, preg_replace, str_contains, str_repeat, str_starts_with, strcspn,
    strlen, strpos, strspn, substr, trim;

class Minifier {

    # Minify SCON to single line
    # Rules:
    #   ; = newline (same depth)
    #   N semicolons (N>=2) = dedent (N-1) levels
    #   ;; = dedent 1, ;;; = dedent 2, ;;;; = dedent 3, etc.
    #   Strings with ; must be quoted (\; escape)
    public static function minify(string $scon): string {
        $lines = explode("\n", $scon);
        $result = '';
        $prevDepth = 0;
        $isFirst = true;

        # Auto-detect indent from first indented line
        $indent = 1;
        if (preg_match('/\n( +)\S/', $scon, $m)) {
            $indent = strlen($m[1]);
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);

            # Skip empty lines and comments
            if ($trimmed === '' || $trimmed[0] === '#') {
                # Preserve header
                if (str_starts_with($trimmed, '#!scon/')) {
                    $result .= $trimmed . ';';
                }
                continue;
            }

            $depth = $indent > 0 ? (int)(strspn($line, ' ') / $indent) : 0;

            if (!$isFirst) {
                $diff = $prevDepth - $depth;
                if ($diff >= 2) {
                    $result .= str_repeat(';', $diff + 1);
                } elseif ($diff === 1) {
                    $result .= ';;';
                } else {
                    $result .= ';';
                }
            }

            $result .= $trimmed;
            $prevDepth = $depth;

            # Scope openers: increase expected depth for children
            # List item (- key: val) children are indented 1 level deeper
            if ($trimmed[-1] === ':' || ($trimmed[0] === '-' && ($trimmed[1] ?? '') === ' ')) {
                $prevDepth = $depth + 1;
            }

            $isFirst = false;
        }

        return $result;
    }

    # Expand minified SCON to indented format
    const MAX_INDENT_DEPTH = 129;

    public static function expand(string $minified, int $indent = 1): string {
        $lines = self::expandLines($minified, $levels);
        foreach ($lines as $n => $line) {
            # No decoder reads past 128 levels, so indentation stops one past it: written in full,
            # 120 KB of `a:;` repeated becomes gigabytes of spaces
            $lines[$n] = str_repeat(' ', $indent * min($levels[$n], self::MAX_INDENT_DEPTH)) . $line;
        }
        return implode("\n", $lines);
    }

    # The lines of the expanded form without their indentation; $levels gets the depth of each.
    # The decoder reads these: the indented text of a deep document grows with the square of its nesting
    public static function expandLines(string $minified, ?array &$levels): array {
        $lines = [];
        $levels = [];
        $depth = 0;
        $len = strlen($minified);
        $start = 0;
        $i = 0;

        while (true) {
            $i += strcspn($minified, '";', $i);
            if ($i >= $len) break;

            if ($minified[$i] === '"') {
                # Handle escape in quotes
                $i++;
                while ($i < $len) {
                    $i += strcspn($minified, '"\\', $i);
                    if ($i >= $len) break;
                    if ($minified[$i] === '"') {
                        $i++;
                        break;
                    }
                    $i += 2;
                }
                if ($i > $len) $i = $len;
                continue;
            }

            # Count consecutive semicolons
            $semiCount = strspn($minified, ';', $i);

            # Emit current buffer
            $trimmed = substr($minified, $start, $i - $start);
            if ($trimmed !== '' && ($trimmed[0] <= ' ' || $trimmed[-1] <= ' ')) $trimmed = trim($trimmed);
            if ($trimmed !== '') {
                $lines[] = $trimmed;
                $levels[] = $depth;

                # Scope openers: increase depth for children
                $isListItem = $trimmed[0] === '-' && ($trimmed[1] ?? '') === ' ';
                if ($trimmed[-1] === ':') {
                    # Quoted spans are blanked first: a colon inside a quoted key must not look like "key: value"
                    $bare = str_contains($trimmed, '"') ? preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $trimmed) : $trimmed;
                    # Array header as first field of a list item (- k[2]{a}:): its rows sit one level down, not two
                    $isListHeader = $isListItem && preg_match('/\\]( ?\\{[^}]*\\})?:$/', $bare);
                    if (strpos($bare, ':') === strlen($bare) - 1 && !$isListHeader) {
                        $depth++;
                    }
                }
                # List item children are indented 1 level deeper
                if ($isListItem) {
                    $depth++;
                }
            }

            # Apply dedent: N semicolons = dedent (N-1) levels
            if ($semiCount >= 2) {
                $depth = max(0, $depth - ($semiCount - 1));
            }

            $i += $semiCount;
            $start = $i;
        }

        # Last buffer
        $trimmed = trim(substr($minified, $start));
        if ($trimmed !== '') {
            $lines[] = $trimmed;
            $levels[] = $depth;
        }

        return $lines;
    }
}
