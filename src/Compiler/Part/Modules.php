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
use Shyim\ScssPhp\Compiler\Configuration;
use Shyim\ScssPhp\Compiler\Module;
use Shyim\ScssPhp\Compiler\ModuleScope;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Filesystem\SourceFile;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassModule\MathModule;
use Shyim\ScssPhp\Type;

/**
 * The module system during the evaluation: `@use` and `@forward`, the loading
 * of the modules, and the members the scope of the stylesheet being evaluated
 * sees. The members of a module are in ModuleMembers, its CSS in ModuleCss.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 */
trait Modules
{
    /**
     * @return array<int, Module>
     */
    private function getModulesById()
    {
        $modules = [];

        foreach ($this->modules as $module) {
            $modules[$module->id] = $module;
        }

        if ($this->entryModule !== null) {
            $modules[$this->entryModule->id] = $this->entryModule;
        }

        return $modules;
    }

    /**
     * Handle a `@use` rule.
     *
     * @param array<mixed>        $urlNode       the parsed string AST holding the module URL
     * @param string|null  $namespace     the requested namespace, `*`, or null to derive it
     * @param array<mixed> $configuration the variables of the `with` clause
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function compileUse($urlNode, $namespace, array $configuration = [])
    {
        $url = $this->compileStringContent($this->coerceString($urlNode));
        $scope = $this->moduleScope;
        assert($scope !== null);

        $this->enableModules();

        if ($namespace === null) {
            $namespace = $this->moduleMembers->getDefaultModuleNamespace($url);
        }

        if ($namespace !== '*' && isset($scope->namespaces[$namespace])) {
            throw $this->error('There\'s already a module with namespace "%s".', $namespace);
        }

        if ($configuration) {
            $values = [];

            foreach ($configuration as list($name, $value)) {
                $values[$this->normalizeName($name)] = $this->reduceWithoutSlash($value);
            }

            $moduleConfiguration = new Configuration($values, true);
        } else {
            $moduleConfiguration = new Configuration();
        }

        $module = $this->loadModule($url, $moduleConfiguration);
        $this->moduleMembers->assertConfigurationIsEmpty($moduleConfiguration);

        if ($namespace === '*') {
            if (! \in_array($module, $scope->globalModules, true)) {
                $this->assertNoGlobalModuleConflict($scope, $module);
                $scope->globalModules[] = $module;
            }
        } else {
            $scope->namespaces[$namespace] = $module;
        }

        $this->registerLoadedModule($scope, $module);
    }

    /**
     * Handle a `@forward` rule.
     *
     * @param array<mixed>       $urlNode
     * @param string|null $prefix
     * @param array<mixed>|null  $show
     * @param array<mixed>|null  $hide
     * @param array<mixed>       $configuration
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function compileForward($urlNode, $prefix, $show, $hide, array $configuration)
    {
        $url = $this->compileStringContent($this->coerceString($urlNode));
        $scope = $this->moduleScope;
        assert($scope !== null);

        $this->enableModules();

        $oldConfiguration = $this->configuration !== null ? $this->configuration : new Configuration();
        $adjustedConfiguration = $oldConfiguration->throughForward($prefix, $show, $hide);

        if ($configuration) {
            $newValues = $adjustedConfiguration->getValues();
            $configuredNames = [];
            $unguardedNames = [];

            foreach ($configuration as list($name, $value, $isGuarded)) {
                $name = $this->normalizeName($name);
                $configuredNames[$name] = true;

                if ($isGuarded) {
                    $oldValue = $adjustedConfiguration->remove($name);

                    if ($oldValue !== null && $oldValue !== static::$null) {
                        $newValues[$name] = $oldValue;
                        continue;
                    }
                } else {
                    $unguardedNames[$name] = true;
                }

                $newValues[$name] = $this->reduceWithoutSlash($value);
            }

            $newConfiguration = new Configuration(
                $newValues,
                $adjustedConfiguration->isExplicit() || $adjustedConfiguration->isEmpty()
            );

            $module = $this->loadModule($url, $newConfiguration, '@forward');

            // The values consumed by the forwarded module are consumed for the
            // configuration of this module as well.
            foreach (array_keys($adjustedConfiguration->getValues()) as $name) {
                if (! isset($unguardedNames[$name]) && ! $newConfiguration->has($name)) {
                    $adjustedConfiguration->remove($name);
                }
            }

            // Only the variables configured by this rule are checked here: the ones
            // coming from an outer `with` clause are checked by the rule having it.
            foreach (array_keys($newConfiguration->getValues()) as $name) {
                if (! isset($configuredNames[$name])) {
                    $newConfiguration->remove($name);
                }
            }

            $this->moduleMembers->assertConfigurationIsEmpty($newConfiguration);
        } else {
            $module = $this->loadModule($url, $adjustedConfiguration, '@forward', false, false);
        }

        $forward = ['module' => $module, 'prefix' => $prefix, 'show' => $show, 'hide' => $hide];

        if ($scope->importForwards !== null) {
            $scope->importForwards[] = $forward;
        } else {
            $this->moduleMembers->assertNoForwardConflict($scope->module, $forward);
            $scope->module->forwards[] = $forward;
        }

        $this->registerLoadedModule($scope, $module);
    }

    /**
     * Start using the module system for the current compilation.
     *
     * @return void
     */
    private function enableModules()
    {
        if (! $this->usesModules) {
            $this->usesModules = true;
            // what a name resolves to does not only depend on the scopes anymore
            $this->resetFunctionMemoization();
        }
    }

    /**
     * Register a module loaded by a stylesheet, to output its CSS.
     *
     * @param ModuleScope $scope
     * @param Module      $module
     *
     * @return void
     */
    private function registerLoadedModule(ModuleScope $scope, Module $module)
    {
        if ($module->builtin !== null) {
            return;
        }

        if ($scope->importForwards === null) {
            if ($this->moduleWasJustLoaded && $this->scope !== null && $this->scope === $this->rootBlock) {
                // The comments written before the rule loading a module for the first
                // time are written before the CSS of that module.
                $this->moduleCss->registerCommentsForModule($scope->module, $module, $this->scope);
            }

            // The CSS of a module is output once, before the CSS of the modules using it.
            $scope->module->addUpstream($module);

            return;
        }

        // For a stylesheet loaded by `@import`, the CSS of the modules it loads
        // is included where the stylesheet is imported, like its own CSS.
        if ($scope->cssGroupId === null) {
            $scope->cssGroupId = $this->moduleCss->createGroup($this->cssModuleId);
        }

        assert($this->scope !== null && $this->env !== null);
        $this->moduleCss->include($module, $scope->includedCss, $scope->cssGroupId, $this->scope, $this->env);
    }

    /**
     * Whether a stylesheet has `@use` or `@forward` rules.
     *
     * @param Block $tree
     *
     * @return bool
     */
    private function loadsModules(Block $tree)
    {
        // these rules come first in the stylesheet
        foreach ($tree->children as $child) {
            switch ($child[0]) {
                case Type::T_USE:
                case Type::T_FORWARD:
                    return true;

                case Type::T_COMMENT:
                case Type::T_ASSIGN:
                case Type::T_CHARSET:
                    break;

                default:
                    return false;
            }
        }

        return false;
    }

    /**
     * @param Block $tree
     *
     * @return bool
     */
    private function hasForwardRule(Block $tree)
    {
        foreach ($tree->children as $child) {
            if ($child[0] === Type::T_FORWARD) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the variables visible from the current scope.
     *
     * @return array<string, array<mixed>|Number>
     */
    private function getVisibleVariables()
    {
        $variables = [];
        $moduleScope = $this->moduleScope;

        // the members forwarded by the stylesheets which were already imported
        for ($scope = $moduleScope; $scope !== null; $scope = $scope->parent) {
            foreach ($scope->importedModules as $module) {
                foreach ($this->moduleMembers->getModuleMembers($module) as $key => $owner) {
                    if ($key[0] !== '^' && $key[0] !== '@' && ! isset($variables[$key])) {
                        $variables[$key] = $this->moduleMembers->getModuleMember($owner[0], $owner[1]);
                    }
                }
            }
        }

        $envs = [];

        for ($env = $this->getStoreEnv(); $env !== null; $env = $env->parentStore !== null ? $env->parentStore : $env->parent) {
            $envs[] = $env;

            if (\count($envs) > 10000) {
                break;
            }
        }

        // the innermost scopes take precedence
        foreach (array_reverse($envs) as $env) {
            foreach ($env->store as $key => $value) {
                $key = (string) $key;

                if ($value === null || $key === '' || $key[0] === '^' || $key[0] === '@' || $key[0] === '%') {
                    continue;
                }

                $variables[$key] = $value;
            }
        }

        return $variables;
    }

    /**
     * Make the members forwarded by an imported stylesheet available in the
     * importing one.
     *
     * @param ModuleScope $scope
     * @param array<mixed>       $forwards
     * @param string      $path
     *
     * @return void
     *
     * @phpstan-param list<array{module: Module, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null}> $forwards
     */
    private function importForwardedMembers(ModuleScope $scope, array $forwards, $path)
    {
        $forwarded = new Module(++$this->moduleCount, $path . '#import');
        $forwarded->forwards = $forwards;

        $env = $this->getStoreEnv();
        $members = $this->moduleMembers->getModuleMembers($forwarded);

        if ($env !== $scope->rootEnv) {
            // nested import: the members only exist in the current scope
            foreach ($members as $key => $owner) {
                $env->store[$key] = $this->moduleMembers->getModuleMember($owner[0], $owner[1]);

                if ($key[0] !== '^' && $key[0] !== '@') {
                    $env->forwardedOwners[$key] = $owner;
                }
            }

            return;
        }

        // the forwarded members shadow the ones which were already defined
        foreach ($members as $key => $owner) {
            unset($env->store[$key]);
        }

        $scope->importedModules[] = $forwarded;

        if ($scope->importForwards !== null) {
            // the importing stylesheet is imported itself
            foreach ($forwards as $forward) {
                $scope->importForwards[] = $forward;
            }
        } else {
            // the module exposes the members forwarded by the stylesheets it imports
            foreach ($forwards as $forward) {
                $scope->module->forwards[] = $forward;
            }
        }
    }

    /**
     * Load a module.
     *
     * A module is evaluated only once per compilation: loading it again returns
     * the same module.
     *
     * @param string        $url
     * @param Configuration $configuration
     * @param string        $rule             the rule loading the module, for the error messages
     * @param bool          $nameInError
     * @param bool          $ownConfiguration whether the configuration comes from the rule itself
     *
     * @return Module
     *
     * @throws CompilerException
     */
    private function loadModule($url, Configuration $configuration, $rule = '@use', $nameInError = false, $ownConfiguration = true)
    {
        if (strncmp($url, 'sass:', 5) === 0) {
            if ($ownConfiguration && $configuration->isExplicit() && ! $configuration->isEmpty()) {
                if ($nameInError) {
                    throw $this->error('Built-in module %s can\'t be configured.', $url);
                }

                throw $this->error('Built-in modules can\'t be configured.');
            }

            $name = substr($url, 5);

            if (! isset(self::BUILTIN_MODULES[$name])) {
                throw $this->error('Unknown built-in module "%s".', $url);
            }

            if (! isset($this->modules[$url])) {
                $this->modules[$url] = new Module(++$this->moduleCount, $url, $name);
            }

            return $this->modules[$url];
        }

        $file = $this->findModule($url, $this->currentDirectory);
        $path = $file->path;
        $key = $file->canonicalId;
        $this->includedFiles[$key] ??= $path;

        // Adapter identifiers are opaque and may even match a built-in Sass URL.
        $moduleKey = 'file:' . $key;
        if (isset($this->modules[$moduleKey])) {
            $module = $this->modules[$moduleKey];
            assert($module->configuration !== null);

            // No error when the module has no variable the configuration could have
            // changed: a variable which is not in the module is an error of its own.
            $couldHaveBeenConfigured = false;

            if ($configuration->isExplicit() && ! $module->configuration->sameOriginal($configuration)) {
                foreach (array_keys($configuration->getValues()) as $variable) {
                    $key = $this->normalizeName((string) $variable);

                    if (
                        $this->moduleMembers->getModuleMember($module, $key) !== null
                        || $this->moduleMembers->declaresGlobalVariable($module, $key)
                    ) {
                        $couldHaveBeenConfigured = true;
                        break;
                    }
                }
            }

            if ($couldHaveBeenConfigured) {
                if ($nameInError) {
                    throw $this->error('%s was already loaded, so it can\'t be configured using "with".', $this->getPrettyPath($path));
                }

                throw $this->error('This module was already loaded, so it can\'t be configured using "with".');
            }

            $this->moduleWasJustLoaded = false;
            $this->checkCssErrorOf($module, $rule);

            return $module;
        }

        if (isset($this->activeModules[$key]) || isset($this->importsInProgress[$key])) {
            if ($nameInError) {
                throw $this->error('Module loop: %s is already being loaded.', $this->getPrettyPath($path));
            }

            throw $this->error('Module loop: this module is already being loaded.');
        }

        $callSpan = $this->callSpan;

        if ($rule[0] === '@') {
            // the rule is where it is written, not where the stylesheet it is in is imported
            $this->callSpan = null;
        }

        $this->pushCallStack(ltrim($rule, '@') . ' ' . $this->getPrettyPath($path));
        $this->callSpan = $callSpan;
        $tree = $this->loadStylesheet($file);

        $module = new Module(++$this->moduleCount, $path);
        $module->configuration = $configuration;
        $module->trees[] = $tree;

        $this->activeModules[$key] = true;

        // The module is evaluated in its own scope, which sees nothing of the
        // stylesheet loading it.
        $env = $this->env;
        $storeEnv = $this->storeEnv;
        $rootEnv = $this->rootEnv;
        $moduleScope = $this->moduleScope;
        $outputScope = $this->scope;
        $rootBlock = $this->rootBlock;
        $cssModuleId = $this->cssModuleId;
        $currentConfiguration = $this->configuration;
        $currentDirectory = $this->currentDirectory;
        $sourcePosition = [$this->sourceIndex, $this->sourceLine, $this->sourceColumn];

        $this->env = null;
        $this->storeEnv = null;
        $this->scope = null;
        $this->cssModuleId = $module->id;
        $this->configuration = $configuration;
        $this->currentDirectory = dirname($path);

        $module->env = $this->rootEnv = $this->pushEnv($tree);
        $this->moduleScope = new ModuleScope($module, $module->env);
        $module->css = $this->rootBlock = $this->scope = $this->makeOutputBlock(Type::T_ROOT);

        // The CSS of a module loaded by `meta.load()` is not written, and neither
        // is the one of the modules it loads: what is wrong with it is no error yet.
        $cssErrorModule = $this->cssErrorModule;
        $this->cssErrorModule = $rule === 'load()' || $cssErrorModule !== null ? $module : null;

        try {
            $this->compileTreeStatements($tree, $this->scope);
        } finally {
            $this->cssErrorModule = $cssErrorModule;
        }

        $this->moduleCss->markEnd($tree, $module->css);

        $this->env = $env;
        $this->storeEnv = $storeEnv;
        $this->rootEnv = $rootEnv;
        $this->moduleScope = $moduleScope;
        $this->scope = $outputScope;
        $this->rootBlock = $rootBlock;
        $this->cssModuleId = $cssModuleId;
        $this->configuration = $currentConfiguration;
        $this->currentDirectory = $currentDirectory;
        list($this->sourceIndex, $this->sourceLine, $this->sourceColumn) = $sourcePosition;

        unset($this->activeModules[$key]);
        $this->modules[$moduleKey] = $module;
        $this->popCallStack();
        $this->moduleWasJustLoaded = true;
        $this->checkCssErrorOf($module, $rule);

        return $module;
    }

    /**
     * The error the CSS of a module gives was not thrown when `meta.load()`
     * loaded it: it is when a rule writing its CSS loads it.
     *
     * @param Module $module
     * @param string $rule   the rule loading the module
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function checkCssErrorOf(Module $module, $rule)
    {
        if ($module->cssError === null || $rule === 'load()') {
            return;
        }

        if ($this->cssErrorModule !== null) {
            // loaded by a module whose CSS is not written either
            if ($this->cssErrorModule->cssError === null) {
                $this->cssErrorModule->cssError = $module->cssError;
            }

            return;
        }

        throw $module->cssError;
    }

    /**
     * Find the file of a module.
     *
     * @param string      $url
     * @param string|null $currentDirectory
     *
     * @return SourceFile
     *
     * @throws CompilerException
     */
    private function findModule($url, $currentDirectory)
    {
        // resolve the ".." segments, which may go through directories which do not exist
        if (strpos($url, '..') !== false) {
            $segments = [];

            foreach (explode('/', $url) as $segment) {
                if ($segment === '..' && $segments !== [] && end($segments) !== '..' && end($segments) !== '') {
                    array_pop($segments);
                } else {
                    $segments[] = $segment;
                }
            }

            $url = implode('/', $segments);
        }

        return $this->findStylesheet($url, $currentDirectory, false);
    }

    /**
     * Returns the module a namespace refers to in the current stylesheet.
     *
     * @param string $namespace
     *
     * @return Module
     *
     * @throws CompilerException
     */
    private function getNamespacedModule($namespace)
    {
        if ($this->moduleScope === null || ! isset($this->moduleScope->namespaces[$namespace])) {
            throw $this->error('There is no module with namespace "%s".', $namespace);
        }

        return $this->moduleScope->namespaces[$namespace];
    }

    /**
     * Check that the members of a module loaded without namespace do not
     * conflict with the ones of the other modules loaded without namespace.
     *
     * @param ModuleScope $scope
     * @param Module      $module
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function assertNoGlobalModuleConflict(ModuleScope $scope, Module $module)
    {
        // Conflicts between the global modules are reported when the member is
        // used. A variable declared by the stylesheet before the module is
        // loaded would be shadowed by it, though.
        foreach ($this->moduleMembers->getModuleMembers($module) as $key => $owner) {
            if ($key[0] === '^' || $key[0] === '@' || Module::isPrivate($key)) {
                continue;
            }

            if (isset($scope->rootEnv->store[$key]) && $scope->rootEnv === $this->getStoreEnv()) {
                throw $this->error(
                    'This module and the new module both define a variable named "$%s".',
                    str_replace('_', '-', $key)
                );
            }
        }
    }

    /**
     * Returns a member of the modules loaded without namespace by the current
     * stylesheet (and of the modules forwarded by the stylesheets it imports).
     *
     * @param string $key
     *
     * @return mixed
     *
     * @throws CompilerException
     */
    private function getGlobalModuleMember($key)
    {
        $scope = $this->moduleScope;

        if ($scope === null || $key === '' || $key[0] === '%') {
            return null;
        }

        $prefix = $key[0] === '^' || $key[0] === '@' ? $key[0] : '';

        if (Module::isPrivate($prefix === '' ? $key : substr($key, 1))) {
            return null;
        }

        for ($importScope = $scope; $importScope !== null; $importScope = $importScope->parent) {
            for ($i = \count($importScope->importedModules) - 1; $i >= 0; $i--) {
                $member = $this->moduleMembers->getModuleMember($importScope->importedModules[$i], $key);

                if ($member !== null) {
                    return $member;
                }
            }
        }

        $found = null;
        $foundOwner = null;

        foreach ($scope->globalModules as $module) {
            $owner = $this->moduleMembers->findModuleMemberOwner($module, $key);

            if ($owner === null) {
                continue;
            }

            if ($foundOwner !== null && ($foundOwner[0] !== $owner[0] || $foundOwner[1] !== $owner[1])) {
                throw $this->error(
                    'This %s is available from multiple global modules.',
                    $prefix === '' ? 'variable' : ($prefix === '^' ? 'function' : 'mixin')
                );
            }

            $foundOwner = $owner;
            $found = $this->moduleMembers->getModuleMember($owner[0], $owner[1]);
        }

        return $found;
    }

    /**
     * Returns the module exposing a variable without namespace in the current
     * stylesheet, if any.
     *
     * @param string $key
     *
     * @return array{0: Module, 1: string}|null
     */
    private function findGlobalModuleVariableOwner($key)
    {
        $scope = $this->moduleScope;

        if ($scope === null || Module::isPrivate($key)) {
            return null;
        }

        for ($importScope = $scope; $importScope !== null; $importScope = $importScope->parent) {
            for ($i = \count($importScope->importedModules) - 1; $i >= 0; $i--) {
                $owner = $this->moduleMembers->findModuleMemberOwner($importScope->importedModules[$i], $key);

                if ($owner !== null) {
                    return $owner;
                }
            }
        }

        $found = null;

        foreach ($scope->globalModules as $module) {
            $owner = $this->moduleMembers->findModuleMemberOwner($module, $key);

            if ($owner === null) {
                continue;
            }

            if ($found !== null && ($found[0] !== $owner[0] || $found[1] !== $owner[1])) {
                throw $this->error('This variable is available from multiple global modules.');
            }

            $found = $owner;
        }

        return $found;
    }

    /**
     * Assign a variable of a module (`namespace.$variable: value`).
     *
     * @param string       $name      the namespaced name `namespace.variable`
     * @param array<mixed>|Number $value
     * @param bool         $isDefault
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function assignModuleVariable($name, $value, $isDefault)
    {
        list($namespace, $member) = explode('.', $name, 2);

        $module = $this->getNamespacedModule($namespace);
        $key = $this->normalizeName($member);

        if (Module::isPrivate($key)) {
            throw $this->error('Private members can\'t be accessed from outside their modules.');
        }

        if ($module->builtin !== null) {
            if ($this->moduleMembers->getModuleMember($module, $key) === null) {
                throw $this->error('Undefined variable.');
            }

            throw $this->error('Cannot modify built-in variable.');
        }

        $owner = null;

        // the variables of the forwarded modules are assigned rather than the
        // ones of the module shadowing them
        foreach ($module->forwards as $forward) {
            $forwardedName = Module::forwardedName($forward, $key, true);

            if ($forwardedName !== null) {
                $owner = $this->moduleMembers->findModuleMemberOwner($forward['module'], $forwardedName);

                if ($owner !== null) {
                    break;
                }
            }
        }

        if ($owner === null) {
            $owner = $this->moduleMembers->findModuleMemberOwner($module, $key);
        }

        if ($owner === null && $module->env !== null && $this->moduleMembers->declaresGlobalVariable($module, $key)) {
            $module->env->store[$key] = static::$null;
            $owner = [$module, $key];
        }

        if ($owner === null) {
            throw $this->error('Undefined variable.');
        }

        if ($owner[0]->builtin !== null) {
            throw $this->error('Cannot modify built-in variable.');
        }

        assert($owner[0]->env !== null);

        if ($isDefault && $owner[0]->env->store[$owner[1]] !== static::$null) {
            return;
        }

        $owner[0]->env->store[$owner[1]] = $this->reduceWithoutSlash($value);
    }

    /**
     * Assign a variable declared at the root of the stylesheet to the module
     * loaded without namespace exposing a variable with this name, if any.
     *
     * @param string       $name
     * @param array<mixed>|Number $value
     * @param bool         $isDefault
     * @param bool         $isGlobal  whether the assignment has the `!global` flag
     *
     * @return bool whether the variable was the one of a module
     */
    private function assignGlobalModuleVariable($name, $value, $isDefault = false, $isGlobal = false)
    {
        $scope = $this->moduleScope;
        $env = $this->getStoreEnv();

        if ($env->forwardedOwners !== null && ! $isGlobal) {
            // variable forwarded by a stylesheet imported in the current scope
            $key = $this->normalizeName($name);

            if (isset($env->forwardedOwners[$key])) {
                $owner = $env->forwardedOwners[$key];
                assert($owner[0]->env !== null);

                if (! $isDefault || $owner[0]->env->store[$owner[1]] === static::$null) {
                    $owner[0]->env->store[$owner[1]] = $env->store[$key] = $this->reduceWithoutSlash($value);
                }

                return true;
            }
        }

        if (
            $scope === null
            || ($scope->globalModules === [] && $scope->importedModules === [] && $scope->parent === null)
            || (! $isGlobal && $env !== $this->rootEnv)
        ) {
            return false;
        }

        $key = $this->normalizeName($name);

        if (isset($this->rootEnv->store[$key])) {
            return false;
        }

        $owner = $this->findGlobalModuleVariableOwner($key);

        if ($owner === null) {
            return false;
        }

        if ($owner[0]->builtin !== null) {
            throw $this->error('Cannot modify built-in variable.');
        }

        assert($owner[0]->env !== null);

        if (! $isDefault || $owner[0]->env->store[$owner[1]] === static::$null) {
            $owner[0]->env->store[$owner[1]] = $this->reduceWithoutSlash($value);
        }

        return true;
    }

    /**
     * Returns the mixin of a module (`@include namespace.mixin`).
     *
     * @param string $name the namespaced name `namespace.mixin`
     *
     * @return CallableBlock|array<mixed>
     *
     * @throws CompilerException
     */
    private function getModuleMixin($name)
    {
        list($namespace, $member) = explode('.', $name, 2);

        $module = $this->getNamespacedModule($namespace);
        $key = $this->normalizeName($member);

        if (Module::isPrivate($key)) {
            throw $this->error('Private members can\'t be accessed from outside their modules.');
        }

        $mixin = $this->moduleMembers->getModuleMember($module, static::$namespaces['mixin'] . $key);

        if ($mixin === null) {
            throw $this->error('Undefined mixin.');
        }

        return $mixin;
    }

    /**
     * Resolve a namespaced module member to a function reference.
     *
     * @param string $namespace
     * @param string $member
     *
     * @return array<mixed>
     *
     * @throws CompilerException
     */
    private function getModuleFunctionReference($namespace, $member)
    {
        $module = $this->getNamespacedModule($namespace);
        $key = $this->normalizeName($member);

        if (Module::isPrivate($key)) {
            throw $this->error('Private members can\'t be accessed from outside their modules.');
        }

        $function = $this->moduleMembers->getModuleMember($module, static::$namespaces['function'] . $key);

        if ($function === null) {
            throw $this->error('Undefined function.');
        }

        if (\is_array($function)) {
            // built-in function
            return $function;
        }

        return [Type::T_FUNCTION_REFERENCE, 'scss', $member, $function];
    }

    /**
     * Invoke a member function of a built-in module with already-sorted arguments.
     *
     * @param string                     $moduleName
     * @param string                     $member     kebab-case member name
     * @param array<array<mixed>|Number> $args       positional arguments
     *
     * @return array<mixed>|Number
     */
    private function callModuleFunction($moduleName, $member, array $args)
    {
        if ($moduleName === 'math') {
            return MathModule::call($this, $member, $args);
        }

        throw $this->error('There is no module named "%s".', $moduleName);
    }

    /**
     * Resolve a namespaced module variable, e.g. `math.$pi`.
     *
     * @param string $name        the namespaced name `namespace.member`
     * @param bool   $shouldThrow
     *
     * @return mixed|null
     *
     * @throws CompilerException
     */
    private function getModuleVariable($name, $shouldThrow = true)
    {
        list($namespace, $member) = explode('.', $name, 2);

        if ($this->moduleScope === null || ! isset($this->moduleScope->namespaces[$namespace])) {
            if ($shouldThrow) {
                throw $this->error('There is no module with namespace "%s".', $namespace);
            }

            return null;
        }

        $key = $this->normalizeName($member);

        if (Module::isPrivate($key)) {
            throw $this->error('Private members can\'t be accessed from outside their modules.');
        }

        $module = $this->moduleScope->namespaces[$namespace];
        $value = $this->moduleMembers->getModuleMember($module, $key);

        if ($value === null && $this->moduleMembers->declaresGlobalVariable($module, $key)) {
            // declared by an assignment which was not evaluated (yet)
            return static::$null;
        }

        if ($value === null && $shouldThrow) {
            throw $this->error('Undefined variable.');
        }

        return $value;
    }

    /**
     * Enter the scope of a mixin or function defined by another stylesheet
     * than the one calling it.
     *
     * The arguments of the call are evaluated in the scope of the caller, while
     * the default values of the parameters and the body of the callable are
     * evaluated in the scope of its definition.
     *
     * @return void
     */
    private function enterCalleeScope()
    {
        assert($this->pendingCallee !== null);
        list($callable, $marker) = $this->pendingCallee;
        $this->pendingCallee = null;

        $scope = $callable->moduleScope;
        assert($scope !== null && $this->env !== null);

        if ($scope->rootEnv !== $this->rootEnv) {
            // another module: nothing of the caller is visible
            $this->env->isolated = true;
            $this->env->marker = $marker;
            $this->env->declarationScopeParent = $callable->parentEnv;
            $this->rootEnv = $scope->rootEnv;
        }

        $this->moduleScope = $scope;
    }
}
