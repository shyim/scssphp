<?php

/**
 * SCSSPHP
 *
 * @copyright 2012-2020 Leaf Corcoran
 *
 * @license http://opensource.org/licenses/MIT MIT
 *
 * @link http://scssphp.github.io/scssphp
 */

namespace Shyim\ScssPhp\Compiler\Builtin;

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about maps: the global ones and the ones of `sass:map`.
 *
 * Each function is a method named after it (`map-get()` is `libMapGet()`),
 * next to the list of its parameters. What it takes from the compiler is
 * what it calls on it.
 *
 * @internal
 *
 * @phpstan-import-type SassMap from \Shyim\ScssPhp\Type
 */
final class MapFunctions
{
    /**
     * @var Compiler
     */
    private $compiler;

    /**
     * Last map keys array that had its string key index built (O(1) identity check).
     *
     * @var array<int, array<mixed>|Number>|null
     */
    private $lastMapKeys = null;

    /**
     * String/keyword text => last entry index for $lastMapKeys.
     *
     * @var array<string, int>
     */
    private $lastMapIndex = [];

    /**
     * Bounded cache of map key arrays => string key indices for maps with >= 4 entries.
     *
     * @var array<string, array{0: array<int, array<mixed>|Number>, 1: array<string, int>}>
     */
    private $mapIndexCache = [];

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * Clears cached map key indices between compilations.
     *
     * @return void
     */
    public function reset()
    {
        $this->lastMapKeys = null;
        $this->lastMapIndex = [];
        $this->mapIndexCache = [];
    }

    // functions which only exist in the built-in modules

    /**
     * `map.deep-merge($map1, $map2)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function mapModuleDeepMerge($args)
    {
        return $this->deepMergeMaps($this->compiler->assertMap($args[0], 'map1'), $this->compiler->assertMap($args[1], 'map2'));
    }

    /**
     * @param array<mixed> $map1
     * @param array<mixed> $map2
     *
     * @return array<mixed>
     */
    private function deepMergeMaps(array $map1, array $map2)
    {
        if (\count($map1[1]) === 0) {
            return $map2;
        }

        if (\count($map2[1]) === 0) {
            return $map1;
        }

        foreach ($map2[1] as $i => $key) {
            $value = $map2[2][$i];
            $index = $this->mapGetEntryIndex($map1, $key);

            if ($index === null) {
                $map1[1][] = $key;
                $map1[2][] = $value;
                continue;
            }

            $nestedMap1 = $this->compiler->tryMap($map1[2][$index]);
            $nestedMap2 = $this->compiler->tryMap($value);

            if ($nestedMap1 !== null && $nestedMap2 !== null) {
                $map1[2][$index] = $this->deepMergeMaps($nestedMap1, $nestedMap2);
            } else {
                $map1[2][$index] = $value;
            }
        }

        return $map1;
    }

    /**
     * `map.deep-remove($map, $key, $keys...)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function mapModuleDeepRemove($args)
    {
        $map = $this->compiler->assertMap($args[0], 'map');
        $keys = array_merge([$args[1]], $args[2][2]);
        $lastKey = array_pop($keys);

        return $this->modifyMap($map, $keys, function ($value) use ($lastKey) {
            $nestedMap = $this->compiler->tryMap($value);

            if ($nestedMap === null) {
                return $value;
            }

            $index = $this->mapGetEntryIndex($nestedMap, $lastKey);

            if ($index === null) {
                return $value;
            }

            array_splice($nestedMap[1], $index, 1);
            array_splice($nestedMap[2], $index, 1);

            return $nestedMap;
        }, false);
    }

    /**
     * `map.set($map, $key, $value)` and `map.set($map, $keys..., $key, $value)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function mapModuleSet($args)
    {
        $map = $this->compiler->assertMap($args[0], 'map');

        if (\count($args) === 3) {
            $keys = [$args[1]];
            $value = $args[2];
        } else {
            $keys = $args[1][2];

            if (\count($keys) === 0) {
                throw new SassScriptException('Expected $args to contain a key.');
            }

            if (\count($keys) === 1) {
                throw new SassScriptException('Expected $args to contain a value.');
            }

            $value = array_pop($keys);
        }

        return $this->modifyMap($map, $keys, function () use ($value) {
            return $value;
        });
    }

    /** @var list<string> */
    public static $libMapGet = ['map', 'key', 'keys...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libMapGet($args)
    {
        $arg0 = $args[0];
        $map = \is_array($arg0) && $arg0[0] === Type::T_MAP
            ? $arg0
            : $this->compiler->assertMap($arg0, 'map');

        if (!isset($args[2]) || $args[2][2] === []) {
            $index = $this->mapGetEntryIndex($map, $args[1]);

            return $index !== null ? $map[2][$index] : Compiler::$null;
        }

        $index = $this->mapGetEntryIndex($map, $args[1]);

        if ($index === null) {
            return Compiler::$null;
        }

        $map = $map[2][$index];
        $value = $map;

        foreach ($args[2][2] as $key) {
            if (!\is_array($map) || $map[0] !== Type::T_MAP) {
                return Compiler::$null;
            }

            $index = $this->mapGetEntryIndex($map, $key);

            if ($index === null) {
                return Compiler::$null;
            }

            $map = $map[2][$index];
            $value = $map;
        }

        return $value;
    }

    /**
     * Fast direct lookup for `map-get($map, $key)` when `$map` is already a T_MAP.
     *
     * @param array<mixed>        $map
     * @param Number|array<mixed> $key
     *
     * @return Number|array<mixed>
     */
    public function mapGetFast(array $map, $key)
    {
        $index = $this->mapGetEntryIndex($map, $key);

        return $index !== null ? $map[2][$index] : Compiler::$null;
    }

    /**
     * Fast direct lookup for `map-has-key($map, $key)` when `$map` is already a T_MAP.
     *
     * @param array<mixed>        $map
     * @param Number|array<mixed> $key
     *
     * @return array<mixed>
     */
    public function mapHasKeyFast(array $map, $key)
    {
        return $this->mapGetEntryIndex($map, $key) !== null ? Compiler::$true : Compiler::$false;
    }

    /**
     * Gets the value corresponding to that key in the map
     *
     * @param array<mixed>        $map
     * @param Number|array<mixed> $key
     *
     * @return Number|array<mixed>|null
     */
    public function mapGet(array $map, $key)
    {
        $index = $this->mapGetEntryIndex($map, $key);

        if ($index !== null) {
            return $map[2][$index];
        }

        return null;
    }

    /**
     * Gets the index corresponding to that key in the map entries
     *
     * @param array<mixed>        $map
     * @param Number|array<mixed> $key
     *
     * @return int|null
     */
    private function mapGetEntryIndex(array $map, $key)
    {
        $keys = $map[1];
        $count = \count($keys);

        if ($count === 0) {
            return null;
        }

        if ($key instanceof Number) {
            if (is_nan((float) $key->getDimension())) {
                // not a number: equal to nothing as a key
                return null;
            }

            for ($i = $count - 1; $i >= 0; $i--) {
                if ($keys[$i] instanceof Number && $key->equals($keys[$i])) {
                    return $i;
                }
            }

            return null;
        }

        $isString = $key[0] === Type::T_STRING;
        $text = null;

        if ($isString) {
            $content = $key[2];
            $text = \count($content) === 1 && \is_string($content[0])
                ? $content[0]
                : $this->compiler->compileStringContent($key);
        } elseif ($key[0] === Type::T_KEYWORD) {
            $raw = $key[1];
            $cached = Compiler::$keywordKeyCache[$raw] ?? $this->compiler->keywordTextOrColor($raw);

            if ($cached !== false) {
                $text = $cached;
            }
        }

        if ($text !== null) {
            // A string: equal to the strings with the same text, quoted or not. A
            // keyword with this text may be the name of a color though.
            if ($count >= 4) {
                if ($this->lastMapKeys === $keys) {
                    return $this->lastMapIndex[$text] ?? null;
                }

                $bucket = $this->mapCacheBucket($keys, $count);

                if (isset($this->mapIndexCache[$bucket]) && $this->mapIndexCache[$bucket][0] === $keys) {
                    $this->lastMapKeys = $keys;
                    $this->lastMapIndex = $this->mapIndexCache[$bucket][1];

                    return $this->lastMapIndex[$text] ?? null;
                }

                $index = $this->buildStringKeyIndex($keys);

                if (\count($this->mapIndexCache) >= 64) {
                    $this->mapIndexCache = [];
                }

                $this->mapIndexCache[$bucket] = [$keys, $index];
                $this->lastMapKeys = $keys;
                $this->lastMapIndex = $index;

                return $index[$text] ?? null;
            }

            $mayBeColor = null;
            $hasBackslash = strpos($text, '\\') !== false;

            for ($i = $count - 1; $i >= 0; $i--) {
                $candidate = $keys[$i];

                if ($candidate instanceof Number) {
                    continue;
                }

                if ($candidate[0] === Type::T_KEYWORD) {
                    if ($candidate[1] !== $text && (! $hasBackslash || $this->compiler->stringText($candidate) !== $text)) {
                        continue;
                    }

                    if ($isString) {
                        if ($mayBeColor === null) {
                            $candRaw = $candidate[1];
                            $mayBeColor = (Compiler::$keywordKeyCache[$candRaw] ?? $this->compiler->keywordTextOrColor($candRaw)) === false;
                        }

                        if ($mayBeColor) {
                            continue;
                        }
                    }

                    return $i;
                }

                if ($candidate[0] === Type::T_STRING) {
                    $candContent = $candidate[2];
                    $candText = \count($candContent) === 1 && \is_string($candContent[0])
                        ? $candContent[0]
                        : $this->compiler->compileStringContent($candidate);

                    if ($candText === $text) {
                        return $i;
                    }
                } elseif ($candidate[0] === Type::T_FUNCTION && $this->compiler->compileValue($candidate) === $text) {
                    return $i;
                }
            }

            return null;
        }

        for ($i = $count - 1; $i >= 0; $i--) {
            if ($this->compiler->sassEquals($key, $keys[$i])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param array<int, array<mixed>|Number> $keys
     * @param int                             $count
     *
     * @return string
     */
    private function mapCacheBucket(array $keys, $count)
    {
        $first = $keys[0];
        $last = $keys[$count - 1];

        $f = $first instanceof Number
            ? 'n'
            : ($first[0] === Type::T_KEYWORD
                ? $first[1]
                : ($first[0] === Type::T_STRING && \count($first[2]) === 1 && \is_string($first[2][0]) ? $first[2][0] : $first[0]));

        $l = $last instanceof Number
            ? 'n'
            : ($last[0] === Type::T_KEYWORD
                ? $last[1]
                : ($last[0] === Type::T_STRING && \count($last[2]) === 1 && \is_string($last[2][0]) ? $last[2][0] : $last[0]));

        return $count . "\0" . $f . "\0" . $l;
    }

    /**
     * Builds a string-key lookup table for a map's keys array.
     *
     * @param array<int, array<mixed>|Number> $keys
     *
     * @return array<string, int>
     */
    private function buildStringKeyIndex(array $keys)
    {
        $index = [];

        foreach ($keys as $i => $candidate) {
            if ($candidate instanceof Number) {
                continue;
            }

            if ($candidate[0] === Type::T_KEYWORD) {
                $candRaw = $candidate[1];
                $candText = Compiler::$keywordKeyCache[$candRaw] ?? $this->compiler->keywordTextOrColor($candRaw);

                if ($candText !== false) {
                    $index[$candText] = $i;
                }
            } elseif ($candidate[0] === Type::T_STRING) {
                $content = $candidate[2];
                $text = \count($content) === 1 && \is_string($content[0])
                    ? $content[0]
                    : $this->compiler->compileStringContent($candidate);
                $index[$text] = $i;
            } elseif ($candidate[0] === Type::T_FUNCTION) {
                $index[$this->compiler->compileValue($candidate)] = $i;
            }
        }

        return $index;
    }

    /** @var list<string> */
    public static $libMapKeys = ['map'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libMapKeys($args)
    {
        $map = $this->compiler->assertMap($args[0], 'map');
        $keys = $map[1];

        return [Type::T_LIST, ',', $keys];
    }

    /** @var list<string> */
    public static $libMapValues = ['map'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libMapValues($args)
    {
        $map = $this->compiler->assertMap($args[0], 'map');
        $values = $map[2];

        return [Type::T_LIST, ',', $values];
    }

    /** @var list<list<string>> */
    public static $libMapRemove = [
        ['map'],
        ['map', 'key', 'keys...'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libMapRemove($args)
    {
        $map = $this->compiler->assertMap($args[0], 'map');

        if (\count($args) === 1) {
            return $map;
        }

        $keys = [];
        $keys[] = $this->compiler->compileStringContent($this->compiler->coerceString($args[1]));

        foreach ($args[2][2] as $key) {
            $keys[] = $this->compiler->compileStringContent($this->compiler->coerceString($key));
        }

        for ($i = \count($map[1]) - 1; $i >= 0; $i--) {
            if (\in_array($this->compiler->compileStringContent($this->compiler->coerceString($map[1][$i])), $keys)) {
                array_splice($map[1], $i, 1);
                array_splice($map[2], $i, 1);
            }
        }

        return $map;
    }

    /** @var list<string> */
    public static $libMapHasKey = ['map', 'key', 'keys...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libMapHasKey($args)
    {
        $arg0 = $args[0];
        $map = \is_array($arg0) && $arg0[0] === Type::T_MAP
            ? $arg0
            : $this->compiler->assertMap($arg0, 'map');

        if (!isset($args[2]) || $args[2][2] === []) {
            return $this->mapGetEntryIndex($map, $args[1]) !== null ? Compiler::$true : Compiler::$false;
        }

        $keys = array_merge([$args[1]], $args[2][2]);
        $lastKey = array_pop($keys);

        foreach ($keys as $key) {
            $value = $this->mapGet($map, $key);

            if ($value === null || $value instanceof Number || $value[0] !== Type::T_MAP) {
                return Compiler::$false;
            }

            $map = $value;
        }

        return $this->compiler->toBool($this->mapHasKey($map, $lastKey));
    }

    /**
     * @param array<mixed>        $map
     * @param array<mixed>|Number $keyValue
     *
     * @return bool
     */
    private function mapHasKey(array $map, $keyValue)
    {
        return $this->mapGetEntryIndex($map, $keyValue) !== null;
    }

    /** @var list<list<string>> */
    public static $libMapMerge = [
        ['map1', 'map2'],
        ['map-1', 'map-2'],
        ['map1', 'args...']
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libMapMerge($args)
    {
        $map1 = $this->compiler->assertMap($args[0], 'map1');
        $map2 = $args[1];
        $keys = [];
        if ($map2[0] === Type::T_LIST && isset($map2[3]) && \is_array($map2[3])) {
            // This is an argument list for the variadic signature
            if (\count($map2[2]) === 0) {
                throw new SassScriptException('Expected $args to contain a key.');
            }
            if (\count($map2[2]) === 1) {
                throw new SassScriptException('Expected $args to contain a value.');
            }
            $keys = $map2[2];
            $map2 = array_pop($keys);
        }
        $map2 = $this->compiler->assertMap($map2, 'map2');

        if ($keys === []) {
            return $this->mergeMaps($map1, $map2);
        }

        return $this->modifyMap($map1, $keys, function ($oldValue) use ($map2) {
            $nestedMap = $this->compiler->tryMap($oldValue);

            if ($nestedMap === null) {
                return $map2;
            }

            return $this->mergeMaps($nestedMap, $map2);
        });
    }

    /**
     * @param array<mixed> $map
     * @param array<mixed> $keys
     * @param callable     $modify
     * @param bool         $addNesting
     *
     * @return Number|array<mixed>
     *
     * @phpstan-param array<Number|array<mixed>> $keys
     * @phpstan-param callable(Number|array<mixed>): (Number|array<mixed>) $modify
     */
    private function modifyMap(array $map, array $keys, callable $modify, $addNesting = true)
    {
        if ($keys === []) {
            return $modify($map);
        }

        return $this->modifyNestedMap($map, $keys, $modify, $addNesting);
    }

    /**
     * @param array<mixed> $map
     * @param array<mixed> $keys
     * @param callable     $modify
     * @param bool         $addNesting
     *
     * @return array
     *
     * @phpstan-return SassMap
     *
     * @phpstan-param non-empty-array<Number|array<mixed>> $keys
     * @phpstan-param callable(Number|array<mixed>): (Number|array<mixed>) $modify
     */
    private function modifyNestedMap(array $map, array $keys, callable $modify, $addNesting)
    {
        $key = array_shift($keys);

        $nestedValueIndex = $this->mapGetEntryIndex($map, $key);

        if ($keys === []) {
            if ($nestedValueIndex !== null) {
                $map[2][$nestedValueIndex] = $modify($map[2][$nestedValueIndex]);
            } else {
                $map[1][] = $key;
                $map[2][] = $modify(Compiler::$null);
            }

            /** @var SassMap $map */
            return $map;
        }

        $nestedMap = $nestedValueIndex !== null ? $this->compiler->tryMap($map[2][$nestedValueIndex]) : null;

        if ($nestedMap === null && !$addNesting) {
            /** @var SassMap $map */
            return $map;
        }

        if ($nestedMap === null) {
            $nestedMap = Compiler::$emptyMap;
        }

        $newNestedMap = $this->modifyNestedMap($nestedMap, $keys, $modify, $addNesting);

        if ($nestedValueIndex !== null) {
            $map[2][$nestedValueIndex] = $newNestedMap;
        } else {
            $map[1][] = $key;
            $map[2][] = $newNestedMap;
        }

        /** @var SassMap $map */
        return $map;
    }

    /**
     * Merges 2 Sass maps together
     *
     * @param array<mixed> $map1
     * @param array<mixed> $map2
     *
     * @return array
     *
     * @phpstan-return SassMap
     */
    private function mergeMaps(array $map1, array $map2)
    {
        foreach ($map2[1] as $i2 => $key2) {
            $map1EntryIndex = $this->mapGetEntryIndex($map1, $key2);

            if ($map1EntryIndex !== null) {
                $map1[2][$map1EntryIndex] = $map2[2][$i2];
                continue;
            }

            $map1[1][] = $key2;
            $map1[2][] = $map2[2][$i2];
        }

        /** @var SassMap $map1 */
        return $map1;
    }
}
