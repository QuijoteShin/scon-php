// src/lib.rs
// SCON PHP Extension — zero-intermediate encode/decode via Rust (ext-php-rs FFI)
// Exposes: scon_encode, scon_encode_indent, scon_decode, scon_minify, scon_expand
//
// Decoding goes straight from the tape to PHP values.
//   Decode: SCON string -> TapeDecoder -> Vec<Node> -> walk tape -> emit Zvals directly
//   Encode: Zval -> core Value -> core encoder
//
// This is the same pattern that makes json_decode fast in C: parse -> emit PHP types
// in one logical pass, without constructing an intermediate AST.

#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};
use scon::tape::{unescape, Node, TapeDecoder};
use scon::value::SconMap;
use scon::Value;

// ============================================================================
// Tape -> PHP Zval (decode: zero-intermediate)
// ============================================================================

// Walk tape nodes emitting Zvals directly — no Value, no IndexMap, no CompactString
fn tape_node_to_zval(nodes: &[Node], pos: &mut usize) -> Zval {
    if *pos >= nodes.len() {
        let mut z = Zval::new();
        z.set_null();
        return z;
    }

    match &nodes[*pos] {
        Node::Null => {
            *pos += 1;
            let mut z = Zval::new();
            z.set_null();
            z
        }
        Node::Bool(b) => {
            let b = *b;
            *pos += 1;
            let mut z = Zval::new();
            z.set_bool(b);
            z
        }
        Node::Integer(i) => {
            let i = *i;
            *pos += 1;
            let mut z = Zval::new();
            z.set_long(i);
            z
        }
        Node::Float(f) => {
            let f = *f;
            *pos += 1;
            let mut z = Zval::new();
            z.set_double(f);
            z
        }
        Node::String(s) => {
            let s = *s;
            *pos += 1;
            let mut z = Zval::new();
            z.set_string(&unescape(s), false).ok();
            z
        }
        Node::Array(count) => {
            let count = *count;
            *pos += 1;
            let mut ht = ZendHashTable::with_capacity(count as u32);
            for _ in 0..count {
                let val = tape_node_to_zval(nodes, pos);
                ht.push(val).ok();
            }
            let mut z = Zval::new();
            z.set_hashtable(ht);
            z
        }
        Node::Object(count) => {
            let count = *count;
            *pos += 1;
            let mut ht = ZendHashTable::with_capacity(count as u32);
            for _ in 0..count {
                // Next node must be Key
                let key = if *pos < nodes.len() {
                    if let Node::Key(k) = &nodes[*pos] {
                        *pos += 1;
                        *k
                    } else {
                        *pos += 1;
                        ""
                    }
                } else {
                    break;
                };

                let val = tape_node_to_zval(nodes, pos);

                // PHP turns a key into an integer only when it is written exactly as one: "200" and "-5" do, "007" does not
                let key = unescape(key);
                match key.parse::<i64>() {
                    Ok(n) if n.to_string() == *key => { ht.insert_at_index(n as _, val).ok(); }
                    _ => { ht.insert(&key, val).ok(); }
                }
            }
            let mut z = Zval::new();
            z.set_hashtable(ht);
            z
        }
        Node::Key(_) => {
            // Should not appear at top level — skip
            *pos += 1;
            let mut z = Zval::new();
            z.set_null();
            z
        }
    }
}

// ============================================================================
// PHP Zval -> core Value -> core encoder
// ============================================================================
// Design rationale: quoting and list layout live only in the core crate, so a fix there reaches this extension without being copied here.

// Bounds recursion on self-referencing arrays, which would otherwise end the PHP process
const MAX_DEPTH: usize = 512;

fn zval_to_value(z: &Zval, depth: usize) -> Result<Value, String> {
    if depth > MAX_DEPTH {
        return Err("nesting is too deep".into());
    }
    if z.is_null() {
        Ok(Value::Null)
    } else if z.is_bool() {
        Ok(Value::Bool(z.bool().unwrap_or_default()))
    } else if z.is_long() {
        Ok(Value::Integer(z.long().unwrap_or_default()))
    } else if z.is_double() {
        let n = z.double().unwrap_or_default();
        Ok(if n.is_finite() { Value::Float(n) } else { Value::Null })
    } else if z.is_string() {
        // A string that is not UTF-8 cannot be written; it is refused instead of becoming null
        z.str().map(|s| Value::String(s.into())).ok_or_else(|| "a string is not valid UTF-8".to_string())
    } else if let Some(ht) = z.array() {
        if is_sequential(ht) {
            let mut list = Vec::with_capacity(ht.len());
            for (_, item) in ht.iter() {
                list.push(zval_to_value(item, depth + 1)?);
            }
            Ok(Value::Array(list))
        } else {
            table_to_object(ht, depth)
        }
    } else if let Some(obj) = z.object().filter(|o| o.get_class_name().is_ok_and(|n| n == "stdClass")) {
        // stdClass is how PHP says "object", also when it is empty
        table_to_object(obj.get_properties().map_err(|_| "the object cannot be read".to_string())?, depth)
    } else {
        Err("only null, bool, int, float, string, array and stdClass can be encoded".into())
    }
}

fn table_to_object(ht: &ZendHashTable, depth: usize) -> Result<Value, String> {
    let mut map = SconMap::default();
    for (key, item) in ht.iter() {
        let name = match key {
            ArrayKey::Long(n) => n.to_string(),
            ArrayKey::String(name) => name,
        };
        map.insert(name.into(), zval_to_value(item, depth + 1)?);
    }
    Ok(Value::Object(map))
}

// A PHP array is a list when its keys are 0, 1, 2, ... in order; an empty one is written as a list
fn is_sequential(ht: &ZendHashTable) -> bool {
    ht.iter().enumerate().all(|(i, (key, _))| matches!(key, ArrayKey::Long(n) if n == i as i64))
}

fn encode_zval(data: &Zval, indent: usize) -> PhpResult<String> {
    zval_to_value(data, 0)
        .map(|value| scon::encode_with_indent(&value, indent))
        .map_err(|e| PhpException::default(format!("SCON encode error: {}", e)))
}

// ============================================================================
// PHP functions
// ============================================================================

/// Encode PHP data to SCON string (indent=1 default)
#[php_function]
pub fn scon_encode(data: &Zval) -> PhpResult<String> {
    encode_zval(data, 1)
}

/// Encode PHP data to SCON string with custom indent
#[php_function]
pub fn scon_encode_indent(data: &Zval, indent: i64) -> PhpResult<String> {
    encode_zval(data, indent.max(1) as usize)
}

/// Decode SCON string to PHP array — tape -> Zval direct, no Value intermediate
#[php_function]
pub fn scon_decode(scon_string: &str) -> PhpResult<Zval> {
    let mut decoder = TapeDecoder::new();
    match decoder.decode(scon_string) {
        Ok(tape) => {
            let mut pos = 0;
            Ok(tape_node_to_zval(&tape.nodes, &mut pos))
        }
        Err(e) => Err(PhpException::default(format!("SCON decode error: {}", e))),
    }
}

/// Minify SCON string (semicolon-delimited single line)
#[php_function]
pub fn scon_minify(scon_string: &str) -> String {
    scon::minify(scon_string)
}

/// Expand minified SCON to indented format
#[php_function]
pub fn scon_expand(minified: &str, indent: Option<i64>) -> String {
    scon::expand(minified, indent.unwrap_or(1).max(1) as usize)
}

// Module registration
#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
}
