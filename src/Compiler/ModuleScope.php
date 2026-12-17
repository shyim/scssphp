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
 * The modules a stylesheet has access to.
 *
 * The namespaces defined by `@use` rules are local to the file containing them:
 * neither the files importing it nor the files it imports can see them. The
 * members of a stylesheet are stored in the root scope of the module it is
 * part of, which is shared with the files it imports.
 *
 * @internal
 */
final class ModuleScope
{
    /**
     * The module the stylesheet is part of.
     *
     * @var Module
     */
    public $module;

    /**
     * The root scope of the module.
     *
     * @var Environment
     */
    public $rootEnv;

    /**
     * The modules loaded with a namespace, indexed by namespace.
     *
     * @var array<string, Module>
     */
    public $namespaces = [];

    /**
     * The modules loaded without namespace (`@use "..." as *`).
     *
     * @var list<Module>
     */
    public $globalModules = [];

    /**
     * The modules forwarded by imported stylesheets, whose members are global
     * for the importing stylesheet.
     *
     * @var list<Module>
     */
    public $importedModules = [];

    /**
     * The modules forwarded by the stylesheet itself.
     *
     * Only used for the stylesheets loaded by `@import`: the `@forward` rules of
     * a module are registered in the module.
     *
     * @var list<array{module: Module, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null}>|null
     */
    public $importForwards;

    /**
     * Ids of the modules whose CSS was already included for the stylesheet
     * (only for the stylesheets loaded by `@import`).
     *
     * @var array<int, true>
     */
    public $includedCss = [];

    /**
     * The scope of the stylesheet importing this one (only for the stylesheets
     * loaded by `@import`). The members forwarded by the stylesheets imported
     * by a stylesheet are global for the stylesheets it imports as well.
     *
     * @var ModuleScope|null
     */
    public $parent;

    /**
     * The id of the group of the copies of the CSS included for the stylesheet.
     *
     * @var int|null
     */
    public $cssGroupId;

    public function __construct(Module $module, Environment $rootEnv)
    {
        $this->module = $module;
        $this->rootEnv = $rootEnv;
    }

    /**
     * Creates the scope of a stylesheet loaded by `@import`, which is part of
     * the same module as the stylesheet importing it.
     *
     * @param ModuleScope $parent
     *
     * @return ModuleScope
     */
    public static function forImport(ModuleScope $parent)
    {
        $scope = new ModuleScope($parent->module, $parent->rootEnv);
        $scope->importForwards = [];
        $scope->parent = $parent;

        return $scope;
    }
}
