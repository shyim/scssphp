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

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\Block\ContentBlock;
use Shyim\ScssPhp\Block\EachBlock;
use Shyim\ScssPhp\Block\ElseBlock;
use Shyim\ScssPhp\Block\ElseifBlock;
use Shyim\ScssPhp\Block\ForBlock;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Block\MediaBlock;
use Shyim\ScssPhp\Block\WhileBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Parser;
use Shyim\ScssPhp\Type;

/**
 * Writes the body of a `@function` as the code of a PHP closure (experimental).
 *
 * The closure is bound to the compiler and called with the arguments of the
 * call, once they are bound to the parameters. The variables of the function
 * are PHP variables: no scope object, no lookup by name, no walk through the
 * tree of the statements. What an expression does to its operands is left to
 * the compiler: the generated code calls it with the values in place of the
 * expressions they come from, except for the arithmetic and the comparisons
 * of two numbers.
 *
 * Only the functions made of what is known to behave the same way are
 * written: compile() returns null for the others, which are evaluated by the
 * compiler as before.
 *
 * @internal
 */
final class FunctionCompiler
{
    private const NUMBER = '\\' . Number::class;

    /**
     * Functions which look at the scope they are called from, or at the way
     * their arguments are written.
     */
    private const UNSUPPORTED_CALLS = [
        'variable-exists' => true, 'min' => true, 'max' => true,
    ];

    private const COLOR_FUNCTIONS = ['rgb' => true, 'rgba' => true, 'hsl' => true, 'hsla' => true, 'hwb' => true];

    private const ARITHMETIC = ['+' => 'plus', '-' => 'minus', '*' => 'times'];

    private const COMPARISONS = [
        '<' => 'lessThan', '>' => 'greaterThan', '<=' => 'lessThanOrEqual', '>=' => 'greaterThanOrEqual',
    ];

    /**
     * @var list<mixed> the values the code refers to as `$k[n]`
     */
    private $constants = [];

    /**
     * @var array<string, true> the variables known to be assigned at this point
     */
    private $assigned = [];

    /**
     * @var int
     */
    private $counter = 0;

    /**
     * @var array<string, true> the variables the function or mixin assigns, or loops with
     */
    private $declared = [];

    /**
     * @var list<string> the variables `variable-exists()` is called with
     */
    private $queriedVariables = [];

    /**
     * @var int|null the line of this file which gave up on the last function or mixin, to find out why
     */
    public $unsupportedAt;

    /**
     * @var string|null the code last written for a text or for selectors holding no expression
     */
    private $lastPlain;

    /**
     * @var bool whether the variables are kept by the compiler, in its scopes, rather than as PHP variables
     */
    private $isScoped = false;

    /**
     * @var bool whether the code is the one of a mixin: its statements write CSS
     */
    private $isMixin = false;

    /**
     * @var array<string, true> the variables of the function or mixin
     */
    private $locals = [];

    /**
     * @param CallableBlock $function
     *
     * @return array{string, list<mixed>}|null the code of the closure and the values of its `$k`
     */
    public function compile(CallableBlock $function)
    {
        return $this->compileCallable($function, false);
    }

    /**
     * Writes the body of a `@mixin` as the code of a PHP closure.
     *
     * The closure is called with the arguments of the `@include` rule, the
     * block the mixin writes to, and the block standing for the parent selector
     * in `@at-root`, if any. The statements writing CSS are given to the
     * compiler, with values in place of the expressions they hold; the
     * statements of the rules, of the `@media` rules and of the blocks passed
     * to other mixins are closures sharing the variables of the mixin.
     *
     * @param CallableBlock $mixin
     *
     * @return array{string, list<mixed>}|null the code of the closure and the values of its `$k`
     */
    public function compileMixin(CallableBlock $mixin)
    {
        return $this->compileCallable($mixin, true);
    }

    /**
     * Writes the statements of a stylesheet as the code of a PHP closure.
     *
     * The variables are the ones of the stylesheet, or the ones of its rules,
     * which the mixins and functions it calls read and assign: they stay in
     * the scopes of the compiler. The code evaluates the expressions and the
     * control directives, gives the rules and the `@media` rules to the
     * compiler with a closure as their statements, and any other statement as
     * it is. This path exercises whole stylesheets in code generation tests.
     *
     * @param Block $tree
     *
     * @return array{string, list<mixed>} the closure and its constants
     */
    public function compileTree(Block $tree)
    {
        $this->constants = [];
        $this->assigned = [];
        $this->locals = [];
        $this->declared = [];
        $this->queriedVariables = [];
        $this->counter = 0;
        $this->isMixin = true;
        $this->isScoped = true;

        $code = $this->scopedStatements($tree, 1);

        return ["function (\$out, \$sp) use (\$k) {\n" . $code . '}', $this->constants];
    }

    /**
     * @param Block $owner the block the statements are the ones of
     * @param int   $depth
     *
     * @return string
     */
    private function scopedStatements(Block $owner, $depth)
    {
        $code = '';
        $indent = str_repeat('    ', $depth);

        foreach ($owner->children as $index => $statement) {
            $compiled = null;

            if (\is_array($statement) && isset($statement[0])) {
                // what was written for a statement which turns out not to be supported is dropped
                $constants = \count($this->constants);

                try {
                    $compiled = $this->scopedStatement($statement, $owner, $index, $depth);
                } catch (UnsupportedCode $e) {
                    array_splice($this->constants, $constants);
                }
            }

            if ($compiled === null) {
                // evaluated by the compiler
                $compiled = $indent . '$this->generatedStatement('
                    . $this->constant(new ChildReference($owner, $index)) . ", \$out, \$sp);\n";
            }

            $code .= $compiled;
        }

        return $code;
    }

    /**
     * The code of a statement, null for the statements given to the compiler
     * as they are
     *
     * @param array<mixed> $statement
     * @param Block        $owner
     * @param int|string   $index
     * @param int          $depth
     *
     * @return string|null
     */
    private function scopedStatement(array $statement, Block $owner, $index, $depth)
    {
        $indent = str_repeat('    ', $depth);
        $position = $this->position($statement);
        $position = $position !== '' ? $indent . $position . "\n" : '';

        switch ($statement[0]) {
            case Type::T_ASSIGN:
                $target = $statement[1];

                if (
                    ! \is_array($target) || ! \array_key_exists(2, $statement)
                    || ! empty($statement[3])
                ) {
                    return null;
                }

                if ($this->isConstant($statement[2])) {
                    // nothing to gain
                    return null;
                }

                $reference = $this->constant(new ChildReference($owner, $index));

                if ($target[0] !== Type::T_VARIABLE) {
                    // a declaration: given with its value
                    $node = '$n' . ++$this->counter;

                    return $position . $indent . $node . ' = ' . $reference . ";\n"
                        . $indent . $node . '[2] = ' . $this->expression($statement[2]) . ";\n"
                        . ($position !== '' ? $indent . "\$this->positionIsSet = true;\n" : '')
                        . $indent . '$this->generatedStatement(' . $node . ", \$out, \$sp);\n";
                }

                if (! \is_string($target[1]) || strpos($target[1], '.') !== false) {
                    return null;
                }

                $code = $indent . "if (\$this->usesModules) {\n"
                    // (the variable may be the one of a module)
                    . $indent . '    $this->generatedStatement(' . $reference . ", \$out, \$sp);\n"
                    . $indent . "} else {\n";

                if (isset($statement['valueSpan'])) {
                    $code .= $indent . '    $this->variableSpans[' . var_export(str_replace('-', '_', $target[1]), true)
                        . '] = ' . $this->plain($statement['valueSpan']) . ";\n";
                }

                return $position . $code . $indent . '    $this->assignLocalVariable(' . var_export($target[1], true) . ', '
                    . $this->withoutSlash($statement[2]) . ', ' . $reference . "[2]);\n" . $indent . "}\n";

            case Type::T_BLOCK:
            case Type::T_MEDIA:
                $block = $statement[1];

                if (
                    ! $block instanceof Block || ! $block->children
                    || ($statement[0] === Type::T_BLOCK ? \get_class($block) !== Block::class : ! $block instanceof MediaBlock)
                ) {
                    return null;
                }

                $id = ++$this->counter;
                $copy = '$b' . $id;
                $node = '$n' . $id;
                $original = $this->constant($block);

                // (the statement itself, which may come with its position)
                return $indent . $node . ' = ' . $this->constant(new ChildReference($owner, $index)) . ";\n"
                    . $indent . $copy . ' = clone ' . $original . ";\n"
                    . $indent . $copy . '->children = ' . $this->scopedClosure($block, $original, $depth) . ";\n"
                    . $indent . "if (\$sp) {\n" . $indent . '    ' . $copy . "->selfParent = \$sp;\n" . $indent . "}\n"
                    . $indent . $node . '[1] = ' . $copy . ";\n"
                    . $indent . '$this->compileChild(' . $node . ", \$out);\n"
                    . ($statement[0] === Type::T_BLOCK
                        // what the compiler found out about the selectors, for the next copy
                        ? $indent . 'if (! \is_array(' . $original . "->selectorInfo)) {\n"
                            . $indent . '    ' . $original . '->selectorInfo = ' . $copy . "->selectorInfo;\n" . $indent . "}\n"
                        : '');

            case Type::T_INCLUDE:
                $content = isset($statement[3]) ? $statement[3] : null;
                $hasContent = $content instanceof ContentBlock && $content->children;
                $arguments = null;

                if (\is_array($statement[2]) && $statement[2]) {
                    $constants = \count($this->constants);

                    try {
                        $isConstant = true;

                        foreach ($statement[2] as $argument) {
                            $isConstant = $isConstant && \is_array($argument) && \array_key_exists(1, $argument)
                                && $this->isConstant($argument[1]);
                        }

                        $arguments = $isConstant ? null : $this->arguments($statement[2]);
                    } catch (UnsupportedCode $e) {
                        array_splice($this->constants, $constants);
                    }
                }

                if ($arguments === null && ! $hasContent) {
                    return null;
                }

                $node = '$n' . ++$this->counter;
                $code = $position . $indent . $node . ' = ' . $this->constant(new ChildReference($owner, $index)) . ";\n";

                if ($arguments !== null) {
                    $code .= $indent . $node . '[2] = ' . $arguments . ";\n";
                }

                if ($hasContent) {
                    $code .= $indent . $node . '[3] = clone ' . $node . "[3];\n"
                        . $indent . $node . '[3]->children = ' . $this->scopedClosure($content, $node . '[3]', $depth) . ";\n";
                }

                return $code . ($position !== '' && $arguments !== null ? $indent . "\$this->positionIsSet = true;\n" : '')
                    . $indent . '$this->generatedStatement(' . $node . ", \$out, \$sp);\n";

            case Type::T_IF:
                $if = $statement[1];

                if (! $if instanceof IfBlock) {
                    return null;
                }

                $code = $position . $indent . 'if (' . $this->condition($if->cond, true) . ") {\n"
                    . $this->scopedBranch($if, $depth + 1);

                foreach ($if->cases as $case) {
                    if ($case instanceof ElseifBlock) {
                        $code .= $indent . '} elseif (' . $this->condition($case->cond) . ") {\n";
                    } elseif ($case instanceof ElseBlock) {
                        $code .= $indent . "} else {\n";
                    } else {
                        throw new UnsupportedCode();
                    }

                    $code .= $this->scopedBranch($case, $depth + 1);
                }

                return $code . $indent . "}\n";

            case Type::T_WHILE:
                $while = $statement[1];

                if (! $while instanceof WhileBlock) {
                    return null;
                }

                $loop = $indent . "if (! \$sp && ! \$this->usesModules) {\n"
                    . $indent . '    $this->runSubtractionLoop(' . $this->constant($while) . ");\n" . $indent . "}\n"
                    . $indent . 'while (' . $this->condition($while->cond, true) . ") {\n"
                    . $this->scopedStatements($while, $depth + 1) . $indent . "}\n";

                return $position . ($this->declaresVariables($while) ? $this->controlFrame($loop, $indent) : $loop);

            case Type::T_EACH:
                $each = $statement[1];

                if (! $each instanceof EachBlock || ! $each->vars) {
                    return null;
                }

                $id = ++$this->counter;
                $inner = $indent . '    ';
                $list = $each->list;
                $listName = ! $list instanceof Number && $list[0] === Type::T_VARIABLE && \is_string($list[1])
                    ? str_replace('-', '_', $list[1])
                    : null;
                $node = '$this->generatedEachNode(' . $this->plain($each->listSpan) . ', '
                    . var_export($listName, true) . ')';
                $code = $position . $indent . '$e' . $id . ' = $this->coerceList(' . $this->expression($list)
                    . ")[2];\n"
                    . $indent . "\$this->pushEnv()->isControlFlow = true;\n"
                    . $indent . 'foreach ($e' . $id . ' as $i' . $id . ") {\n";

                if (\count($each->vars) === 1) {
                    $code .= $inner . '$this->set(' . var_export($each->vars[0], true) . ', '
                        . $this->itemWithoutSlash('$i' . $id, $node) . ", true);\n";
                } else {
                    $code .= $inner . '$x' . $id . ' = $this->coerceList($i' . $id . ")[2];\n";

                    foreach ($each->vars as $i => $variable) {
                        $code .= $inner . '$i' . $id . ' = $x' . $id . '[' . $i . "] ?? static::\$null;\n"
                            . $inner . '$this->set(' . var_export($variable, true) . ', '
                            . $this->itemWithoutSlash('$i' . $id, $node) . ", true);\n";
                    }
                }

                return $code . $this->scopedStatements($each, $depth + 1) . $indent . "}\n"
                    . $indent . "\$this->popEnv();\n";

            case Type::T_FOR:
                $for = $statement[1];

                if (! $for instanceof ForBlock || ! \is_string($for->var)) {
                    return null;
                }

                $id = ++$this->counter;
                $inner = $indent . '    ';

                return $position
                    . $indent . '$a' . $id . ' = $this->assertNumber(' . $this->expression($for->start, true) . ");\n"
                    . $indent . '$z' . $id . ' = $this->assertNumber(' . $this->expression($for->end, true) . ");\n"
                    . $indent . '$i' . $id . ' = $this->assertInteger($a' . $id . ");\n"
                    . $indent . '$n' . $id . ' = $a' . $id . "->getNumeratorUnits();\n"
                    . $indent . '$d' . $id . ' = $a' . $id . "->getDenominatorUnits();\n"
                    . $indent . '$z' . $id . ' = $this->assertInteger($z' . $id . '->coerce($n' . $id . ', $d' . $id . "));\n"
                    . $indent . '$s' . $id . ' = $i' . $id . ' < $z' . $id . " ? 1 : -1;\n"
                    . $indent . "\$this->pushEnv()->isControlFlow = true;\n"
                    . $indent . "for (;;) {\n"
                    . $inner . 'if (' . ($for->until
                        ? '$i' . $id . ' == $z' . $id
                        : '$i' . $id . ' - $s' . $id . ' == $z' . $id) . ") {\n"
                    . $inner . "    break;\n" . $inner . "}\n"
                    . $inner . '$this->set(' . var_export($for->var, true) . ', new ' . self::NUMBER . '($i' . $id
                    . ', $n' . $id . ', $d' . $id . "), true);\n"
                    . $inner . '$i' . $id . ' += $s' . $id . ";\n"
                    . $this->scopedStatements($for, $depth + 1) . $indent . "}\n"
                    . $indent . "\$this->popEnv();\n";
        }

        return null;
    }

    /**
     * The statements of the branch of an `@if`, with the scope of the variables
     * it declares
     *
     * @param Block $branch
     * @param int   $depth
     *
     * @return string
     */
    private function scopedBranch(Block $branch, $depth)
    {
        if (! $this->declaresVariables($branch)) {
            return $this->scopedStatements($branch, $depth);
        }

        return $this->controlFrame($this->scopedStatements($branch, $depth + 1), str_repeat('    ', $depth), true);
    }

    /**
     * The code around the statements of a control directive declaring
     * variables: they are local to it (see Compiler::closeControlFrame()).
     *
     * @param string $code
     * @param string $indent
     * @param bool   $isIndented whether the code is already written for the `try` block
     *
     * @return string
     */
    private function controlFrame($code, $indent, $isIndented = false)
    {
        $id = ++$this->counter;

        if (! $isIndented) {
            $code = preg_replace('/^(?=.)/m', '    ', $code);
        }

        return $indent . '$f' . $id . " = isset(\$this->storeEnv) ? \$this->storeEnv : \$this->env;\n"
            . $indent . '$p' . $id . ' = $f' . $id . "->controlFrame;\n"
            . $indent . '$f' . $id . "->controlFrame = [];\n"
            . $indent . "try {\n" . $code . $indent . "} finally {\n"
            . $indent . '    $this->closeControlFrame($f' . $id . ', $p' . $id . ");\n" . $indent . "}\n";
    }

    /**
     * Whether a control directive declares variables, see
     * Compiler::declaresVariables()
     *
     * @param Block $block
     *
     * @return bool
     */
    private function declaresVariables(Block $block)
    {
        foreach ($block->children as $child) {
            if ($child[0] === Type::T_ASSIGN) {
                if (! $child[1] instanceof Number && $child[1][0] === Type::T_VARIABLE) {
                    return true;
                }
            } elseif ($child[0] === Type::T_IF) {
                if ($this->declaresVariables($child[1])) {
                    return true;
                }

                foreach ($child[1]->cases as $case) {
                    if ($this->declaresVariables($case)) {
                        return true;
                    }
                }
            } elseif ($child[0] === Type::T_WHILE && $this->declaresVariables($child[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The statements of a block as the single statement the compiler finds in
     * the copy of the block
     *
     * @param Block  $block
     * @param string $original the code of the block
     * @param int    $depth
     *
     * @return string
     */
    private function scopedClosure(Block $block, $original, $depth)
    {
        $types = [];

        foreach ($block->children as $statement) {
            $types[] = \is_array($statement) && isset($statement[0]) ? $statement[0] : null;
        }

        $children = $original . '->children';

        return '[[' . var_export(Type::T_GENERATED, true) . ", function (\$out, \$sp) use (\$k) {\n"
            . $this->scopedStatements($block, $depth + 1) . str_repeat('    ', $depth) . "}, 'types' => "
            . $this->plain($types) . ", 'children' => " . $children . ']]';
    }

    /**
     * @param CallableBlock $callable
     * @param bool          $isMixin
     *
     * @return array{string, list<mixed>}|null
     */
    private function compileCallable(CallableBlock $callable, $isMixin)
    {
        $this->constants = [];
        $this->assigned = [];
        $this->locals = [];
        $this->counter = 0;
        $this->isMixin = $isMixin;
        $this->isScoped = false;
        $this->queriedVariables = [];
        $this->declared = [];
        $arguments = [];

        try {
            $code = '';

            foreach ((array) $callable->args as $argument) {
                $name = $this->localName($argument[0]);
                $arguments[$name] = true;
                $this->assigned[$name] = true;
                $code .= '    $v_' . $name . ' = $s[' . var_export($name, true) . "];\n";
            }

            $code .= $this->statements($callable->children, 1);

            foreach ($this->queriedVariables as $name) {
                if (isset($this->declared[$name]) && ! isset($arguments[$name])) {
                    // `variable-exists()` of a variable of the function
                    throw new UnsupportedCode();
                }
            }
        } catch (UnsupportedCode $e) {
            $this->unsupportedAt = $e->getLine();

            return null;
        }

        if (! $isMixin) {
            return ["function (array \$s) use (\$k) {\n" . $code . "    return null;\n}", $this->constants];
        }

        return ["function (array \$s, \$out, \$sp) use (\$k) {\n" . $code . '}', $this->constants];
    }

    /**
     * @param array<mixed> $statements
     * @param int          $depth
     *
     * @return string
     *
     * @phpstan-impure
     */
    private function statements(array $statements, $depth)
    {
        $code = '';
        $indent = str_repeat('    ', $depth);

        foreach ($statements as $statement) {
            if (! \is_array($statement) || ! isset($statement[0])) {
                throw new UnsupportedCode();
            }

            // (also for the statements given to the compiler: their expressions are evaluated before)
            $position = $this->position($statement);

            if ($position !== '') {
                $code .= $indent . $position . "\n";
            }

            if ($this->isMixin) {
                // the statements writing CSS are given to the compiler
                $written = $this->writtenStatement($statement, $depth);

                if ($written !== null) {
                    $code .= $written;
                    continue;
                }
            }

            switch ($statement[0]) {
                case Type::T_COMMENT:
                    if (! isset($statement[1]) || ! \is_string($statement[1]) || $this->isMixin) {
                        throw new UnsupportedCode();
                    }
                    break;

                case Type::T_ASSIGN:
                    $code .= $this->assignment($statement, $indent);
                    break;

                case Type::T_RETURN:
                    if ($this->isMixin) {
                        throw new UnsupportedCode();
                    }

                    $code .= $indent . 'return ' . $this->withoutSlash($statement[1]) . ";\n";
                    break;

                case Type::T_ERROR:
                    $code .= $indent . 'throw $this->errorOfRule($this->sourceIndex, $this->sourceLine, '
                        . $this->expression($statement[1], true) . ");\n";
                    break;

                case Type::T_WARN:
                    $code .= $indent . '$this->warnWithTrace($this->compileDebugValue('
                        . $this->expression($statement[1], true) . "));\n";
                    break;

                case Type::T_DEBUG:
                    $code .= $indent . '$this->debugOfRule($this->sourceIndex, $this->sourceLine, '
                        . $this->expression($statement[1]) . ");\n";
                    break;

                case Type::T_IF:
                    $code .= $this->ifStatement($statement[1], $depth);
                    break;

                case Type::T_WHILE:
                    $code .= $this->whileStatement($statement[1], $depth);
                    break;

                case Type::T_EACH:
                    $code .= $this->eachStatement($statement[1], $depth);
                    break;

                case Type::T_FOR:
                    $code .= $this->forStatement($statement[1], $depth);
                    break;

                default:
                    throw new UnsupportedCode();
            }
        }

        return $code;
    }

    /**
     * The code of a statement of a mixin writing CSS, null for the other
     * statements
     *
     * @param array<mixed> $statement
     * @param int          $depth
     *
     * @return string|null
     */
    private function writtenStatement(array $statement, $depth)
    {
        $indent = str_repeat('    ', $depth);

        switch ($statement[0]) {
            case Type::T_ASSIGN:
                if (\is_array($statement[1]) && $statement[1][0] === Type::T_VARIABLE) {
                    return null;
                }

                // a declaration
                return $this->given($this->node($statement, [
                    1 => $this->text($statement[1]),
                    2 => $this->expression($statement[2]),
                ]), $indent);

            case Type::T_CUSTOM_PROPERTY:
                return $this->given($this->node($statement, [
                    1 => $this->text($statement[1]),
                    2 => $this->text($statement[2]),
                ]), $indent);

            case Type::T_COMMENT:
                if (! isset($statement[2])) {
                    return $this->given($this->plain($statement), $indent);
                }

                return $this->given($this->node($statement, [2 => $this->commentText($statement[2])]), $indent);

            case Type::T_EXTEND:
                return $this->given($this->node($statement, [1 => $this->selectors($statement[1])]), $indent, true);

            case Type::T_MIXIN_CONTENT:
                if (empty($statement[1])) {
                    return $this->given($this->plain($statement), $indent);
                }

                return $this->given($this->node($statement, [1 => $this->arguments($statement[1])]), $indent);

            case Type::T_INCLUDE:
                return $this->includeStatement($statement, $depth);

            case Type::T_BLOCK:
                $block = $statement[1];

                if (! $block instanceof Block || \get_class($block) !== Block::class || ! \is_array($block->selectors)) {
                    throw new UnsupportedCode();
                }

                return $this->blockStatement($statement, ['selectors' => $this->selectors($block->selectors)], $depth);

            case Type::T_MEDIA:
                $media = $statement[1];

                if (! $media instanceof MediaBlock || $media->queryText === null) {
                    throw new UnsupportedCode();
                }

                return $this->blockStatement($statement, ['queryText' => $this->text($media->queryText)], $depth);
        }

        return null;
    }

    /**
     * The code giving a statement to the compiler
     *
     * @param string $statement    the code of the statement
     * @param string $indent
     * @param bool   $inheritsSelf whether the statement is told about the parent selector of `@at-root`
     *
     * @return string
     */
    private function given($statement, $indent, $inheritsSelf = false)
    {
        // (the position was set before the expressions of the statement were evaluated)
        if (! $inheritsSelf) {
            $node = '$n' . ++$this->counter;

            return $indent . $node . ' = ' . $statement . ";\n"
                . $indent . "\$this->positionIsSet = true;\n"
                . $indent . '$this->compileChild(' . $node . ", \$out);\n";
        }

        $node = '$n' . ++$this->counter;

        return $indent . $node . ' = ' . $statement . ";\n"
            . $indent . "if (\$sp) {\n" . $indent . '    ' . $node . "['selfParent'] = \$sp;\n" . $indent . "}\n"
            . $indent . "\$this->positionIsSet = true;\n"
            . $indent . '$this->compileChild(' . $node . ", \$out);\n";
    }

    /**
     * A rule or a `@media` rule: a copy of its block is given to the compiler,
     * with the values of what its selector or its queries hold, and a closure
     * as its statements
     *
     * @param array<mixed>          $statement
     * @param array<string, string> $properties the code of the properties of the block which hold expressions
     * @param int                   $depth
     *
     * @return string
     */
    private function blockStatement(array $statement, array $properties, $depth)
    {
        $indent = str_repeat('    ', $depth);
        $block = $statement[1];
        $copy = '$b' . ++$this->counter;
        $original = $this->constant($block);

        $code = $indent . $copy . ' = clone ' . $original . ";\n";

        foreach ($properties as $name => $value) {
            if ($value !== $this->lastPlain) {
                // (the property of the copy is the one of the block otherwise)
                $code .= $indent . $copy . '->' . $name . ' = ' . $value . ";\n";
            }
        }

        if ($block->children) {
            $code .= $indent . $copy . '->children = ' . $this->closure($block->children, $original, $depth) . ";\n";
        }

        $code .= $indent . "if (\$sp) {\n" . $indent . '    ' . $copy . "->selfParent = \$sp;\n" . $indent . "}\n"
            . $indent . "\$this->positionIsSet = true;\n"
            . $indent . '$this->compileChild([' . var_export($statement[0], true) . ', ' . $copy . "], \$out);\n";

        if ($statement[0] === Type::T_BLOCK && isset($properties['selectors']) && $properties['selectors'] === $this->lastPlain) {
            // what the compiler found out about the selectors, for the next copy
            $code .= $indent . 'if (! \is_array(' . $original . "->selectorInfo)) {\n"
                . $indent . '    ' . $original . '->selectorInfo = ' . $copy . "->selectorInfo;\n" . $indent . "}\n";
        }

        return $code;
    }

    /**
     * @param array<mixed> $statement
     * @param int          $depth
     *
     * @return string
     */
    private function includeStatement(array $statement, $depth)
    {
        $indent = str_repeat('    ', $depth);

        if (! \is_string($statement[1]) || isset($statement[4])) {
            // a mixin given as a value, or a block with parameters
            throw new UnsupportedCode();
        }

        $replacements = [2 => $this->arguments((array) $statement[2])];
        $code = '';

        if (isset($statement[3])) {
            $content = $statement[3];

            if (! $content instanceof ContentBlock) {
                throw new UnsupportedCode();
            }

            if ($content->children) {
                $copy = '$b' . ++$this->counter;
                $original = $this->constant($content);
                $code .= $indent . $copy . ' = clone ' . $original . ";\n"
                    . $indent . $copy . '->children = ' . $this->closure($content->children, $original, $depth) . ";\n";
                $replacements[3] = $copy;
            }
        }

        return $code . $this->given($this->node($statement, $replacements), $indent, true);
    }

    /**
     * The statements of a block as the single statement the compiler finds in
     * the copy of the block: a closure sharing the variables of the mixin.
     *
     * @param array<mixed> $statements
     * @param string       $block      the code of the block the statements are the ones of
     * @param int          $depth
     *
     * @return string
     */
    private function closure(array $statements, $block, $depth)
    {
        $indent = str_repeat('    ', $depth);
        $types = [];

        foreach ($statements as $statement) {
            $types[] = \is_array($statement) && isset($statement[0]) ? $statement[0] : null;
        }

        // Compile the body first so the capture list includes locals used by nested closures.
        $body = $this->scope($statements, $depth + 1);
        $captures = ['$k'];
        foreach ($this->locals as $name => $_) {
            $captures[] = '&$v_' . $name;
        }

        return '[[' . var_export(Type::T_GENERATED, true) . ', function ($out, $sp) use (' . implode(', ', $captures)
            . ") {\n" . $body . $indent . "}, 'types' => " . $this->plain($types)
            . ", 'children' => " . $block . '->children]]';
    }

    /**
     * The code of the arguments of a mixin or of a block, with the values of
     * the expressions
     *
     * @param array<mixed> $arguments
     *
     * @return string
     */
    private function arguments(array $arguments)
    {
        $items = [];
        $hasWrittenArgument = false;
        $hasEvaluatedArgument = false;

        foreach ($arguments as $argument) {
            if (! \is_array($argument) || ! \array_key_exists(1, $argument)) {
                throw new UnsupportedCode();
            }

            $value = $this->argument($argument[1]);

            if ($value === null) {
                $hasWrittenArgument = true;
            } elseif (! $this->isConstant($argument[1])) {
                $hasEvaluatedArgument = true;
            }

            $items[] = $this->node($argument, [1 => $value !== null ? $value : $this->plain($argument[1])]);
        }

        if ($hasWrittenArgument && $hasEvaluatedArgument) {
            // the arguments would not be evaluated from left to right
            throw new UnsupportedCode();
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * The code of the value of an argument, null for an argument holding no
     * variable which the compiler has something to do with: it is given as it
     * is written (the warning about a number written as a division shows it).
     *
     * @param mixed $node
     *
     * @return string|null
     */
    private function argument($node)
    {
        if (! $this->isConstant($node)) {
            if (
                $this->isScoped && \is_array($node) && $node[0] === Type::T_VARIABLE
                && \is_string($node[1]) && strpos($node[1], '.') === false
            ) {
                // The compiler reads the variable: it knows the big maps and lists it
                // has already been through, where a value would be checked again.
                return $this->plain($node);
            }

            return $this->expression($node);
        }

        return $this->hasDivision($node) ? null : $this->expression($node);
    }

    /**
     * Whether an expression holding no variable has a number written as a
     * division
     *
     * @param mixed $node
     *
     * @return bool
     */
    private function hasDivision($node)
    {
        if ($node instanceof Number) {
            return $node->getSlash() !== null;
        }

        if (! \is_array($node)) {
            return false;
        }

        if (isset($node[0]) && $node[0] === Type::T_EXPRESSION && $node[1] === '/') {
            return true;
        }

        foreach ($node as $item) {
            if ((\is_array($item) || $item instanceof Number) && $this->hasDivision($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The code of a text which may hold interpolations (the name of a
     * property, the value of a custom property, the queries of a `@media`
     * rule): the compiler writes it with the values of the expressions.
     *
     * @param mixed $node
     *
     * @return string
     */
    private function text($node)
    {
        if ($this->isConstant($node)) {
            return $this->lastPlain = $this->plain($node);
        }

        if (! \is_array($node) || $node[0] !== Type::T_STRING) {
            throw new UnsupportedCode();
        }

        return $this->composite($node);
    }

    /**
     * @param mixed $node the text of a comment
     *
     * @return string
     */
    private function commentText($node)
    {
        if (! \is_array($node) || $node[0] !== Type::T_STRING || ! \is_array($node[2])) {
            throw new UnsupportedCode();
        }

        $parts = [];

        foreach ($node[2] as $part) {
            if (\is_string($part)) {
                $parts[] = var_export($part, true);
            } elseif (
                \is_array($part) && $part[0] === Type::T_COMMENT && isset($part[2])
                && \is_array($part[2]) && $part[2][0] === Type::T_INTERPOLATE
            ) {
                // an interpolation, with its text
                $parts[] = $this->node($part, [2 => $this->composite($part[2])]);
            } elseif (\is_array($part) && $part[0] === Type::T_INTERPOLATE) {
                $parts[] = $this->composite($part);
            } else {
                throw new UnsupportedCode();
            }
        }

        return $this->node($node, [2 => '[' . implode(', ', $parts) . ']']);
    }

    /**
     * The code of selectors, with the values of their interpolations
     *
     * @param mixed $selectors
     *
     * @return string
     */
    private function selectors($selectors)
    {
        if (! \is_array($selectors)) {
            throw new UnsupportedCode();
        }

        $isPlain = true;
        $list = [];

        foreach ($selectors as $selector) {
            if (! \is_array($selector)) {
                throw new UnsupportedCode();
            }

            $compounds = [];

            foreach ($selector as $compound) {
                if (! \is_array($compound)) {
                    $compounds[] = $this->plain($compound);
                    continue;
                }

                $parts = [];

                foreach ($compound as $part) {
                    if (! \is_array($part) || $part === [Type::T_SELF]) {
                        $parts[] = $this->plain($part);
                    } elseif ($this->isConstant($part)) {
                        $parts[] = $this->plain($part);
                    } elseif ($part[0] === Type::T_INTERPOLATE || $part[0] === Type::T_STRING) {
                        // (a string: the value of an attribute)
                        $parts[] = $this->composite($part);
                        $isPlain = false;
                    } else {
                        throw new UnsupportedCode();
                    }
                }

                $compounds[] = '[' . implode(', ', $parts) . ']';
            }

            $list[] = '[' . implode(', ', $compounds) . ']';
        }

        if ($isPlain) {
            return $this->lastPlain = $this->plain($selectors);
        }

        return '[' . implode(', ', $list) . ']';
    }

    /**
     * The position of the statement being evaluated, as the compiler keeps it
     *
     * @param array<mixed> $statement
     *
     * @return string
     */
    private function position(array $statement)
    {
        if (isset($statement[Parser::SOURCE_LINE])) {
            $index = isset($statement[Parser::SOURCE_INDEX]) ? $statement[Parser::SOURCE_INDEX] : null;
            $line = $statement[Parser::SOURCE_LINE];
            $column = isset($statement[Parser::SOURCE_COLUMN]) ? $statement[Parser::SOURCE_COLUMN] : -1;
        } elseif (isset($statement[1]) && $statement[1] instanceof Block) {
            $index = $statement[1]->sourceIndex;
            $line = $statement[1]->sourceLine;
            $column = $statement[1]->sourceColumn;
        } else {
            return '';
        }

        return '$this->sourceIndex = ' . $this->plain($index) . '; $this->sourceLine = ' . $this->plain($line)
            . '; $this->sourceColumn = ' . $this->plain($column) . ';';
    }

    /**
     * @param array<mixed> $statement
     * @param string       $indent
     *
     * @return string
     */
    private function assignment(array $statement, $indent)
    {
        $target = $statement[1];

        if (! \is_array($target) || $target[0] !== Type::T_VARIABLE || ! \is_string($target[1])) {
            throw new UnsupportedCode();
        }

        $flags = isset($statement[3]) ? (array) $statement[3] : [];

        if ($flags && array_diff($flags, ['!global', '!default'])) {
            // the variable of a module
            throw new UnsupportedCode();
        }

        if (\in_array('!global', $flags, true)) {
            // the variable of the stylesheet: the compiler assigns it
            return $indent . '$this->generatedGlobalAssignment('
                . $this->node($statement, [2 => $this->expression($statement[2])]) . ");\n";
        }

        $name = $this->localName($target[1]);
        $this->declared[$name] = true;
        $code = '';

        if (isset($statement['valueSpan'])) {
            $code .= $indent . '$this->variableSpans[' . var_export($name, true) . '] = '
                . $this->plain($statement['valueSpan']) . ";\n";
        }

        if ($flags) {
            // `!default`: assigned unless the variable has a value
            $current = '$t' . ++$this->counter;
            $span = \is_array($statement[2]) && isset($statement[2]['span']) ? ['span' => $statement[2]['span']] : [];

            return $code . $indent . $current . ' = $v_' . $name . ' ?? $this->get(' . var_export($target[1], true)
                . ", false);\n"
                . $indent . 'if (' . $current . ' === null || ' . $current . " === static::\$null) {\n"
                . $indent . '    $v_' . $name . ' = $this->withoutSlash(' . $this->expression($statement[2]) . ', '
                . $this->plain($span) . ");\n" . $indent . "}\n";
        }

        $code .= $indent . '$v_' . $name . ' = ' . $this->withoutSlash($statement[2]) . ";\n";
        $this->assigned[$name] = true;

        return $code;
    }

    /**
     * @param IfBlock $if
     * @param int     $depth
     *
     * @return string
     */
    private function ifStatement($if, $depth)
    {
        if (! $if instanceof IfBlock) {
            throw new UnsupportedCode();
        }

        $indent = str_repeat('    ', $depth);
        $code = $indent . 'if (' . $this->condition($if->cond, true) . ") {\n" . $this->scope($if->children, $depth + 1);

        foreach ($if->cases as $case) {
            if ($case instanceof ElseifBlock) {
                $code .= $indent . '} elseif (' . $this->condition($case->cond) . ") {\n";
            } elseif ($case instanceof ElseBlock) {
                $code .= $indent . "} else {\n";
            } else {
                throw new UnsupportedCode();
            }

            $code .= $this->scope($case->children, $depth + 1);
        }

        return $code . $indent . "}\n";
    }

    /**
     * @param WhileBlock $while
     * @param int        $depth
     *
     * @return string
     */
    private function whileStatement($while, $depth)
    {
        if (! $while instanceof WhileBlock) {
            throw new UnsupportedCode();
        }

        $indent = str_repeat('    ', $depth);
        list($before, $after) = $this->scopeOfVariables($while->children, $indent);
        $assigned = $this->assigned;

        // nothing is known to be assigned by an earlier iteration
        $code = $before . $this->subtractionLoop($while, $indent) . $indent . 'while (' . $this->condition($while->cond, true) . ") {\n"
            . $this->statements($while->children, $depth + 1) . $indent . "}\n" . $after;

        $this->assigned = $assigned;

        return $code;
    }

    /**
     * The iterations of a loop subtracting a number from another one for as
     * long as it is not smaller, while counting, computed without the objects
     * of the numbers: the loop of the division functions written before
     * `math.div()`, see Compiler::runSubtractionLoop(). The loop itself follows
     * this code, and takes care of what is left.
     *
     * @param WhileBlock $while
     * @param string     $indent
     *
     * @return string
     */
    private function subtractionLoop(WhileBlock $while, $indent)
    {
        $cond = $while->cond;

        if (
            \count($while->children) !== 2
            || ! \is_array($cond) || $cond[0] !== Type::T_EXPRESSION || $cond[1] !== '>='
            || ! \is_array($cond[2]) || $cond[2][0] !== Type::T_VARIABLE || ! \is_string($cond[2][1])
            || ! \is_array($cond[3]) || $cond[3][0] !== Type::T_VARIABLE || ! \is_string($cond[3][1])
        ) {
            return '';
        }

        if (strpos($cond[2][1] . $cond[3][1], '.') !== false) {
            return '';
        }

        $minuend = $this->localName($cond[2][1]);
        $subtrahend = $this->localName($cond[3][1]);
        $counter = null;
        $step = null;
        $hasSubtraction = false;
        $last = $while->children[1];

        foreach ($while->children as $statement) {
            if (
                $statement[0] !== Type::T_ASSIGN || ! empty($statement[3]) || isset($statement['valueSpan'])
                || ! isset($statement[Parser::SOURCE_LINE])
                || ! \is_array($statement[1]) || $statement[1][0] !== Type::T_VARIABLE
                || ! \is_string($statement[1][1])
                || ! \is_array($statement[2]) || $statement[2][0] !== Type::T_EXPRESSION
                || ! \is_array($statement[2][2]) || $statement[2][2][0] !== Type::T_VARIABLE
                || $statement[2][2][1] !== $statement[1][1]
            ) {
                return '';
            }

            $target = $this->localName($statement[1][1]);
            $value = $statement[2];

            if (
                ! $hasSubtraction && $target === $minuend && $value[1] === '-'
                && \is_array($value[3]) && $value[3][0] === Type::T_VARIABLE && \is_string($value[3][1])
                && $this->localName($value[3][1]) === $subtrahend
            ) {
                $hasSubtraction = true;
            } elseif (
                $counter === null && $value[1] === '+' && $value[3] instanceof Number
                && $value[3]->getNumeratorUnits() === [] && $value[3]->getDenominatorUnits() === []
                && $value[3]->getSlash() === null
            ) {
                $counter = $target;
                $step = $value[3];
            } else {
                return '';
            }
        }

        if (
            ! $hasSubtraction || $counter === null || $step === null
            || \count(array_unique([$minuend, $subtrahend, $counter])) !== 3
        ) {
            return '';
        }

        $result = '$r' . ++$this->counter;

        return $indent . 'if (isset($v_' . $minuend . ', $v_' . $subtrahend . ', $v_' . $counter . ') && ('
            . $result . ' = $this->generatedSubtractionLoop($v_' . $minuend . ', $v_' . $subtrahend . ', $v_'
            . $counter . ', ' . $this->constant($step) . ")) !== null) {\n"
            . $indent . '    ' . $this->position($last) . "\n"
            . $indent . '    list($v_' . $minuend . ', $v_' . $counter . ') = ' . $result . ";\n"
            . $indent . "}\n";
    }

    /**
     * @param EachBlock $each
     * @param int       $depth
     *
     * @return string
     */
    private function eachStatement($each, $depth)
    {
        if (! $each instanceof EachBlock || ! $each->vars) {
            throw new UnsupportedCode();
        }

        $indent = str_repeat('    ', $depth);
        $inner = $indent . '    ';
        $id = ++$this->counter;
        $list = $each->list;
        $listName = ! $list instanceof Number && $list[0] === Type::T_VARIABLE && \is_string($list[1])
            ? $this->localName($list[1])
            : null;
        $node = '$this->generatedEachNode(' . $this->plain($each->listSpan) . ', ' . var_export($listName, true) . ')';

        $code = $indent . '$e' . $id . ' = $this->coerceList(' . $this->expression($list) . ")[2];\n";
        $names = [];

        foreach ($each->vars as $variable) {
            $names[] = $name = $this->localName($variable);
            $this->declared[$name] = true;
        }

        list($before, $after) = $this->loopVariables($names, $each->children, $indent, $id);
        $assigned = $this->assigned;
        $code .= $before . $indent . 'foreach ($e' . $id . ' as $i' . $id . ") {\n";

        if (\count($names) === 1) {
            $code .= $inner . '$v_' . $names[0] . ' = ' . $this->itemWithoutSlash('$i' . $id, $node) . ";\n";
        } else {
            $code .= $inner . '$x' . $id . ' = $this->coerceList($i' . $id . ")[2];\n";

            foreach ($names as $i => $name) {
                $code .= $inner . '$i' . $id . ' = $x' . $id . '[' . $i . "] ?? static::\$null;\n";
                $code .= $inner . '$v_' . $name . ' = ' . $this->itemWithoutSlash('$i' . $id, $node) . ";\n";
            }
        }

        foreach ($names as $name) {
            $this->assigned[$name] = true;
        }

        $code .= $this->statements($each->children, $depth + 1) . $indent . "}\n" . $after;
        $this->assigned = $assigned;

        return $code;
    }

    /**
     * @param ForBlock $for
     * @param int      $depth
     *
     * @return string
     */
    private function forStatement($for, $depth)
    {
        if (! $for instanceof ForBlock || ! \is_string($for->var)) {
            throw new UnsupportedCode();
        }

        $indent = str_repeat('    ', $depth);
        $inner = $indent . '    ';
        $id = ++$this->counter;
        $name = $this->localName($for->var);
        $this->declared[$name] = true;
        $number = self::NUMBER;

        $code = $indent . '$a' . $id . ' = $this->assertNumber(' . $this->expression($for->start, true) . ");\n"
            . $indent . '$z' . $id . ' = $this->assertNumber(' . $this->expression($for->end, true) . ");\n"
            . $indent . '$i' . $id . ' = $this->assertInteger($a' . $id . ");\n"
            . $indent . '$n' . $id . ' = $a' . $id . "->getNumeratorUnits();\n"
            . $indent . '$d' . $id . ' = $a' . $id . "->getDenominatorUnits();\n"
            . $indent . '$z' . $id . ' = $this->assertInteger($z' . $id . '->coerce($n' . $id . ', $d' . $id . "));\n"
            . $indent . '$s' . $id . ' = $i' . $id . ' < $z' . $id . " ? 1 : -1;\n";

        list($before, $after) = $this->loopVariables([$name], $for->children, $indent, $id);
        $assigned = $this->assigned;
        $this->assigned[$name] = true;

        $code .= $before . $indent . "for (;;) {\n"
            . $inner . 'if (' . ($for->until
                ? '$i' . $id . ' == $z' . $id
                : '$i' . $id . ' - $s' . $id . ' == $z' . $id) . ") {\n"
            . $inner . "    break;\n" . $inner . "}\n"
            . $inner . '$v_' . $name . ' = new ' . $number . '($i' . $id . ', $n' . $id . ', $d' . $id . ");\n"
            . $inner . '$i' . $id . ' += $s' . $id . ";\n"
            . $this->statements($for->children, $depth + 1) . $indent . "}\n" . $after;

        $this->assigned = $assigned;

        return $code;
    }

    /**
     * The statements of the branch of an `@if`: the variables they declare do
     * not exist anymore after them
     *
     * @param array<mixed> $statements
     * @param int          $depth
     *
     * @return string
     */
    private function scope(array $statements, $depth)
    {
        list($before, $after) = $this->scopeOfVariables($statements, str_repeat('    ', $depth));
        $assigned = $this->assigned;
        $code = $before . $this->statements($statements, $depth) . $after;
        $this->assigned = $assigned;

        return $code;
    }

    /**
     * The code around the statements of a control directive: the variables it
     * assigns which did not exist before it are local to it.
     *
     * @param array<mixed>      $statements
     * @param string            $indent
     * @param array<string, true> $except
     *
     * @return array{string, string}
     */
    private function scopeOfVariables(array $statements, $indent, array $except = [])
    {
        $before = '';
        $after = '';
        $id = ++$this->counter;

        foreach ($this->assignedBy($statements) as $name => $_) {
            if (isset($this->assigned[$name]) || isset($except[$name])) {
                continue;
            }

            $flag = '$h' . $id . '_' . $name;
            $before .= $indent . $flag . ' = isset($v_' . $name . ");\n";
            // (null rather than unset: the variable may be shared with closures)
            $after .= $indent . 'if (! ' . $flag . ") {\n" . $indent . '    $v_' . $name . " = null;\n" . $indent . "}\n";
        }

        return [$before, $after];
    }

    /**
     * The code around an `@each` or a `@for` loop: its variables hide the ones
     * of the same name for as long as it runs, and the variables it declares
     * are local to it.
     *
     * @param list<string> $names
     * @param array<mixed> $statements
     * @param string       $indent
     * @param int          $id
     *
     * @return array{string, string}
     */
    private function loopVariables(array $names, array $statements, $indent, $id)
    {
        list($before, $after) = $this->scopeOfVariables($statements, $indent, array_fill_keys($names, true));

        foreach (array_unique($names) as $name) {
            $saved = '$o' . $id . '_' . $name;
            $before .= $indent . $saved . ' = $v_' . $name . " ?? null;\n";
            $after .= $indent . '$v_' . $name . ' = ' . $saved . ";\n";
        }

        return [$before, $after];
    }

    /**
     * The variables assigned by statements, not counting the ones assigned in
     * the directives they hold: these take care of their own.
     *
     * @param array<mixed> $statements
     *
     * @return array<string, true>
     */
    private function assignedBy(array $statements)
    {
        $names = [];

        foreach ($statements as $statement) {
            if (
                \is_array($statement) && $statement[0] === Type::T_ASSIGN && \is_array($statement[1])
                && $statement[1][0] === Type::T_VARIABLE && \is_string($statement[1][1])
                && ! (isset($statement[3]) && \in_array('!global', (array) $statement[3], true))
            ) {
                $names[$this->localName($statement[1][1])] = true;
            }
        }

        return $names;
    }

    /**
     * @param string $item the variable holding the item of a list
     * @param string $node
     *
     * @return string
     */
    private function itemWithoutSlash($item, $node)
    {
        return $item . ' instanceof ' . self::NUMBER . ' && ' . $item . '->getSlash() !== null'
            . ' ? $this->withoutSlash(' . $item . ', ' . $node . ') : ' . $item;
    }

    /**
     * The value of an expression, as a plain number when it is a number
     * written as a division
     *
     * @param mixed $node
     *
     * @return string
     */
    private function withoutSlash($node)
    {
        $code = $this->expression($node);

        if (! $this->mayHaveSlash($node)) {
            return $code;
        }

        $span = \is_array($node) && isset($node['span']) ? ['span' => $node['span']] : [];

        return '$this->withoutSlash(' . $code . ', ' . $this->plain($span) . ')';
    }

    /**
     * @param mixed $node
     *
     * @return bool
     */
    private function mayHaveSlash($node)
    {
        if ($node instanceof Number) {
            return $node->getSlash() !== null;
        }

        if (! \is_array($node) || ! isset($node[0])) {
            return true;
        }

        switch ($node[0]) {
            case Type::T_EXPRESSION:
                if ($node[1] === 'and' || $node[1] === 'or') {
                    return $this->mayHaveSlash($node[2]) || $this->mayHaveSlash($node[3]);
                }

                return $node[1] === '/';

            case Type::T_UNARY:
                return $node[1] !== 'not' && $this->mayHaveSlash($node[2]);

            case Type::T_VARIABLE:
            case Type::T_FUNCTION_CALL:
            case Type::T_STRING:
            case Type::T_KEYWORD:
            case Type::T_NULL:
            case Type::T_COLOR:
            case Type::T_LIST:
            case Type::T_MAP:
                // a variable never holds such a number, a function never returns one
                return false;
        }

        return true;
    }

    /**
     * PHP code giving whether the value of an expression is neither `false`
     * nor `null`
     *
     * @param mixed $node
     * @param bool  $inExpression
     *
     * @return string
     */
    private function condition($node, $inExpression = false)
    {
        if (\is_array($node) && isset($node[0])) {
            if ($node[0] === Type::T_EXPRESSION) {
                if ($node[1] === 'and') {
                    return '(' . $this->condition($node[2]) . ' && ' . $this->condition($node[3]) . ')';
                }

                if ($node[1] === 'or') {
                    return '(' . $this->condition($node[2]) . ' || ' . $this->condition($node[3]) . ')';
                }

                if (isset(self::COMPARISONS[$node[1]])) {
                    list($left, $right, $both) = $this->operands($node);

                    return '(' . $both . ' ? ' . $left . '->' . self::COMPARISONS[$node[1]] . '(' . $right . ')'
                        . ' : $this->isTruthy($this->reduce(' . $this->operation($node, $left, $right) . ')))';
                }
            } elseif ($node[0] === Type::T_UNARY && $node[1] === 'not') {
                return '! ' . $this->condition($node[2]);
            }
        }

        $value = '$t' . ++$this->counter;

        return '((' . $value . ' = ' . $this->expression($node, $inExpression) . ') !== static::$false && '
            . $value . ' !== static::$null)';
    }

    /**
     * PHP code giving the value of an expression
     *
     * @param mixed $node
     * @param bool  $inExpression whether the compiler evaluates the expression as a part of another one
     *
     * @return string
     */
    private function expression($node, $inExpression = false)
    {
        if ($node instanceof Number) {
            return $this->constant($node);
        }

        if (! \is_array($node) || ! isset($node[0]) || ! \is_string($node[0])) {
            throw new UnsupportedCode();
        }

        switch ($node[0]) {
            case Type::T_VARIABLE:
                if (! \is_string($node[1])) {
                    throw new UnsupportedCode();
                }

                if (strpos($node[1], '.') !== false) {
                    // the variable of a module
                    return '$this->get(' . var_export($node[1], true) . ')';
                }

                if ($this->isScoped) {
                    // The variable of the current scope when it is a number, as the compiler
                    // does it; the compiler otherwise, which has some more to do.
                    $value = '$t' . ++$this->counter;

                    return '((' . $value . ' = (isset($this->storeEnv) ? $this->storeEnv : $this->env)->store['
                        . var_export(str_replace('-', '_', $node[1]), true) . '] ?? null) instanceof ' . self::NUMBER
                        . ' ? ' . $value . ' : $this->reduce(' . $this->plain([Type::T_VARIABLE, $node[1]]) . '))';
                }

                $name = $this->localName($node[1]);

                return isset($this->assigned[$name])
                    ? '$v_' . $name
                    : '($v_' . $name . ' ?? $this->get(' . var_export($node[1], true) . '))';

            case Type::T_KEYWORD:
                if ($node === [Type::T_KEYWORD, 'true']) {
                    return 'static::$true';
                }

                if ($node === [Type::T_KEYWORD, 'false']) {
                    return 'static::$false';
                }

                return $this->constant($node);

            case Type::T_NULL:
                return $node === [Type::T_NULL] ? 'static::$null' : $this->constant($node);

            case Type::T_COLOR:
                return $this->constant($node);

            case Type::T_EXPRESSION:
                return $this->binaryOperation($node);

            case Type::T_UNARY:
                if ($node[1] === 'not') {
                    return '(' . $this->condition($node[2]) . ' ? static::$false : static::$true)';
                }

                if ($this->isConstant($node)) {
                    return '$this->reduce(' . $this->constant($node) . ')';
                }

                return '$this->reduce(' . $this->node($node, [2 => $this->expression($node[2])]) . ')';

            case Type::T_FUNCTION_CALL:
                return $this->call($node);

            case Type::T_CALCULATION:
                // what a calculation makes of an argument depends on how it is written
                return '$this->reduce(' . $this->withValuesOfVariables($node) . ')';

            case Type::T_SELF:
                // the parent selector, which the compiler knows
                return '$this->reduce(' . $this->plain($node) . ')';

            case Type::T_INTERPOLATE:
                if ($inExpression) {
                    // written as a keyword then
                    throw new UnsupportedCode();
                }

                // no break
            case Type::T_STRING:
            case Type::T_LIST:
            case Type::T_MAP:
                if ($this->isConstant($node)) {
                    return $this->isFinal($node)
                        ? $this->constant($node)
                        : '$this->reduce(' . $this->constant($node) . ')';
                }

                return '$this->reduce(' . $this->composite($node) . ')';
        }

        throw new UnsupportedCode();
    }

    /**
     * @param array<mixed> $node
     *
     * @return string
     */
    private function binaryOperation(array $node)
    {
        $operator = $node[1];

        if ($operator === 'and' || $operator === 'or') {
            $left = '$t' . ++$this->counter;
            $isFalsy = '(' . $left . ' = ' . $this->expression($node[2]) . ') === static::$false || '
                . $left . ' === static::$null';
            $right = $this->expression($node[3]);

            return $operator === 'and'
                ? '(' . $isFalsy . ' ? ' . $left . ' : ' . $right . ')'
                : '(' . $isFalsy . ' ? ' . $right . ' : ' . $left . ')';
        }

        if ($operator === '/') {
            if ($this->isConstant($node)) {
                return '$this->reduce(' . $this->constant($node) . ')';
            }

            // (the warning about the division shows how its operands are written)
            return '$this->generatedDivision(' . $this->constant($node) . ', ' . $this->expression($node[2])
                . ', ' . $this->expression($node[3]) . ')';
        }

        if (isset(self::ARITHMETIC[$operator])) {
            list($left, $right, $both) = $this->operands($node);

            return '(' . $both . ' ? ' . $left . '->' . self::ARITHMETIC[$operator] . '(' . $right . ')'
                . ' : $this->reduce(' . $this->operation($node, $left, $right) . '))';
        }

        if (isset(self::COMPARISONS[$operator])) {
            list($left, $right, $both) = $this->operands($node);

            return '(' . $both . ' ? (' . $left . '->' . self::COMPARISONS[$operator] . '(' . $right . ')'
                . ' ? static::$true : static::$false)'
                . ' : $this->reduce(' . $this->operation($node, $left, $right) . '))';
        }

        if ($operator === '==' || $operator === '!=' || $operator === '%') {
            return '$this->reduce('
                . $this->operation($node, $this->expression($node[2]), $this->expression($node[3])) . ')';
        }

        throw new UnsupportedCode();
    }

    /**
     * The operands of an operation, evaluated once each, from left to right
     *
     * @param array<mixed> $node
     *
     * @return array{string, string, string} the two values, and whether both are numbers
     */
    private function operands(array $node)
    {
        $checks = [];
        $values = [];

        foreach ([$node[2], $node[3]] as $operand) {
            $code = $this->expression($operand);

            if ($operand instanceof Number) {
                // known to be a number
                $values[] = $code;
                continue;
            }

            if (preg_match('/^\$v_[a-zA-Z0-9_]+$/D', $code)) {
                $values[] = $code;
                $checks[] = '(' . $code . ' instanceof ' . self::NUMBER . ')';
                continue;
            }

            $value = '$t' . ++$this->counter;
            $values[] = $value;
            $checks[] = '((' . $value . ' = ' . $code . ') instanceof ' . self::NUMBER . ')';
        }

        // `&` rather than `&&`: both operands are evaluated whatever the first one is
        return [$values[0], $values[1], $checks ? implode(' & ', $checks) : 'true'];
    }

    /**
     * The node of an operation, with values as its operands
     *
     * @param array<mixed> $node
     * @param string       $left
     * @param string       $right
     *
     * @return string
     */
    private function operation(array $node, $left, $right)
    {
        return $this->node($node, [2 => $left, 3 => $right]);
    }

    /**
     * @param array<mixed> $node
     *
     * @return string
     */
    private function call(array $node)
    {
        $name = $node[1];

        if (! \is_string($name) || ! \is_array($node[2]) || isset($node['calculationError'])) {
            // (the name of a calculation with other arguments: an error unless the
            // stylesheet defines the function, which the compiler finds out)
            throw new UnsupportedCode();
        }

        $member = strrchr($name, '.');
        $plainName = strtolower($member !== false ? substr($member, 1) : $name);

        if ($plainName === 'variable-exists' && ! $this->isScoped) {
            // The compiler knows the variables of the stylesheet and the arguments,
            // not the other variables of the function.
            $variable = isset($node[2][0][1]) && \count($node[2]) === 1 && empty($node[2][0][0]) ? $node[2][0][1] : null;

            if (
                ! \is_array($variable) || ! $this->isConstant($variable)
                || ($variable[0] !== Type::T_KEYWORD && ($variable[0] !== Type::T_STRING || ! $this->isFinal($variable)))
            ) {
                throw new UnsupportedCode();
            }

            $this->queriedVariables[] = str_replace(
                '-',
                '_',
                $variable[0] === Type::T_KEYWORD ? (string) $variable[1] : implode('', $variable[2])
            );
        } elseif (isset(self::UNSUPPORTED_CALLS[$plainName])) {
            throw new UnsupportedCode();
        }

        if (\count($node[2]) === 1 && isset(self::COLOR_FUNCTIONS[$plainName])) {
            // `rgb(1 2 3 / 50%)`: the compiler looks at how the argument is written
            return '$this->reduce(' . $this->withValuesOfVariables($node) . ')';
        }

        $arguments = [];
        $values = [];
        $isPositional = true;
        $hasWrittenArgument = false;
        $hasEvaluatedArgument = false;

        foreach ($node[2] as $argument) {
            if (! \is_array($argument) || ! \array_key_exists(1, $argument)) {
                throw new UnsupportedCode();
            }

            if ($argument[0] !== null || ! empty($argument[2])) {
                $isPositional = false;
            }

            $value = $this->argument($argument[1]);

            if ($value === null) {
                // as it is written: the compiler evaluates it, and warns about it if it has to
                $value = $this->plain($argument[1]);
                $isPositional = false;
                $hasWrittenArgument = true;
            } elseif (! $this->isConstant($argument[1])) {
                $hasEvaluatedArgument = true;
            }

            $values[] = $value;
            $arguments[] = $this->node($argument, [1 => $value]);
        }

        if ($hasWrittenArgument && $hasEvaluatedArgument) {
            // the arguments would not be evaluated from left to right
            throw new UnsupportedCode();
        }

        $span = isset($node['span']) ? $node['span'] : null;

        if ($plainName === 'if' && $member === false && (! $isPositional || \count($arguments) !== 3)) {
            // only the argument `if()` returns is evaluated, whatever the way they are given
            throw new UnsupportedCode();
        }

        // a call with nothing but arguments given by position may be the direct call of a built-in function
        $call = $isPositional && $member === false
            ? '$this->callBuiltInFromGeneratedCode(' . var_export($name, true) . ', ' . $this->plain($span)
                . ', [' . implode(', ', $values) . '])'
            : '$this->callFromGeneratedCode(' . var_export($name, true) . ', ' . $this->plain($span)
                . ', [' . implode(', ', $arguments) . '])';

        if ($name !== 'if' || ! $isPositional || \count($arguments) !== 3 || $hasWrittenArgument) {
            return $call;
        }

        // the built-in `if()` only evaluates the argument it returns
        return '($this->generatedIfIsBuiltIn() ? (' . $this->condition($node[2][0][1], true)
            . ' ? ' . $this->withoutSlash($node[2][1][1]) . ' : ' . $this->withoutSlash($node[2][2][1]) . ')'
            . ' : ' . $call . ')';
    }

    /**
     * The code of an expression as it is written, with the values of its
     * variables: for the expressions the compiler does not evaluate the same
     * way when a value takes the place of an operation or of a call.
     *
     * @param mixed $node
     *
     * @return string
     */
    private function withValuesOfVariables($node)
    {
        if ($node instanceof Number) {
            return $this->constant($node);
        }

        if (! \is_array($node) || ! isset($node[0]) || ! \is_string($node[0])) {
            throw new UnsupportedCode();
        }

        switch ($node[0]) {
            case Type::T_VARIABLE:
                // (a value, not something written in the calculation)
                return '$this->calculationVariable(' . $this->expression($node) . ')';

            case Type::T_KEYWORD:
            case Type::T_NULL:
            case Type::T_COLOR:
                return $this->plain($node);

            case Type::T_INTERPOLATE:
                return $this->node($node, [1 => $this->expression($node[1])]);

            case Type::T_UNARY:
                return $this->node($node, [2 => $this->withValuesOfVariables($node[2])]);

            case Type::T_EXPRESSION:
                if ($node[1] === '/' && ! $this->isConstant($node)) {
                    // the warning about the division shows how its operands are written
                    throw new UnsupportedCode();
                }

                // no break
            case Type::T_CALCULATION_OPERATION:
                return $this->node($node, [
                    2 => $this->withValuesOfVariables($node[2]),
                    3 => $this->withValuesOfVariables($node[3]),
                ]);

            case Type::T_CALCULATION:
            case Type::T_LIST:
                if (! \is_array($node[2]) || ($node[0] === Type::T_LIST && ! empty($node[3]))) {
                    throw new UnsupportedCode();
                }

                $items = [];

                foreach ($node[2] as $item) {
                    $items[] = $this->withValuesOfVariables($item);
                }

                $replacements = [2 => '[' . implode(', ', $items) . ']'];

                if ($node[0] === Type::T_CALCULATION && isset($node['call']) && \is_array($node['call'])) {
                    // The arguments as the ones of the function the stylesheet may define
                    // with the name of the calculation: with the values of the variables too.
                    $arguments = [];

                    foreach ($node['call'] as $argument) {
                        if (! \is_array($argument) || ! \array_key_exists(1, $argument)) {
                            throw new UnsupportedCode();
                        }

                        $arguments[] = $this->node($argument, [1 => $this->withValuesOfVariables($argument[1])]);
                    }

                    $replacements['call'] = '[' . implode(', ', $arguments) . ']';
                }

                return $this->node($node, $replacements);

            case Type::T_STRING:
                if (! \is_array($node[2])) {
                    throw new UnsupportedCode();
                }

                $parts = [];

                foreach ($node[2] as $part) {
                    $parts[] = \is_string($part) ? var_export($part, true) : $this->withValuesOfVariables($part);
                }

                return $this->node($node, [2 => '[' . implode(', ', $parts) . ']']);

            case Type::T_FUNCTION_CALL:
                if (
                    ! \is_string($node[1]) || ! \is_array($node[2]) || strtolower($node[1]) === 'if'
                    || isset(self::UNSUPPORTED_CALLS[strtolower((string) substr((string) strrchr('.' . $node[1], '.'), 1))])
                ) {
                    throw new UnsupportedCode();
                }

                $arguments = [];

                foreach ($node[2] as $argument) {
                    if (! \is_array($argument) || ! \array_key_exists(1, $argument)) {
                        throw new UnsupportedCode();
                    }

                    $arguments[] = $this->node($argument, [1 => $this->withValuesOfVariables($argument[1])]);
                }

                return $this->node($node, [2 => '[' . implode(', ', $arguments) . ']']);
        }

        throw new UnsupportedCode();
    }

    /**
     * A string, a list or a map with the values of the expressions it holds
     *
     * @param array<mixed> $node
     *
     * @return string
     */
    private function composite(array $node)
    {
        switch ($node[0]) {
            case Type::T_INTERPOLATE:
                return $this->node($node, [1 => $this->expression($node[1])]);

            case Type::T_STRING:
                if (! \is_array($node[2])) {
                    throw new UnsupportedCode();
                }

                $parts = [];

                foreach ($node[2] as $part) {
                    if (\is_string($part)) {
                        $parts[] = var_export($part, true);
                    } elseif (\is_array($part) && isset($part[0]) && $part[0] === Type::T_INTERPOLATE) {
                        $parts[] = $this->composite($part);
                    } else {
                        $parts[] = $this->expression($part);
                    }
                }

                return $this->node($node, [2 => '[' . implode(', ', $parts) . ']']);

            case Type::T_LIST:
                if (! \is_array($node[2]) || ! empty($node[3])) {
                    throw new UnsupportedCode();
                }

                $items = [];

                foreach ($node[2] as $item) {
                    $items[] = $this->expression($item);
                }

                return $this->node($node, [2 => '[' . implode(', ', $items) . ']']);

            case Type::T_MAP:
                // The keys stay as they are written: the compiler checks that they
                // are all different when one of them is not a plain value.
                $values = [];
                $keys = [];
                $hasConstantKeys = true;

                foreach ($node[1] as $key) {
                    $hasConstantKeys = $hasConstantKeys && $this->isConstant($key);
                }

                foreach ($node[2] as $value) {
                    $values[] = $this->expression($value);
                }

                if ($hasConstantKeys) {
                    return $this->node($node, [1 => $this->constant($node[1]), 2 => '[' . implode(', ', $values) . ']']);
                }

                foreach ($node[1] as $key) {
                    $keys[] = $this->expression($key);
                }

                // the compiler checks the keys once it has their values
                return '$this->generatedMap(' . $this->node($node, [
                    1 => '[' . implode(', ', $keys) . ']',
                    2 => '[' . implode(', ', $values) . ']',
                ]) . ')';
        }

        throw new UnsupportedCode();
    }

    /**
     * Whether an expression holds no variable and no call
     *
     * @param mixed $node
     *
     * @return bool
     */
    private function isConstant($node)
    {
        if ($node instanceof Number) {
            return true;
        }

        if (! \is_array($node) || ! isset($node[0])) {
            return false;
        }

        switch ($node[0]) {
            case Type::T_KEYWORD:
            case Type::T_NULL:
            case Type::T_COLOR:
                return true;

            case Type::T_INTERPOLATE:
                return $this->isConstant($node[1]);

            case Type::T_UNARY:
                return $this->isConstant($node[2]);

            case Type::T_EXPRESSION:
                return $this->isConstant($node[2]) && $this->isConstant($node[3]);

            case Type::T_STRING:
                foreach ((array) $node[2] as $part) {
                    if (! \is_string($part) && ! $this->isConstant($part)) {
                        return false;
                    }
                }

                return \is_array($node[2]);

            case Type::T_LIST:
                if (! \is_array($node[2]) || ! empty($node[3])) {
                    return false;
                }

                foreach ($node[2] as $item) {
                    if (! $this->isConstant($item)) {
                        return false;
                    }
                }

                return true;

            case Type::T_MAP:
                foreach (array_merge($node[1], $node[2]) as $item) {
                    if (! $this->isConstant($item)) {
                        return false;
                    }
                }

                return true;
        }

        return false;
    }

    /**
     * Whether the compiler returns a constant expression as it is
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private function isFinal(array $node)
    {
        if ($node[0] !== Type::T_STRING) {
            return false;
        }

        foreach ($node[2] as $part) {
            if (! \is_string($part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The code of an array, with the given code in place of some of its items
     *
     * @param array<mixed>              $node
     * @param array<int|string, string> $replacements
     *
     * @return string
     */
    private function node(array $node, array $replacements)
    {
        $items = [];
        $isList = array_is_list($node);

        foreach ($node as $key => $value) {
            $code = isset($replacements[$key]) ? $replacements[$key] : $this->plain($value);
            $items[] = $isList ? $code : var_export($key, true) . ' => ' . $code;
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * The code of a value which is not an expression to evaluate
     *
     * @param mixed $value
     *
     * @return string
     */
    private function plain($value)
    {
        if ($value === null || \is_bool($value) || \is_int($value) || \is_string($value)) {
            return var_export($value, true);
        }

        if (\is_array($value)) {
            $isPlain = true;

            array_walk_recursive($value, function ($item) use (&$isPlain) {
                if ($item !== null && ! \is_bool($item) && ! \is_int($item) && ! \is_string($item)) {
                    $isPlain = false;
                }
            });

            if ($isPlain) {
                $items = [];
                $isList = array_is_list($value);

                foreach ($value as $key => $item) {
                    $items[] = ($isList ? '' : var_export($key, true) . ' => ') . $this->plain($item);
                }

                return '[' . implode(', ', $items) . ']';
            }
        }

        return $this->constant($value);
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private function constant($value)
    {
        $this->constants[] = $value;

        return '$k[' . (\count($this->constants) - 1) . ']';
    }

    /**
     * The name of the PHP variable of a variable, without its prefix
     *
     * @param mixed $name
     *
     * @return string
     */
    private function localName($name)
    {
        if (! \is_string($name)) {
            throw new UnsupportedCode();
        }

        $name = str_replace('-', '_', $name);

        if (! preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
            throw new UnsupportedCode();
        }

        $this->locals[$name] = true;

        return $name;
    }
}
