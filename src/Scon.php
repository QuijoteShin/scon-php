<?php
# src/Scon.php
namespace Scon;

#
# S.C.O.N. — Schema-Compact Object Notation
# Extension: .scon | Content-Type: text/scon; charset=utf-8
#
# Performance comparison (OpenAPI 3.1 spec, 71 endpoints):
#
# Format           | Bytes   | Ratio | Lines | Words  | Gzip    |
# -----------------|---------|-------|-------|--------|---------|
# JSON             | 90,886  | 1.00x |     1 |  1,297 |  4,632  |
# JSON (pretty)    | 90,886  | 1.00x | 3,000+|  1,297 |  4,632  |
# TOON             |157,752  | 1.74x | 5,179 |  8,682 |  5,932  |
# SCON             | 26,347  | 0.29x |   826 |  1,981 |  3,969  |
# SCON (minified)  | 20,211  | 0.22x |     1 |  1,157 |  3,818  |
#
# SCON achieves ~71% reduction vs JSON and ~83% vs TOON by extracting
# repeated schema definitions (s:, r:, sec:) and referencing them (@s:).
# Minification adds `;` for newlines and `;;`/`;;;` for dedent operators.
# Even gzipped, SCON is 17% smaller than JSON due to structural dedup.
#

class Scon {

    # Native extension auto-detect — uses Rust FFI when php-scon is loaded
    private static function hasNative(): bool {
        return \extension_loaded('scon') || \extension_loaded('scon-php-ext');
    }

    # The decode limits reached the extension in 1.2.0; an older build takes the text alone
    private static function nativeTakesLimits(): bool {
        $version = \phpversion('scon-php-ext') ?: \phpversion('scon');
        return $version !== false && \version_compare($version, '1.2.0', '>=');
    }

    # The extension writes the default layout only. An option that asks for anything else
    # (dedup, header, directives, schemas, another delimiter) is the PHP encoder's to honour:
    # taking the native path there would drop the option without a word.
    private static function nativeEncodes(array $options): bool {
        foreach ($options as $name => $value) {
            $native = match ($name) {
                'indent' => \is_int($value) && $value >= 1,
                'delimiter' => $value === ',',
                'mode' => $value === 'warn',
                'enforce' => $value === null,
                'autoExtract', 'header' => !$value,
                'schemas', 'responses', 'security' => empty($value),
                default => false,
            };
            if (!$native) return false;
        }
        return true;
    }

    # 'strict' is accepted and changes nothing in either decoder, so it does not decide the path
    private static function nativeDecodes(array $options): bool {
        foreach ($options as $name => $value) {
            $native = match ($name) {
                'strict' => true,
                'associative' => $value === true,
                'maxDepth', 'maxNodes' => \is_int($value) && self::nativeTakesLimits(),
                default => false,
            };
            if (!$native) return false;
        }
        return true;
    }

    # Encode PHP data to SCON string
    public static function encode(mixed $data, array $options = []): string {
        if (self::hasNative() && self::nativeEncodes($options)) {
            $indent = $options['indent'] ?? 1;
            return $indent > 1 ? \scon_encode_indent($data, $indent) : \scon_encode($data);
        }
        $encoder = new Encoder($options);
        $schemas = $options['schemas'] ?? [];
        $responses = $options['responses'] ?? [];
        $security = $options['security'] ?? [];
        return $encoder->encode($data, $schemas, $responses, $security);
    }

    # Decode SCON string — uses native tape decoder when available
    public static function decode(string $sconString, array $options = []): array|object {
        if (self::hasNative() && self::nativeDecodes($options)) {
            return isset($options['maxDepth']) || isset($options['maxNodes'])
                ? \scon_decode($sconString, $options['maxDepth'] ?? null, $options['maxNodes'] ?? null)
                : \scon_decode($sconString);
        }
        $decoder = new Decoder($options);
        return $decoder->decode($sconString);
    }

    # Minify SCON string to single line
    public static function minify(string $sconString): string {
        if (self::hasNative()) {
            return \scon_minify($sconString);
        }
        return Minifier::minify($sconString);
    }

    # Expand minified SCON to indented format
    public static function expand(string $minifiedString, array $options = []): string {
        if (self::hasNative()) {
            return \scon_expand($minifiedString, $options['indent'] ?? 1);
        }
        return Minifier::expand($minifiedString, $options['indent'] ?? 1);
    }

    # Validate SCON data against rules (pure PHP only, no native equivalent)
    public static function validate(mixed $data, array $options = []): array {
        $validator = new Validator($options);
        return $validator->validate($data);
    }

    # Check if native extension is available
    public static function isAccelerated(): bool {
        return self::hasNative();
    }
}
