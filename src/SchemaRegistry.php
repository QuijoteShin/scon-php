<?php
# src/SchemaRegistry.php
namespace Scon;

use RuntimeException;

class SchemaRegistry {

    private array $schemas = [];
    private array $responses = [];
    private array $security = [];
    private array $resolving = []; # cycle detection
    # Limits for definitions nobody verified: a definition may hold @ref markers that only expand here
    private int $nodesLeft = PHP_INT_MAX;
    private int $maxDepth = PHP_INT_MAX;
    private int $depth = 0;
    private int $peak = 0;
    # Resolved definitions as [value, values in it, levels in it]: a definition that names another through
    # markers would otherwise be built again, and take memory again, at every mention
    private array $memo = [];
    private int $cuts = 0; # cycles cut so far: a value with a cut in it depends on where it was asked from

    # Bound what the resolutions that follow may visit and how deep they may nest
    public function limit(int $nodes, int $depth): void {
        $this->nodesLeft = $nodes;
        $this->maxDepth = $depth;
        $this->depth = 0;
        $this->peak = 0;
    }

    # Register a definition
    public function register(string $type, string $name, array $definition): void {
        # A name seen for the first time cannot be part of anything resolved before it
        if ($this->memo && $this->has($type, $name)) $this->memo = [];
        match ($type) {
            's' => $this->schemas[$name] = $definition,
            'r' => $this->responses[$name] = $definition,
            'sec' => $this->security[$name] = $definition,
            default => throw new RuntimeException("Unknown definition type: $type")
        };
    }

    # Resolve a reference by type and name
    public function resolve(string $type, string $name): array {
        $store = match ($type) {
            's' => $this->schemas,
            'r' => $this->responses,
            'sec' => $this->security,
            default => throw new RuntimeException("Unknown ref type: $type")
        };

        if (!isset($store[$name])) {
            throw new RuntimeException("Undefined reference: @$type:$name");
        }

        $refKey = "$type:$name";
        if (isset($this->resolving[$refKey])) {
            # Circular reference - return marker for lazy resolution
            $this->cuts++;
            return ['$ref' => "#/definitions/$name"];
        }

        $known = $this->memo[$refKey] ?? null;
        if ($known !== null) {
            # Charged as if it were built again: what it stands for is as large as the first time
            if (($this->nodesLeft -= $known[1]) < 0) {
                throw new RuntimeException('Document expands beyond the node limit');
            }
            $reach = $this->depth + $known[2];
            if ($reach > $this->maxDepth) {
                throw new RuntimeException("Maximum nesting depth exceeded ($this->maxDepth)");
            }
            if ($reach > $this->peak) $this->peak = $reach;
            return $known[0];
        }

        $cuts = $this->cuts;
        $nodes = $this->nodesLeft;
        $outerPeak = $this->peak;
        $this->peak = $this->depth;

        $this->resolving[$refKey] = true;
        $resolved = $this->deepResolveRefs($store[$name]);
        unset($this->resolving[$refKey]);

        if ($this->cuts === $cuts) {
            $this->memo[$refKey] = [$resolved, $nodes - $this->nodesLeft, $this->peak - $this->depth];
        }
        if ($outerPeak > $this->peak) $this->peak = $outerPeak;

        return $resolved;
    }

    # Resolve with override (deep merge + dot-notation + field removal)
    public function resolveWithOverride(string $type, string $name, array $overrides): array {
        $base = $this->resolve($type, $name);

        # Process field removals first
        $removals = [];
        $merges = [];
        foreach ($overrides as $key => $val) {
            if (str_starts_with($key, '-')) {
                $removals[] = substr($key, 1);
            } else {
                $merges[$key] = $val;
            }
        }

        # Apply removals
        foreach ($removals as $field) {
            if (str_contains($field, '.')) {
                $this->unsetDotPath($base, $field);
            } else {
                unset($base[$field]);
            }
        }

        # Apply deep merges with dot-notation support
        foreach ($merges as $key => $val) {
            if (str_contains($key, '.')) {
                $this->setDotPath($base, $key, $val);
            } else {
                if (is_array($val) && isset($base[$key]) && is_array($base[$key])
                    && !$this->isSequential($val)) {
                    $base[$key] = $this->deepMerge($base[$key], $val);
                } else {
                    $base[$key] = $val;
                }
            }
        }

        return $base;
    }

    # Resolve polymorphic references (oneOf with pipe)
    public function resolvePolymorphic(array $refs): array {
        $schemas = [];
        foreach ($refs as $ref) {
            $schemas[] = $this->resolve($ref['type'], $ref['name']);
        }
        return ['oneOf' => $schemas];
    }

    # Check if a definition exists
    public function has(string $type, string $name): bool {
        return match ($type) {
            's' => isset($this->schemas[$name]),
            'r' => isset($this->responses[$name]),
            'sec' => isset($this->security[$name]),
            default => false
        };
    }

    # Get all definitions of a type (for encoding)
    public function getAll(string $type): array {
        return match ($type) {
            's' => $this->schemas,
            'r' => $this->responses,
            'sec' => $this->security,
            default => []
        };
    }

    # Reset all definitions
    public function reset(): void {
        $this->schemas = [];
        $this->responses = [];
        $this->security = [];
        $this->resolving = [];
        $this->memo = [];
    }

    # Deep-resolve any @ref markers within a definition
    private function deepResolveRefs(array $data): array {
        if (++$this->depth > $this->maxDepth) {
            throw new RuntimeException("Maximum nesting depth exceeded ($this->maxDepth)");
        }
        if ($this->depth > $this->peak) $this->peak = $this->depth;
        if (($this->nodesLeft -= count($data)) < 0) {
            throw new RuntimeException('Document expands beyond the node limit');
        }
        foreach ($data as $key => $val) {
            if (is_array($val)) {
                if (isset($val['@ref'])) {
                    $ref = $val['@ref'];
                    if (isset($val['@overrides'])) {
                        $resolved = $this->resolveWithOverride($ref['type'], $ref['name'], $val['@overrides']);
                    } else {
                        $resolved = $this->resolve($ref['type'], $ref['name']);
                    }
                } elseif (isset($val['@polymorphic'])) {
                    $resolved = $this->resolvePolymorphic($val['@polymorphic']);
                } else {
                    $resolved = $this->deepResolveRefs($val);
                }
                # Written only when it changed: an untouched definition stays one shared array however often it is referenced
                if ($resolved !== $val) $data[$key] = $resolved;
            }
        }
        $this->depth--;
        return $data;
    }

    # Set a value using dot-notation path (a.b.c = val)
    private function setDotPath(array &$arr, string $path, mixed $val): void {
        $keys = explode('.', $path);
        $ref = &$arr;
        foreach ($keys as $i => $key) {
            if ($i === count($keys) - 1) {
                $ref[$key] = $val;
            } else {
                if (!isset($ref[$key]) || !is_array($ref[$key])) {
                    $ref[$key] = [];
                }
                $ref = &$ref[$key];
            }
        }
    }

    # Unset a value using dot-notation path
    private function unsetDotPath(array &$arr, string $path): void {
        $keys = explode('.', $path);
        $ref = &$arr;
        foreach ($keys as $i => $key) {
            if ($i === count($keys) - 1) {
                unset($ref[$key]);
            } else {
                if (!isset($ref[$key]) || !is_array($ref[$key])) {
                    return;
                }
                $ref = &$ref[$key];
            }
        }
    }

    # Deep merge: objects merge recursively, arrays replace
    private function deepMerge(array $base, array $override): array {
        foreach ($override as $key => $val) {
            if (is_array($val) && isset($base[$key]) && is_array($base[$key])
                && !$this->isSequential($val) && !$this->isSequential($base[$key])) {
                $base[$key] = $this->deepMerge($base[$key], $val);
            } else {
                $base[$key] = $val;
            }
        }
        return $base;
    }

    private function isSequential(array $arr): bool {
        if (empty($arr)) return true;
        return array_keys($arr) === range(0, count($arr) - 1);
    }
}
