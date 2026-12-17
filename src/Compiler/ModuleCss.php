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
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Type;

/**
 * The CSS of the modules: where it goes in the output, and the copies of it
 * which `meta.load-css()` and the stylesheets loaded by `@import` include.
 *
 * @internal
 */
final class ModuleCss
{
    /**
     * @var Compiler
     */
    private $compiler;

    /**
     * The groups of copies of the CSS of modules: the ids of the modules of the
     * group, and the id of the module the copies were included in.
     *
     * @var list<array{modules: array<int, true>, host: int}>
     */
    private $cssGroups = [];

    /**
     * The selectors of the rule a copy is included in which are written on a
     * line of their own, by their position
     *
     * @var array<int, true>|null
     */
    private $parentLineBreaks;

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * Forget the copies of the last compilation.
     *
     * @return void
     */
    public function reset()
    {
        $this->cssGroups = [];
    }

    /**
     * The groups of copies, see createGroup()
     *
     * @return list<array{modules: array<int, true>, host: int}>
     */
    public function getGroups()
    {
        return $this->cssGroups;
    }

    /**
     * Include a copy of the CSS of a module (and of the modules it depends on)
     * at a position of the output.
     *
     * When this happens in a style rule, the selectors of the rule are added to
     * the ones of the copies, as if the CSS of the module was nested in the rule.
     *
     * @param Module           $module
     * @param array<int, true> $included ids of the modules whose CSS is already included
     * @param int              $groupId  the group of the copies, see createGroup()
     * @param OutputBlock      $out      the block the copy goes in
     * @param Environment      $env      the environment of the rule including it
     * @param OutputBlock|null $rule     the style rule including it
     *
     * @return void
     */
    public function include(Module $module, array &$included, $groupId, OutputBlock $out, Environment $env, ?OutputBlock $rule = null)
    {
        $this->cssGroups[$groupId]['modules'] += $module->getUpstreamIds();
        $parentSelectors = $this->compiler->multiplySelectors($env);
        $this->parentLineBreaks = $this->compiler->multipliedLineBreaks;

        foreach ($module->withUpstream($included) as $sorted) {
            if ($sorted->css === null) {
                continue;
            }

            foreach ($sorted->css->lines as $line) {
                $out->lines[] = $line;
            }

            foreach ($sorted->css->children as $child) {
                $clone = $this->cloneOutputBlock($child, $out, $groupId, $parentSelectors);

                if ($this->isImportDirectiveBlock($clone)) {
                    // plain CSS imports always go to the beginning of the stylesheet
                    $this->insertRootDirective($clone, $out);
                } elseif ($clone->isNestedCss && $rule !== null) {
                    // a rule of a plain CSS file with a parent selector stays nested
                    $clone->parent = $rule;
                    $rule->children[] = $clone;
                } else {
                    $out->children[] = $clone;
                }
            }
        }
    }

    /**
     * Whether an output block is a plain CSS `@import` rule.
     *
     * @param OutputBlock $block
     *
     * @return bool
     */
    private function isImportDirectiveBlock(OutputBlock $block)
    {
        return $block->type === Type::T_COMMENT
            && isset($block->lines[0])
            && strncmp($block->lines[0], '@import', 7) === 0;
    }

    /**
     * Insert a root directive after the ones (and the comments) which are
     * already at the beginning of the output.
     *
     * @param OutputBlock $directive
     * @param OutputBlock $out
     *
     * @return void
     */
    private function insertRootDirective(OutputBlock $directive, OutputBlock $out)
    {
        $root = $out;

        while ($root->parent) {
            $root = $root->parent;
        }

        $children = array_values($root->children);
        $i = 0;

        while ($i < \count($children) && $children[$i]->type === Type::T_COMMENT) {
            $i++;
        }

        $directive->parent = $root;
        array_splice($children, $i, 0, [$directive]);
        $root->children = $children;
    }

    /**
     * Create a group for copies of the CSS of modules.
     *
     * The copies of a group are extended by the modules of the group (as the
     * CSS they are the copy of is), and by the module they are included in.
     *
     * @param int $hostModuleId the module the copies are included in
     *
     * @return int
     */
    public function createGroup($hostModuleId)
    {
        $this->cssGroups[] = ['modules' => [], 'host' => $hostModuleId];

        return \count($this->cssGroups) - 1;
    }

    /**
     * Whether selectors have a parent selector which was kept as text.
     *
     * @param array<mixed> $selectors
     *
     * @return bool
     */
    private static function hasParentSelectorText(array $selectors)
    {
        foreach ($selectors as $selector) {
            if (! \is_array($selector)) {
                continue;
            }

            foreach ($selector as $compound) {
                if (\is_array($compound) && \in_array('&', $compound, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param OutputBlock $block
     * @param OutputBlock $parent
     * @param int         $groupId
     * @param array<mixed>       $parentSelectors the selectors of the style rule the copy is nested in
     *
     * @return OutputBlock
     */
    private function cloneOutputBlock(OutputBlock $block, OutputBlock $parent, $groupId, array $parentSelectors)
    {
        $clone = clone $block;
        $clone->parent = $parent;

        if ($clone->groupId === null) {
            $clone->groupId = $groupId;
        }

        if ($clone->isNestedCss) {
            // a rule of a plain CSS file nested in another one: it is kept as it is written
        } elseif (
            $parentSelectors && $clone->selectors && $clone->type === null
            && $clone->fromPlainCss && self::hasParentSelectorText($clone->selectors)
        ) {
            // the parent selector is the one of CSS
            $clone->isNestedCss = true;
        } elseif ($parentSelectors && $clone->selectors && $clone->type === null) {
            $selectors = [];
            $lineBreaks = null;

            foreach ($parentSelectors as $p => $parentSelector) {
                foreach ($clone->selectors as $index => $selector) {
                    $stillHasSelf = false;

                    if (isset($this->parentLineBreaks[$p]) || isset($clone->selectorLineBreaks[$index])) {
                        $lineBreaks[\count($selectors)] = true;
                    }

                    $selectors[] = $this->compiler->joinSelectors($parentSelector, $selector, $stillHasSelf);
                }
            }

            $clone->selectors = $selectors;
            $clone->selectorLineBreaks = $lineBreaks;
        }

        foreach ($clone->children as $i => $child) {
            $clone->children[$i] = $this->cloneOutputBlock($child, $clone, $groupId, $parentSelectors);
        }

        return $clone;
    }

    /**
     * Gather the CSS of the modules loaded by the entrypoint in its output.
     *
     * @param Module $entrypoint
     *
     * @return void
     */
    public function combine(Module $entrypoint)
    {
        $root = $entrypoint->css;
        assert($root !== null);

        $seen = [];
        $lines = [];
        $children = [];

        // the plain CSS `@import` rules (and the comments before them) of all the
        // modules come before the rest of the CSS
        $imports = [];
        $containsCss = [];

        $visit = function (Module $module) use (&$visit, &$seen, &$lines, &$children, &$imports, &$containsCss, $root) {
            if (isset($seen[$module->id])) {
                return;
            }

            $seen[$module->id] = true;
            $seenUpstream = [];

            foreach ($module->upstream as $upstream) {
                if (isset($seenUpstream[$upstream->id]) || ! $this->transitivelyContainsCss($upstream, $containsCss)) {
                    continue;
                }

                $seenUpstream[$upstream->id] = true;

                if (isset($module->preModuleComments[$upstream->id])) {
                    // With the plain CSS `@import` rules until there is CSS, then where they are.
                    foreach ($module->preModuleComments[$upstream->id] as $comment) {
                        $comment->parent = $root;

                        if ($children === []) {
                            $imports[] = $comment;
                        } else {
                            $children[] = $comment;
                        }
                    }
                }

                $visit($upstream);
            }

            if ($module->css === null) {
                return;
            }

            foreach ($module->css->lines as $line) {
                $lines[] = $line;
            }

            $moduleChildren = array_values($module->css->children);
            $afterImports = 0;

            foreach ($moduleChildren as $i => $child) {
                if ($child->type !== Type::T_COMMENT) {
                    break;
                }

                if (isset($child->lines[0]) && strncmp($child->lines[0], '@import', 7) === 0) {
                    $afterImports = $i + 1;
                }
            }

            foreach ($moduleChildren as $i => $child) {
                $child->parent = $root;

                if ($i < $afterImports) {
                    $imports[] = $child;
                } else {
                    $children[] = $child;
                }
            }
        };

        $visit($entrypoint);

        $root->lines = $lines;
        $root->children = array_merge($imports, $children);
    }

    /**
     * Whether a module, or a module it loads, has CSS
     *
     * @param Module           $module
     * @param array<int, bool> $known what is known already, by the id of the modules
     *
     * @return bool
     */
    private function transitivelyContainsCss(Module $module, array &$known)
    {
        if (isset($known[$module->id])) {
            return $known[$module->id];
        }

        // (a module is not loaded by one it loads)
        $known[$module->id] = false;
        $result = $module->css !== null && ($module->css->children !== [] || $module->css->lines !== []);

        foreach ($module->upstream as $upstream) {
            if ($result) {
                break;
            }

            $result = $this->transitivelyContainsCss($upstream, $known);
        }

        return $known[$module->id] = $result;
    }

    /**
     * Keeps the comments written before the rule loading a module, to write
     * them before the CSS of that module
     *
     * @param Module      $module   the module with the rule
     * @param Module      $upstream the module it loads
     * @param OutputBlock $css      the CSS of the module so far
     *
     * @return void
     */
    public function registerCommentsForModule(Module $module, Module $upstream, OutputBlock $css)
    {
        if ($css->children === []) {
            return;
        }

        foreach ($css->children as $child) {
            if ($child->type !== Type::T_COMMENT) {
                return;
            }
        }

        $known = [];

        if (! $this->transitivelyContainsCss($upstream, $known)) {
            return;
        }

        $module->preModuleComments[$upstream->id] = array_merge(
            $module->preModuleComments[$upstream->id] ?? [],
            array_values($css->children)
        );
        $css->children = [];
    }

    /**
     * Mark the output of the last statement of the stylesheet of a module, when
     * it is a comment or a plain CSS import.
     *
     * @param Block       $tree
     * @param OutputBlock $css
     *
     * @return void
     */
    public function markEnd(Block $tree, OutputBlock $css)
    {
        $statement = end($tree->children);

        if ($statement === false || $css->children === []) {
            return;
        }

        $children = array_values($css->children);

        if ($statement[0] === Type::T_COMMENT) {
            $last = end($children);

            if ($last->type === Type::T_COMMENT && ! $this->isImportDirectiveBlock($last)) {
                $last->isModuleEnd = true;
            }
        } elseif ($statement[0] === Type::T_IMPORT) {
            // the imports are moved to the beginning of the output
            for ($i = \count($children) - 1; $i >= 0; $i--) {
                if ($this->isImportDirectiveBlock($children[$i])) {
                    $children[$i]->isModuleEnd = true;
                    break;
                }
            }
        }
    }

    /**
     * Add the blank line which separates the comment or the plain CSS import
     * ending the stylesheet of a module from the rules of another module.
     *
     * @param OutputBlock $root
     *
     * @return void
     */
    public function separate(OutputBlock $root)
    {
        $children = array_values($root->children);

        foreach ($children as $i => $child) {
            if (! $child->isModuleEnd || ! isset($children[$i + 1])) {
                continue;
            }

            $next = $children[$i + 1];

            if ($next->type !== Type::T_COMMENT && $next->moduleId !== $child->moduleId) {
                $child->lines[] = '';
            }
        }
    }
}
