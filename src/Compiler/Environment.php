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

namespace Shyim\ScssPhp\Compiler;

/**
 * Compiler environment
 *
 * @author Anthon Pang <anthon.pang@gmail.com>
 *
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 */
final class Environment
{
    /**
     * @var \Shyim\ScssPhp\Block|null
     */
    public $block;

    /**
     * @var \Shyim\ScssPhp\Compiler\Environment|null
     */
    public $parent;

    /**
     * @var Environment|null
     */
    public $declarationScopeParent;

    /**
     * @var Environment|null
     */
    public $parentStore;

    /**
     * @var array|null
     *
     * @phpstan-var SelectorList|null
     */
    public $selectors;

    /**
     * The selectors which are written on a line of their own, by their position
     *
     * @var array<int, true>|null
     */
    public $selectorLineBreaks;

    /**
     * @var string|null
     */
    public $marker;

    /**
     * @var array<string, array<mixed>|\Shyim\ScssPhp\Node\Number>
     */
    public $store;

    /**
     * @var array<string, array<mixed>|\Shyim\ScssPhp\Node\Number>
     */
    public $storeUnreduced;

    /**
     * @var int
     */
    public $depth;

    /**
     * Whether the scope is the one of a control directive (`@if`, `@each`,
     * `@for`, `@while`): at the root of the stylesheet, the variables assigned
     * in it are the global ones when they exist.
     *
     * @var bool|null
     */
    public $isControlFlow;

    /**
     * The selectors of the rule, and what they are once the parent selectors
     * of the rules it is in are resolved (null when it is not known yet).
     *
     * The last item is the resolved selectors which are written on a line of
     * their own, by their position.
     *
     * @var array{array<mixed>, array<mixed>, array<int, true>|null}|null
     */
    public $multipliedSelectors;

    /**
     * The variables declared in the scope by the `@if` or `@while` directive
     * being evaluated in it, indexed by name: they are removed at the end of
     * the directive (null outside of these directives).
     *
     * @var array<string, true>|null
     */
    public $controlFrame;

    /**
     * The modules owning the variables of the scope which were forwarded by a
     * stylesheet imported in this scope, indexed by name of the variable.
     *
     * @var array<string, array{0: Module, 1: string}>|null
     */
    public $forwardedOwners;

    /**
     * Whether the scope is the one of a mixin or function of another module
     * than its caller: nothing is resolved through the scope of the caller.
     *
     * @var bool|null
     */
    public $isolated;
}
