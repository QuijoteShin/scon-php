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

use ext_php_rs::ffi::zend_hash_str_update;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use scon::tape::{unescape, Node, TapeDecoder};
use scon::{Doc, Encoder};
use std::borrow::Cow;
use std::panic::{catch_unwind, AssertUnwindSafe};

// A Rust panic that reaches PHP aborts the whole process (an FPM worker, with every request it holds).
// Each entry point turns it into an exception instead.
fn guarded<T>(operation: &str, body: impl FnOnce() -> PhpResult<T>) -> PhpResult<T> {
    catch_unwind(AssertUnwindSafe(body))
        .unwrap_or_else(|_| Err(PhpException::default(format!("SCON {} error: internal failure", operation))))
}

// ============================================================================
// Tape -> PHP Zval (decode: zero-intermediate)
// ============================================================================

// PHP turns a key into an integer only when it is written exactly as one: "200" and "-5" do, "007" and "-0" do not
fn integer_key(key: &str) -> Option<i64> {
    let bytes = key.as_bytes();
    let digits = bytes.strip_prefix(b"-").unwrap_or(bytes);
    let canonical = !digits.is_empty()
        && digits.len() <= 19
        && digits.iter().all(u8::is_ascii_digit)
        && (digits[0] != b'0' || bytes.len() == 1);
    if canonical { key.parse().ok() } else { None }
}

fn insert(table: &mut ZendHashTable, key: &str, mut value: Zval) {
    match integer_key(key) {
        Some(index) => { table.insert_at_index(index as _, value).ok(); }
        None => {
            // Pointer and length go straight to the engine: a key may hold a NUL byte, and no C string is built per key.
            // SAFETY: `key` is valid for `key.len()` bytes and the table copies it; the table takes over `value`.
            unsafe { zend_hash_str_update(table, key.as_ptr().cast(), key.len(), &mut value) };
            std::mem::forget(value);
        }
    }
}

// Walk tape nodes emitting Zvals directly — no Value, no IndexMap, no CompactString
fn tape_node_to_zval(nodes: &[Node], pos: &mut usize) -> Zval {
    let mut z = Zval::new();
    let Some(node) = nodes.get(*pos) else {
        z.set_null();
        return z;
    };
    *pos += 1;

    match *node {
        Node::Null => z.set_null(),
        Node::Bool(b) => z.set_bool(b),
        Node::Integer(i) => z.set_long(i),
        Node::Float(f) => z.set_double(f),
        Node::String(s) => { z.set_string(&unescape(s), false).ok(); }
        Node::Array(count) => {
            let mut ht = ZendHashTable::with_capacity(count as u32);
            for _ in 0..count {
                let val = tape_node_to_zval(nodes, pos);
                ht.push(val).ok();
            }
            z.set_hashtable(ht);
        }
        Node::Object(count) => {
            let mut ht = ZendHashTable::with_capacity(count as u32);
            for _ in 0..count {
                // Next node must be Key
                let key = match nodes.get(*pos) {
                    Some(Node::Key(k)) => *k,
                    Some(_) => "",
                    None => break,
                };
                *pos += 1;
                let val = tape_node_to_zval(nodes, pos);
                insert(&mut ht, &unescape(key), val);
            }
            z.set_hashtable(ht);
        }
        // Should not appear at top level — skip
        Node::Key(_) => z.set_null(),
    }
    z
}

// ============================================================================
// PHP Zval -> core Doc -> core encoder
// ============================================================================
// Design rationale: quoting and list layout live only in the core crate, so a fix there reaches this extension without being copied here.

// Bounds recursion on self-referencing arrays, which would otherwise end the PHP process
const MAX_DEPTH: usize = 512;

// The Doc borrows every string from the PHP value it describes: nothing is copied before writing
fn zval_to_doc<'a>(z: &'a Zval, depth: usize) -> Result<Doc<'a>, String> {
    if depth > MAX_DEPTH {
        return Err("nesting is too deep".into());
    }
    if z.is_null() {
        Ok(Doc::Null)
    } else if z.is_bool() {
        Ok(Doc::Bool(z.bool().unwrap_or_default()))
    } else if z.is_long() {
        Ok(Doc::Integer(z.long().unwrap_or_default()))
    } else if z.is_double() {
        let n = z.double().unwrap_or_default();
        Ok(if n.is_finite() { Doc::Float(n) } else { Doc::Null })
    } else if z.is_string() {
        // A string that is not UTF-8 cannot be written; it is refused instead of becoming null
        z.str().map(|s| Doc::String(Cow::Borrowed(s))).ok_or_else(|| "a string is not valid UTF-8".to_string())
    } else if let Some(ht) = z.array() {
        table_to_doc(ht, depth, false)
    } else if let Some(obj) = z.object().filter(|o| o.get_class_name().is_ok_and(|n| n == "stdClass")) {
        // stdClass is how PHP says "object", also when it is empty
        table_to_doc(obj.get_properties().map_err(|_| "the object cannot be read".to_string())?, depth, true)
    } else {
        Err("only null, bool, int, float, string, array and stdClass can be encoded".into())
    }
}

// A PHP array is a list when its keys are 0, 1, 2, ... in order; an empty one is written as a list.
// One walk decides it: items collect as a list until a key breaks the sequence, then become entries.
fn table_to_doc<'a>(ht: &'a ZendHashTable, depth: usize, always_object: bool) -> Result<Doc<'a>, String> {
    let len = ht.len();
    let mut list: Vec<Doc<'a>> = Vec::with_capacity(if always_object { 0 } else { len });
    let mut entries: Option<Vec<(Cow<'a, str>, Doc<'a>)>> = always_object.then(|| Vec::with_capacity(len));
    let mut index_text = itoa::Buffer::new();

    // next_zval hands the key as the engine holds it: no String is built per key
    let mut walk = ht.iter();
    while let Some((key, item)) = walk.next_zval() {
        let value = zval_to_doc(item, depth + 1)?;
        if entries.is_none() {
            if key.long() == Some(list.len() as i64) {
                list.push(value);
                continue;
            }
            entries = Some(
                list.drain(..)
                    .enumerate()
                    .map(|(index, earlier)| (Cow::Owned(index_text.format(index).to_owned()), earlier))
                    .collect(),
            );
            entries.as_mut().unwrap().reserve(len);
        }
        let name = match key.long() {
            Some(index) => Cow::Owned(index_text.format(index).to_owned()),
            None => {
                let text = key.str().ok_or_else(|| "a key is not valid UTF-8".to_string())?;
                // SAFETY: `key` is a second handle on the string the table itself holds, so the bytes
                // stay where they are for as long as the table is borrowed, which is 'a.
                Cow::Borrowed(unsafe { std::mem::transmute::<&str, &'a str>(text) })
            }
        };
        if let Some(entries) = entries.as_mut() {
            entries.push((name, value));
        }
    }

    Ok(match entries {
        Some(entries) => Doc::Object(entries),
        None => Doc::Array(list),
    })
}

fn encode_zval(data: &Zval, indent: usize) -> PhpResult<String> {
    guarded("encode", || {
        zval_to_doc(data, 0)
            .map(|doc| Encoder::new().with_indent(indent).encode_node(&doc))
            .map_err(|e| PhpException::default(format!("SCON encode error: {}", e)))
    })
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

/// Decode SCON string to PHP array — tape -> Zval direct, no Value intermediate.
/// max_depth and max_nodes override the limits for input nobody verified (defaults: 128, and 16 nodes per input byte).
#[php_function]
pub fn scon_decode(scon_string: &str, max_depth: Option<i64>, max_nodes: Option<i64>) -> PhpResult<Zval> {
    guarded("decode", || {
        let mut decoder = TapeDecoder::new();
        if let Some(depth) = max_depth {
            decoder = decoder.with_max_depth(depth.max(0) as usize);
        }
        if let Some(nodes) = max_nodes {
            decoder = decoder.with_max_nodes(nodes.max(0) as usize);
        }
        match decoder.decode(scon_string) {
            Ok(tape) => {
                let mut pos = 0;
                Ok(tape_node_to_zval(tape.nodes(), &mut pos))
            }
            Err(e) => Err(PhpException::default(format!("SCON decode error: {}", e))),
        }
    })
}

/// Minify SCON string (semicolon-delimited single line)
#[php_function]
pub fn scon_minify(scon_string: &str) -> PhpResult<String> {
    guarded("minify", || Ok(scon::minify(scon_string)))
}

/// Expand minified SCON to indented format
#[php_function]
pub fn scon_expand(minified: &str, indent: Option<i64>) -> PhpResult<String> {
    guarded("expand", || Ok(scon::expand(minified, indent.unwrap_or(1).clamp(1, 64) as usize)))
}

// Module registration
#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
}
