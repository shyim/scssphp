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

namespace Shyim\ScssPhp\Formatter;

/**
 * Output block
 *
 * @author Anthon Pang <anthon.pang@gmail.com>
 *
 * @internal
 */
final class OutputBlock
{
    /**
     * @var string|null
     */
    public $type;

    /**
     * @var int
     */
    public $depth;

    /**
     * The selectors of the rule: complex selectors as lists while the
     * stylesheet is evaluated, their text once the `@extend` rules are applied
     *
     * @var array<int, mixed>|null
     */
    public $selectors;

    /**
     * The selectors which are written on a line of their own, by their
     * position (null when there is none)
     *
     * @var array<int, true>|null
     */
    public $selectorLineBreaks;

    /**
     * Whether the block is a rule of a plain CSS file which is nested in
     * another rule
     *
     * @var bool
     */
    public $isNestedCss = false;

    /**
     * Whether the block is a rule of a plain CSS file
     *
     * @var bool
     */
    public $fromPlainCss = false;

    /**
     * @var string[]
     */
    public $lines;

    /**
     * @var OutputBlock[]
     */
    public $children;

    /**
     * @var OutputBlock|null
     */
    public $parent;

    /**
     * Whether the block is a copy of the rule it is in, holding what follows
     * the rules nested in it: `a {b {c: d} e: f}` is `a b {c: d}` then `a {e: f}`
     *
     * @var bool
     */
    public $isCopyAfterNested = false;

    /**
     * The last copy of the rule made for what follows the rules nested in it
     *
     * @var OutputBlock|null
     */
    public $copyAfterNested;

    /**
     * @var string|null
     */
    public $sourceName;

    /**
     * @var int|null
     */
    public $sourceLine;

    /**
     * @var int|null
     */
    public $sourceColumn;

    /**
     * The media queries of a `@media` rule
     *
     * @var list<\Shyim\ScssPhp\Compiler\MediaQuery>|null
     */
    public $mediaQueries;

    /**
     * The comment written after the opening bracket of the block, on its line
     *
     * @var string|null
     */
    public $openComment;

    /**
     * The comment written after the closing bracket of the block, on its line
     *
     * @var string|null
     */
    public $trailingComment;

    /**
     * Whether the block is written even when it has no content (unknown at-rules)
     *
     * @var bool|null
     */
    public $keepEmpty;

    /**
     * The rank of the block among the blocks and the `@extend` rules, in the
     * order they were evaluated
     *
     * @var int|null
     */
    public $order;

    /**
     * The id of the module the block is part of the CSS of
     *
     * @var int|null
     */
    public $moduleId;

    /**
     * Whether the block is the last statement of the stylesheet of a module
     * (only set for the comments and the plain CSS imports)
     *
     * @var bool|null
     */
    public $isModuleEnd;

    /**
     * The id of the group of modules whose CSS was copied together with the
     * block (when including the CSS of modules somewhere else than in the CSS
     * of the entrypoint)
     *
     * @var int|null
     */
    public $groupId;
}
