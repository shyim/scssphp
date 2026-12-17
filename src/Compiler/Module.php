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

use Shyim\ScssPhp\Formatter\OutputBlock;

/**
 * A Sass module: a stylesheet loaded through `@use` or `@forward` (or the
 * entrypoint of the compilation), or one of the built-in `sass:*` modules.
 *
 * @internal
 */
final class Module
{
    /**
     * @var int
     */
    public $id;

    /**
     * The logical path of the stylesheet, or `sass:name`
     * for a built-in module.
     *
     * @var string
     */
    public $url;

    /**
     * The name of the built-in module, or null for a user-defined module.
     *
     * @var string|null
     */
    public $builtin;

    /**
     * The root scope of the module, holding its members (null for built-in modules).
     *
     * @var Environment|null
     */
    public $env;

    /**
     * The syntax trees of the stylesheet of the module and of the stylesheets
     * it imports.
     *
     * @var list<\Shyim\ScssPhp\Block>
     */
    public $trees = [];

    /**
     * The CSS of the module itself (not including the one of the modules it loads).
     *
     * @var OutputBlock|null
     */
    public $css;

    /**
     * The modules loaded by this one through `@use` and `@forward`, in order.
     *
     * @var list<Module>
     */
    public $upstream = [];

    /**
     * The comments written before the rule which loaded an upstream module
     * first, by the id of that module: they are written before its CSS.
     *
     * @var array<int, list<OutputBlock>>
     */
    public $preModuleComments = [];

    /**
     * The `@forward` rules of the module.
     *
     * @var list<array{module: Module, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null}>
     */
    public $forwards = [];

    /**
     * The configuration the module was loaded with.
     *
     * @var Configuration|null
     */
    public $configuration;

    /**
     * The error writing the CSS of the module gives, when the module was loaded
     * by `meta.load()`: its CSS is not written, unless a rule loads it later.
     *
     * @var \Shyim\ScssPhp\Exception\CompilerException|null
     */
    public $cssError;

    /**
     * Ids of the modules this one depends on (directly or not), including itself.
     *
     * @var array<int, true>|null
     */
    private $upstreamIds;

    /**
     * @param int         $id
     * @param string      $url
     * @param string|null $builtin
     */
    public function __construct($id, $url, $builtin = null)
    {
        $this->id = $id;
        $this->url = $url;
        $this->builtin = $builtin;
    }

    /**
     * Whether the member of a module is private, based on its normalized name.
     *
     * @param string $name
     *
     * @return bool
     */
    public static function isPrivate($name)
    {
        return isset($name[0]) && ($name[0] === '_' || $name[0] === '-');
    }

    /**
     * Returns the name a forwarded module knows a member with, or null when
     * the member is not exposed by the `@forward` rule.
     *
     * @param array<string, mixed> $forward
     * @param string               $name       normalized name of the member (using underscores)
     * @param bool                 $isVariable
     *
     * @return string|null
     *
     * @phpstan-param array{module?: Module|null, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null} $forward
     */
    public static function forwardedName(array $forward, $name, $isVariable)
    {
        $kind = $isVariable ? 'variables' : 'members';
        $dashedName = str_replace('_', '-', $name);

        if ($forward['show'] !== null && ! isset($forward['show'][$kind][$dashedName])) {
            return null;
        }

        if ($forward['hide'] !== null && isset($forward['hide'][$kind][$dashedName])) {
            return null;
        }

        if ($forward['prefix'] !== null) {
            $prefix = str_replace('-', '_', $forward['prefix']);

            if (strncmp($name, $prefix, \strlen($prefix)) !== 0 || \strlen($name) === \strlen($prefix)) {
                return null;
            }

            $name = substr($name, \strlen($prefix));
        }

        if (self::isPrivate($name)) {
            return null;
        }

        return $name;
    }

    /**
     * Returns the name a member of a forwarded module is exposed with, or null
     * when the `@forward` rule does not expose it.
     *
     * @param array<string, mixed> $forward
     * @param string               $name       normalized name of the member in the forwarded module
     * @param bool                 $isVariable
     *
     * @return string|null
     *
     * @phpstan-param array{module: Module, prefix: string|null, show: array<string, array<string, true>>|null, hide: array<string, array<string, true>>|null} $forward
     */
    public static function exposedName(array $forward, $name, $isVariable)
    {
        if (self::isPrivate($name)) {
            return null;
        }

        if ($forward['prefix'] !== null) {
            $name = str_replace('-', '_', $forward['prefix']) . $name;
        }

        return self::forwardedName($forward, $name, $isVariable) === null ? null : $name;
    }

    /**
     * Ids of the modules this one depends on (directly or not), including itself.
     *
     * @return array<int, true>
     */
    public function getUpstreamIds()
    {
        if ($this->upstreamIds === null) {
            $ids = [$this->id => true];

            foreach ($this->upstream as $module) {
                $ids += $module->getUpstreamIds();
            }

            $this->upstreamIds = $ids;
        }

        return $this->upstreamIds;
    }

    /**
     * Registers a module loaded by this one.
     *
     * @param Module $module
     *
     * @return void
     */
    public function addUpstream(Module $module)
    {
        if (! \in_array($module, $this->upstream, true)) {
            $this->upstream[] = $module;
            $this->upstreamIds = null;
        }
    }

    /**
     * Returns the modules whose CSS has to be output for the module: the
     * modules it depends on, each of them coming after the ones it depends on
     * itself, then the module.
     *
     * @param array<int, true> $seen ids of the modules to leave out, completed with the returned ones
     *
     * @return list<Module>
     */
    public function withUpstream(array &$seen)
    {
        if (isset($seen[$this->id])) {
            return [];
        }

        $seen[$this->id] = true;
        $modules = [];

        foreach ($this->upstream as $upstream) {
            foreach ($upstream->withUpstream($seen) as $sorted) {
                $modules[] = $sorted;
            }
        }

        $modules[] = $this;

        return $modules;
    }
}
