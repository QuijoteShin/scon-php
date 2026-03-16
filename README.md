# scon/scon

**SCON — Schema-Compact Object Notation for PHP**

Human-readable serialization with structural dedup. 59-66% payload reduction, 64% fewer LLM tokens, pure PHP 8.1+.

[![Packagist](https://img.shields.io/packagist/v/scon/scon.svg)](https://packagist.org/packages/scon/scon)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

## Install

```bash
composer require scon/scon
```

For native performance, the `php-scon` extension (Rust FFI) is available separately.

## Quick Start

```php
use Scon\Encoder;
use Scon\Decoder;

$data = ['name' => 'scon', 'version' => 1, 'features' => ['dedup' => true]];

# Encode
$encoder = new Encoder();
$scon = $encoder->encode($data);
// name: scon
// version: 1
// features:
//  dedup: true

# Decode
$decoder = new Decoder();
$parsed = $decoder->decode($scon);
```

## Features

- **Structural dedup**: xxHash128 fingerprinting detects repeated subtrees — 59-66% payload reduction on OpenAPI specs
- **Schema subsystem**: Registry with cycle detection, deep merge, dot-notation overrides
- **Validation**: Configurable validation modes
- **Minifier**: Bidirectional minify/expand
- **Pure PHP**: No extensions required, PHP 8.1+

## API

```php
use Scon\{Encoder, Decoder, Minifier, Validator, SchemaRegistry, TreeHash};

# Encode / Decode
$encoder = new Encoder();
$scon = $encoder->encode($data);
$scon = $encoder->withAutoExtract(true)->encode($data); # structural dedup

$decoder = new Decoder();
$data = $decoder->decode($sconString);

# Minify / Expand
$mini = Minifier::minify($sconString);
$expanded = Minifier::expand($mini, indent: 1);

# Validate
$validator = new Validator(mode: 'strict');
$result = $validator->validate($data);
```

## Performance

Payload reduction on OpenAPI 3.1 spec (71 endpoints):

| Format | Bytes | Ratio |
|--------|------:|------:|
| JSON | 90,886 | 1.00x |
| SCON | 26,347 | 0.29x |
| SCON (minified) | 20,211 | 0.22x |

LLM token efficiency (cl100k_base): **64% fewer tokens** — less context window waste for RAG pipelines, tool-use agents, and structured prompts.

For native performance, the `php-scon` extension (Rust FFI) achieves near-parity decode speed with PHP's built-in `json_decode`.

Full methodology: [DOI 10.5281/zenodo.14733092](https://doi.org/10.5281/zenodo.14733092)
Benchmarks, optimization log (21 phases), and industrial protocol fixtures: [github.com/QuijoteShin/scon](https://github.com/QuijoteShin/scon)

## Also available

- **Rust**: `cargo add scon` — [crates.io/crates/scon](https://crates.io/crates/scon)
- **JavaScript**: `npm install scon-notation` — [npmjs.com/package/scon-notation](https://www.npmjs.com/package/scon-notation)

## License

MIT
