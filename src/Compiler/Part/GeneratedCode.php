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

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\CodeCache\ChildReference;
use Shyim\ScssPhp\CodeCache\FunctionCompiler;
use Shyim\ScssPhp\CodeCache\Runtime;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * The side of the compiler the generated PHP code calls: see
 * CodeCache\FunctionCompiler for the code, and CodeCache\Runtime for the list
 * of what it may use of the compiler, here and in the rest of it.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait GeneratedCode
{
    /**
     * Evaluates the statements of a stylesheet: as generated code when it has
     * some
     *
     * @param Block       $tree
     * @param OutputBlock $out
     *
     * @return void
     */
    private function compileTreeStatements(Block $tree, OutputBlock $out)
    {
        if (
            $this->generateFunctionCode === false
            || ($tree->compiled !== null ? $tree->compiled === false : ! $this->generateFunctionCode)
        ) {
            $this->generatedCodeCalls[5]++;
            $this->compileChildrenNoReturn($tree->children, $out);

            return;
        }

        if ($tree->bound === null || $tree->bound[0] !== $this) {
            if ($tree->compiled === null) {
                // (all of the stylesheet: this is how the generated code gets tested)
                $tree->compiled = $this->evaluateGeneratedCode((new FunctionCompiler())->compileTree($tree));
            }

            $tree->bound = [
                $this,
                $tree->compiled instanceof \Closure ? \Closure::bind($tree->compiled, $this->generatedCodeRuntime(), Runtime::class) : null,
            ];
        }

        $body = $tree->bound[1];

        if ($body === null) {
            $this->generatedCodeCalls[5]++;
            $this->compileChildrenNoReturn($tree->children, $out);

            return;
        }

        // the frame compileChildrenNoReturn() adds
        $this->generatedCodeCalls[4]++;
        $this->pushCallStack('');
        $body($out, null);
        $this->popCallStack();
    }

    /**
     * What the generated code is bound to: its methods are the ones of the
     * compiler the code may call, its properties the ones it may use
     *
     * @return Runtime
     */
    private function generatedCodeRuntime()
    {
        if ($this->runtime === null) {
            $runtime = new Runtime(
                $this,
                [
                    &$this->definedFunctions,
                    &$this->userFunctions,
                    &$this->rootEnv,
                    &$this->warnGlobalBuiltIn,
                ],
                $this->mapFunctions
            );
            $runtime->sourceIndex = &$this->sourceIndex;
            $runtime->sourceLine = &$this->sourceLine;
            $runtime->sourceColumn = &$this->sourceColumn;
            // set by the generated code
            $runtime->positionIsSet = $this->positionIsSet;
            $this->positionIsSet = &$runtime->positionIsSet;
            $runtime->env = &$this->env;
            $runtime->storeEnv = &$this->storeEnv;
            $runtime->usesModules = &$this->usesModules;
            $runtime->variableSpans = &$this->variableSpans;
            $this->runtime = $runtime;
        }

        return $this->runtime;
    }

    /**
     * @param array{string, list<mixed>} $generated the code of a closure, and the values it refers to as `$k`
     *
     * @return \Closure
     */
    private function evaluateGeneratedCode(array $generated)
    {
        $k = [];

        foreach ($generated[1] as $value) {
            $k[] = $value instanceof ChildReference ? $value->resolve() : $value;
        }

        return eval('return ' . $generated[0] . ';');
    }

    /**
     * Evaluates a statement the generated code leaves to the compiler, the way
     * compileChildrenNoReturn() does it
     *
     * @internal
     *
     * @param array<mixed> $statement
     * @param OutputBlock  $out
     * @param Block|null   $selfParent
     *
     * @return void
     */
    public function generatedStatement(array $statement, OutputBlock $out, $selfParent)
    {
        if ($selfParent && isset($statement[1]) && \is_object($statement[1]) && $statement[1] instanceof Block) {
            $oldSelfParent = $statement[1]->selfParent;
            $statement[1]->selfParent = $selfParent;
            $ret = $this->compileChild($statement, $out);
            $statement[1]->selfParent = $oldSelfParent;
        } else {
            if ($selfParent && ($statement[0] === Type::T_INCLUDE || $statement[0] === Type::T_EXTEND)) {
                $statement['selfParent'] = $selfParent;
            }

            $ret = $this->compileChild($statement, $out);
        }

        if (isset($ret)) {
            throw $this->error('This at-rule is not allowed here.');
        }
    }

    /**
     * The body of a function as generated code, if it has one that can be used
     * for this call
     *
     * @param CallableBlock $func
     *
     * @return \Closure|null
     */
    private function generatedBody(CallableBlock $func)
    {
        // The variables of a function declared in a rule or a mixin are not only
        // its own. (The function of a module is called in the scope of its module.)
        if ($func->parentEnv !== $this->rootEnv) {
            return null;
        }

        if ($func->bound !== null && $func->bound[0] === $this) {
            return $func->bound[1];
        }

        if ($func->compiled === null && $this->generateFunctionCode) {
            $generator = new FunctionCompiler();
            $generated = $func->type === Type::T_MIXIN ? $generator->compileMixin($func) : $generator->compile($func);
            $func->compiled = false;

            if ($generated !== null) {
                $func->compiled = $this->evaluateGeneratedCode($generated);
            }
        }

        // kept by the block rather than by its id, which another block gets once this one is gone
        $body = $func->compiled instanceof \Closure ? \Closure::bind($func->compiled, $this->generatedCodeRuntime(), Runtime::class) : null;
        $func->bound = [$this, $body];

        return $body;
    }

    /**
     * Calls a function with the values of its arguments, the way a call found
     * in an expression is evaluated
     *
     * @internal
     *
     * @param string                    $name
     * @param array{int, int, int}|null $span
     * @param array<mixed>              $argValues
     *
     * @return array<mixed>|Number
     */
    public function callFromGeneratedCode($name, $span, array $argValues)
    {
        $callSpan = $this->callSpan;
        $callName = $this->callName;
        $this->callSpan = $span;
        $this->callName = $name;

        try {
            $result = $this->fncall($name, $argValues);
        } finally {
            $this->callSpan = $callSpan;
            $this->callName = $callName;
        }

        return $result instanceof Number && $result->getSlash() !== null
            ? $this->withoutSlash($result, ['span' => $span])
            : $result;
    }

    /**
     * Calls a function with the values of its arguments, all of them given by
     * position: a built-in function with one list of parameters is called
     * directly, where the regular call looks for a function of that name in
     * each scope, matches the arguments with the parameters and evaluates them.
     *
     * @internal
     *
     * @param string                    $name
     * @param array{int, int, int}|null $span
     * @param list<array<mixed>|Number> $values
     *
     * @return array<mixed>|Number
     */
    public function callBuiltInFromGeneratedCode($name, $span, array $values)
    {
        // Direct fast path for the three hottest built-in functions in generated
        // code (`map-get`, `map-has-key`, `type-of`), skipping parameter sorting,
        // rest-list allocation, and dynamic dispatch.
        if (! $this->usesModules && ! $this->warnGlobalBuiltIn) {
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

                if (
                    $val instanceof Number
                        ? $val->getSlash() === null
                        : ($val[0] === Type::T_KEYWORD || $val[0] === Type::T_STRING || $val[0] === Type::T_MAP
                            || $val[0] === Type::T_NULL || $val[0] === Type::T_COLOR
                            || ($val[0] === Type::T_LIST && ! (isset($val[3]) && \is_array($val[3]))))
                ) {
                    return $this->libTypeOf($values);
                }
            }
        }

        if (isset($this->directBuiltIns[$name])) {
            $entry = $this->directBuiltIns[$name];
        } elseif (isset(self::$builtinFunctions[$name])) {
            $entry = $this->findDirectBuiltIn($name);
        } else {
            $entry = false;
        }

        if (
            $entry !== false && ! $this->usesModules
            && ! isset($this->definedFunctions[$entry[3]]) && ! isset($this->userFunctions[$entry[3]])
            && ($count = \count($values)) >= $entry[2] && ($count <= \count($entry[1]) || $entry[4] !== null)
        ) {
            $sorted = [];

            foreach ($entry[1] as $i => $parameter) {
                if ($i >= $count) {
                    $value = $parameter[1];
                } else {
                    $value = $values[$i];

                    if ($value instanceof Number) {
                        if ($value->getSlash() !== null) {
                            $sorted = null;
                            break;
                        }
                    } else {
                        switch ($value[0]) {
                            case Type::T_COLOR:
                                // what a function makes of a color is not written like the color was
                                unset($value['format']);
                                break;

                            case Type::T_LIST:
                                if (isset($value[3]) && \is_array($value[3])) {
                                    $sorted = null;
                                    break 2;
                                }
                                break;

                            case Type::T_KEYWORD:
                                if ($value === [Type::T_KEYWORD, 'null']) {
                                    $value = null;
                                }
                                break;

                            case Type::T_STRING:
                            case Type::T_NULL:
                            case Type::T_MAP:
                            case Type::T_FUNCTION:
                            case Type::T_FUNCTION_REFERENCE:
                                break;

                            default:
                                // a value the compiler has something to do with before the call
                                $sorted = null;
                                break 2;
                        }
                    }
                }

                $sorted[] = $value;
            }

            if ($sorted !== null && $entry[4] !== null) {
                // the arguments after the declared ones
                $rest = [];

                for ($i = \count($entry[1]); $i < $count; $i++) {
                    $value = $values[$i];

                    if (
                        $value instanceof Number
                            ? $value->getSlash() !== null
                            : $value[0] !== Type::T_KEYWORD && $value[0] !== Type::T_STRING
                    ) {
                        $sorted = null;
                        break;
                    }

                    $rest[] = $value;
                }

                if ($sorted !== null) {
                    $sorted[] = [Type::T_LIST, ',', $rest, []];
                }
            }

            if ($sorted !== null) {
                $callSpan = $this->callSpan;
                $callName = $this->callName;
                $this->callSpan = $span;
                $this->callName = $name;

                try {
                    // a direct call is the call of a global function
                    $global = $entry[5];
                    $this->globalBuiltInCall = $global !== null;

                    if ($this->warnGlobalBuiltIn && $global !== null && $global[1] !== null) {
                        $this->warnForGlobalBuiltIn($global[0], $global[1]);
                    }

                    $result = $entry[0][0]->{$entry[0][1]}($sorted);

                    if (! isset($result)) {
                        // the function leaves the call as it is, with the values of its arguments
                        $argValues = [];

                        foreach ($values as $value) {
                            $argValues[] = [null, $value, false];
                        }

                        $result = $this->fncall(
                            [Type::T_FUNCTION, strtolower($name), [Type::T_LIST, ',', []], 'native'],
                            $argValues
                        );
                    }
                } finally {
                    $this->callSpan = $callSpan;
                    $this->callName = $callName;
                }

                return $result instanceof Number && $result->getSlash() !== null
                    ? $this->withoutSlash($result, ['span' => $span])
                    : $result;
            }
        }

        $argValues = [];

        foreach ($values as $value) {
            $argValues[] = [null, $value, false];
        }

        return $this->callFromGeneratedCode($name, $span, $argValues);
    }

    /**
     * @param string $name
     *
     * @return array{array<mixed>, list<array{string, mixed, bool}>, int, string, string|null, array{string, string|null}|null}|false
     */
    private function findDirectBuiltIn($name)
    {
        $normalizedName = $this->normalizeName($name);
        $entry = false;

        if (! isset(self::$builtinFunctions[$name])) {
            // Not known yet as a built-in function with a standard name (finding it
            // out may come with a warning): asked again the next time.
            return false;
        }

        if (
            ! isset($this->definedFunctions[$normalizedName]) && ! isset($this->userFunctions[$normalizedName])
            && ! $this->usesModules && strpos($name, '.') === false
        ) {
            $reference = $this->getFunctionReference($name);
            static $special = [
                'libIf' => true, 'libMin' => true, 'libMax' => true,
                'libRgb' => true, 'libRgba' => true, 'libHsl' => true, 'libHsla' => true,
                'libHwb' => true, 'libLab' => true, 'libLch' => true, 'libOklab' => true, 'libOklch' => true,
                'libColor' => true,
            ];

            if (
                $reference !== static::$null && $reference[0] === Type::T_FUNCTION_REFERENCE
                && $reference[1] === 'native' && isset(self::$builtinFunctions[$name])
                && \is_array($reference[3]) && \is_string($reference[3][1]) && ! isset($special[$reference[3][1]])
                && \is_array($reference[4]) && ! \is_array(reset($reference[4]))
            ) {
                $prototype = $this->parseFunctionPrototype($reference[4]);
                $parameters = [];
                $required = 0;

                foreach ($prototype['arguments'] as $argument) {
                    $default = $argument[2];

                    if ($default === null) {
                        if ($required !== \count($parameters)) {
                            $parameters = null;
                            break;
                        }

                        $required++;
                    } elseif ($default === [Type::T_KEYWORD, 'null']) {
                        $default = null;
                    } elseif (
                        $default instanceof Number
                            ? $default->getSlash() !== null
                            : ! \in_array($default[0], [Type::T_KEYWORD, Type::T_NULL], true)
                    ) {
                        // a default value to evaluate
                        $parameters = null;
                        break;
                    }

                    $parameters[] = [$argument[1], $default, $argument[2] !== null];
                }

                if ($parameters !== null) {
                    $entry = [
                        $reference[3],
                        $parameters,
                        $required,
                        $normalizedName,
                        $prototype['rest_argument'],
                        self::GLOBAL_BUILTIN_MODULES[$reference[3][1]] ?? null,
                    ];
                }
            } elseif ($reference !== static::$null && $reference[1] === 'native') {
                // not known yet as a function to call directly: asked again the next time
                return false;
            }
        }

        return $this->directBuiltIns[$name] = $entry;
    }

    /**
     * Whether `if()` is the built-in function, which only evaluates the
     * argument it returns
     *
     * @internal
     *
     * @return bool
     */
    public function generatedIfIsBuiltIn()
    {
        if (! $this->usesModules && ! isset($this->definedFunctions['if']) && ! isset($this->userFunctions['if'])) {
            return true;
        }

        $reference = $this->getFunctionReference('if');

        return $reference !== static::$null && $reference[0] === Type::T_FUNCTION_REFERENCE
            && $reference[1] === 'native' && \is_array($reference[3]) && $reference[3][1] === 'libIf';
    }

    /**
     * A map literal with keys which are not plain values, given with the
     * values of its keys and of its values
     *
     * @internal
     *
     * @param array<mixed> $map
     *
     * @return array<mixed>
     */
    public function generatedMap(array $map)
    {
        if (\count($map[1]) > 1) {
            $this->assertDistinctMapKeys($map[1]);
        }

        return $map;
    }

    /**
     * A division written with `/`, given with the values of its operands
     *
     * @internal
     *
     * @param array<mixed>        $node  the operation as it is written, which the warning shows
     * @param array<mixed>|Number $left
     * @param array<mixed>|Number $right
     *
     * @return array<mixed>|Number
     */
    public function generatedDivision(array $node, $left, $right)
    {
        if ($left instanceof Number && $right instanceof Number && empty($node[7])) {
            if (! $this->isQuiet) {
                $this->warnAboutDivision($node);
            }

            return $this->opDivNumberNumber($left, $right);
        }

        $node[2] = $left;
        $node[3] = $right;

        return $this->reduce($node);
    }

    /**
     * An assignment with `!global`, given with the value to assign
     *
     * @internal
     *
     * @param array<mixed> $statement
     *
     * @return void
     */
    public function generatedGlobalAssignment(array $statement)
    {
        $this->compileChild($statement, new OutputBlock());
    }

    /**
     * The types of the statements of a block, which may be generated code
     *
     * @param array<mixed> $statements
     *
     * @return list<string|null>
     */
    private static function statementTypes(array $statements)
    {
        if (isset($statements[0][0]) && $statements[0][0] === Type::T_GENERATED) {
            return $statements[0]['types'];
        }

        $types = [];

        foreach ($statements as $statement) {
            $types[] = $statement[0];
        }

        return $types;
    }

    /**
     * The numbers a loop subtracting a number from another one for as long as
     * it is not smaller, while counting, gives: see runSubtractionLoop()
     *
     * @internal
     *
     * @param mixed  $minuend
     * @param mixed  $subtrahend
     * @param mixed  $counter
     * @param Number $step
     *
     * @return array{Number, Number}|null the minuend and the counter after the iterations which could be
     *                                    computed this way, if any
     */
    public function generatedSubtractionLoop($minuend, $subtrahend, $counter, Number $step)
    {
        if (
            ! $minuend instanceof Number || ! $subtrahend instanceof Number || ! $counter instanceof Number
            || $minuend->getNumeratorUnits() !== $subtrahend->getNumeratorUnits()
            || $minuend->getDenominatorUnits() !== $subtrahend->getDenominatorUnits()
            || $counter->getNumeratorUnits() !== [] || $counter->getDenominatorUnits() !== []
        ) {
            return null;
        }

        $x = $minuend->getDimension();
        $y = $subtrahend->getDimension();
        $count = $counter->getDimension();
        $increment = $step->getDimension();
        $iterations = 0;

        // the operations of Number::greaterThanOrEqual(), Number::minus() and Number::plus()
        while ($x >= $y) {
            $difference = $x - $y;

            if ($difference === $x) {
                // nothing changes anymore
                break;
            }

            $x = $difference;
            $count = $count + $increment;
            $iterations++;
        }

        if ($iterations === 0) {
            return null;
        }

        return [
            new Number($x, $minuend->getNumeratorUnits(), $minuend->getDenominatorUnits()),
            new Number($count, [], []),
        ];
    }

    /**
     * Where the list of an `@each` rule is written: where the variable was
     * declared, for a variable
     *
     * @internal
     *
     * @param array<mixed>|null $span
     * @param string|null       $variable
     *
     * @return array<mixed>
     */
    public function generatedEachNode($span, $variable)
    {
        if ($variable !== null && isset($this->variableSpans[$variable])) {
            return ['span' => $this->variableSpans[$variable]];
        }

        return ['span' => $span];
    }
}
