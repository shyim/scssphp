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
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * The scopes of the variables: reading, assigning and declaring them.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait Scopes
{
    /**
     * Convert env linked list to stack
     *
     * @param Environment $env
     *
     * @return Environment[]
     *
     * @phpstan-return non-empty-array<Environment>
     */
    private function compactEnv(Environment $env)
    {
        for ($envs = []; $env; $env = $env->parent) {
            $envs[] = $env;
        }

        return $envs;
    }

    /**
     * Convert env stack to singly linked list
     *
     * @param Environment[] $envs
     *
     * @return Environment|null the innermost one, or nothing when there is none
     */
    private function extractEnv($envs)
    {
        for ($env = null; $e = array_pop($envs);) {
            $e->parent = $env;
            $env = $e;
        }

        return $env;
    }

    /**
     * Push environment
     *
     * @internal
     *
     * @param \Shyim\ScssPhp\Block $block
     *
     * @return \Shyim\ScssPhp\Compiler\Environment
     */
    public function pushEnv(?Block $block = null)
    {
        $parent = $this->env;
        $env = new Environment();
        $env->parent = $parent;
        $env->parentStore = $this->storeEnv;
        $env->store  = [];
        $env->block  = $block;
        $env->depth  = $parent !== null ? $parent->depth + 1 : 0;

        $this->env = $env;
        $this->storeEnv = null;

        return $env;
    }

    /**
     * Pop environment
     *
     * @internal
     *
     * @return void
     */
    public function popEnv()
    {
        $env = $this->env;

        if ($env === null) {
            return;
        }

        $this->storeEnv = $env->parentStore;
        $this->env = $env->parent;
    }

    /**
     * Get store environment
     *
     * @return \Shyim\ScssPhp\Compiler\Environment
     */
    private function getStoreEnv()
    {
        /** @var Environment $env */
        $env = $this->storeEnv ?? $this->env;

        return $env;
    }

    /**
     * Set variable
     *
     * @internal
     *
     * @param string                                $name
     * @param mixed                                 $value
     * @param bool                                  $shadow
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param mixed                                 $valueUnreduced
     *
     * @return void
     */
    public function set($name, $value, $shadow = false, ?Environment $env = null, $valueUnreduced = null)
    {
        $name = self::$normalizedNames[$name]
            ?? (self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);

        if ($env === null) {
            /** @var Environment $env */
            $env = $this->storeEnv ?? $this->env;
        }

        if ($shadow) {
            // same as setRaw(), inlined as this is the hot path of every assignment
            $env->store[$name] = $value;

            if ($valueUnreduced) {
                $env->storeUnreduced[$name] = $valueUnreduced;
            }
        } else {
            $this->setExisting($name, $value, $env, $valueUnreduced);
        }
    }

    /**
     * Assigns a variable without `!global` flag: the variable of an enclosing
     * local scope when there is one (global variables are only assigned from
     * the root of the stylesheet), a new variable of the current scope otherwise.
     *
     * @internal
     *
     * @param string              $name
     * @param array<mixed>|Number $value
     * @param array<mixed>|Number $valueUnreduced
     *
     * @return void
     */
    public function assignLocalVariable($name, $value, $valueUnreduced)
    {
        $name = self::$normalizedNames[$name]
            ?? (self::$normalizedNames[$name] = strpos($name, '-') !== false ? str_replace('-', '_', $name) : $name);
        /** @var Environment $storeEnv */
        $storeEnv = $this->storeEnv ?? $this->env;
        $env = $storeEnv;

        if ($env !== $this->rootEnv && ! \array_key_exists($name, $env->store)) {
            $maxDepth = 10000;
            // whether there are only control directives between the assignment and the root
            $isSemiGlobal = ! empty($env->isControlFlow);

            // the enclosing scopes, without the global one: a mixin or a function is
            // enclosed by the scope it is declared in
            for (;;) {
                if (isset($env->marker)) {
                    if (! empty($env->declarationScopeParent)) {
                        $env = $env->declarationScopeParent;
                    } else {
                        $env = $storeEnv;
                        break;
                    }
                } elseif (isset($env->parentStore)) {
                    $env = $env->parentStore;
                } elseif (isset($env->parent)) {
                    $env = $env->parent;
                } else {
                    $env = $storeEnv;
                    break;
                }

                if ($env === $this->rootEnv) {
                    if (! $isSemiGlobal || ! \array_key_exists($name, $env->store)) {
                        $env = $storeEnv;
                    }

                    break;
                }

                if ($maxDepth-- <= 0) {
                    $env = $storeEnv;
                    break;
                }

                if (\array_key_exists($name, $env->store)) {
                    break;
                }

                $isSemiGlobal = $isSemiGlobal && ! empty($env->isControlFlow);
            }
        }

        if ($env->controlFrame !== null && ! \array_key_exists($name, $env->store)) {
            // declared by an `@if` or a `@while` directive: see closeControlFrame()
            $env->controlFrame[$name] = true;
        }

        $env->store[$name] = $value;

        if ($valueUnreduced) {
            $env->storeUnreduced[$name] = $valueUnreduced;
        }
    }

    /**
     * Ends an `@if` or `@while` directive: the variables it declared do not
     * exist anymore.
     *
     * @internal
     *
     * @param Environment              $env
     * @param array<string, true>|null $previousFrame
     *
     * @return void
     */
    public function closeControlFrame(Environment $env, $previousFrame)
    {
        if ($env->controlFrame) {
            foreach ($env->controlFrame as $name => $_) {
                unset($env->store[$name], $env->storeUnreduced[$name]);
            }
        }

        $env->controlFrame = $previousFrame;
    }

    /**
     * Whether a control directive declares variables: they are local to it.
     *
     * @param Block $block
     *
     * @return bool
     */
    private function declaresVariables(Block $block)
    {
        if ($block->declaresVariables !== null) {
            return $block->declaresVariables;
        }

        $declares = false;

        foreach ($block->children as $child) {
            if ($child[0] === Type::T_ASSIGN) {
                if (! $child[1] instanceof Number && $child[1][0] === Type::T_VARIABLE) {
                    $declares = true;
                    break;
                }
            } elseif ($child[0] === Type::T_IF) {
                // the branches which do not need a scope use this one
                if ($this->declaresVariables($child[1])) {
                    $declares = true;
                    break;
                }

                foreach ($child[1]->cases as $case) {
                    if ($this->declaresVariables($case)) {
                        $declares = true;
                        break 2;
                    }
                }
            } elseif ($child[0] === Type::T_WHILE) {
                if ($this->declaresVariables($child[1])) {
                    $declares = true;
                    break;
                }
            }
        }

        return $block->declaresVariables = $declares;
    }

    /**
     * Set existing variable
     *
     * @param string                                $name
     * @param mixed                                 $value
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param mixed                                 $valueUnreduced
     *
     * @return void
     */
    private function setExisting($name, $value, Environment $env, $valueUnreduced = null)
    {
        $storeEnv = $env;
        $hasNamespace = $name[0] === '^' || $name[0] === '@' || $name[0] === '%';

        $maxDepth = 10000;

        for (;;) {
            if ($maxDepth-- <= 0) {
                break;
            }

            if (\array_key_exists($name, $env->store)) {
                break;
            }

            if (isset($env->marker) && (! $hasNamespace || isset($env->isolated))) {
                if (! empty($env->declarationScopeParent)) {
                    $env = $env->declarationScopeParent;
                    continue;
                } else {
                    $env = $storeEnv;
                    break;
                }
            }

            if (isset($env->parentStore)) {
                $env = $env->parentStore;
            } elseif (isset($env->parent)) {
                $env = $env->parent;
            } else {
                $env = $storeEnv;
                break;
            }
        }

        $env->store[$name] = $value;

        if ($valueUnreduced) {
            $env->storeUnreduced[$name] = $valueUnreduced;
        }
    }

    /**
     * Set raw variable
     *
     * @param string                                $name
     * @param mixed                                 $value
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param mixed                                 $valueUnreduced
     *
     * @return void
     */
    private function setRaw($name, $value, Environment $env, $valueUnreduced = null)
    {
        $env->store[$name] = $value;

        if ($valueUnreduced) {
            $env->storeUnreduced[$name] = $valueUnreduced;
        }
    }

    /**
     * Has variable?
     *
     * @param string                                $name
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     *
     * @return bool
     */
    private function has($name, ?Environment $env = null)
    {
        return ! \is_null($this->get($name, false, $env));
    }

    /**
     * Inject variables
     *
     * @param array<string, array<mixed>|Number> $args
     */
    private function injectVariables(array $args): void
    {
        foreach ($args as $name => $value) {
            if ($name[0] === '$') {
                $name = substr($name, 1);
            }

            $this->set($name, $value);
        }
    }
}
