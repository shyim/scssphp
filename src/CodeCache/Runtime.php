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

namespace Shyim\ScssPhp\CodeCache;

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Compiler\Builtin\MapFunctions;
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * What the generated PHP code uses of the compiler.
 *
 * The generated code is made of closures bound to an object of this class:
 * `$this` is this object in them, so that they reach its methods and its
 * properties, and nothing else of the compiler. The methods are the ones of
 * the compiler under the same name; the properties are the ones of the
 * compiler themselves (references), so that the position of a statement
 * stays one assignment away.
 *
 * The constants list these members: FunctionCompiler writes no code using
 * another one, and the files of the cache written with another list are not
 * used. Renaming or removing one of them changes the list. Changing what one
 * of them does, for the code already in a cache, needs a new
 * TreeDumper::FORMAT.
 *
 * @internal
 */
final class Runtime
{
    /**
     * The methods of the compiler the generated code calls
     */
    public const METHODS = [
        // the values of the expressions
        'reduce',
        'get',
        'withoutSlash',
        'coerceList',
        'isTruthy',
        'assertNumber',
        'assertInteger',
        'generatedDivision',
        'generatedMap',
        // the calls of functions
        'callFromGeneratedCode',
        'callBuiltInFromGeneratedCode',
        'generatedIfIsBuiltIn',
        // the variables and their scopes
        'set',
        'assignLocalVariable',
        'generatedGlobalAssignment',
        'pushEnv',
        'popEnv',
        'closeControlFrame',
        // the statements given back to the compiler
        'compileChild',
        'generatedStatement',
        'generatedEachNode',
        'runSubtractionLoop',
        'generatedSubtractionLoop',
        // `@debug`, `@warn` and `@error`
        'compileDebugValue',
        'debugOfRule',
        'warnWithTrace',
        'errorOfRule',
        // the value of a variable in a calculation
        'calculationVariable',
    ];

    /**
     * The properties of the compiler the generated code reads or writes
     */
    public const PROPERTIES = [
        // the position of the statement being evaluated
        'sourceIndex',
        'sourceLine',
        'sourceColumn',
        'positionIsSet',
        // the scopes
        'env',
        'storeEnv',
        'usesModules',
        'variableSpans',
    ];

    /**
     * The static properties of the compiler the generated code reads
     */
    public const STATICS = [
        'null',
        'true',
        'false',
    ];

    /**
     * The values of `null`, `true` and `false`
     *
     * @var array<mixed>
     */
    public static $null = [Type::T_NULL];

    /**
     * @var array<mixed>
     */
    public static $true = [Type::T_KEYWORD, 'true'];

    /**
     * @var array<mixed>
     */
    public static $false = [Type::T_KEYWORD, 'false'];

    /**
     * The position of the statement being evaluated and the scopes: the
     * properties of the compiler themselves (references to them)
     *
     * @var mixed
     */
    public $sourceIndex;

    /**
     * @var mixed
     */
    public $sourceLine;

    /**
     * @var mixed
     */
    public $sourceColumn;

    /**
     * @var mixed
     */
    public $positionIsSet;

    /**
     * @var mixed
     */
    public $env;

    /**
     * @var mixed
     */
    public $storeEnv;

    /**
     * @var mixed
     */
    public $usesModules;

    /**
     * @var mixed
     */
    public $variableSpans;

    /**
     * @var Compiler
     */
    private $compiler;

    /**
     * @var array<string, mixed>|null
     */
    private $definedFunctions;

    /**
     * @var array<string, mixed>|null
     */
    private $userFunctions;

    /**
     * @var Environment|null
     */
    private $rootEnv;

    /**
     * @var bool|null
     */
    private $warnGlobalBuiltIn;

    /**
     * @var MapFunctions|null
     */
    private $mapFunctions;

    /**
     * @var array<string, true>
     */
    private const FINAL_TYPES = [
        Type::T_KEYWORD => true,
        Type::T_NULL => true,
        Type::T_COLOR => true,
        Type::T_FUNCTION => true,
        Type::T_FUNCTION_REFERENCE => true,
        Type::T_MIXIN_REFERENCE => true,
        Type::T_MODULE_REFERENCE => true,
    ];

    /**
     * @param Compiler          $compiler
     * @param array<int, mixed> $refs
     * @param MapFunctions|null $mapFunctions
     */
    public function __construct(
        Compiler $compiler,
        array $refs = [],
        ?MapFunctions $mapFunctions = null
    ) {
        $this->compiler = $compiler;

        if ($refs !== []) {
            $this->definedFunctions = &$refs[0];
            $this->userFunctions = &$refs[1];
            $this->rootEnv = &$refs[2];
            $this->warnGlobalBuiltIn = &$refs[3];
        }

        $this->mapFunctions = $mapFunctions;
    }

    /**
     * @param mixed $value
     * @param mixed $inExp
     *
     * @return mixed
     */
    public function reduce($value, $inExp = false)
    {
        if ($value instanceof Number) {
            return $value;
        }

        if (\is_array($value)) {
            $type = $value[0];

            if (isset(self::FINAL_TYPES[$type])) {
                return $value;
            }

            if ($type === Type::T_STRING) {
                $c = \count($value[2]);

                if ($c === 0 || ($c === 1 && \is_string($value[2][0]))) {
                    return $value;
                }
            } elseif ($type === Type::T_LIST) {
                if ($value[2] === [] && (! isset($value[3]) || $value[3] === [])) {
                    return $value;
                }
            } elseif ($type === Type::T_EXPRESSION) {
                $op = $value[1];

                if ($op === '==' || $op === '!=') {
                    $left = $value[2];
                    $right = $value[3];

                    if ($right === self::$null) {
                        if ($left === self::$null) {
                            return $op === '==' ? self::$true : self::$false;
                        }

                        if (
                            $left instanceof Number
                            || (\is_array($left) && ($left[0] === Type::T_KEYWORD || $left[0] === Type::T_STRING
                                || $left[0] === Type::T_COLOR || $left[0] === Type::T_LIST || $left[0] === Type::T_MAP
                                || $left[0] === Type::T_FUNCTION || $left[0] === Type::T_FUNCTION_REFERENCE
                                || $left[0] === Type::T_MIXIN_REFERENCE || $left[0] === Type::T_MODULE_REFERENCE))
                        ) {
                            return $op === '!=' ? self::$true : self::$false;
                        }
                    } elseif ($left === self::$null) {
                        if (
                            $right instanceof Number
                            || (\is_array($right) && ($right[0] === Type::T_KEYWORD || $right[0] === Type::T_STRING
                                || $right[0] === Type::T_COLOR || $right[0] === Type::T_LIST || $right[0] === Type::T_MAP
                                || $right[0] === Type::T_FUNCTION || $right[0] === Type::T_FUNCTION_REFERENCE
                                || $right[0] === Type::T_MIXIN_REFERENCE || $right[0] === Type::T_MODULE_REFERENCE))
                        ) {
                            return $op === '!=' ? self::$true : self::$false;
                        }
                    } elseif ($right === self::$false || $right === self::$true) {
                        if (
                            $left instanceof Number
                            || (\is_array($left) && ($left[0] === Type::T_KEYWORD || $left[0] === Type::T_STRING
                                || $left[0] === Type::T_COLOR || $left[0] === Type::T_LIST || $left[0] === Type::T_MAP
                                || $left[0] === Type::T_NULL || $left[0] === Type::T_FUNCTION))
                        ) {
                            $eq = \is_array($left) && $left[0] === Type::T_KEYWORD && $left[1] === $right[1];

                            return ($op === '==') === $eq ? self::$true : self::$false;
                        }
                    } elseif (
                        ($left instanceof Number || (\is_array($left) && (isset(self::FINAL_TYPES[$left[0]]) || ($left[0] === Type::T_STRING && (\count($left[2]) === 0 || (\count($left[2]) === 1 && \is_string($left[2][0])))))))
                        && ($right instanceof Number || (\is_array($right) && (isset(self::FINAL_TYPES[$right[0]]) || ($right[0] === Type::T_STRING && (\count($right[2]) === 0 || (\count($right[2]) === 1 && \is_string($right[2][0])))))))
                    ) {
                        if ($left instanceof Number) {
                            $eq = $right instanceof Number && $left->equals($right);
                        } elseif ($right instanceof Number) {
                            $eq = false;
                        } elseif ($left[0] === Type::T_STRING && $right[0] === Type::T_STRING) {
                            $eq = ($left[2] === [] ? '' : $left[2][0]) === ($right[2] === [] ? '' : $right[2][0]);
                        } elseif ($left[0] === Type::T_KEYWORD && $right[0] === Type::T_KEYWORD && $left[1] === $right[1]) {
                            $eq = true;
                        } elseif (
                            $left[0] === Type::T_KEYWORD && $right[0] === Type::T_STRING
                            && $left[1] !== 'true' && $left[1] !== 'false'
                        ) {
                            $kt = Compiler::$keywordKeyCache[$left[1]] ?? $this->compiler->keywordTextOrColor($left[1]);
                            $eq = $kt !== false && $kt === ($right[2] === [] ? '' : $right[2][0]);
                        } elseif (
                            $right[0] === Type::T_KEYWORD && $left[0] === Type::T_STRING
                            && $right[1] !== 'true' && $right[1] !== 'false'
                        ) {
                            $kt = Compiler::$keywordKeyCache[$right[1]] ?? $this->compiler->keywordTextOrColor($right[1]);
                            $eq = $kt !== false && $kt === ($left[2] === [] ? '' : $left[2][0]);
                        } else {
                            $eq = $this->compiler->sassEquals($left, $right);
                        }

                        return ($op === '==') === $eq ? self::$true : self::$false;
                    }
                } elseif ($op === '+') {
                    $left = $value[2];
                    $right = $value[3];
                    $leftText = null;
                    $leftQuote = null;
                    $rightText = null;
                    $rightQuote = null;

                    if (\is_array($left)) {
                        if ($left[0] === Type::T_STRING) {
                            $lc = \count($left[2]);

                            if ($lc === 0) {
                                $leftText = '';
                                $leftQuote = $left[1];
                            } elseif ($lc === 1 && \is_string($left[2][0])) {
                                $leftText = $left[2][0];
                                $leftQuote = $left[1];
                            }
                        } elseif ($left[0] === Type::T_KEYWORD) {
                            $kt = Compiler::$keywordKeyCache[$left[1]] ?? $this->compiler->keywordTextOrColor($left[1]);

                            if ($kt !== false) {
                                $leftText = $kt;
                                $leftQuote = '';
                            }
                        }
                    }

                    if (\is_array($right)) {
                        if ($right[0] === Type::T_STRING) {
                            $rc = \count($right[2]);

                            if ($rc === 0) {
                                $rightText = '';
                                $rightQuote = $right[1];
                            } elseif ($rc === 1 && \is_string($right[2][0])) {
                                $rightText = $right[2][0];
                                $rightQuote = $right[1];
                            }
                        } elseif ($right[0] === Type::T_KEYWORD) {
                            $kt = Compiler::$keywordKeyCache[$right[1]] ?? $this->compiler->keywordTextOrColor($right[1]);

                            if ($kt !== false) {
                                $rightText = $kt;
                                $rightQuote = '';
                            }
                        }
                    }

                    if ($leftText !== null && $rightText !== null) {
                        return [Type::T_STRING, $leftQuote, [$leftText . $rightText]];
                    }

                    if ($leftText !== null && $right instanceof Number) {
                        return [Type::T_STRING, $leftQuote, [$leftText . $right->output($this->compiler)]];
                    }

                    if ($left instanceof Number && $rightText !== null) {
                        return [Type::T_STRING, $rightQuote, [$left->output($this->compiler) . $rightText]];
                    }
                }
            }
        }

        return $this->compiler->reduce($value, $inExp);
    }

    /**
     * @param mixed $name
     * @param mixed $shouldThrow
     * @param mixed $env
     * @param mixed $unreduced
     *
     * @return mixed
     */
    public function get($name, $shouldThrow = true, $env = null, $unreduced = false)
    {
        if (
            $env === null && ! $unreduced && \is_string($name) && $name !== ''
            && $name[0] !== '^' && $name[0] !== '@' && $name[0] !== '%'
            && (! $this->usesModules || strpos($name, '.') === false)
        ) {
            /** @var Environment|null $curEnv */
            $curEnv = $this->storeEnv ?? $this->env;

            if ($curEnv !== null) {
                $norm = Compiler::$normalizedNames[$name]
                    ?? (Compiler::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);

                for ($depth = 0; $depth < 8; $depth++) {
                    if (isset($curEnv->store[$norm])) {
                        return $curEnv->store[$norm];
                    }

                    $nextEnv = isset($curEnv->marker)
                        ? ($curEnv->declarationScopeParent ?: $this->rootEnv)
                        : ($curEnv->parentStore ?? $curEnv->parent);

                    if ($nextEnv === null || $nextEnv === $curEnv) {
                        break;
                    }

                    $curEnv = $nextEnv;
                }
            }
        }

        return $this->compiler->get($name, $shouldThrow, $env, $unreduced);
    }

    /**
     * @param mixed $value
     * @param mixed $node
     *
     * @return mixed
     */
    public function withoutSlash($value, $node)
    {
        return $this->compiler->withoutSlash($value, $node);
    }

    /**
     * @param mixed $item
     *
     * @return mixed
     */
    public function coerceList($item)
    {
        if (\is_array($item) && $item[0] === Type::T_LIST) {
            return $item;
        }

        return $this->compiler->coerceList($item);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    public function isTruthy($value)
    {
        return $this->compiler->isTruthy($value);
    }

    /**
     * @param mixed $value
     * @param mixed $varName
     *
     * @return mixed
     */
    public function assertNumber($value, $varName = null)
    {
        return $this->compiler->assertNumber($value, $varName);
    }

    /**
     * @param mixed $value
     * @param mixed $varName
     *
     * @return mixed
     */
    public function assertInteger($value, $varName = null)
    {
        return $this->compiler->assertInteger($value, $varName);
    }

    /**
     * @param mixed $node
     * @param mixed $left
     * @param mixed $right
     *
     * @return mixed
     */
    public function generatedDivision($node, $left, $right)
    {
        return $this->compiler->generatedDivision($node, $left, $right);
    }

    /**
     * @param mixed $map
     *
     * @return mixed
     */
    public function generatedMap($map)
    {
        return $this->compiler->generatedMap($map);
    }

    /**
     * @param mixed $name
     * @param mixed $span
     * @param mixed $argValues
     *
     * @return mixed
     */
    public function callFromGeneratedCode($name, $span, $argValues)
    {
        return $this->compiler->callFromGeneratedCode($name, $span, $argValues);
    }

    /**
     * @param mixed $name
     * @param mixed $span
     * @param mixed $values
     *
     * @return mixed
     */
    public function callBuiltInFromGeneratedCode($name, $span, $values)
    {
        if (
            ! $this->usesModules
            && ! $this->warnGlobalBuiltIn
            && $this->definedFunctions !== null
            && $this->mapFunctions !== null
        ) {
            if (
                $name === 'map-get' && \count($values) === 2
                && ! isset($this->definedFunctions['map_get']) && ! isset($this->userFunctions['map_get'])
                && \is_array($values[0]) && $values[0][0] === Type::T_MAP
            ) {
                $key = $values[1];

                if (
                    $key instanceof Number
                        ? $key->getSlash() === null
                        : ($key[0] === Type::T_KEYWORD || $key[0] === Type::T_STRING || $key[0] === Type::T_COLOR || $key[0] === Type::T_NULL)
                ) {
                    return $this->mapFunctions->mapGetFast($values[0], $key);
                }
            } elseif (
                $name === 'map-has-key' && \count($values) === 2
                && ! isset($this->definedFunctions['map_has_key']) && ! isset($this->userFunctions['map_has_key'])
                && \is_array($values[0]) && $values[0][0] === Type::T_MAP
            ) {
                $key = $values[1];

                if (
                    $key instanceof Number
                        ? $key->getSlash() === null
                        : ($key[0] === Type::T_KEYWORD || $key[0] === Type::T_STRING || $key[0] === Type::T_COLOR || $key[0] === Type::T_NULL)
                ) {
                    return $this->mapFunctions->mapHasKeyFast($values[0], $key);
                }
            } elseif (
                $name === 'type-of' && \count($values) === 1
                && ! isset($this->definedFunctions['type_of']) && ! isset($this->userFunctions['type_of'])
            ) {
                $val = $values[0];

                if ($val instanceof Number) {
                    if ($val->getSlash() === null) {
                        return [Type::T_KEYWORD, Type::T_NUMBER];
                    }
                } elseif (\is_array($val)) {
                    $t = $val[0];

                    if ($t === Type::T_MAP) {
                        return [Type::T_KEYWORD, Type::T_MAP];
                    }

                    if ($t === Type::T_STRING) {
                        return [Type::T_KEYWORD, Type::T_STRING];
                    }

                    if ($t === Type::T_NULL) {
                        return [Type::T_KEYWORD, Type::T_NULL];
                    }

                    if ($t === Type::T_COLOR) {
                        return [Type::T_KEYWORD, Type::T_COLOR];
                    }

                    if ($t === Type::T_LIST && ! (isset($val[3]) && \is_array($val[3]))) {
                        return [Type::T_KEYWORD, Type::T_LIST];
                    }

                    if ($t === Type::T_KEYWORD) {
                        if ($val === self::$true || $val === self::$false) {
                            return [Type::T_KEYWORD, 'bool'];
                        }

                        $raw = $val[1];
                        $kt = Compiler::$keywordKeyCache[$raw] ?? $this->compiler->keywordTextOrColor($raw);

                        return [Type::T_KEYWORD, $kt === false ? 'color' : 'string'];
                    }
                }
            }
        }

        return $this->compiler->callBuiltInFromGeneratedCode($name, $span, $values);
    }

    /**
     *
     * @return mixed
     */
    public function generatedIfIsBuiltIn()
    {
        if (
            ! $this->usesModules
            && $this->definedFunctions !== null
            && ! isset($this->definedFunctions['if'])
            && ! isset($this->userFunctions['if'])
        ) {
            return true;
        }

        return $this->compiler->generatedIfIsBuiltIn();
    }

    /**
     * @param mixed $name
     * @param mixed $value
     * @param mixed $shadow
     * @param mixed $env
     * @param mixed $valueUnreduced
     *
     * @return void
     */
    public function set($name, $value, $shadow = false, $env = null, $valueUnreduced = null)
    {
        $this->compiler->set($name, $value, $shadow, $env, $valueUnreduced);
    }

    /**
     * @param mixed $name
     * @param mixed $value
     * @param mixed $valueUnreduced
     *
     * @return void
     */
    public function assignLocalVariable($name, $value, $valueUnreduced)
    {
        $this->compiler->assignLocalVariable($name, $value, $valueUnreduced);
    }

    /**
     * @param mixed $statement
     *
     * @return void
     */
    public function generatedGlobalAssignment($statement)
    {
        $this->compiler->generatedGlobalAssignment($statement);
    }

    /**
     * @param mixed $block
     *
     * @return mixed
     */
    public function pushEnv($block = null)
    {
        return $this->compiler->pushEnv($block);
    }

    /**
     *
     * @return void
     */
    public function popEnv()
    {
        $this->compiler->popEnv();
    }

    /**
     * @param mixed $env
     * @param mixed $previousFrame
     *
     * @return void
     */
    public function closeControlFrame($env, $previousFrame)
    {
        $this->compiler->closeControlFrame($env, $previousFrame);
    }

    /**
     * @param mixed $child
     * @param mixed $out
     *
     * @return mixed
     */
    public function compileChild($child, $out)
    {
        return $this->compiler->compileChild($child, $out);
    }

    /**
     * @param mixed $statement
     * @param mixed $out
     * @param mixed $selfParent
     *
     * @return void
     */
    public function generatedStatement($statement, $out, $selfParent)
    {
        $this->compiler->generatedStatement($statement, $out, $selfParent);
    }

    /**
     * @param mixed $span
     * @param mixed $variable
     *
     * @return mixed
     */
    public function generatedEachNode($span, $variable)
    {
        return $this->compiler->generatedEachNode($span, $variable);
    }

    /**
     * @param mixed $while
     *
     * @return void
     */
    public function runSubtractionLoop($while)
    {
        $this->compiler->runSubtractionLoop($while);
    }

    /**
     * @param mixed $minuend
     * @param mixed $subtrahend
     * @param mixed $counter
     * @param mixed $step
     *
     * @return mixed
     */
    public function generatedSubtractionLoop($minuend, $subtrahend, $counter, $step)
    {
        return $this->compiler->generatedSubtractionLoop($minuend, $subtrahend, $counter, $step);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    public function compileDebugValue($value)
    {
        return $this->compiler->compileDebugValue($value);
    }

    /**
     * @param mixed $sourceIndex
     * @param mixed $line
     * @param mixed $value
     *
     * @return void
     */
    public function debugOfRule($sourceIndex, $line, $value)
    {
        $this->compiler->debugOfRule($sourceIndex, $line, $value);
    }

    /**
     * @param mixed $message
     * @param mixed $deprecation
     * @param mixed $span
     * @param mixed $labels
     * @param bool  $trace
     *
     * @return void
     */
    public function warnWithTrace($message, $deprecation = false, $span = null, $labels = null, $trace = true)
    {
        $this->compiler->warnWithTrace($message, $deprecation, $span, $labels, $trace);
    }

    /**
     * @param mixed $sourceIndex
     * @param mixed $line
     * @param mixed $value
     *
     * @return mixed
     */
    public function errorOfRule($sourceIndex, $line, $value)
    {
        return $this->compiler->errorOfRule($sourceIndex, $line, $value);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    public function calculationVariable($value)
    {
        return $this->compiler->calculationVariable($value);
    }

    /**
     * Identifies the list: a part of the name of the files of the cache
     *
     * @return string
     */
    public static function signature()
    {
        static $signature = null;

        if ($signature === null) {
            $signature = substr(sha1(implode(',', self::METHODS) . ';' . implode(',', self::PROPERTIES) . ';' . implode(',', self::STATICS)), 0, 12);
        }

        return $signature;
    }

    /**
     * The members of the compiler a piece of PHP code uses: methods as
     * `name()`, properties as `name`, static properties as `::$name`
     *
     * @param string $code
     *
     * @return list<string>
     */
    public static function references($code)
    {
        $references = [];

        if (preg_match_all('/\$this->(\w+)(\(?)/', $code, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $references[$match[1] . ($match[2] === '(' ? '()' : '')] = true;
            }
        }

        if (preg_match_all('/\b(?:static|self)::(\$?\w+\(?)/', $code, $matches)) {
            foreach ($matches[1] as $name) {
                $references['::' . (substr($name, -1) === '(' ? $name . ')' : $name)] = true;
            }
        }

        $references = array_keys($references);
        sort($references);

        return $references;
    }

    /**
     * The members of the compiler a piece of PHP code uses without them
     * being in the list
     *
     * @param string $code
     *
     * @return list<string>
     */
    public static function unknownReferences($code)
    {
        static $known = null;

        if ($known === null) {
            $known = [];

            foreach (self::METHODS as $name) {
                $known[$name . '()'] = true;
            }

            foreach (self::PROPERTIES as $name) {
                $known[$name] = true;
            }

            foreach (self::STATICS as $name) {
                $known['::$' . $name] = true;
            }
        }

        $unknown = [];

        foreach (self::references($code) as $reference) {
            if (! isset($known[$reference])) {
                $unknown[] = $reference;
            }
        }

        return $unknown;
    }
}
