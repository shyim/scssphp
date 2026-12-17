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

use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Block\CallableBlock;
use Shyim\ScssPhp\Block\IfBlock;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\SassModule\MathModule;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The members of the modules: the variables, functions and mixins a module
 * gives to the ones using it (its own and the ones it forwards), and the ones
 * of the built-in modules.
 *
 * @internal
 */
final class ModuleMembers
{
    /**
     * @var Compiler
     */
    private $compiler;

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * Returns the member of a module, or null if the module has no such member.
     *
     * @param Module $module
     * @param string $key    the normalized name of the member, prefixed like in the
     *                       scopes for the functions and the mixins
     *
     * @return mixed a value for a variable, a CallableBlock for a mixin or a function, or
     *               an array describing a built-in function or mixin
     */
    public function getModuleMember(Module $module, $key)
    {
        if ($module->builtin !== null) {
            return $this->getBuiltinModuleMember($module->builtin, $key);
        }

        if ($module->env !== null && isset($module->env->store[$key])) {
            return $module->env->store[$key];
        }

        if ($module->forwards === []) {
            return null;
        }

        $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';
        $name = $prefix === '' ? $key : substr($key, 1);

        foreach ($module->forwards as $forward) {
            $forwardedName = Module::forwardedName($forward, $name, $prefix === '');

            if ($forwardedName === null) {
                continue;
            }

            $member = $this->getModuleMember($forward['module'], $prefix . $forwardedName);

            if ($member !== null) {
                return $member;
            }
        }

        return null;
    }

    /**
     * Returns the module owning a member exposed by a module (which is either
     * the module itself or a module it forwards).
     *
     * @param Module $module
     * @param string $key
     *
     * @return array{0: Module, 1: string}|null the module and the key of the member in this module
     */
    public function findModuleMemberOwner(Module $module, $key)
    {
        if ($module->builtin !== null) {
            return $this->getBuiltinModuleMember($module->builtin, $key) !== null ? [$module, $key] : null;
        }

        if ($module->env !== null && isset($module->env->store[$key])) {
            return [$module, $key];
        }

        $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';
        $name = $prefix === '' ? $key : substr($key, 1);

        foreach ($module->forwards as $forward) {
            $forwardedName = Module::forwardedName($forward, $name, $prefix === '');

            if ($forwardedName === null) {
                continue;
            }

            $owner = $this->findModuleMemberOwner($forward['module'], $prefix . $forwardedName);

            if ($owner !== null) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * Returns the keys of the members exposed by a module, with their owner.
     *
     * @param Module $module
     *
     * @return array<string, array{0: Module, 1: string}>
     */
    public function getModuleMembers(Module $module)
    {
        $members = [];

        if ($module->builtin !== null) {
            foreach ($this->getBuiltinModuleMemberKeys($module->builtin) as $key) {
                $members[$key] = [$module, $key];
            }

            return $members;
        }

        if ($module->env !== null) {
            foreach ($module->env->store as $key => $value) {
                $key = (string) $key;

                if ($value === null || $key === '' || $key[0] === '%') {
                    continue;
                }

                $members[$key] = [$module, $key];
            }
        }

        foreach ($module->forwards as $forward) {
            foreach ($this->getModuleMembers($forward['module']) as $key => $owner) {
                $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';
                $name = Module::exposedName($forward, $prefix === '' ? $key : substr($key, 1), $prefix === '');

                if ($name !== null && ! isset($members[$prefix . $name])) {
                    $members[$prefix . $name] = $owner;
                }
            }
        }

        return $members;
    }

    /**
     * Check that the members exposed by a `@forward` rule do not conflict with
     * the ones of the modules which are already forwarded.
     *
     * @param Module $module
     * @param array<mixed>  $forward
     *
     * @return void
     *
     * @throws CompilerException
     *
     * @phpstan-param array{module: Module, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null} $forward
     */
    public function assertNoForwardConflict(Module $module, array $forward)
    {
        if ($module->forwards === []) {
            return;
        }

        $existing = [];

        foreach ($module->forwards as $previous) {
            foreach ($this->getModuleMembers($previous['module']) as $key => $owner) {
                $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';
                $name = Module::exposedName($previous, $prefix === '' ? $key : substr($key, 1), $prefix === '');

                if ($name !== null) {
                    $existing[$prefix . $name] = $owner;
                }
            }
        }

        foreach ($this->getModuleMembers($forward['module']) as $key => $owner) {
            $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';
            $name = Module::exposedName($forward, $prefix === '' ? $key : substr($key, 1), $prefix === '');

            if ($name === null || ! isset($existing[$prefix . $name])) {
                continue;
            }

            if ($existing[$prefix . $name][0] !== $owner[0] || $existing[$prefix . $name][1] !== $owner[1]) {
                throw $this->compiler->error(
                    'Two forwarded modules both define a %s named %s%s.',
                    $prefix === '' ? 'variable' : ($prefix === '^' ? 'function' : 'mixin'),
                    $prefix === '' ? '$' : '',
                    str_replace('_', '-', $name)
                );
            }
        }
    }

    /**
     * Returns the member of a built-in module.
     *
     * @param string $module
     * @param string $key
     *
     * @return mixed
     */
    private function getBuiltinModuleMember($module, $key)
    {
        if ($key[0] === '^') {
            $member = str_replace('_', '-', substr($key, 1));

            if ($module === 'math') {
                if (! MathModule::hasFunction($member)) {
                    return null;
                }

                return [Type::T_FUNCTION_REFERENCE, 'module', "math.$member", 'math', MathModule::getPrototype($member)];
            }

            if (isset(Compiler::BUILTIN_MODULE_FUNCTIONS[$module][$member])) {
                list($method, $prototype) = Compiler::BUILTIN_MODULE_FUNCTIONS[$module][$member];

                return [Type::T_FUNCTION_REFERENCE, 'native', $member, $this->compiler->getBuiltinFunction($member, $method), $prototype];
            }

            $functions = $this->builtinFunctions($module);
            if (isset($functions[$member])) {
                $name = $functions[$member];
                $libName = Compiler::normalizeNativeFunctionName($name);

                return [
                    Type::T_FUNCTION_REFERENCE,
                    'native',
                    $name,
                    $function = $this->compiler->getBuiltinFunction($name, $libName),
                    $module === 'color' && $member === 'alpha' && $this->compiler->getSassVersion() === SassVersion::V2
                        ? ['color']
                        : ($function !== null ? Compiler::builtinPrototype($function[0], $libName) : null)
                ];
            }

            return null;
        }

        if ($key[0] === '@') {
            if ($module === 'meta' && $key === '@load_css') {
                return [Type::T_MIXIN, 'load-css'];
            }

            if ($module === 'meta' && $key === '@apply') {
                return [Type::T_MIXIN, 'apply'];
            }

            if ($module === 'meta' && $key === '@css') {
                return [Type::T_MIXIN, 'css'];
            }

            return null;
        }

        if ($module === 'math') {
            $variables = MathModule::getVariables();
            $member = str_replace('_', '-', $key);

            if (isset($variables[$member])) {
                return $variables[$member];
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function builtinFunctions(string $module): array
    {
        $functions = Compiler::BUILTIN_MODULES[$module];
        if ($module === 'meta' && $this->compiler->getSassVersion() === SassVersion::V2) {
            unset($functions['feature-exists']);
        }

        return $functions;
    }

    /**
     * Returns the keys of the members of a built-in module.
     *
     * @param string $module
     *
     * @return list<string>
     */
    private function getBuiltinModuleMemberKeys($module)
    {
        $keys = [];

        foreach ($this->builtinFunctions($module) as $member => $name) {
            $keys[] = '^' . str_replace('-', '_', $member);
        }

        if (isset(Compiler::BUILTIN_MODULE_FUNCTIONS[$module])) {
            foreach (Compiler::BUILTIN_MODULE_FUNCTIONS[$module] as $member => $definition) {
                $keys[] = '^' . str_replace('-', '_', $member);
            }
        }

        if ($module === 'math') {
            foreach (array_keys(MathModule::FUNCTIONS) as $member) {
                $keys[] = '^' . str_replace('-', '_', $member);
            }

            foreach (array_keys(MathModule::getVariables()) as $member) {
                $keys[] = str_replace('-', '_', $member);
            }
        }

        if ($module === 'meta') {
            $keys[] = '@load_css';
            $keys[] = '@apply';
            $keys[] = '@css';
        }

        return $keys;
    }

    /**
     * Returns the namespace a module gets when the `@use` rule has no `as` clause.
     *
     * @param string $url
     *
     * @return string
     *
     * @throws CompilerException
     */
    public function getDefaultModuleNamespace($url)
    {
        $basename = $url;

        if (($pos = strrpos($basename, '/')) !== false) {
            $basename = substr($basename, $pos + 1);
        }

        if (($pos = strrpos($basename, ':')) !== false) {
            $basename = substr($basename, $pos + 1);
        }

        if (($pos = strpos($basename, '.')) !== false) {
            $basename = substr($basename, 0, $pos);
        }

        if (isset($basename[0]) && $basename[0] === '_') {
            $basename = substr($basename, 1);
        }

        if (! preg_match('/^(?:-?[a-zA-Z_\x80-\xff]|--)[a-zA-Z0-9_\x80-\xff-]*$/', $basename)) {
            throw $this->compiler->error(
                "The default namespace \"%s\" is not a valid Sass identifier.\n\n"
                . 'Recommendation: add an "as" clause to define an explicit namespace.',
                $basename
            );
        }

        return $basename;
    }

    /**
     * Check that all the values of the `with` clause of a rule were used to
     * configure a module.
     *
     * @param Configuration $configuration
     * @param bool          $nameInError
     *
     * @return void
     *
     * @throws CompilerException
     */
    public function assertConfigurationIsEmpty(Configuration $configuration, $nameInError = false)
    {
        if (! $configuration->isExplicit() || $configuration->isEmpty()) {
            return;
        }

        $names = array_keys($configuration->getValues());

        if ($nameInError) {
            throw $this->compiler->error('$%s was not declared with !default in the @used module.', str_replace('_', '-', $names[0]));
        }

        throw $this->compiler->error('This variable was not declared with !default in the @used module.');
    }

    /**
     * Whether statements have a `!global` assignment of a variable, at any depth.
     *
     * Such an assignment declares the variable for the module (with a null value)
     * even when it is never evaluated, so that a module always has the same
     * members whatever the way it is evaluated.
     *
     * @param Module $module
     * @param string $key    normalized name of the variable
     *
     * @return bool
     */
    public function declaresGlobalVariable(Module $module, $key)
    {
        foreach ($module->trees as $tree) {
            if ($this->hasGlobalAssignment($tree->children, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed>  $children
     * @param string $key
     *
     * @return bool
     */
    private function hasGlobalAssignment(array $children, $key)
    {
        foreach ($children as $child) {
            if ($child[0] === Type::T_ASSIGN) {
                if (
                    $child[1][0] === Type::T_VARIABLE
                    && ! empty($child[3])
                    && \in_array('!global', $child[3])
                    && $this->compiler->normalizeName($child[1][1]) === $key
                ) {
                    return true;
                }

                continue;
            }

            if (! isset($child[1]) || ! $child[1] instanceof Block) {
                continue;
            }

            if ($child[1]->children && $this->hasGlobalAssignment($child[1]->children, $key)) {
                return true;
            }

            if ($child[1] instanceof IfBlock) {
                foreach ($child[1]->cases as $case) {
                    if ($this->hasGlobalAssignment($case->children, $key)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
