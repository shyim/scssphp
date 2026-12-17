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

use Shyim\ScssPhp\Node\Number;

/**
 * The values a module is configured with (`@use "..." with (...)`).
 *
 * A configuration is consumed by the `!default` variable declarations of the
 * module it is given to: the values which are still there once the module is
 * loaded are the ones that the module does not allow to configure.
 *
 * A configuration passing through a `@forward` rule is seen by the forwarded
 * module through a view, which applies the prefix and the `show` / `hide`
 * clauses of the rule to the names of the variables.
 *
 * @internal
 */
final class Configuration
{
    /**
     * The configured values, indexed by normalized variable name (using
     * underscores). Only used for a configuration which is not a view.
     *
     * @var array<string, array<mixed>|Number>
     */
    private $values = [];

    /**
     * The configuration this one is a view of.
     *
     * @var Configuration|null
     */
    private $parent;

    /**
     * The `@forward` rule the view goes through.
     *
     * @var array<string, mixed>|null
     *
     * @phpstan-var array{prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null}|null
     */
    private $forward;

    /**
     * Whether the configuration comes from a `with` clause, as opposed to a
     * configuration passed along by a `@forward` rule.
     *
     * @var bool
     */
    private $explicit;

    /**
     * @param array<string, array<mixed>|Number> $values
     * @param bool                        $explicit
     */
    public function __construct(array $values = [], $explicit = false)
    {
        $this->values = $values;
        $this->explicit = $explicit;
    }

    /**
     * Creates the view of the configuration for a module loaded by a `@forward` rule.
     *
     * @param string|null                             $prefix
     * @param array<string, array<string, true>>|null $show
     * @param array<string, array<string, true>>|null $hide
     *
     * @return Configuration
     */
    public function throughForward($prefix, $show, $hide)
    {
        if ($this->isEmpty()) {
            return new Configuration();
        }

        if ($prefix === null && $show === null && $hide === null) {
            return $this;
        }

        $view = new Configuration([], $this->explicit);
        $view->parent = $this;
        $view->forward = ['prefix' => $prefix, 'show' => $show, 'hide' => $hide];

        return $view;
    }

    /**
     * @return bool
     */
    public function isExplicit()
    {
        return $this->explicit;
    }

    /**
     * Whether both configurations come from the same `with` clause.
     *
     * @param Configuration $other
     *
     * @return bool
     */
    public function sameOriginal(Configuration $other)
    {
        return $this->getOriginal() === $other->getOriginal();
    }

    /**
     * @return Configuration
     */
    private function getOriginal()
    {
        $configuration = $this;

        while ($configuration->parent !== null) {
            $configuration = $configuration->parent;
        }

        return $configuration;
    }

    /**
     * The name the configuration this one is a view of knows a variable with.
     *
     * @param string $name
     *
     * @return string|null
     */
    private function outerName($name)
    {
        assert($this->forward !== null);

        if (Module::isPrivate($name)) {
            return null;
        }

        if ($this->forward['prefix'] !== null) {
            $name = str_replace('-', '_', $this->forward['prefix']) . $name;
        }

        $dashedName = str_replace('_', '-', $name);

        if ($this->forward['show'] !== null && ! isset($this->forward['show']['variables'][$dashedName])) {
            return null;
        }

        if ($this->forward['hide'] !== null && isset($this->forward['hide']['variables'][$dashedName])) {
            return null;
        }

        return $name;
    }

    /**
     * Returns the remaining values of the configuration.
     *
     * @return array<string, array<mixed>|Number>
     */
    public function getValues()
    {
        if ($this->parent === null) {
            return $this->values;
        }

        assert($this->forward !== null);
        $values = [];

        foreach ($this->parent->getValues() as $name => $value) {
            $innerName = Module::forwardedName($this->forward, $name, true);

            if ($innerName !== null) {
                $values[$innerName] = $value;
            }
        }

        return $values;
    }

    /**
     * @return bool
     */
    public function isEmpty()
    {
        return $this->parent === null ? $this->values === [] : $this->getValues() === [];
    }

    /**
     * Takes the value configured for a variable, if any.
     *
     * @param string $name normalized name of the variable
     *
     * @return array<mixed>|Number|null
     */
    public function remove($name)
    {
        if ($this->parent !== null) {
            $outerName = $this->outerName($name);

            return $outerName === null ? null : $this->parent->remove($outerName);
        }

        if (! isset($this->values[$name])) {
            return null;
        }

        $value = $this->values[$name];
        unset($this->values[$name]);

        return $value;
    }

    /**
     * Whether a value is configured for a variable.
     *
     * @param string $name normalized name of the variable
     *
     * @return bool
     */
    public function has($name)
    {
        if ($this->parent !== null) {
            $outerName = $this->outerName($name);

            return $outerName !== null && $this->parent->has($outerName);
        }

        return isset($this->values[$name]);
    }
}
