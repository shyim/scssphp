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

namespace Shyim\ScssPhp\Selector;

/**
 * Holds the selector of a style rule, which changes as it gets extended.
 *
 * @internal
 */
final class SelectorBox
{
    /**
     * A list of complex selectors, see {@see SelectorParser}.
     *
     * @var array<mixed>
     */
    public $value;

    /**
     * What the selectors of the list are written like, when the extender knows it
     *
     * @var list<string>|null
     */
    public $texts;

    /**
     * @param array<mixed> $value
     */
    public function __construct(array $value)
    {
        $this->value = $value;
    }
}
