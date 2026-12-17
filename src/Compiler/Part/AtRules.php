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
use Shyim\ScssPhp\Block\AtRootBlock;
use Shyim\ScssPhp\Block\DirectiveBlock;
use Shyim\ScssPhp\Block\MediaBlock;
use Shyim\ScssPhp\Block\NestedPropertyBlock;
use Shyim\ScssPhp\Compiler\Environment;
use Shyim\ScssPhp\Compiler\MediaQuery;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * The at-rules which hold rules: `@media`, `@at-root`, `@keyframes`, `@supports` and the other directives.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 *
 * @phpstan-import-type ComplexSelector from \Shyim\ScssPhp\Type
 */
trait AtRules
{
    /**
     * Compile media
     *
     * @param \Shyim\ScssPhp\Block $media
     *
     * @return void
     */
    private function compileMedia(Block $media, ?OutputBlock $out = null)
    {
        assert($media instanceof MediaBlock);

        if ($this->inNestedCss && $out !== null && $media->queryText !== null) {
            try {
                $queries = MediaQuery::parseList($this->compileValue($media->queryText));
            } catch (SassScriptException $e) {
                throw $this->error($e->getMessage());
            }

            $this->compileNestedCssAtRule($media, ['@media ' . implode($this->formatter->tagSeparator, $queries)], $out);

            return;
        }

        $this->pushEnv($media);

        $queries = null;
        // the block the rule comes right before, rather than being the last child of its parent
        $insertBefore = null;
        // what splitOutputBlocks() did
        $split = null;

        if ($media->queryText !== null) {
            assert($this->scope !== null);

            try {
                $queries = MediaQuery::parseList($this->compileValue($media->queryText));
            } catch (SassScriptException $e) {
                throw $this->error($e->getMessage());
            }

            // the rule is moved out of the style rules it is in
            $parentScope = $this->scope;
            $ancestor = null;

            while (empty($parentScope->type) && $parentScope->parent !== null) {
                $ancestor = $parentScope;
                $parentScope = $parentScope->parent;
            }

            if ($parentScope->type === Type::T_MEDIA && $parentScope->parent !== null) {
                $parentQueries = $parentScope->mediaQueries;

                if ($parentQueries === null) {
                    try {
                        $selector = $parentScope->selectors ? (string) reset($parentScope->selectors) : '';
                        $parentQueries = MediaQuery::parseList(trim(substr($selector, \strlen('@media'))));
                    } catch (SassScriptException $e) {
                        // not a list of queries: the rules are kept as they are
                    }
                }

                $merged = $parentQueries !== null ? MediaQuery::mergeLists($parentQueries, $queries) : null;

                if ($merged !== null) {
                    // a single rule stands for both of them, next to the rule it was in
                    $queries = $merged;
                    $ancestor = $parentScope;
                    $parentScope = $parentScope->parent;
                }
            }

            $mediaQueries = $queries ? ['@media ' . implode($this->formatter->tagSeparator, $queries)] : [];

            if ($mediaQueries && $ancestor !== null) {
                // what was written in these rules so far comes before the media rule,
                // and what is written next comes after it
                $split = $this->splitOutputBlocks($this->scope, $ancestor);
                $insertBefore = $ancestor;
            }
        } else {
            $mediaQueries = $this->compileMediaQuery($this->multiplyMedia($this->env) ?? []);
            $parentScope = null;
        }

        if (! empty($mediaQueries)) {
            assert($this->scope !== null);
            $previousScope = $this->scope;
            $isLegacy = $parentScope === null;

            if ($parentScope === null) {
                $parentScope = $this->mediaParent($this->scope);
            }

            $mediaScope = null;

            foreach ($mediaQueries as $mediaQuery) {
                $this->scope = $this->makeOutputBlock(Type::T_MEDIA, [$mediaQuery]);
                $this->scope->mediaQueries = $queries;

                if (! $isLegacy) {
                    $this->scope->parent = $parentScope;
                    $mediaScope = $this->scope;
                }

                if ($insertBefore !== null) {
                    $children = [];

                    foreach ($parentScope->children as $child) {
                        if ($child === $insertBefore) {
                            $children[] = $this->scope;
                        }

                        $children[] = $child;
                    }

                    $parentScope->children = $children;
                    $insertBefore = null;
                } else {
                    $parentScope->children[] = $this->scope;
                }

                $parentScope = $this->scope;
            }

            // top level properties in a media cause it to be wrapped
            $needsWrap = false;
            $isInStyleRule = false;

            for ($parentEnv = $this->env; $parentEnv !== null; $parentEnv = $parentEnv->parent) {
                if (! empty($parentEnv->selectors)) {
                    // the comments are in a copy of the style rule
                    $isInStyleRule = true;
                    break;
                }
            }

            foreach (self::statementTypes($media->children) as $type) {
                if (
                    $type !== Type::T_BLOCK &&
                    $type !== Type::T_MEDIA &&
                    $type !== Type::T_DIRECTIVE &&
                    $type !== Type::T_IMPORT &&
                    ($type !== Type::T_COMMENT || $isInStyleRule)
                ) {
                    $needsWrap = true;
                    break;
                }
            }

            // the rules nested in a rule of a plain CSS file stay in it
            $isInPlainCssRule = $isInStyleRule && $this->currentRule !== null && $this->currentRule[0]->isPlainCss;

            if ($needsWrap || ($isInPlainCssRule && $media->children)) {
                $wrapped = new Block();
                $wrapped->isPlainCss   = $isInPlainCssRule;
                $wrapped->sourceName   = $media->sourceName;
                $wrapped->sourceIndex  = $media->sourceIndex;
                $wrapped->sourceLine   = $media->sourceLine;
                $wrapped->sourceColumn = $media->sourceColumn;
                $wrapped->selectors    = [];
                $wrapped->comments     = [];
                $wrapped->children     = $media->children;

                $media->children = [[Type::T_BLOCK, $wrapped]];
            }

            $this->compileChildrenNoReturn($media->children, $this->scope);

            $this->scope = $previousScope;

            if (
                $split !== null && $mediaScope !== null
                && ! isset($this->splitOutputBlockIds[spl_object_id($mediaScope)])
                && ! $this->hasOutputLines($mediaScope)
            ) {
                // nothing is written: the rules do not have to be split
                $this->undoSplitOutputBlocks($split, $mediaScope);
            }
        }

        $this->popEnv();
    }

    /**
     * Splits the blocks from a block up to one of its ancestors, to write
     * something between what they already contain and what comes next: what
     * they contain is moved to copies of them, added before the ancestor.
     *
     * @param OutputBlock $scope
     * @param OutputBlock $ancestor
     *
     * @return array{OutputBlock, OutputBlock, list<array{OutputBlock, OutputBlock[], array<mixed>}>}
     *         the parent of the ancestor, the copy of the ancestor and what the blocks contained
     */
    private function splitOutputBlocks(OutputBlock $scope, OutputBlock $ancestor)
    {
        $parent = $ancestor->parent;
        assert($parent !== null);

        $block = $scope;
        $previousBlock = null;
        $previousCopy = null;
        $snapshots = [];

        for (;;) {
            $snapshots[] = [$block, $block->children, $block->lines];
            $this->splitOutputBlockIds[spl_object_id($block)] = true;
            $copy = clone $block;
            $copy->isModuleEnd = false;

            foreach ($copy->children as $key => $child) {
                if ($child === $previousBlock) {
                    assert($previousCopy !== null);
                    $copy->children[$key] = $previousCopy;
                    $previousCopy->parent = $copy;
                } else {
                    $child->parent = $copy;
                }
            }

            $block->children = $previousBlock !== null ? [$previousBlock] : [];
            $block->lines = [];
            $previousBlock = $block;
            $previousCopy = $copy;

            if ($block === $ancestor || $block->parent === null) {
                break;
            }

            $block = $block->parent;
        }

        // the copy goes before the ancestor
        $children = [];

        foreach ($parent->children as $child) {
            if ($child === $ancestor) {
                $previousCopy->parent = $parent;
                $children[] = $previousCopy;
            }

            $children[] = $child;
        }

        $parent->children = $children;

        return [$parent, $previousCopy, $snapshots];
    }

    /**
     * @param array{OutputBlock, OutputBlock, list<array{OutputBlock, OutputBlock[], array<mixed>}>} $split
     * @param OutputBlock $inserted the block which was added after the copy
     *
     * @return void
     */
    private function undoSplitOutputBlocks(array $split, OutputBlock $inserted)
    {
        list($parent, $copy, $snapshots) = $split;

        foreach ($snapshots as $snapshot) {
            $block = $snapshot[0];

            if ($block->lines || \count($block->children) > 1) {
                // something was written since
                return;
            }
        }

        foreach ($snapshots as list($block, $children, $lines)) {
            $block->children = $children;
            $block->lines = $lines;

            foreach ($children as $child) {
                $child->parent = $block;
            }
        }

        $children = [];

        foreach ($parent->children as $child) {
            if ($child !== $copy && $child !== $inserted) {
                $children[] = $child;
            }
        }

        $parent->children = $children;
    }

    /**
     * @param OutputBlock $block
     *
     * @return bool
     */
    private function hasOutputLines(OutputBlock $block)
    {
        if ($block->lines) {
            return true;
        }

        foreach ($block->children as $child) {
            if ($this->hasOutputLines($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Media parent
     *
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $scope
     *
     * @return \Shyim\ScssPhp\Formatter\OutputBlock
     */
    private function mediaParent(OutputBlock $scope)
    {
        while (! empty($scope->parent)) {
            if (! empty($scope->type) && $scope->type !== Type::T_MEDIA) {
                break;
            }

            $scope = $scope->parent;
        }

        return $scope;
    }

    /**
     * Compile directive
     *
     * @param DirectiveBlock|array<mixed>                   $directive
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     *
     * @return void
     */
    private function compileDirective($directive, OutputBlock $out)
    {
        if (\is_array($directive)) {
            $directiveName = $this->compileDirectiveName($directive[0]);
            $s = '@' . $directiveName;

            if (! empty($directive[1])) {
                $s .= ' ' . $this->compileValue($directive[1]);
            }
            if ($out->type === Type::T_ROOT) {
                // written where it is, between the rules
                $child = $this->makeOutputBlock(Type::T_COMMENT);
                $child->lines[] = $s . ';';
                $out->children[] = $child;
            } else {
                $this->appendOutputLine($out, Type::T_DIRECTIVE, $s . ';');
            }
        } else {
            $directive->name = $this->compileDirectiveName($directive->name);
            $s = '@' . $directive->name;

            if (! empty($directive->value)) {
                $s .= ' ' . $this->compileValue($directive->value);
            }

            if ($this->inNestedCss) {
                $this->compileNestedCssAtRule($directive, [$s], $out);
            } elseif ($directive->name === 'keyframes' || substr($directive->name, -10) === '-keyframes') {
                $this->compileKeyframeBlock($directive, [$s]);
            } else {
                $this->compileNestedBlock($directive, [$s]);
            }
        }
    }

    /**
     * directive names can include some interpolation
     *
     * @param string|array<mixed> $directiveName
     * @return string
     * @throws CompilerException
     */
    private function compileDirectiveName($directiveName)
    {
        if (is_string($directiveName)) {
            return $directiveName;
        }

        return $this->compileValue($directiveName);
    }

    /**
     * Compile at-root
     *
     * @param \Shyim\ScssPhp\Block $block
     *
     * @return void
     */
    private function compileAtRoot(Block $block)
    {
        assert($block instanceof AtRootBlock);
        $env     = $this->pushEnv($block);
        $envs    = $this->compactEnv($env);
        list($with, $without) = $this->compileWith(isset($block->with) ? $block->with : null);

        // wrap inline selector
        if ($block->selector) {
            $wrapped = new Block();
            $wrapped->sourceName   = $block->sourceName;
            $wrapped->sourceIndex  = $block->sourceIndex;
            $wrapped->sourceLine   = $block->sourceLine;
            $wrapped->sourceColumn = $block->sourceColumn;
            $wrapped->selectors    = $block->selector;
            $wrapped->comments     = [];
            $wrapped->parent       = $block;
            $wrapped->children     = $block->children;
            $wrapped->selfParent   = $block->selfParent;

            $block->children = [[Type::T_BLOCK, $wrapped]];
            $block->selector = null;
        }

        $keepsRule = $this->testWithWithout('rule', $with, $without);

        if ($keepsRule && $this->selfSelectors !== null) {
            // the declarations are the ones of the style rule, which is kept
            foreach ($block->children as $child) {
                if (
                    ($child[0] === Type::T_ASSIGN && $child[1][0] !== Type::T_VARIABLE)
                    || $child[0] === Type::T_CUSTOM_PROPERTY
                ) {
                    $wrapped = new Block();
                    $wrapped->sourceName   = $block->sourceName;
                    $wrapped->sourceIndex  = $block->sourceIndex;
                    $wrapped->sourceLine   = $block->sourceLine;
                    $wrapped->sourceColumn = $block->sourceColumn;
                    $wrapped->selectors    = [];
                    $wrapped->comments     = [];
                    $wrapped->parent       = $block;
                    $wrapped->children     = $block->children;
                    $wrapped->selfParent   = $block->selfParent;

                    $block = clone $block;
                    $block->children = [[Type::T_BLOCK, $wrapped]];
                    break;
                }
            }
        }

        $selfParent = $block->selfParent;
        assert($selfParent !== null, 'at-root blocks must have a selfParent set.');

        if (
            ! $selfParent->selectors &&
            isset($block->parent) &&
            isset($block->parent->selectors) && $block->parent->selectors
        ) {
            $selfParent = $block->parent;
        }

        if (! $selfParent->selectors) {
            // in a mixin: the parent selector is the one of the rule the mixin is included in
            $parentSelectors = $this->multiplySelectors($env);

            if ($parentSelectors) {
                $selfParent = new Block();
                $selfParent->selectors = $parentSelectors;
                $selfParent->selectorLineBreaks = $this->multipliedLineBreaks;
            }
        }

        $this->env = $this->filterWithWithout($envs, $with, $without);

        assert($this->scope !== null);
        $saveScope   = $this->scope;
        $this->scope = $this->filterScopeWithWithout($saveScope, $with, $without);

        // propagate selfParent to the children where they still can be useful
        $excludesRule = $this->atRootExcludesRule;
        $this->atRootExcludesRule = ! $keepsRule;
        $inKeyframes = $this->inKeyframes;
        $inKeyframeBlock = $this->inKeyframeBlock;

        if ($inKeyframes && ! $this->testWithWithout('keyframes', $with, $without)) {
            // out of the `@keyframes` rule: the rules are style rules again
            $this->inKeyframes = false;
            $this->inKeyframeBlock = false;
        }

        try {
            $this->compileChildrenNoReturn($block->children, $this->scope, $selfParent);
        } finally {
            $this->atRootExcludesRule = $excludesRule;
            $this->inKeyframes = $inKeyframes;
            $this->inKeyframeBlock = $inKeyframeBlock;
        }

        assert($this->scope !== null);

        if ($keepsRule) {
            $this->completeScope($this->scope, $saveScope);
        }
        $this->scope = $saveScope;
        $this->env   = $this->extractEnv($envs);

        $this->popEnv();
    }

    /**
     * Filter at-root scope depending on with/without option
     *
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $scope
     * @param array<string, bool>                                  $with
     * @param array<string, bool>                                  $without
     *
     * @return OutputBlock
     */
    private function filterScopeWithWithout($scope, $with, $without)
    {
        $filteredScopes = [];
        $childStash = [];

        if ($scope->type === Type::T_ROOT) {
            return $scope;
        }
        assert($this->rootBlock !== null);

        // start from the root
        while ($scope->parent && $scope->parent->type !== Type::T_ROOT) {
            array_unshift($childStash, $scope);
            $scope = $scope->parent;
        }

        for (;;) {
            if (! $scope) {
                break;
            }

            if ($this->isWith($scope, $with, $without)) {
                $s = clone $scope;
                $s->children = [];
                $s->lines    = [];
                $s->parent   = null;

                // the at-rule goes on in its copy: it is not written where it has no content
                $scope->keepEmpty = false;

                if ($s->type !== Type::T_MEDIA && $s->type !== Type::T_DIRECTIVE) {
                    $s->selectors = [];
                }

                $filteredScopes[] = $s;
            }

            if (\count($childStash)) {
                $scope = array_shift($childStash);
            } elseif ($scope->children) {
                $scope = end($scope->children);
            } else {
                $scope = null;
            }
        }

        if (! \count($filteredScopes)) {
            return $this->rootBlock;
        }

        $newScope = array_shift($filteredScopes);
        $newScope->parent = $this->rootBlock;

        $this->rootBlock->children[] = $newScope;

        $p = &$newScope;

        while (\count($filteredScopes)) {
            $s = array_shift($filteredScopes);
            $s->parent = $p;
            $p->children[] = $s;
            $newScope = &$p->children[0];
            $p = &$p->children[0];
        }

        return $newScope;
    }

    /**
     * found missing selector from a at-root compilation in the previous scope
     * (if at-root is just enclosing a property, the selector is in the parent tree)
     *
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $scope
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $previousScope
     *
     * @return OutputBlock
     */
    private function completeScope($scope, $previousScope)
    {
        if (! $scope->type && ! $scope->selectors && \count($scope->lines)) {
            $found = $this->findScopeWithSelectors($previousScope, $scope->depth);
            $scope->selectors = $found !== null ? $found->selectors : [];
            $scope->selectorLineBreaks = $found !== null ? $found->selectorLineBreaks : null;
        }

        if ($scope->children) {
            foreach ($scope->children as $k => $c) {
                $scope->children[$k] = $this->completeScope($c, $previousScope);
            }
        }

        return $scope;
    }

    /**
     * Find a selector by the depth node in the scope
     *
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $scope
     * @param int                                    $depth
     *
     * @return OutputBlock|null
     */
    private function findScopeWithSelectors($scope, $depth)
    {
        if ($scope->depth === $depth && $scope->selectors) {
            return $scope;
        }

        if ($scope->children) {
            foreach (array_reverse($scope->children) as $c) {
                if ($s = $this->findScopeWithSelectors($c, $depth)) {
                    return $s;
                }
            }
        }

        return null;
    }

    /**
     * Compile @at-root's with: inclusion / without: exclusion into 2 lists uses to filter scope/env later
     *
     * @param array<mixed>|null $withCondition
     *
     * @return array<mixed>
     *
     * @phpstan-return array{array<string, bool>, array<string, bool>}
     */
    private function compileWith($withCondition)
    {
        // just compile what we have in 2 lists
        $with = [];
        $without = ['rule' => true];

        if ($withCondition) {
            if ($withCondition[0] === Type::T_INTERPOLATE) {
                $w = $this->compileValue($withCondition);

                $buffer = "($w)";
                $parser = $this->parserFactory(__METHOD__);

                if ($parser->parseValue($buffer, $reParsedWith)) {
                    \assert(\is_array($reParsedWith));
                    $withCondition = $reParsedWith;
                }
            }

            $withConfig = $this->mapFunctions->mapGet($withCondition, static::$with);
            if ($withConfig !== null) {
                $without = []; // cancel the default
                $list = $this->coerceList($withConfig);

                foreach ($list[2] as $item) {
                    $keyword = $this->compileStringContent($this->coerceString($item));

                    $with[$keyword] = true;
                }
            }

            $withoutConfig = $this->mapFunctions->mapGet($withCondition, static::$without);
            if ($withoutConfig !== null) {
                $without = []; // cancel the default
                $list = $this->coerceList($withoutConfig);

                foreach ($list[2] as $item) {
                    $keyword = $this->compileStringContent($this->coerceString($item));

                    $without[$keyword] = true;
                }
            }
        }

        return [$with, $without];
    }

    /**
     * Filter env stack
     *
     * @param Environment[] $envs
     * @param array<string, bool> $with
     * @param array<string, bool> $without
     *
     * @return Environment|null
     */
    private function filterWithWithout($envs, $with, $without)
    {
        $filtered = [];

        foreach ($envs as $e) {
            if ($e->block && ! $this->isWith($e->block, $with, $without)) {
                $ec = clone $e;
                $ec->block     = null;
                $ec->selectors = [];

                $filtered[] = $ec;
            } else {
                $filtered[] = $e;
            }
        }

        return $this->extractEnv($filtered);
    }

    /**
     * Filter WITH rules
     *
     * @param \Shyim\ScssPhp\Block|\Shyim\ScssPhp\Formatter\OutputBlock $block
     * @param array<string, bool>                                                         $with
     * @param array<string, bool>                                                         $without
     *
     * @return bool
     */
    private function isWith($block, $with, $without)
    {
        if (isset($block->type)) {
            if ($block->type === Type::T_MEDIA) {
                return $this->testWithWithout('media', $with, $without);
            }

            if ($block->type === Type::T_DIRECTIVE) {
                assert($block instanceof DirectiveBlock || $block instanceof OutputBlock);
                if (isset($block->name)) {
                    return $this->testWithWithout($this->compileDirectiveName($block->name), $with, $without);
                } elseif (isset($block->selectors) && preg_match(',@(\w+),ims', json_encode($block->selectors) ?: '', $m)) {
                    return $this->testWithWithout($m[1], $with, $without);
                } else {
                    return $this->testWithWithout('???', $with, $without);
                }
            }
        } elseif (isset($block->selectors)) {
            // a selector starting with number is a keyframe rule
            if (\count($block->selectors)) {
                $s = reset($block->selectors);

                while (\is_array($s)) {
                    $s = reset($s);
                }

                if (\is_object($s) && $s instanceof Number) {
                    return $this->testWithWithout('keyframes', $with, $without);
                }
            }

            return $this->testWithWithout('rule', $with, $without);
        }

        return true;
    }

    /**
     * Test a single type of block against with/without lists
     *
     * @param string $what
     * @param array<string, bool>  $with
     * @param array<string, bool>  $without
     *
     * @return bool
     *   true if the block should be kept, false to reject
     */
    private function testWithWithout($what, $with, $without)
    {
        // if without, reject only if in the list (or 'all' is in the list)
        if (\count($without)) {
            return (isset($without[$what]) || isset($without['all'])) ? false : true;
        }

        // otherwise reject all what is not in the with list
        return (isset($with[$what]) || isset($with['all'])) ? true : false;
    }

    /**
     * Compile keyframe block
     *
     * @param \Shyim\ScssPhp\Block $block
     * @param string[]               $selectors
     *
     * @return void
     */
    private function compileKeyframeBlock(Block $block, $selectors)
    {
        $env = $this->pushEnv($block);

        $envs = $this->compactEnv($env);

        $this->env = $this->extractEnv(array_filter($envs, function (Environment $e) {
            return ! isset($e->block->selectors);
        }));

        $this->scope = $this->makeOutputBlock($block->type, $selectors);
        $this->scope->depth = 1;
        $this->scope->keepEmpty = true;
        assert($this->scope->parent !== null);
        $this->scope->parent->children[] = $this->scope;

        $wasInKeyframes = $this->inKeyframes;
        $this->inKeyframes = true;

        try {
            $this->compileChildrenNoReturn($block->children, $this->scope);
        } finally {
            $this->inKeyframes = $wasInKeyframes;
        }

        assert($this->scope !== null);
        $this->scope = $this->scope->parent;
        $this->env   = $this->extractEnv($envs);

        $this->popEnv();
    }

    /**
     * Compile nested properties lines
     *
     * @param \Shyim\ScssPhp\Block                 $block
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     *
     * @return void
     */
    private function compileNestedPropertiesBlock(Block $block, OutputBlock $out)
    {
        assert($block instanceof NestedPropertyBlock);

        if ($out->selectors && $out->parent !== null && ! $this->inKeyframes && ! $out->isCopyAfterNested) {
            // after a nested rule, the declarations are in a copy of the rule
            $lastKey = array_key_last($out->parent->children);

            if ($lastKey !== null && $out->parent->children[$lastKey] !== $out) {
                $out = $this->blockAfterNestedRules($out, $out->parent->children[$lastKey]);
            }
        }

        $nested = $this->makeOutputBlock($block->type);
        $nested->parent = $out;

        if ($block->hasValue) {
            $nested->depth = $out->depth + 1;
        }

        $out->children[] = $nested;

        // The name of each declaration made in the block starts with the name of
        // the property: the ones of the mixins included and of the control rules too.
        $previousPrefix = $this->declarationPrefix;
        $this->declarationPrefix = $previousPrefix . $this->compileValue($block->prefix) . '-';

        try {
            foreach ($block->children as $child) {
                $this->compileChild($child, $nested);
            }
        } finally {
            $this->declarationPrefix = $previousPrefix;
        }
    }

    /**
     * Compile an at-rule which is in a rule of a plain CSS file nested in
     * another rule: it is written where it is, with what it contains.
     *
     * @param \Shyim\ScssPhp\Block                 $block
     * @param string[]                                 $selectors
     * @param \Shyim\ScssPhp\Formatter\OutputBlock $out
     *
     * @return void
     */
    private function compileNestedCssAtRule(Block $block, $selectors, OutputBlock $out)
    {
        $this->pushEnv($block);

        $atRule = $this->makeOutputBlock($block->type, $selectors);
        $atRule->parent = $out;
        $out->children[] = $atRule;

        $isKeyframes = false;

        if ($block instanceof DirectiveBlock && \is_string($block->name)) {
            $isKeyframes = $block->name === 'keyframes' || substr($block->name, -10) === '-keyframes';
            // an unknown at-rule is written even when it is empty
            $atRule->keepEmpty = $block->name !== 'supports';
        }

        $wasInKeyframes = $this->inKeyframes;
        $this->inKeyframes = $wasInKeyframes || $isKeyframes;

        try {
            $this->compileChildrenNoReturn($block->children, $atRule);
        } finally {
            $this->inKeyframes = $wasInKeyframes;
        }

        $this->popEnv();
    }

    /**
     * Compile nested block
     *
     * @param \Shyim\ScssPhp\Block $block
     * @param string[]               $selectors
     *
     * @return void
     */
    private function compileNestedBlock(Block $block, $selectors)
    {
        $this->pushEnv($block);

        $this->scope = $this->makeOutputBlock($block->type, $selectors);
        assert($this->scope->parent !== null);
        $this->scope->parent->children[] = $this->scope;

        if ($block instanceof DirectiveBlock && $block->name !== 'supports') {
            // an unknown at-rule is written even when it is empty
            $this->scope->keepEmpty = true;
        }

        // wrap assign children in a block
        // except for @font-face
        if (!$block instanceof DirectiveBlock || $this->compileDirectiveName($block->name) !== 'font-face') {
            // need wrapping?
            // (the rules nested in a rule of a plain CSS file stay in it)
            $isInPlainCssRule = $this->currentRule !== null && $this->currentRule[0]->isPlainCss
                && ! $this->atRootExcludesRule;
            $needWrapping = $isInPlainCssRule && $block->children;

            foreach (self::statementTypes($block->children) as $type) {
                if ($type === Type::T_ASSIGN) {
                    $needWrapping = true;
                    break;
                }
            }

            if ($needWrapping) {
                $wrapped = new Block();
                $wrapped->isPlainCss   = $isInPlainCssRule;
                $wrapped->sourceName   = $block->sourceName;
                $wrapped->sourceIndex  = $block->sourceIndex;
                $wrapped->sourceLine   = $block->sourceLine;
                $wrapped->sourceColumn = $block->sourceColumn;
                $wrapped->selectors    = [];
                $wrapped->comments     = [];
                $wrapped->parent       = $block;
                $wrapped->children     = $block->children;
                $wrapped->selfParent   = $this->atRootExcludesRule ? null : $block->selfParent;

                $block->children = [[Type::T_BLOCK, $wrapped]];
            }
        }

        $this->compileChildrenNoReturn($block->children, $this->scope);

        assert($this->scope !== null);
        $this->scope = $this->scope->parent;

        $this->popEnv();
    }

    /**
     * evaluate media query : compile internal value keeping the structure unchanged
     *
     * @param array<int, array<mixed>> $queryList
     *
     * @return array<int, array<mixed>>
     */
    private function evaluateMediaQuery($queryList)
    {
        static $parser = null;

        $outQueryList = [];

        foreach ($queryList as $kql => $query) {
            $shouldReparse = false;

            foreach ($query as $kq => $q) {
                for ($i = 1; $i < \count($q); $i++) {
                    $value = $this->compileValue($q[$i]);

                    // the parser had no mean to know if media type or expression if it was an interpolation
                    // so you need to reparse if the T_MEDIA_TYPE looks like anything else a media type
                    if (
                        $q[0] == Type::T_MEDIA_TYPE &&
                        (strpos($value, '(') !== false ||
                        strpos($value, ')') !== false ||
                        strpos($value, ':') !== false ||
                        strpos($value, ',') !== false)
                    ) {
                        $shouldReparse = true;
                    }

                    $queryList[$kql][$kq][$i] = [Type::T_KEYWORD, $value];
                }
            }

            if ($shouldReparse) {
                if (\is_null($parser)) {
                    $parser = $this->parserFactory(__METHOD__);
                }

                $queryString = $this->compileMediaQuery([$queryList[$kql]]);
                $queryString = reset($queryString);

                if ($queryString !== false && strpos($queryString, '@media ') === 0) {
                    $queryString = substr($queryString, 7);
                    $queries = [];

                    if ($parser->parseMediaQueryList($queryString, $queries)) {
                        $queries = $this->evaluateMediaQuery($queries[2]);

                        while (\count($queries)) {
                            $outQueryList[] = array_shift($queries);
                        }

                        continue;
                    }
                }
            }

            $outQueryList[] = $queryList[$kql];
        }

        return $outQueryList;
    }

    /**
     * Compile media query
     *
     * @param array<int, array<mixed>> $queryList
     *
     * @return string[]
     */
    private function compileMediaQuery($queryList)
    {
        $start   = '@media ';
        $default = trim($start);
        $out     = [];
        $current = '';

        foreach ($queryList as $query) {
            $type = null;
            $parts = [];

            $mediaTypeOnly = true;

            foreach ($query as $q) {
                if ($q[0] !== Type::T_MEDIA_TYPE) {
                    $mediaTypeOnly = false;
                    break;
                }
            }

            foreach ($query as $q) {
                switch ($q[0]) {
                    case Type::T_MEDIA_TYPE:
                        $newType = array_map([$this, 'compileValue'], \array_slice($q, 1));

                        // combining not and anything else than media type is too risky and should be avoided
                        if (! $mediaTypeOnly) {
                            if (\in_array(Type::T_NOT, $newType) || ($type && \in_array(Type::T_NOT, $type))) {
                                if ($type) {
                                    array_unshift($parts, implode(' ', array_filter($type)));
                                }

                                if (! empty($parts)) {
                                    if (\strlen($current)) {
                                        $current .= $this->formatter->tagSeparator;
                                    }

                                    $current .= implode(' and ', $parts);
                                }

                                if ($current) {
                                    $out[] = $start . $current;
                                }

                                $current = '';
                                $type    = null;
                                $parts   = [];
                            }
                        }

                        if ($newType === ['all'] && $default) {
                            $default = $start . 'all';
                        }

                        // all can be safely ignored and mixed with whatever else
                        if ($newType !== ['all']) {
                            if ($type) {
                                $type = $this->mergeMediaTypes($type, $newType);

                                if (empty($type)) {
                                    // merge failed : ignore this query that is not valid, skip to the next one
                                    $parts = [];
                                    $default = ''; // if everything fail, no @media at all
                                    continue 3;
                                }
                            } else {
                                $type = $newType;
                            }
                        }
                        break;

                    case Type::T_MEDIA_EXPRESSION:
                        if (isset($q[2])) {
                            $parts[] = '('
                                . $this->compileValue($q[1])
                                . $this->formatter->assignSeparator
                                . $this->compileValue($q[2])
                                . ')';
                        } else {
                            $parts[] = '('
                                . $this->compileValue($q[1])
                                . ')';
                        }
                        break;

                    case Type::T_MEDIA_VALUE:
                        $parts[] = $this->compileValue($q[1]);
                        break;
                }
            }

            if ($type) {
                array_unshift($parts, implode(' ', array_filter($type)));
            }

            if (! empty($parts)) {
                if (\strlen($current)) {
                    $current .= $this->formatter->tagSeparator;
                }

                $current .= implode(' and ', $parts);
            }
        }

        if ($current) {
            $out[] = $start . $current;
        }

        // no @media type except all, and no conflict?
        if (! $out && $default) {
            $out[] = $default;
        }

        return $out;
    }

    /**
     * Merge media types
     *
     * @param array<int, mixed> $type1
     * @param array<int, mixed> $type2
     *
     * @return array<int, mixed>|null
     */
    private function mergeMediaTypes($type1, $type2)
    {
        if (empty($type1)) {
            return $type2;
        }

        if (empty($type2)) {
            return $type1;
        }

        if (\count($type1) > 1) {
            $m1 = strtolower($type1[0]);
            $t1 = strtolower($type1[1]);
        } else {
            $m1 = '';
            $t1 = strtolower($type1[0]);
        }

        if (\count($type2) > 1) {
            $m2 = strtolower($type2[0]);
            $t2 = strtolower($type2[1]);
        } else {
            $m2 = '';
            $t2 = strtolower($type2[0]);
        }

        if (($m1 === Type::T_NOT) ^ ($m2 === Type::T_NOT)) {
            if ($t1 === $t2) {
                return null;
            }

            return [
                $m1 === Type::T_NOT ? $m2 : $m1,
                $m1 === Type::T_NOT ? $t2 : $t1,
            ];
        }

        if ($m1 === Type::T_NOT && $m2 === Type::T_NOT) {
            // CSS has no way of representing "neither screen nor print"
            if ($t1 !== $t2) {
                return null;
            }

            return [Type::T_NOT, $t1];
        }

        if ($t1 !== $t2) {
            return null;
        }

        // t1 == t2, neither m1 nor m2 are "not"
        return [empty($m1) ? $m2 : $m1, $t1];
    }

    /**
     * Compiles a block of a `@keyframes` rule: it is written where it is, with
     * the selector it has
     *
     * @param Block       $block
     * @param OutputBlock $parent
     *
     * @return void
     */
    private function compileKeyframeRule(Block $block, OutputBlock $parent)
    {
        $env = $this->pushEnv($block);
        assert($block->selectors !== null);
        $env->selectors = $this->evalSelectors($block->selectors);

        foreach ($env->selectors as $selector) {
            $text = $this->collapseSelectors([$selector]);

            if (! preg_match('/^(?:from|to|\+?(?:\d+(?:\.\d*)?|\.\d*)(?:e[+-]?\d+)?%)$/i', $text)) {
                throw $this->error(
                    preg_match('/^(?:--|-?[a-zA-Z_\\\\]|[^\x00-\x7f])/', $text)
                        ? 'Expected "to" or "from".'
                        : (preg_match('/^\+?[0-9.]/', $text) ? 'expected "%".' : 'Expected number.')
                );
            }
        }

        $out = $this->makeOutputBlock(null);
        $out->selectors = $env->selectors;
        $out->parent = $parent;
        $parent->children[] = $out;

        $inKeyframeBlock = $this->inKeyframeBlock;
        $this->inKeyframeBlock = true;
        // the at-rules in there are written where they are
        $inNestedCss = $this->inNestedCss;
        $this->inNestedCss = true;

        try {
            $this->compileChildrenNoReturn($block->children, $out);
        } finally {
            $this->inKeyframeBlock = $inKeyframeBlock;
            $this->inNestedCss = $inNestedCss;
        }

        $this->popEnv();
    }

    /**
     * Multiply media
     *
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param array<int, array<mixed>>|null                                 $childQueries
     *
     * @return array<int, array<mixed>>|null
     */
    private function multiplyMedia(?Environment $env = null, $childQueries = null)
    {
        if (
            ! isset($env) ||
            ! empty($env->block->type) && $env->block->type !== Type::T_MEDIA
        ) {
            return $childQueries;
        }

        // plain old block, skip
        if (empty($env->block->type)) {
            return $this->multiplyMedia($env->parent, $childQueries);
        }

        assert($env->block instanceof MediaBlock);

        $parentQueries = isset($env->block->queryList)
            ? $env->block->queryList
            : [[[Type::T_MEDIA_VALUE, $env->block->value]]];

        $store = [$this->env, $this->storeEnv];

        $this->env      = $env;
        $this->storeEnv = null;
        $parentQueries  = $this->evaluateMediaQuery($parentQueries);

        list($this->env, $this->storeEnv) = $store;

        if (\is_null($childQueries)) {
            $childQueries = $parentQueries;
        } else {
            $originalQueries = $childQueries;
            $childQueries = [];

            foreach ($parentQueries as $parentQuery) {
                foreach ($originalQueries as $childQuery) {
                    $childQueries[] = array_merge(
                        $parentQuery,
                        [[Type::T_MEDIA_TYPE, [Type::T_KEYWORD, 'all']]],
                        $childQuery
                    );
                }
            }
        }

        return $this->multiplyMedia($env->parent, $childQueries);
    }
}
