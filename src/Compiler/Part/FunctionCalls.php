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

namespace Shyim\ScssPhp\Compiler\Part;

use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\Block\EachBlock;
use Shyim\ScssPhp\Block\ElseBlock;
use Shyim\ScssPhp\Block\ElseifBlock;
use Shyim\ScssPhp\Block\ForBlock;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Block\WhileBlock;
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Parser;
use Shyim\ScssPhp\SassModule\MathModule;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * Calling functions and mixins: finding them, giving the arguments to the parameters, remembering the results of the functions without side effect.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait FunctionCalls
{
    /**
     * Function caller
     *
     * @param string|array<mixed> $functionReference
     * @param array<int, array<mixed>>        $argValues
     *
     * @return array<mixed>|Number
     */
    private function fncall($functionReference, $argValues)
    {
        // a string means this is a static hard reference coming from the parsing
        if (\is_string($functionReference)) {
            $name = $functionReference;

            // Direct fast paths for the hottest global built-in functions in
            // interpreted mode (`map-get`, `map-has-key`, `if`, `type-of`),
            // avoiding getFunctionReference(), callNativeFunction(), and argument sorting.
            if (! $this->usesModules && ! $this->warnGlobalBuiltIn) {
                if (
                    $name === 'map-get'
                    && ! isset($this->definedFunctions['map_get']) && ! isset($this->userFunctions['map_get'])
                    && \count($argValues) === 2 && isset($argValues[0][1], $argValues[1][1])
                    && empty($argValues[0][0]) && empty($argValues[1][0])
                    && empty($argValues[0][2]) && empty($argValues[1][2])
                ) {
                    $map = $this->reduce($argValues[0][1]);
                    $key = $this->reduce($argValues[1][1]);

                    if ($key instanceof Number && $key->getSlash() !== null) {
                        $key = $this->withoutSlash($key, $argValues[1][1]);
                    }

                    if (\is_array($map) && $map[0] === Type::T_MAP) {
                        return $this->mapFunctions->mapGetFast($map, $key);
                    }

                    if ($map instanceof Number && $map->getSlash() !== null) {
                        $map = $this->withoutSlash($map, $argValues[0][1]);
                    }

                    $this->globalBuiltInCall = true;

                    return $this->mapFunctions->libMapGet([$map, $key, static::$emptyArgumentList]);
                }

                if (
                    $name === 'map-has-key'
                    && ! isset($this->definedFunctions['map_has_key']) && ! isset($this->userFunctions['map_has_key'])
                    && \count($argValues) === 2 && isset($argValues[0][1], $argValues[1][1])
                    && empty($argValues[0][0]) && empty($argValues[1][0])
                    && empty($argValues[0][2]) && empty($argValues[1][2])
                ) {
                    $map = $this->reduce($argValues[0][1]);
                    $key = $this->reduce($argValues[1][1]);

                    if ($key instanceof Number && $key->getSlash() !== null) {
                        $key = $this->withoutSlash($key, $argValues[1][1]);
                    }

                    if (\is_array($map) && $map[0] === Type::T_MAP) {
                        return $this->mapFunctions->mapHasKeyFast($map, $key);
                    }

                    if ($map instanceof Number && $map->getSlash() !== null) {
                        $map = $this->withoutSlash($map, $argValues[0][1]);
                    }

                    $this->globalBuiltInCall = true;

                    return $this->mapFunctions->libMapHasKey([$map, $key, static::$emptyArgumentList]);
                }

                if (
                    $name === 'if'
                    && ! isset($this->definedFunctions['if']) && ! isset($this->userFunctions['if'])
                    && \count($argValues) === 3 && isset($argValues[0][1], $argValues[1][1], $argValues[2][1])
                    && empty($argValues[0][0]) && empty($argValues[1][0]) && empty($argValues[2][0])
                    && empty($argValues[0][2]) && empty($argValues[1][2]) && empty($argValues[2][2])
                ) {
                    $condition = $this->reduce($argValues[0][1], true);
                    $chosen = $condition === static::$false || $condition === static::$null
                        ? $argValues[2][1]
                        : $argValues[1][1];
                    $res = $this->reduce($chosen);

                    return $res instanceof Number && $res->getSlash() !== null
                        ? $this->withoutSlash($res, $chosen)
                        : $res;
                }

                if (
                    $name === 'type-of'
                    && ! isset($this->definedFunctions['type_of']) && ! isset($this->userFunctions['type_of'])
                    && \count($argValues) === 1 && isset($argValues[0][1])
                    && empty($argValues[0][0]) && empty($argValues[0][2])
                ) {
                    $val = $this->reduce($argValues[0][1]);

                    if ($val instanceof Number && $val->getSlash() !== null) {
                        $val = $this->withoutSlash($val, $argValues[0][1]);
                    }

                    return [Type::T_KEYWORD, $this->getTypeOf($val)];
                }
            }

            $functionReference = $this->getFunctionReference($name);
            if ($functionReference === static::$null || $functionReference[0] !== Type::T_FUNCTION_REFERENCE) {
                $functionReference = [Type::T_FUNCTION, $name, [Type::T_LIST, ',', []]];
            }
        }

        // a function type means we just want a plain css function call
        if ($functionReference[0] === Type::T_FUNCTION) {
            // for CSS functions, simply flatten the arguments into a list
            $listArgs = [];

            foreach ((array) $argValues as $arg) {
                if (! \array_key_exists(1, $arg)) {
                    // trailing comma
                    continue;
                }

                if (! empty($arg[0]) && empty($functionReference[3])) {
                    throw $this->error("Plain CSS functions don't support keyword arguments.");
                }

                $value = $this->reduce($arg[1]);

                if (empty($arg[2])) {
                    $listArgs[] = $value;
                    continue;
                }

                // the items of a list followed by `...` are the arguments
                if (! $value instanceof Number && $value[0] === Type::T_MAP) {
                    if ($value[1]) {
                        throw $this->error("Plain CSS functions don't support keyword arguments.");
                    }
                } elseif (! $value instanceof Number && $value[0] === Type::T_LIST) {
                    if (isset($value[3]) && \is_array($value[3]) && $value[3]) {
                        throw $this->error("Plain CSS functions don't support keyword arguments.");
                    }

                    foreach ($value[2] as $item) {
                        $listArgs[] = $item;
                    }
                } else {
                    $listArgs[] = $value;
                }
            }

            return [Type::T_FUNCTION, $functionReference[1], [Type::T_LIST, ',', $listArgs], true];
        }

        if ($functionReference === static::$null || $functionReference[0] !== Type::T_FUNCTION_REFERENCE) {
            return static::$defaultValue;
        }


        switch ($functionReference[1]) {
            // SCSS @function
            case 'scss':
                return $this->callScssFunction($functionReference[3], $argValues);

            case 'user':
            case 'native':
                // native PHP functions
                list(, , $name, $fn, $prototype) = $functionReference;

                if ($functionReference[1] === 'native') {
                    $name = $functionReference['lower'] ?? strtolower($name);
                }

                if (
                    $name === 'if' && \is_array($fn) && $fn[1] === 'libIf'
                    && \count($argValues) === 3 && isset($argValues[0][1], $argValues[1][1], $argValues[2][1])
                    && empty($argValues[0][0]) && empty($argValues[1][0]) && empty($argValues[2][0])
                    && empty($argValues[0][2]) && empty($argValues[1][2]) && empty($argValues[2][2])
                ) {
                    // `if()` with its three arguments, by far the most called function of
                    // many stylesheets: only the chosen argument is evaluated
                    $condition = $this->reduce($argValues[0][1], true);
                    $chosen = $condition === static::$false || $condition === static::$null
                        ? $argValues[2][1]
                        : $argValues[1][1];
                    $res = $this->reduce($chosen);

                    return $res instanceof Number && $res->getSlash() !== null
                        ? $this->withoutSlash($res, $chosen)
                        : $res;
                }

                // special cases of css valid functions min/max
                if (($name === 'min' || $name === 'max') && \count($argValues) >= 1) {
                    $hasSplat = false;

                    foreach ($argValues as $argValue) {
                        if (! empty($argValue[2])) {
                            // `min($list...)` can only be the Sass function
                            $hasSplat = true;
                        }
                    }

                    if (! $hasSplat) {
                        $cssFunction = $this->cssValidArg(
                            [Type::T_FUNCTION_CALL, $name, $argValues],
                            ['min', 'max', 'calc', 'env', 'var']
                        );
                        if ($cssFunction !== false) {
                            return $cssFunction;
                        }
                    }
                }
                $returnValue = $this->callNativeFunction(
                    $name,
                    $fn,
                    $prototype,
                    $argValues,
                    $functionReference['global'] ?? null,
                    $functionReference['parsed'] ?? null
                );

                if (! isset($returnValue)) {
                    // a native function leaving the call as it is, with the values of its arguments
                    return $this->fncall([Type::T_FUNCTION, $name, [Type::T_LIST, ',', []], 'native'], $argValues);
                }

                return $returnValue;

            case 'module':
                // built-in `sass:*` module member
                list(, , $qualifiedName, $moduleName, $prototype) = $functionReference;
                $member = substr($qualifiedName, strpos($qualifiedName, '.') + 1);

                $fn = function ($sorted) use ($moduleName, $member) {
                    return $this->callModuleFunction($moduleName, $member, $sorted);
                };

                $returnValue = $this->callNativeFunction($qualifiedName, $fn, $prototype, $argValues);

                if (! isset($returnValue)) {
                    return static::$defaultValue;
                }

                return $returnValue;

            default:
                return static::$defaultValue;
        }
    }

    /**
     * @param array<mixed>|Number $arg
     * @param string[]            $allowed_function
     * @param bool                $inFunction
     *
     * @return array<mixed>|Number|false
     */
    private function cssValidArg($arg, $allowed_function = [], $inFunction = false)
    {
        if ($arg instanceof Number) {
            return $this->stringifyFncallArgs($arg);
        }

        switch ($arg[0]) {
            case Type::T_INTERPOLATE:
                return [Type::T_KEYWORD, $this->CompileValue($arg)];

            case Type::T_FUNCTION:
                if (! \in_array($arg[1], $allowed_function)) {
                    return false;
                }
                if ($arg[2][0] === Type::T_LIST) {
                    foreach ($arg[2][2] as $k => $subarg) {
                        $arg[2][2][$k] = $this->cssValidArg($subarg, $allowed_function, $arg[1]);
                        if ($arg[2][2][$k] === false) {
                            return false;
                        }
                    }
                }
                return $arg;

            case Type::T_FUNCTION_CALL:
                if (! \in_array($arg[1], $allowed_function)) {
                    return false;
                }
                $cssArgs = [];
                foreach ($arg[2] as $argValue) {
                    if ($argValue === static::$null) {
                        return false;
                    }
                    $cssArg = $this->cssValidArg($argValue[1], $allowed_function, $arg[1]);
                    if (empty($argValue[0]) && $cssArg !== false) {
                        $cssArgs[] = [$argValue[0], $cssArg];
                    } else {
                        return false;
                    }
                }

                return $this->fncall([Type::T_FUNCTION, $arg[1], [Type::T_LIST, ',', []]], $cssArgs);

            case Type::T_STRING:
            case Type::T_KEYWORD:
                if (!$inFunction or !\in_array($inFunction, ['calc', 'env', 'var'])) {
                    return false;
                }
                return $this->stringifyFncallArgs($arg);

            case Type::T_LIST:
                if (!$inFunction) {
                    return false;
                }
                if (empty($arg['enclosing']) and $arg[1] === '') {
                    foreach ($arg[2] as $k => $subarg) {
                        $arg[2][$k] = $this->cssValidArg($subarg, $allowed_function, $inFunction);
                        if ($arg[2][$k] === false) {
                            return false;
                        }
                    }
                    $arg[0] = Type::T_STRING;
                    return $arg;
                }
                return false;

            case Type::T_EXPRESSION:
                if (! \in_array($arg[1], ['+', '-', '/', '*'])) {
                    return false;
                }
                $arg[2] = $this->cssValidArg($arg[2], $allowed_function, $inFunction);
                $arg[3] = $this->cssValidArg($arg[3], $allowed_function, $inFunction);
                if ($arg[2] === false || $arg[3] === false) {
                    return false;
                }
                return $this->expToString($arg, true);

            case Type::T_VARIABLE:
            case Type::T_SELF:
            default:
                return false;
        }
    }

    /**
     * @internal
     *
     * Reformat fncall arguments to proper css function output
     *
     * @param array<mixed>|Number $arg
     *
     * @return array<mixed>|Number
     */
    public function stringifyFncallArgs($arg)
    {
        if ($arg instanceof Number) {
            return $arg;
        }

        switch ($arg[0]) {
            case Type::T_LIST:
                foreach ($arg[2] as $k => $v) {
                    $arg[2][$k] = $this->stringifyFncallArgs($v);
                }
                break;

            case Type::T_EXPRESSION:
                if ($arg[1] === '/') {
                    $arg[2] = $this->stringifyFncallArgs($arg[2]);
                    $arg[3] = $this->stringifyFncallArgs($arg[3]);
                    $arg[5] = $arg[6] = false; // no space around /
                    $arg = $this->expToString($arg);
                }
                break;

            case Type::T_FUNCTION_CALL:
                $name = strtolower($arg[1]);

                if (\in_array($name, ['max', 'min', 'calc'])) {
                    $args = $arg[2];
                    $arg = $this->fncall([Type::T_FUNCTION, $name, [Type::T_LIST, ',', []]], $args);
                }
                break;
        }

        return $arg;
    }

    /**
     * Find a function reference
     * @param string $name
     * @param bool $safeCopy
     * @return array<mixed>
     */
    private function getFunctionReference($name, $safeCopy = false)
    {
        // Namespaced module member, e.g. `math.div`.
        if (strpos($name, '.') !== false) {
            list($namespace, $member) = explode('.', $name, 2);

            return $this->getModuleFunctionReference($namespace, $member);
        }

        if (isset($name[1]) && $name[0] === '-' && $name[1] === '-') {
            // the name of a function of CSS, which no function of Sass has
            return static::$null;
        }

        $normalizedName = self::$normalizedNames[$name]
            ?? (self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);

        // SCSS @function
        // Looking for a function which was never defined means going through the
        // whole chain of scopes, for each call of a built-in function.
        if (
            (isset($this->definedFunctions[$normalizedName]) || $this->usesModules)
            && $func = $this->get(static::$namespaces['function'] . $name, false)
        ) {
            if (\is_array($func)) {
                // function of a built-in module loaded without namespace
                return $func;
            }

            if ($safeCopy) {
                $func = clone $func;
            }

            return [Type::T_FUNCTION_REFERENCE, 'scss', $name, $func];
        }

        if (isset($this->userFunctions[$normalizedName])) {
            list($f, $prototype) = $this->userFunctions[$normalizedName];

            return [Type::T_FUNCTION_REFERENCE, 'user', $name, $f, $prototype];
        }

        if ($this->isRemovedGlobalFunction($normalizedName)) {
            return static::$null;
        }

        if (isset($this->builtinFunctionRefs[$name])) {
            return $this->builtinFunctionRefs[$name];
        }

        if (!isset(self::$builtinFunctions[$name])) {
            $method = self::nativeFunctionMethod($normalizedName);
            if ($method === null) {
                return static::$null;
            }

            [$property, $libName] = $method;
            $owner = $property === null ? $this : $this->$property;
            self::$builtinFunctions[$name] = [$libName, self::builtinPrototype($owner, $libName), $property];
        }

        [$libName, $prototype, $property] = self::$builtinFunctions[$name];

        if ($libName === 'libRandom' && $this->sassVersion === SassVersion::V1) {
            // Before Sass 2.1, random() only had the Sass function and no
            // plain-CSS overload.
            $prototype = ['limit:null'];
        }

        $reference = [
            Type::T_FUNCTION_REFERENCE,
            'native',
            $name,
            [$property === null ? $this : $this->$property, $libName],
            $prototype,
            'lower' => strtolower($name),
        ];

        if (isset(self::GLOBAL_BUILTIN_MODULES[$libName])) {
            $reference['global'] = self::GLOBAL_BUILTIN_MODULES[$libName];
        }

        if (\is_array($prototype) && ! \is_array(reset($prototype))) {
            $reference['parsed'] = $this->parseFunctionPrototype($prototype);
        }

        return $this->builtinFunctionRefs[$name] = $reference;
    }

    /**
     * Call SCSS @function
     *
     * @param CallableBlock|null $func
     * @param array<int, array<mixed>>              $argValues
     *
     * @return array<mixed>|Number
     */
    private function callScssFunction($func, $argValues)
    {
        if (! $func) {
            return static::$defaultValue;
        }
        $name = $func->name;

        $callEnv = $this->pushEnv();

        $callingModuleScope = $this->moduleScope;

        if ($func->moduleScope !== $callingModuleScope && $func->moduleScope !== null) {
            $this->pendingCallee = [$func, 'function'];
        }

        // set the args
        if (isset($func->args)) {
            $this->calleeFrame = 'function ' . $name;
            $this->applyArguments($func->args, $argValues);
            $this->calleeFrame = null;
        }

        if ($this->pendingCallee !== null) {
            $this->enterCalleeScope();
        }

        $callEnv->marker = 'function';

        if (! empty($func->parentEnv)) {
            $callEnv->declarationScopeParent = $func->parentEnv;
        } else {
            throw $this->error("@function $name() without parentEnv");
        }

        // Stylesheets tend to call the same helper functions over and over with
        // the same arguments (unit conversions, the `divide()` polyfills, color
        // contrast computations...). The result of a function that has no side
        // effect and depends on nothing but its arguments is computed only once.
        $memoId = null;
        $memoKey = null;

        if ($this->memoizeFunctions && $func instanceof CallableBlock) {
            $memoId = spl_object_id($func);

            if ($this->functionMemoState[$memoId] ?? $this->initFunctionMemoization($func, $memoId)) {
                try {
                    // at this point, the scope contains nothing but the arguments
                    $memoKey = self::fastMemoKey($callEnv->store);

                    if ($memoKey === null && (! $this->hasFunctionReferences || self::isSerializableValue($callEnv->store))) {
                        $memoKey = 'Z' . serialize($callEnv->store);
                    }

                    if ($memoKey !== null && $this->functionMemoGlobals[$memoId] !== []) {
                        $memoKey = $this->appendGlobalsToMemoKey($memoKey, $this->functionMemoGlobals[$memoId]);
                    }
                } catch (\Throwable $e) {
                    $memoKey = null;
                }

                if ($memoKey !== null && isset($this->functionMemo[$memoId][$memoKey])) {
                    list($ret, $this->sourceIndex, $this->sourceLine, $this->sourceColumn) = $this->functionMemo[$memoId][$memoKey];
                    $this->functionMemoState[$memoId] = 2;
                    $this->popEnv();

                    if ($this->moduleScope !== $callingModuleScope && $callingModuleScope !== null) {
                        $this->moduleScope = $callingModuleScope;
                        $this->rootEnv = $callingModuleScope->rootEnv;
                    }

                    return $ret;
                }
            }
        }

        $loggedMessages = $this->loggedMessages;

        $body = $func instanceof CallableBlock && $this->generateFunctionCode !== false
            && ($func->compiled !== null ? $func->compiled !== false : $this->generateFunctionCode)
            ? $this->generatedBody($func)
            : null;

        if ($body !== null) {
            // the frame compileChildren() adds for the statements of the function
            $this->generatedCodeCalls[0]++;
            $this->pushCallStack($callEnv->marker . ' ' . $name);
            $ret = $body($callEnv->store);
            array_pop($this->callStack);
        } else {
            // throw away lines and children
            $tmp = new OutputBlock();
            $tmp->lines    = [];
            $tmp->children = [];

            $this->generatedCodeCalls[1]++;
            $ret = $this->compileChildren($func->children, $tmp, $callEnv->marker . ' ' . $name);
        }

        $this->popEnv();

        if ($this->moduleScope !== $callingModuleScope && $callingModuleScope !== null) {
            $this->moduleScope = $callingModuleScope;
            $this->rootEnv = $callingModuleScope->rootEnv;
        }

        if (! isset($ret)) {
            $ret = static::$defaultValue;
        }

        if (
            $memoKey !== null
            && $loggedMessages === $this->loggedMessages
            && ! empty($this->functionMemoState[$memoId])
            && \strlen($memoKey) <= self::FUNCTION_MEMO_MAX_KEY_LENGTH
        ) {
            $size = $this->functionMemoSize[$memoId] ?? 0;

            if ($size >= self::FUNCTION_MEMO_PROBATION && $this->functionMemoState[$memoId] === 1) {
                // never called twice with the same arguments so far: give up on it
                $this->functionMemoState[$memoId] = 0;
                unset($this->functionMemo[$memoId], $this->functionMemoSize[$memoId]);
            } elseif ($size < self::FUNCTION_MEMO_MAX_ENTRIES) {
                // The position of the last evaluated statement is part of the observable
                // state of the compiler (it is used for the source map), so it is restored
                // along with the result.
                $this->functionMemo[$memoId][$memoKey] = [$ret, $this->sourceIndex, $this->sourceLine, $this->sourceColumn];
                $this->functionMemoSize[$memoId] = $size + 1;
            }
        }

        return $ret;
    }

    /**
     * Fast canonical memoization key for argument stores holding only simple
     * values (Numbers, keywords, null, single-part strings, plain RGB(A) colors),
     * avoiding serialize() and Number::__serialize(). Returns null to fall back
     * to serialize() for lists, maps or other complex values.
     *
     * @param array<string, mixed> $store
     *
     * @return string|null
     */
    private static function fastMemoKey(array $store)
    {
        $key = 'F';

        foreach ($store as $name => $val) {
            $part = self::fastMemoVal($val, 0);

            if ($part === null) {
                return null;
            }

            $key .= "\x00" . $name . "\x01" . $part;
        }

        return $key;
    }

    /**
     * Canonical memoization fragment for a single Sass value.
     *
     * @param mixed $val
     * @param int   $depth
     *
     * @return string|null
     */
    private static function fastMemoVal($val, $depth)
    {
        if ($val instanceof Number) {
            if ($val->getSlash() !== null) {
                return null;
            }

            $dim = $val->getNumericDimension();

            if (\is_int($dim)) {
                if ($dim < -9007199254740992 || $dim > 9007199254740992) {
                    return null;
                }

                $dim = (float) $dim;
            }

            $num = $val->getNumeratorUnits();
            $den = $val->getDenominatorUnits();
            $out = 'N' . pack('E', $dim);

            if ($num !== []) {
                $out .= \count($num) === 1 ? $num[0] : implode('*', $num);
            }

            if ($den !== []) {
                $out .= '/' . (\count($den) === 1 ? $den[0] : implode('*', $den));
            }

            return $out;
        }

        if (! \is_array($val) || ! isset($val[0])) {
            return null;
        }

        $t = $val[0];

        if ($t === Type::T_KEYWORD && \count($val) === 2 && \is_string($val[1])) {
            return 'K' . $val[1];
        }

        if ($t === Type::T_NULL && \count($val) === 1) {
            return 'U';
        }

        if ($t === Type::T_STRING && \count($val) === 3 && \is_string($val[1])) {
            $parts = $val[2];
            $c = \count($parts);

            if ($c === 0) {
                return 'S' . $val[1] . "\x02";
            }

            if ($c === 1 && \is_string($parts[0])) {
                return 'S' . $val[1] . "\x02" . $parts[0];
            }

            return null;
        }

        if (
            $t === Type::T_COLOR && ! isset($val['space']) && ! isset($val['format'])
            && (\count($val) === 4 || (\count($val) === 5 && \array_key_exists(4, $val)))
        ) {
            return 'C'
                . (\is_int($val[1]) || \is_float($val[1]) ? pack('E', (float) $val[1]) : 'n')
                . (\is_int($val[2]) || \is_float($val[2]) ? pack('E', (float) $val[2]) : 'n')
                . (\is_int($val[3]) || \is_float($val[3]) ? pack('E', (float) $val[3]) : 'n')
                . (\array_key_exists(4, $val)
                    ? (\is_int($val[4]) || \is_float($val[4]) ? pack('E', (float) $val[4]) : 'n')
                    : '1');
        }

        if (
            $t === Type::T_LIST && $depth < 2 && ! isset($val[3]) && \is_string($val[1])
            && \is_array($val[2]) && \count($val[2]) <= 16
        ) {
            $enc = $val['enclosing'] ?? '';

            if (\count($val) !== (isset($val['enclosing']) ? 4 : 3) || ! \is_string($enc)) {
                return null;
            }

            $out = 'L' . $val[1] . "\x02" . $enc . "\x02" . \count($val[2]);

            foreach ($val[2] as $item) {
                $part = self::fastMemoVal($item, $depth + 1);

                if ($part === null) {
                    return null;
                }

                $out .= "\x03" . \strlen($part) . ':' . $part;
            }

            return $out;
        }

        return null;
    }

    /**
     * Check that a value contains nothing but plain Sass values, as opposed to
     * references to functions (which embed the compiler or a whole scope).
     *
     * @param array<mixed> $value
     *
     * @return bool
     */
    private static function isSerializableValue(array $value)
    {
        foreach ($value as $item) {
            if (\is_array($item)) {
                if (! self::isSerializableValue($item)) {
                    return false;
                }
            } elseif (\is_object($item) && ! $item instanceof Number) {
                return false;
            }
        }

        return true;
    }

    /**
     * Forget everything known about the memoization of functions.
     *
     * This must be called whenever the function a name resolves to may change.
     *
     * @return void
     */
    private function resetFunctionMemoization()
    {
        $this->memoAnalysisPending = null;

        if ($this->functionMemoState !== []) {
            $this->functionMemoState = [];
            $this->functionMemoBlocks = [];
            $this->functionMemo = [];
            $this->functionMemoSize = [];
            $this->functionMemoGlobals = [];
            $this->functionMemoCallees = [];
            $this->serializedGlobals = [];
            $this->globalValueIds = [];
        }
    }

    /**
     * Forget what is known about the functions affected by the (re)definition
     * of a function.
     *
     * @param string $name
     *
     * @return void
     */
    private function invalidateFunctionMemoization($name)
    {
        $name = $this->normalizeName($name);

        foreach ($this->functionMemoBlocks as $id => $block) {
            // Functions that are not memoizable are analyzed again as well: the
            // reason may have been a call to the function being defined.
            if (
                $this->functionMemoState[$id] === 0
                || isset($this->functionMemoCallees[$id][$name])
                || $this->normalizeName($block->name) === $name
            ) {
                unset(
                    $this->functionMemoState[$id],
                    $this->functionMemoBlocks[$id],
                    $this->functionMemo[$id],
                    $this->functionMemoSize[$id],
                    $this->functionMemoGlobals[$id],
                    $this->functionMemoCallees[$id]
                );
            }
        }
    }

    /**
     * Complete a memoization key with the current value of global variables.
     *
     * @param string       $key
     * @param list<string> $names normalized variable names
     *
     * @return string|null null when one of the values cannot be part of a key
     */
    private function appendGlobalsToMemoKey($key, array $names)
    {
        $store = $this->rootEnv->store;
        // each module has its own global variables
        $cachePrefix = $this->usesModules ? spl_object_id($this->rootEnv) . ':' : '';

        foreach ($names as $name) {
            if (! isset($store[$name])) {
                // undefined
                $key .= "\0-";
                continue;
            }

            $value = $store[$name];
            $name = $cachePrefix . $name;

            // Global variables rarely change, and comparing a value to itself is
            // immediate, while serializing a big map on each call is not.
            if (isset($this->serializedGlobals[$name]) && $this->serializedGlobals[$name][0] === $value) {
                $key .= $this->serializedGlobals[$name][1];
                continue;
            }

            if ($this->hasFunctionReferences && \is_array($value) && ! self::isSerializableValue($value)) {
                return null;
            }

            $serialized = serialize($value);
            $id = $this->globalValueIds[$serialized] ?? ($this->globalValueIds[$serialized] = \count($this->globalValueIds));
            $part = "\0" . $id;
            $this->serializedGlobals[$name] = [$value, $part];
            $key .= $part;
        }

        return $key;
    }

    /**
     * Decide whether the results of a function can be memoized.
     *
     * @param CallableBlock $func
     * @param int           $id
     *
     * @return int the memoization state of the function
     */
    private function initFunctionMemoization(CallableBlock $func, $id)
    {
        $scope = $func->moduleScope;

        if ($scope !== null && ($scope->globalModules !== [] || $scope->importedModules !== [] || $scope->parent !== null)) {
            // the names which are not defined by the stylesheet can come from other modules
            $this->functionMemoBlocks[$id] = $func;

            return $this->functionMemoState[$id] = 0;
        }

        $isRoot = $this->memoAnalysisPending === null;

        if ($isRoot) {
            $this->memoAnalysisPending = [];
            $this->memoAnalysisIsCyclic = false;
            $this->memoAnalysisHasFailure = false;
        }

        // -1 while being analyzed, to detect (mutually) recursive functions
        $this->functionMemoState[$id] = -1;
        $this->functionMemoBlocks[$id] = $func;

        // Arguments (including the default values) are evaluated before the
        // memoized result is looked up, and are all part of the memoization key.
        $defined = [];

        foreach ((array) $func->args as $arg) {
            $defined[$this->normalizeName($arg[0])] = true;
        }

        $uses = ['variables' => [], 'functions' => []];

        if ($this->arePureStatements($func->children, $defined, $uses)) {
            $this->functionMemoState[$id] = 1;
            $this->functionMemoGlobals[$id] = array_keys($uses['variables']);
            $this->functionMemoCallees[$id] = $uses['functions'];
            $this->memoAnalysisPending[] = $id;
        } else {
            // Recursive calls are assumed to be fine, so a failure is always definitive.
            $this->functionMemoState[$id] = 0;
            $this->memoAnalysisHasFailure = true;
        }

        if ($isRoot) {
            $pending = $this->memoAnalysisPending;
            $this->memoAnalysisPending = null;

            if ($this->memoAnalysisIsCyclic) {
                if ($this->memoAnalysisHasFailure) {
                    // Some of the functions found to be memoizable may have relied on a
                    // recursive call to a function that was rejected afterwards. They
                    // get analyzed again, on their own, the next time they are called.
                    foreach ($pending as $pendingId) {
                        unset(
                            $this->functionMemoState[$pendingId],
                            $this->functionMemoBlocks[$pendingId],
                            $this->functionMemoGlobals[$pendingId],
                            $this->functionMemoCallees[$pendingId]
                        );
                    }
                } else {
                    // What a function being analyzed depends on was not known yet when a
                    // recursive call to it was met. All the functions analyzed together
                    // are given the same (complete) dependencies instead.
                    $globals = [];
                    $callees = [];

                    foreach ($pending as $pendingId) {
                        $globals += array_fill_keys($this->functionMemoGlobals[$pendingId], true);
                        $callees += $this->functionMemoCallees[$pendingId];
                    }

                    $globals = array_keys($globals);

                    foreach ($pending as $pendingId) {
                        $this->functionMemoGlobals[$pendingId] = $globals;
                        $this->functionMemoCallees[$pendingId] = $callees;
                    }
                }
            }
        }

        return $this->functionMemoState[$id] ?? 0;
    }

    /**
     * Check whether statements of a function body are free of side effects and
     * depend on nothing but the given variables.
     *
     * The analysis is conservative: anything that is not known to be safe makes
     * the function not memoizable.
     *
     * @param array<mixed>        $stms
     * @param array<string, true> $defined variables known to be local at this point; variables assigned
     *                                     by the statements are added to it
     * @param array               $uses    collects the global variables that may be read and the functions
     *                                     that may be called
     *
     * @phpstan-param array{variables: array<string, true>, functions: array<string, true>} $uses
     *
     * @return bool
     */
    private function arePureStatements($stms, array &$defined, array &$uses)
    {
        foreach ($stms as $stm) {
            switch ($stm[0]) {
                case Type::T_ASSIGN:
                    // only plain variable assignments, without `!global` or `!default`
                    if (
                        $stm[1][0] !== Type::T_VARIABLE
                        || ! \is_string($stm[1][1])
                        || ! empty($stm[3])
                        || ! $this->isPureExpression($stm[2], $defined, $uses)
                    ) {
                        return false;
                    }

                    $defined[$this->normalizeName($stm[1][1])] = true;
                    break;

                case Type::T_RETURN:
                case Type::T_ERROR:
                case Type::T_WARN:
                case Type::T_DEBUG:
                    // a call that actually logs a message does not get memoized
                    if (! $this->isPureExpression($stm[1], $defined, $uses)) {
                        return false;
                    }
                    break;

                case Type::T_IF:
                    $if = $stm[1];

                    if (! $if instanceof IfBlock || ! $this->isPureExpression($if->cond, $defined, $uses)) {
                        return false;
                    }

                    // Variables assigned in a nested block are not known to be
                    // assigned once that block is left, hence the copies.
                    $scope = $defined;

                    if (! $this->arePureStatements($if->children, $scope, $uses)) {
                        return false;
                    }

                    foreach ($if->cases as $case) {
                        if ($case instanceof ElseifBlock) {
                            if (! $this->isPureExpression($case->cond, $defined, $uses)) {
                                return false;
                            }
                        } elseif (! $case instanceof ElseBlock) {
                            return false;
                        }

                        $scope = $defined;

                        if (! $this->arePureStatements($case->children, $scope, $uses)) {
                            return false;
                        }
                    }
                    break;

                case Type::T_WHILE:
                    $while = $stm[1];

                    if (! $while instanceof WhileBlock || ! $this->isPureExpression($while->cond, $defined, $uses)) {
                        return false;
                    }

                    $scope = $defined;

                    if (! $this->arePureStatements($while->children, $scope, $uses)) {
                        return false;
                    }
                    break;

                case Type::T_FOR:
                    $for = $stm[1];

                    if (
                        ! $for instanceof ForBlock
                        || ! $this->isPureExpression($for->start, $defined, $uses)
                        || ! $this->isPureExpression($for->end, $defined, $uses)
                    ) {
                        return false;
                    }

                    $scope = $defined;
                    $scope[$this->normalizeName($for->var)] = true;

                    if (! $this->arePureStatements($for->children, $scope, $uses)) {
                        return false;
                    }
                    break;

                case Type::T_EACH:
                    $each = $stm[1];

                    if (! $each instanceof EachBlock || ! $this->isPureExpression($each->list, $defined, $uses)) {
                        return false;
                    }

                    $scope = $defined;

                    foreach ($each->vars as $var) {
                        $scope[$this->normalizeName($var)] = true;
                    }

                    if (! $this->arePureStatements($each->children, $scope, $uses)) {
                        return false;
                    }
                    break;

                default:
                    // comments, nested definitions...
                    return false;
            }
        }

        return true;
    }

    /**
     * Check whether evaluating an expression has no side effect and depends on
     * nothing but the given variables.
     *
     * @param mixed               $value
     * @param array<string, true> $defined variables known to be local
     * @param array               $uses    collects the global variables that may be read and the functions
     *                                     that may be called
     *
     * @phpstan-param array{variables: array<string, true>, functions: array<string, true>} $uses
     *
     * @return bool
     */
    private function isPureExpression($value, array $defined, array &$uses)
    {
        if ($value instanceof Number) {
            return true;
        }

        if (! \is_array($value)) {
            // raw string parts
            return \is_scalar($value) || $value === null;
        }

        if (! isset($value[0])) {
            return false;
        }

        switch ($value[0]) {
            case Type::T_KEYWORD:
            case Type::T_COLOR:
            case Type::T_NULL:
                return true;

            case Type::T_VARIABLE:
                if (! \is_string($value[1]) || strpos($value[1], '.') !== false) {
                    return false;
                }

                $name = $this->normalizeName($value[1]);

                if (! isset($defined[$name])) {
                    // Not known to be local at this point: it may be read from the
                    // global scope (the scope of a function is the one of its definition).
                    $uses['variables'][$name] = true;
                }

                return true;

            case Type::T_EXPRESSION:
                return $this->isPureExpression($value[2], $defined, $uses) && $this->isPureExpression($value[3], $defined, $uses);

            case Type::T_UNARY:
                return $this->isPureExpression($value[2], $defined, $uses);

            case Type::T_INTERPOLATE:
                return $this->isPureExpression($value[1], $defined, $uses);

            case Type::T_LIST:
                if (! \is_array($value[2]) || ! empty($value[3])) {
                    return false;
                }

                foreach ($value[2] as $item) {
                    if (! $this->isPureExpression($item, $defined, $uses)) {
                        return false;
                    }
                }

                return true;

            case Type::T_MAP:
                foreach ($value[1] as $item) {
                    if (! $this->isPureExpression($item, $defined, $uses)) {
                        return false;
                    }
                }

                foreach ($value[2] as $item) {
                    if (! $this->isPureExpression($item, $defined, $uses)) {
                        return false;
                    }
                }

                return true;

            case Type::T_STRING:
                if (! \is_array($value[2])) {
                    return false;
                }

                foreach ($value[2] as $item) {
                    if (! $this->isPureExpression($item, $defined, $uses)) {
                        return false;
                    }
                }

                return true;

            case Type::T_FUNCTION_CALL:
                if (! \is_string($value[1]) || ! \is_array($value[2])) {
                    return false;
                }

                foreach ($value[2] as $arg) {
                    if ($arg === static::$null) {
                        // trailing comma
                        continue;
                    }

                    if (! \is_array($arg) || ! \array_key_exists(1, $arg) || ! $this->isPureExpression($arg[1], $defined, $uses)) {
                        return false;
                    }
                }

                return $this->isPureFunctionName($value[1], $uses);

            case Type::T_CALCULATION:
                // a calculation computes with its arguments, unless the stylesheet
                // defines a function with its name
                foreach ($value[2] as $argument) {
                    if (! $this->isPureExpression($argument, $defined, $uses)) {
                        return false;
                    }
                }

                if (isset($value['call'])) {
                    $name = $this->normalizeName($value[1]);
                    // defining a function with this name later changes what it resolves to
                    $uses['functions'][$name] = true;

                    if (isset($this->definedFunctions[$name]) || isset($this->userFunctions[$name]) || $this->usesModules) {
                        return $this->isPureExpression([Type::T_FUNCTION_CALL, $value[1], $value['call']], $defined, $uses);
                    }
                }

                return true;

            case Type::T_CALCULATION_OPERATION:
                return $this->isPureExpression($value[2], $defined, $uses) && $this->isPureExpression($value[3], $defined, $uses);

            default:
                return false;
        }
    }

    /**
     * Check whether the function a name currently resolves to can be called
     * from a memoized function.
     *
     * @param string              $name
     * @param array               $uses    collects the global variables that may be read and the functions
     *                                     that may be called
     *
     * @phpstan-param array{variables: array<string, true>, functions: array<string, true>} $uses
     *
     * @return bool
     */
    private function isPureFunctionName($name, array &$uses)
    {
        if (strpos($name, '.') !== false) {
            return $this->isPureModuleFunctionName($name);
        }

        // Defining a function with this name later changes what it resolves to.
        $uses['functions'][$this->normalizeName($name)] = true;

        // same resolution order as getFunctionReference()
        $normalizedName = $this->normalizeName($name);
        $func = isset($this->definedFunctions[$normalizedName])
            ? $this->get(static::$namespaces['function'] . $name, false)
            : null;

        if ($func) {
            if (! $func instanceof CallableBlock || $func->moduleScope !== $this->moduleScope) {
                // function of another module, which would have to be analyzed in its own scope
                return false;
            }

            $id = spl_object_id($func);

            $state = $this->functionMemoState[$id] ?? $this->initFunctionMemoization($func, $id);

            if ($state === 0) {
                return false;
            }

            if ($state === -1) {
                // Recursive call to a function being analyzed: assume the best. Whether
                // that holds is settled once the whole analysis is done.
                $this->memoAnalysisIsCyclic = true;

                return true;
            }

            // the caller depends on everything the called function depends on
            foreach ($this->functionMemoGlobals[$id] as $global) {
                $uses['variables'][$global] = true;
            }

            $uses['functions'] += $this->functionMemoCallees[$id];

            return true;
        }

        if (isset($this->userFunctions[$normalizedName])) {
            return false;
        }

        return isset(self::PURE_NATIVE_FUNCTIONS[$normalizedName]);
    }

    /**
     * Check whether the function of a module (`namespace.function`) can be
     * called from a memoized function.
     *
     * Only the functions of the built-in modules are considered.
     *
     * @param string $name
     *
     * @return bool
     */
    private function isPureModuleFunctionName($name)
    {
        list($namespace, $member) = explode('.', $name, 2);

        if ($this->moduleScope === null || ! isset($this->moduleScope->namespaces[$namespace])) {
            return false;
        }

        $module = $this->moduleScope->namespaces[$namespace]->builtin;
        $member = str_replace('_', '-', $member);

        switch ($module) {
            case 'math':
                return $member !== 'random' && MathModule::hasFunction($member);

            case 'color':
            case 'list':
            case 'map':
            case 'string':
                if (isset(self::BUILTIN_MODULE_FUNCTIONS[$module][$member])) {
                    return true;
                }

                return isset(self::BUILTIN_MODULES[$module][$member])
                    && isset(self::PURE_NATIVE_FUNCTIONS[str_replace('-', '_', self::BUILTIN_MODULES[$module][$member])]);

            case 'meta':
                return $member === 'inspect' || $member === 'type-of';

            default:
                return false;
        }
    }

    /**
     * Call built-in and registered (PHP) functions
     *
     * @param string   $name
     * @param callable $function
     * @param array<mixed> $prototype
     * @param array<int, array<mixed>>    $args
     * @param array{string, string|null}|null $global the module a global built-in function is in and its
     *                                                name there, when it is called as a global function;
     *                                                the name is null when the function decides whether to warn
     * @param array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}|null $parsedPrototype
     *
     * @return array<mixed>|Number|null
     */
    private function callNativeFunction($name, $function, $prototype, $args, $global = null, $parsedPrototype = null)
    {
        // the name of the method of a built-in function
        $libName = \is_array($function) && \is_string($function[1]) ? $function[1] : null;
        $sorted = $this->sortNativeFunctionArgs($libName, $prototype, $args, $parsedPrototype);

        if ($name !== 'if') {
            foreach ($sorted as $idx => $val) {
                if ($val === null) {
                    continue;
                }

                if ($val instanceof Number) {
                    if ($val->getSlash() !== null) {
                        $sorted[$idx] = $this->withoutSlash($val, $val);
                    }
                    continue;
                }

                $vt = $val[0];

                if (isset(self::FINAL_TYPES[$vt])) {
                    if ($vt === Type::T_COLOR && isset($val['format'])) {
                        unset($val['format']);
                        $sorted[$idx] = $val;
                    }
                    continue;
                }

                if ($vt === Type::T_STRING && (\count($val[2]) === 0 || (\count($val[2]) === 1 && \is_string($val[2][0])))) {
                    continue;
                }

                if ($vt === Type::T_LIST && isset($val[3]) && \is_array($val[3])) {
                    // argument rest list: reduce positional items and keyword items
                    if ($val[2] !== []) {
                        foreach ($val[2] as $i => $item) {
                            $red = $this->reduce($item);
                            $val[2][$i] = $red instanceof Number && $red->getSlash() !== null
                                ? $this->withoutSlash($red, $item)
                                : $red;
                        }
                    }

                    if ($val[3] !== []) {
                        foreach ($val[3] as $k => $item) {
                            $val[3][$k] = $this->reduce($item);
                        }
                    }

                    $sorted[$idx] = $val;
                    continue;
                }

                $reduced = $this->reduce($val);

                if ($reduced instanceof Number) {
                    if ($reduced->getSlash() !== null) {
                        $reduced = $this->withoutSlash($reduced, $val);
                    }
                } elseif (isset($reduced['format']) && $reduced[0] === Type::T_COLOR) {
                    // what a function makes of a color is not written like the color was
                    unset($reduced['format']);
                }

                $sorted[$idx] = $reduced;
            }
        }

        $this->globalBuiltInCall = $global !== null;

        if ($this->warnGlobalBuiltIn && $global !== null && $global[1] !== null) {
            $this->warnForGlobalBuiltIn($global[0], $global[1]);
        }

        if (\is_array($function)) {
            return $function[0]->{$function[1]}($sorted);
        }

        $returnValue = $function($sorted);
        if ($returnValue !== null && !self::isSassValue($returnValue)) {
            throw $this->error('Custom function "%s" must return a Sass value or null. Use ValueConverter::fromPhp() to convert PHP values.', $name);
        }

        return $returnValue;
    }

    private function isRemovedGlobalFunction(string $name): bool
    {
        return $this->sassVersion === SassVersion::V2 && match ($name) {
            'red', 'green', 'blue', 'hue', 'saturation', 'lightness', 'whiteness', 'blackness',
            'adjust_hue', 'lighten', 'darken', 'saturate', 'desaturate',
            'fade_in', 'fade_out', 'opacify', 'transparentize', 'feature_exists' => true,
            default => false,
        };
    }

    /**
     * @internal
     *
     * Get built-in function
     *
     * @param string      $name    Normalized name
     * @param string|null $libName the name of its method, when it is known
     *
     * @return array{object, string}|null the object the function is a method of, and the name of the method
     */
    public function getBuiltinFunction($name, $libName = null)
    {
        $method = $libName === null ? self::nativeFunctionMethod($name) : self::builtinMethod($libName);
        if ($method === null) {
            return null;
        }

        return [$method[0] === null ? $this : $this->{$method[0]}, $method[1]];
    }

    /**
     * Sorts keyword arguments
     *
     * @param string|null $functionName
     * @param array<mixed> $prototypes
     * @param array<int, array<mixed>>  $args
     * @param array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}|null $parsedPrototype
     *
     * @return list<mixed>
     */
    private function sortNativeFunctionArgs($functionName, array $prototypes, $args, $parsedPrototype = null): array
    {
        // specific cases ?
        static $colorFunctions = [
            'libRgb' => true, 'libRgba' => true, 'libHsl' => true, 'libHsla' => true, 'libHwb' => true,
            'libLab' => true, 'libLch' => true, 'libOklab' => true, 'libOklch' => true, 'libColor' => true,
            'colorModuleHwb' => true,
        ];
        if ($functionName !== null && isset($colorFunctions[$functionName]) && \count($args) === 1 && isset($args[0][1]) && empty($args[0][2])) {
            // in `1 2 3 / 0.4`, the slash separates the alpha channel instead of being a division
            $args[0][1] = $this->markSlashAlphaInColorFunction($args[0][1]);
        }

        if ($parsedPrototype !== null || ! \is_array(reset($prototypes))) {
            // Fast path for the vast majority of the calls: a function with a single
            // prototype, called with nothing but positional arguments.
            $prototype = $parsedPrototype ?? $this->parseFunctionPrototype($prototypes);
            $count = \count($args);

            $restArgument = $prototype['rest_argument'];
            $declaredCount = \count($prototype['arguments']);

            if ($restArgument !== null || $count <= $declaredCount) {
                $isPositional = true;
                $expectedKey = 0;

                foreach ($args as $k => $arg) {
                    if ($k !== $expectedKey++ || ! empty($arg[0]) || ! empty($arg[2]) || ! isset($arg[1])) {
                        // non-list, keyword argument, splat or trailing comma
                        $isPositional = false;
                        break;
                    }
                }

                if ($isPositional) {
                    $finalArgs = [];

                    foreach ($prototype['arguments'] as $i => $argument) {
                        if ($i < $count) {
                            $value = $args[$i][1];
                        } elseif ($argument[2] !== null) {
                            $value = $argument[2];
                        } else {
                            // missing argument: reported by the regular path
                            $isPositional = false;
                            break;
                        }

                        // special null value as default: translate to real null here
                        if ($value === [Type::T_KEYWORD, 'null']) {
                            $value = null;
                        }

                        $finalArgs[] = $value;
                    }

                    if ($isPositional) {
                        if ($restArgument !== null) {
                            // the arguments after the declared ones
                            $rest = [];

                            for ($i = $declaredCount; $i < $count; $i++) {
                                $rest[] = $args[$i][1];
                            }

                            $finalArgs[] = [Type::T_LIST, ',', $rest, []];
                        }

                        return $finalArgs;
                    }
                }
            }

            $prototypes = [$prototypes];
        }

        list($positionalArgs, $namedArgs, $names, $separator) = $this->evaluateArguments($args, false);

        // Most native functions declare a single prototype; avoid the array_map
        // callback machinery for that common case.
        if (\count($prototypes) === 1) {
            $parsedPrototypes = [$this->parseFunctionPrototype(reset($prototypes))];
        } else {
            $parsedPrototypes = array_map([$this, 'parseFunctionPrototype'], $prototypes);
        }
        /** @var non-empty-array<array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}> $parsedPrototypes */
        $matchedPrototype = $this->selectFunctionPrototype($parsedPrototypes, \count($positionalArgs), $names);

        $this->verifyPrototype($matchedPrototype, \count($positionalArgs), $names);

        $vars = $this->applyArgumentsToDeclaration($matchedPrototype, $positionalArgs, $namedArgs, $separator);

        $finalArgs = [];
        foreach ($matchedPrototype['arguments'] as [$normalizedName, , $default]) {
            $value = $vars[$normalizedName] ?? $default;
            $finalArgs[] = $value === [Type::T_KEYWORD, 'null'] ? null : $value;
        }

        if ($matchedPrototype['rest_argument'] !== null) {
            $finalArgs[] = $vars[$matchedPrototype['rest_argument']];
        }

        return $finalArgs;
    }

    /**
     * Parses a function prototype to the internal representation of arguments.
     *
     * The input is an array of strings describing each argument, as supported
     * in {@see registerFunction}. Argument names don't include the `$`.
     * The output contains the list of positional argument, with their normalized
     * name (underscores are replaced by dashes), their original name (to be used
     * in case of error reporting) and their default value. The output also contains
     * the normalized name of the rest argument, or null if the function prototype
     * is not variadic.
     *
     * @param string[] $prototype
     *
     * @return array<mixed>
     * @phpstan-return array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}
     */
    private function parseFunctionPrototype(array $prototype)
    {
        // Prototypes are static per registered function but this method is called
        // (via array_map) on every native function invocation, including parsing
        // default values with a Parser. Memoize on the prototype's string content.
        static $cache = [];
        $cacheKey = $this->sassVersion->value . "\x00" . implode("\x00", $prototype);
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $parser = null;

        $arguments = [];
        $restArgument = null;

        foreach ($prototype as $p) {
            if (null !== $restArgument) {
                throw new \InvalidArgumentException('The argument declaration is invalid. The rest argument must be the last one.');
            }

            $default = null;
            $p = explode(':', $p, 2);
            $name = str_replace('_', '-', $p[0]);

            if (isset($p[1])) {
                $defaultSource = trim($p[1]);

                if ($defaultSource === 'null') {
                    // differentiate this null from the static::$null
                    $default = [Type::T_KEYWORD, 'null'];
                } else {
                    // Prototype defaults are shared across compilations. Registering
                    // them as a stylesheet would shift source indexes on the first run.
                    $parser ??= new Parser(__METHOD__, -1, sassVersion: $this->sassVersion);
                    if (!$parser->parseValue($defaultSource, $default)) {
                        throw new \InvalidArgumentException(sprintf('Invalid default value for argument "%s".', $name));
                    }
                }
            }

            if (substr($name, -3) === '...') {
                $restArgument = substr($name, 0, -3);
            } else {
                $arguments[] = [$name, $p[0], $default];
            }
        }

        return $cache[$cacheKey] = [
            'arguments' => $arguments,
            'rest_argument' => $restArgument,
        ];
    }

    /**
     * Returns the function prototype for the given positional and named arguments.
     *
     * If no exact match is found, finds the closest approximation. Note that this
     * doesn't guarantee that $positional and $names are valid for the returned
     * prototype.
     *
     * @param array[]               $prototypes
     * @param int                   $positional
     * @param array<string, string> $names A set of names, as both keys and values
     *
     * @return array<mixed>
     *
     * @phpstan-param non-empty-array<array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}> $prototypes
     * @phpstan-return array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null}
     */
    private function selectFunctionPrototype(array $prototypes, $positional, array $names)
    {
        $fuzzyMatch = null;
        $minMismatchDistance = null;

        foreach ($prototypes as $prototype) {
            // Ideally, find an exact match.
            if ($this->checkPrototypeMatches($prototype, $positional, $names)) {
                return $prototype;
            }

            $mismatchDistance = \count($prototype['arguments']) - $positional;

            if ($minMismatchDistance !== null) {
                if (abs($mismatchDistance) > abs($minMismatchDistance)) {
                    continue;
                }

                // If two overloads have the same mismatch distance, favor the overload
                // that has more arguments.
                if (abs($mismatchDistance) === abs($minMismatchDistance) && $mismatchDistance < 0) {
                    continue;
                }
            }

            $minMismatchDistance = $mismatchDistance;
            $fuzzyMatch = $prototype;
        }

        return $fuzzyMatch;
    }

    /**
     * Checks whether the argument invocation matches the callable prototype.
     *
     * The rules are similar to {@see verifyPrototype}. The boolean return value
     * avoids the overhead of building and catching exceptions when the reason of
     * not matching the prototype does not need to be known.
     *
     * @param array<mixed>                 $prototype
     * @param int                   $positional
     * @param array<string, string> $names
     *
     * @return bool
     *
     * @phpstan-param array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null} $prototype
     */
    private function checkPrototypeMatches(array $prototype, $positional, array $names)
    {
        $nameUsed = 0;

        foreach ($prototype['arguments'] as $i => $argument) {
            list($name, , $default) = $argument;

            if ($i < $positional) {
                if (isset($names[$name])) {
                    return false;
                }
            } elseif (isset($names[$name])) {
                $nameUsed++;
            } elseif ($default === null) {
                return false;
            }
        }

        if ($prototype['rest_argument'] !== null) {
            return true;
        }

        if ($positional > \count($prototype['arguments'])) {
            return false;
        }

        if ($nameUsed < \count($names)) {
            return false;
        }

        return true;
    }

    /**
     * Verifies that the argument invocation is valid for the callable prototype.
     *
     * @param array<mixed>                 $prototype
     * @param int                   $positional
     * @param array<string, string> $names
     *
     * @return void
     *
     * @throws SassScriptException
     *
     * @phpstan-param array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null} $prototype
     */
    private function verifyPrototype(array $prototype, $positional, array $names)
    {
        $nameUsed = 0;

        foreach ($prototype['arguments'] as $i => $argument) {
            list($name, $originalName, $default) = $argument;

            if ($i < $positional) {
                if (isset($names[$name])) {
                    throw new SassScriptException(sprintf('Argument $%s was passed both by position and by name.', $originalName));
                }
            } elseif (isset($names[$name])) {
                $nameUsed++;
            } elseif ($default === null) {
                throw new SassScriptException(sprintf('Missing argument $%s.', $originalName));
            }
        }

        if ($prototype['rest_argument'] !== null) {
            return;
        }

        if ($positional > \count($prototype['arguments'])) {
            $message = sprintf(
                'Only %d %sargument%s allowed, but %d %s passed.',
                \count($prototype['arguments']),
                empty($names) ? '' : 'positional ',
                \count($prototype['arguments']) === 1 ? '' : 's',
                $positional,
                $positional === 1 ? 'was' : 'were'
            );
            throw new SassScriptException($message);
        }

        if ($nameUsed < \count($names)) {
            $unknownNames = array_values(array_diff($names, array_column($prototype['arguments'], 0)));
            $lastName = array_pop($unknownNames);
            $message = sprintf(
                'No parameter%s named $%s%s.',
                $unknownNames ? 's' : '',
                $unknownNames ? implode(', $', $unknownNames) . ' or $' : '',
                $lastName
            );
            throw new SassScriptException($message);
        }
    }

    /**
     * Evaluates the argument from the invocation.
     *
     * This returns several things about this invocation:
     * - the list of positional arguments
     * - the map of named arguments, indexed by normalized names
     * - the set of names used in the arguments (that's an array using the normalized names as keys for O(1) access)
     * - the separator used by the list using the splat operator, if any
     * - a boolean indicator whether any splat argument (list or map) was used, to support the incomplete error reporting.
     *
     * @param array<int, array<mixed>> $args
     * @param bool    $reduce Whether arguments should be reduced to their value
     *
     * @return array<mixed>
     *
     * @throws SassScriptException
     *
     * @phpstan-return array{0: list<array<mixed>|Number>, 1: array<string, array<mixed>|Number>, 2: array<string, string>, 3: string|null, 4: bool}
     */
    private function evaluateArguments(array $args, $reduce = true)
    {
        // this represents trailing commas
        if (\count($args) && end($args) === static::$null) {
            array_pop($args);
        }

        $splatSeparator = null;
        $keywordArgs = [];
        $names = [];
        $positionalArgs = [];
        $hasKeywordArgument = false;
        $hasSplat = false;

        if (! $reduce) {
            // a list of arguments is evaluated right away: the arguments before it are too
            foreach ($args as $arg) {
                if (! empty($arg[2])) {
                    $reduce = true;
                    break;
                }
            }
        }

        foreach ($args as $arg) {
            if (!empty($arg[0])) {
                $hasKeywordArgument = true;

                /** @var string $rawArgName */
                $rawArgName = $arg[0][1];
                $name = str_replace('_', '-', $rawArgName);

                if (isset($keywordArgs[$name])) {
                    throw new SassScriptException(sprintf('Duplicate named argument $%s.', $arg[0][1]));
                }

                $keywordArgs[$name] = $this->maybeReduce($reduce, $arg[1]);
                $names[$name] = $name;
            } elseif (! empty($arg[2])) {
                // $arg[2] means a var followed by ... in the arg ($list... )
                $val = $this->reduce($arg[1], true);
                $hasSplat = true;
                // where the list is written
                $listNode = isset($arg[3]) ? ['span' => $arg[3]] : $arg[1];

                if ($val[0] === Type::T_LIST) {
                    foreach ($val[2] as $item) {
                        if (\is_null($splatSeparator)) {
                            $splatSeparator = $val[1];
                        }

                        $positionalArgs[] = $this->withoutSlash($item, $listNode);
                    }

                    if (isset($val[3]) && \is_array($val[3])) {
                        foreach ($val[3] as $name => $item) {
                            /** @var string $name */
                            $normalizedName = str_replace('_', '-', $name);

                            if (isset($keywordArgs[$normalizedName])) {
                                throw new SassScriptException(sprintf('Duplicate named argument $%s.', $name));
                            }

                            $keywordArgs[$normalizedName] = $this->withoutSlash($item, $listNode);
                            $names[$normalizedName] = $normalizedName;
                            $hasKeywordArgument = true;
                        }
                    }
                } elseif ($val[0] === Type::T_MAP) {
                    foreach ($val[1] as $i => $name) {
                        if (
                            $name instanceof Number
                            || ($name[0] !== Type::T_STRING && ($name[0] !== Type::T_KEYWORD || $this->coerceColor($name)))
                        ) {
                            throw new SassScriptException(sprintf(
                                "Variable keyword argument map must have string keys.\n%s is not a string in %s.",
                                $this->valueToText($name),
                                $this->compileValue($this->inspectFormatValue($val))
                            ));
                        }

                        $name = $this->identifierArgument($this->coerceString($name), null, $arg[3] ?? null);
                        $item = $val[2][$i];

                        if (! is_numeric($name)) {
                            $normalizedName = str_replace('_', '-', $name);

                            if (isset($keywordArgs[$normalizedName])) {
                                throw new SassScriptException(sprintf('Duplicate named argument $%s.', $name));
                            }

                            $keywordArgs[$normalizedName] = $this->withoutSlash($item, $listNode);
                            $names[$normalizedName] = $normalizedName;
                            $hasKeywordArgument = true;
                        } else {
                            // (a map has no separator: the arguments are separated by commas)
                            $positionalArgs[] = $this->withoutSlash($item, $listNode);
                        }
                    }
                } elseif ($val[0] !== Type::T_NULL) { // values other than null are treated a single-element lists, while null is the empty list
                    $positionalArgs[] = $this->withoutSlash($val, $listNode);
                }
            } elseif ($hasKeywordArgument) {
                throw new SassScriptException('Positional arguments must come before keyword arguments.');
            } else {
                $positionalArgs[] = $this->maybeReduce($reduce, $arg[1]);
            }
        }

        return [$positionalArgs, $keywordArgs, $names, $splatSeparator, $hasSplat];
    }

    /**
     * @param bool                $reduce
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>|Number
     */
    private function maybeReduce($reduce, $value)
    {
        $reduced = $reduce ? $this->reduce($value, true) : $value;

        // the arguments are plain numbers, not divisions
        return $reduced instanceof Number && $reduced->getSlash() !== null
            ? $this->withoutSlash($reduced, $value)
            : $reduced;
    }

    /**
     * Apply argument values per definition
     *
     * @param array<int, array<mixed>>    $argDef
     * @param array<int, array<mixed>>|null $argValues
     * @param bool       $storeInEnv
     * @param bool       $reduce     only used if $storeInEnv = false
     *
     * @return array<string, array<mixed>|Number>
     *
     * @phpstan-param list<array{0: string, 1: array<mixed>|Number|null, 2: bool}> $argDef
     *
     * @throws \Exception
     */
    private function applyArguments($argDef, $argValues, $storeInEnv = true, $reduce = true)
    {
        $output = [];

        if (\is_null($argValues)) {
            $argValues = [];
        }

        if ($storeInEnv && $reduce && $this->applyPositionalArguments($argDef, $argValues)) {
            return $output;
        }

        if ($storeInEnv) {
            /** @var Environment $storeEnv */
            $storeEnv = $this->storeEnv ?? $this->env;
            $store = $storeEnv->store;
        }

        $prototype = ['arguments' => [], 'rest_argument' => null];
        $originalRestArgumentName = null;

        foreach ($argDef as $arg) {
            list($name, $default, $isVariable) = $arg;
            $normalizedName = strpos($name, '_') !== false ? str_replace('_', '-', $name) : $name;

            if ($isVariable) {
                $originalRestArgumentName = $name;
                $prototype['rest_argument'] = $normalizedName;
            } else {
                $prototype['arguments'][] = [$normalizedName, $name, !empty($default) ? $default : null];
            }
        }

        // the callee of the call being prepared (calls made by the arguments have their own)
        $pendingCallee = $this->pendingCallee;
        $this->pendingCallee = null;

        list($positionalArgs, $namedArgs, $names, $splatSeparator) = $this->evaluateArguments($argValues, $reduce);

        $this->verifyPrototype($prototype, \count($positionalArgs), $names);

        $vars = $this->applyArgumentsToDeclaration($prototype, $positionalArgs, $namedArgs, $splatSeparator);

        foreach ($prototype['arguments'] as $argument) {
            list($normalizedName, $name) = $argument;

            if (!isset($vars[$normalizedName])) {
                continue;
            }

            $val = $vars[$normalizedName];

            if ($storeInEnv) {
                $storeKey = self::$normalizedNames[$name]
                    ?? (self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);
                $store[$storeKey] = $reduce ? $val : $this->reduceWithoutSlash($val);
            } else {
                $output[$name] = $val;
            }
        }

        if ($prototype['rest_argument'] !== null) {
            /** @var string $name */
            $name = $originalRestArgumentName;
            $val = $vars[$prototype['rest_argument']];

            if ($storeInEnv) {
                $storeKey = self::$normalizedNames[$name]
                    ?? (self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);
                $store[$storeKey] = $reduce ? $val : $this->reduceWithoutSlash($val);
            } else {
                $output[$name] = $val;
            }
        }

        if ($storeInEnv) {
            $storeEnv->store = $store;
        }

        if ($pendingCallee !== null) {
            // the default values are evaluated in the scope of the callee
            $this->pendingCallee = $pendingCallee;
            $this->enterCalleeScope();
        }

        // the default values are evaluated in the frame of the callee
        $calleeFrame = $this->calleeFrame;
        $this->calleeFrame = null;

        if ($calleeFrame !== null) {
            $this->pushCallStack($calleeFrame);
        }

        try {
            foreach ($prototype['arguments'] as $argument) {
                list($normalizedName, $name, $default) = $argument;

                if (isset($vars[$normalizedName])) {
                    continue;
                }
                /** @var array<mixed>|Number $default */

                if ($storeInEnv) {
                    $this->set($name, $this->reduceWithoutSlash($default), true);
                } else {
                    $output[$name] = ($reduce ? $this->reduceWithoutSlash($default) : $default);
                }
            }
        } finally {
            if ($calleeFrame !== null) {
                $this->popCallStack();
            }
        }

        return $output;
    }

    /**
     * Binds the arguments of a call made of nothing but positional arguments to
     * parameters without rest parameter, which is what most calls are: the same
     * as {@see applyArguments} does, without building a prototype for each call.
     *
     * @param array<array<mixed>> $argDef
     * @param array<array<mixed>> $argValues
     *
     * @return bool false when the call needs the general way
     */
    private function applyPositionalArguments(array $argDef, array $argValues)
    {
        $count = \count($argValues);
        $declaredCount = \count($argDef);
        $hasRest = $declaredCount > 0 && ! empty($argDef[$declaredCount - 1][2]);
        $fixedCount = $hasRest ? $declaredCount - 1 : $declaredCount;

        if (! $hasRest && $count > $declaredCount) {
            return false;
        }

        $expectedKey = 0;

        foreach ($argValues as $k => $arg) {
            if ($k !== $expectedKey++ || ! empty($arg[0]) || ! empty($arg[2]) || ! isset($arg[1])) {
                // non-list, keyword argument, list of arguments or trailing comma
                return false;
            }
        }

        $expectedKey = 0;

        foreach ($argDef as $i => $def) {
            if ($i !== $expectedKey++) {
                return false;
            }

            if ($i < $fixedCount && ($def[2] || ($i >= $count && empty($def[1])))) {
                // unexpected rest parameter or missing required argument: reported by the general way
                return false;
            }
        }

        /** @var Environment $storeEnv */
        $storeEnv = $this->storeEnv ?? $this->env;
        $store = $storeEnv->store;

        // the callee of the call being prepared (calls made by the arguments have their own)
        $pendingCallee = $this->pendingCallee;
        $this->pendingCallee = null;

        $values = [];

        foreach ($argValues as $arg) {
            $val = $this->reduce($arg[1], true);

            if ($val instanceof Number) {
                // the arguments are plain numbers, not divisions
                $values[] = $val->getSlash() !== null ? $this->withoutSlash($val, $arg[1]) : $val;
            } else {
                $values[] = $val;
            }
        }

        $boundCount = $count < $fixedCount ? $count : $fixedCount;

        for ($i = 0; $i < $boundCount; $i++) {
            $rawName = $argDef[$i][0];
            $normName = self::$normalizedNames[$rawName]
                ?? (self::$normalizedNames[$rawName] = strpos($rawName, '-') !== false ? str_replace('-', '_', $rawName) : $rawName);
            $store[$normName] = $values[$i];
        }

        if ($hasRest) {
            $restRawName = $argDef[$fixedCount][0];
            $restNormName = self::$normalizedNames[$restRawName]
                ?? (self::$normalizedNames[$restRawName] = strpos($restRawName, '-') !== false ? str_replace('-', '_', $restRawName) : $restRawName);
            $restItems = $count > $fixedCount ? \array_slice($values, $fixedCount) : [];
            $store[$restNormName] = [Type::T_LIST, ',', $restItems, []];
        }

        $storeEnv->store = $store;

        if ($pendingCallee !== null) {
            // the default values are evaluated in the scope of the callee
            $this->pendingCallee = $pendingCallee;
            $this->enterCalleeScope();
        }

        // the default values are evaluated in the frame of the callee
        $calleeFrame = $this->calleeFrame;
        $this->calleeFrame = null;

        if ($count >= $fixedCount) {
            return true;
        }

        if ($calleeFrame !== null) {
            $this->pushCallStack($calleeFrame);
        }

        try {
            for ($i = $count; $i < $fixedCount; $i++) {
                $this->set($argDef[$i][0], $this->reduceWithoutSlash($argDef[$i][1]), true);
            }
        } finally {
            if ($calleeFrame !== null) {
                $this->popCallStack();
            }
        }

        return true;
    }

    /**
     * Apply argument values per definition.
     *
     * This method assumes that the arguments are valid for the provided prototype.
     * The validation with {@see verifyPrototype} must have been run before calling
     * it.
     * Arguments are returned as a map from the normalized argument names to the
     * value. Additional arguments are collected in a sass argument list available
     * under the name of the rest argument in the result.
     *
     * Defaults are not applied as they are resolved in a different environment.
     *
     * @param array<mixed>                       $prototype
     * @param array<array<mixed>|Number>         $positionalArgs
     * @param array<string, array<mixed>|Number> $namedArgs
     * @param string|null                 $splatSeparator
     *
     * @return array<string, array<mixed>|Number>
     *
     * @phpstan-param array{arguments: list<array{0: string, 1: string, 2: array<mixed>|Number|null}>, rest_argument: string|null} $prototype
     */
    private function applyArgumentsToDeclaration(array $prototype, array $positionalArgs, array $namedArgs, $splatSeparator)
    {
        $output = [];
        $minLength = min(\count($positionalArgs), \count($prototype['arguments']));

        for ($i = 0; $i < $minLength; $i++) {
            list($name) = $prototype['arguments'][$i];
            $val = $positionalArgs[$i];

            $output[$name] = $val;
        }

        $restNamed = $namedArgs;

        for ($i = \count($positionalArgs); $i < \count($prototype['arguments']); $i++) {
            $argument = $prototype['arguments'][$i];
            list($name) = $argument;

            if (isset($namedArgs[$name])) {
                $val = $namedArgs[$name];
                unset($restNamed[$name]);
            } else {
                continue;
            }

            $output[$name] = $val;
        }

        if ($prototype['rest_argument'] !== null) {
            $name = $prototype['rest_argument'];
            $rest = array_values(array_slice($positionalArgs, \count($prototype['arguments'])));

            $val = [Type::T_LIST, \is_null($splatSeparator) ? ',' : $splatSeparator , $rest, $restNamed];

            $output[$name] = $val;
        }

        return $output;
    }
}
