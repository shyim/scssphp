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
 * The fact that a complex selector extends a simple selector.
 *
 * @internal
 */
final class Extension
{
    /**
     * The complex selector which extends.
     *
     * @var array<mixed>
     */
    public $extender;

    /**
     * The selector which is extended.
     *
     * @var SimpleSelector
     */
    public $target;

    /**
     * The keys of the other simple selectors a compound selector must have to
     * be extended (`@extend .a.b`), which the extended selector does not keep.
     *
     * @var list<string>
     */
    public $requires;

    /**
     * Whether it is fine for the extension to match nothing.
     *
     * @var bool
     */
    public $optional;

    /**
     * Whatever identifies the rule the extension comes from.
     *
     * @var mixed
     */
    public $source;

    /**
     * @param array<mixed>   $extender
     * @param SimpleSelector $target
     * @param bool           $optional
     * @param list<string>   $requires
     * @param mixed          $source
     */
    public function __construct(array $extender, SimpleSelector $target, $optional = true, array $requires = [], $source = null)
    {
        $this->extender = $extender;
        $this->target = $target;
        $this->optional = $optional;
        $this->requires = $requires;
        $this->source = $source;
    }

    /**
     * @param array<mixed> $extender
     *
     * @return Extension
     */
    public function withExtender(array $extender)
    {
        return new Extension($extender, $this->target, $this->optional, $this->requires, $this->source);
    }
}
