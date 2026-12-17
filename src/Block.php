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

namespace Shyim\ScssPhp;

/**
 * Block
 *
 * @author Anthon Pang <anthon.pang@gmail.com>
 *
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 */
class Block
{
    /**
     * @var string|null
     */
    public $type;

    /**
     * @var Block|null
     */
    public $parent;

    /**
     * @var string
     */
    public $sourceName;

    /**
     * @var int
     */
    public $sourceIndex;

    /**
     * @var int
     */
    public $sourceLine;

    /**
     * @var int
     */
    public $sourceColumn;

    /**
     * Where the block starts in its stylesheet, when it is known
     *
     * @var int|null
     */
    public $sourceOffset;

    /**
     * Where the opening bracket of the block is in its stylesheet
     *
     * @var int|null
     */
    public $sourceBrace;

    /**
     * Where the block ends in its stylesheet, after its closing bracket
     *
     * @var int|null
     */
    public $sourceEnd;

    /**
     * For the block of a stylesheet, the warnings of the parser: the message,
     * where the part it is about starts and ends, the deprecation and, for a
     * warning the compiler writes the message of, what it is about.
     *
     * @var list<array<mixed>>|null
     */
    public $parseWarnings;

    /**
     * @var array|null
     *
     * @phpstan-var SelectorList|null
     */
    public $selectors;

    /**
     * The selectors of the rule which are not written on the line of the
     * previous one, by their position (null when there is none)
     *
     * @var array<int, true>|null
     */
    public $selectorLineBreaks;

    /**
     * Whether the rule is written in a plain CSS file: the rules nested in it
     * stay nested, as they are written
     *
     * @var bool
     */
    public $isPlainCss = false;

    /**
     * @var array<int, array<mixed>>
     */
    public $comments;

    /**
     * @var array<int, array<mixed>>
     */
    public $children;

    /**
     * @var Block|null
     */
    public $selfParent;

    /**
     * Whether the block is a control directive which declares variables, and
     * so needs a scope of its own (null when it is not known yet).
     *
     * @var bool|null
     */
    public $declaresVariables;

    /**
     * What is known about the selectors of the rule: false when they have to be
     * evaluated each time (they hold an interpolation), true when they do not
     * (not evaluated yet), or the evaluated selectors, whether they have a
     * parent selector, and whether it is at their top level.
     *
     * @var array{array<mixed>, bool, bool}|bool|null
     */
    public $selectorInfo;

    /**
     * The statements of the block as a PHP closure, for the blocks which have
     * generated code: functions, mixins and stylesheets (false when they cannot
     * be written as code, null when it is not known yet).
     *
     * @var \Closure|false|null
     */
    public $compiled;

    /**
     * The compiler the generated code is bound to, and the bound closure (null
     * when the block has none).
     *
     * @var array{\Shyim\ScssPhp\Compiler, \Closure|null}|null
     */
    public $bound;
}
