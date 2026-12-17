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

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Formatter\OutputBlock;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Parser;
use Shyim\ScssPhp\Selector\SelectorExtender;
use Shyim\ScssPhp\Selector\SelectorParser;
use Shyim\ScssPhp\Selector\SimpleSelector;
use Shyim\ScssPhp\Type;

/**
 * The `@extend` rules: what they are replayed with once the stylesheet is evaluated, and the selectors written for the rules they extend.
 *
 * @internal
 *
 * @phpstan-import-type ResolvedSelector from \Shyim\ScssPhp\Type
 */
final class ExtendRules
{
    /**
     * @var Compiler
     */
    private $compiler;

    /**
     * @var array<int, array<mixed>>
     */
    private $extends;

    /**
     * The selectors (as lists of complex selectors) of the blocks whose
     * selector was changed by `@extend` rules, indexed by object id of the block.
     *
     * @var array<int, array<mixed>>
     */
    private $extendedSelectors = [];

    /**
     * Whether the stylesheet uses the module system: the `@extend` rules of a
     * module then only reach the CSS of the modules it depends on.
     *
     * @var bool
     */
    private $usesModules = false;

    /**
     * The module of the entrypoint, when the module system is used.
     *
     * @var Module|null
     */
    private $entryModule;

    /**
     * The loaded modules and the one of the entrypoint, indexed by id.
     *
     * @var array<int, Module>
     */
    private $modules = [];

    /**
     * The groups of copies of the CSS of modules: the ids of the modules of the
     * group, and the id of the module the copies were included in.
     *
     * @var list<array{modules: array<int, true>, host: int}>
     */
    private $cssGroups = [];

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * Forget the rules of the last compilation.
     *
     * @return void
     */
    public function reset()
    {
        $this->extends = [];
        $this->extendedSelectors = [];
        $this->usesModules = false;
        $this->entryModule = null;
        $this->modules = [];
        $this->cssGroups = [];
    }

    /**
     * Apply the rules to the evaluated stylesheet: the selectors of its rules
     * get the ones which extend them.
     *
     * @param OutputBlock                                           $root
     * @param bool                                                  $usesModules
     * @param Module|null                                           $entryModule
     * @param array<int, Module>                                    $modules     indexed by id, the one of the entrypoint included
     * @param list<array{modules: array<int, true>, host: int}>     $cssGroups
     *
     * @return void
     */
    public function apply(OutputBlock $root, $usesModules, $entryModule, array $modules, array $cssGroups)
    {
        $this->usesModules = $usesModules;
        $this->entryModule = $entryModule;
        $this->modules = $modules;
        $this->cssGroups = $cssGroups;

        if ($this->extends !== []) {
            $this->applyExtensions($root);
        }

        $this->flattenSelectors($root);
    }

    /**
     * Add a rule
     *
     * @param string[]          $target   the simple selectors to extend
     * @param array<mixed>      $origin   the selectors of the rule the `@extend` is in
     * @param array<mixed>|null $block    the statement
     * @param OutputBlock       $rule     the rule the `@extend` is in
     * @param int|null          $moduleId the module the rule extends the selectors of (and of the
     *                                    modules it depends on), when the module system is used
     * @param int               $order    its rank among the rules and the blocks
     *
     * @return void
     */
    public function add($target, $origin, $block, OutputBlock $rule, $moduleId, $order)
    {
        $i = \count($this->extends);
        $this->extends[] = [$target, $origin, $block];

        if ($moduleId !== null) {
            $this->extends[$i][4] = $moduleId;
        }

        $this->extends[$i][5] = $order;
        $this->extends[$i][6] = $rule;
    }

    /**
     * A pattern matching the text of the selectors which may have one of the
     * selectors extended by the `@extend` rules: most rules of a stylesheet have
     * none, and need not be parsed for the selector engine.
     *
     * @return string|null null when the selectors can't be told apart that way
     */
    private function extendTargetPattern()
    {
        $targets = [];

        foreach ($this->extends as $extend) {
            $target = \is_array($extend[0]) ? implode('', $extend[0]) : null;

            if ($target === null || ! preg_match('/^[.%#]?[a-zA-Z_-][a-zA-Z0-9_-]*$/D', $target)) {
                // a selector which can be written in several ways
                return null;
            }

            $targets[preg_quote($target, '/')] = true;

            if (\count($targets) > 500) {
                return null;
            }
        }

        if (! $targets) {
            return null;
        }

        return '/' . implode('|', array_keys($targets)) . '/i';
    }

    /**
     * Apply the `@extend` rules to the selectors of the style rules.
     *
     * The rules and the `@extend` rules are replayed in the order they were
     * evaluated, as each `@extend` applies to the rules and to the other
     * `@extend` rules which are already there, and each rule is extended by the
     * `@extend` rules which are already there. The selectors which end up being
     * different are kept for flattenSelectors(), the other ones are
     * written as before.
     *
     * With modules, each module has its own rules and `@extend` rules, and the
     * `@extend` rules of a module then apply to the modules it depends on.
     *
     * @param OutputBlock $root
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function applyExtensions(OutputBlock $root)
    {
        $blocks = [];
        $this->collectRuleBlocks($root, $blocks);

        // The rules and the `@extend` rules in the order they were evaluated in (a
        // rule before the `@extend` rules of the same position): sorted by a single
        // number, without a callback for each comparison.
        $events = [];
        $positions = [];

        foreach ($blocks as $block) {
            $positions[] = ($block->order !== null ? $block->order : 0) * 2;
            $events[] = [0, 0, $block];
        }

        foreach ($this->extends as $i => $extend) {
            $positions[] = (isset($extend[5]) ? $extend[5] : 0) * 2 + 1;
            $events[] = [0, 1, $i];
        }

        asort($positions);
        $sorted = [];

        foreach ($positions as $index => $_) {
            $sorted[] = $events[$index];
        }

        $events = $sorted;

        // the groups of copies each module has its CSS in
        $groupsByModule = [];

        foreach ($this->cssGroups as $groupId => $group) {
            foreach ($group['modules'] as $moduleId => $_) {
                $groupsByModule[$moduleId][] = $groupId;
            }
        }

        /** @var array<string, SelectorExtender> $stores */
        $stores = [];
        $boxes = [];
        $boxesByBlock = [];
        // the `@extend` rules which could be replayed, with their target
        $replayed = [];
        // the media queries each extension was made in
        $mediaContexts = [];

        $targetPattern = $this->extendTargetPattern();
        // The rules with an `@extend` rule are known to the selector engine in any
        // case: a selector written in the stylesheet is never dropped as redundant.
        $extenderBlocks = [];

        foreach ($this->extends as $extend) {
            if (isset($extend[6]) && $extend[6] instanceof OutputBlock) {
                $extenderBlocks[spl_object_id($extend[6])] = true;
            } else {
                $targetPattern = null;
            }
        }

        // The selectors of the rules as text, and the rules which have the name of
        // a target of an `@extend` rule: found in one search through all the
        // texts, rather than one for each rule.
        $selectorTexts = [];

        foreach ($blocks as $block) {
            assert($block->selectors !== null);
            $selectorTexts[] = $this->compiler->collapseSelectors($block->selectors);
        }

        $hasTarget = null;

        if ($targetPattern !== null && $blocks) {
            $hasTarget = [];
            $joined = implode("\n", $selectorTexts);

            if (preg_match_all($targetPattern, $joined, $matches, PREG_OFFSET_CAPTURE) === false) {
                $hasTarget = null;
            } else {
                if (strpos($joined, '\\') !== false) {
                    // a name may be written with escapes: these rules are looked at
                    foreach ($selectorTexts as $index => $text) {
                        if (strpos($text, '\\') !== false) {
                            $hasTarget[$index] = true;
                        }
                    }
                }

                // the matches come in the order of the texts
                $index = 0;
                $end = \strlen($selectorTexts[0]);

                foreach ($matches[0] as $match) {
                    while ($match[1] > $end) {
                        $index++;
                        $end += 1 + \strlen($selectorTexts[$index]);
                    }

                    $hasTarget[$index] = true;
                }
            }
        }

        $blockIndexes = [];

        foreach ($blocks as $index => $block) {
            $blockIndexes[spl_object_id($block)] = $index;
        }

        foreach ($events as $event) {
            if ($event[1] === 0) {
                $block = $event[2];
                $blockIndex = $blockIndexes[spl_object_id($block)];
                $selectorText = $selectorTexts[$blockIndex];

                if (
                    $hasTarget !== null && ! isset($hasTarget[$blockIndex])
                    && ! isset($extenderBlocks[spl_object_id($block)])
                ) {
                    // has nothing an `@extend` rule extends: the selector stays as it is
                    continue;
                }

                $list = SelectorParser::parse($selectorText);

                if ($list === null) {
                    continue;
                }

                $list = self::withLineBreaks($list, $block->selectorLineBreaks);

                $key = ($block->groupId !== null ? $block->groupId : '-') . ':' . (int) $block->moduleId;

                if (! isset($stores[$key])) {
                    $stores[$key] = new SelectorExtender(sassVersion: $this->compiler->getSassVersion());
                }

                $box = $stores[$key]->addSelector($list);
                $boxes[] = [$block, $box, $list];
                $boxesByBlock[spl_object_id($block)] = $box;

                continue;
            }

            list($target, $origin, $statement) = $this->extends[$event[2]];
            $moduleId = isset($this->extends[$event[2]][4]) ? $this->extends[$event[2]][4] : 0;

            $extender = SelectorParser::parse($this->compiler->collapseSelectors($origin));
            $ruleBlock = isset($this->extends[$event[2]][6]) ? $this->extends[$event[2]][6] : null;

            if ($extender !== null && $ruleBlock instanceof OutputBlock && \count($extender) === \count($ruleBlock->selectors ?: [])) {
                $extender = self::withLineBreaks($extender, $ruleBlock->selectorLineBreaks);
            }

            if (
                $extender !== null && $ruleBlock instanceof OutputBlock
                && isset($boxesByBlock[spl_object_id($ruleBlock)])
                && $ruleBlock->selectors && \is_array(reset($ruleBlock->selectors))
                && $this->compiler->collapseSelectors($ruleBlock->selectors) === $this->compiler->collapseSelectors($origin)
            ) {
                // the selector of the rule, as the previous `@extend` rules extended it
                $extender = $boxesByBlock[spl_object_id($ruleBlock)]->value;
            }

            $targetList = SelectorParser::parse(implode('', $target));

            if (
                $extender === null || $targetList === null || \count($targetList) !== 1
                || $targetList[0][0] !== [] || \count($targetList[0][1]) !== 1 || $targetList[0][1][0][1] !== []
            ) {
                // not a selector
                throw $this->compiler->errorAtLine($statement[Parser::SOURCE_LINE], 'expected selector.');
            }

            $simples = $targetList[0][1][0][0];
            $requires = [];

            foreach (\array_slice($simples, 1) as $simple) {
                $requires[] = $simple->key();
            }

            $context = $ruleBlock instanceof OutputBlock ? $this->mediaContextOf($ruleBlock) : null;

            if ($context !== null) {
                // the same selector does not extend another one from two media queries
                foreach ($extender as $complex) {
                    $mergeKey = $moduleId . ':' . $simples[0]->key() . ':' . SelectorParser::serializeComplex($complex);

                    if (! isset($mediaContexts[$mergeKey])) {
                        $mediaContexts[$mergeKey] = $context;
                    } elseif ($mediaContexts[$mergeKey] !== $context) {
                        throw $this->compiler->errorAtLine(
                            $statement[Parser::SOURCE_LINE],
                            'You may not @extend the same selector from within different media queries.'
                        );
                    }
                }
            }

            $keys = ['-:' . $moduleId];

            if (isset($groupsByModule[$moduleId])) {
                foreach ($groupsByModule[$moduleId] as $groupId) {
                    $keys[] = $groupId . ':' . $moduleId;
                }
            }

            foreach ($keys as $key) {
                if (! isset($stores[$key])) {
                    $stores[$key] = new SelectorExtender(sassVersion: $this->compiler->getSassVersion());
                }

                $stores[$key]->addExtension($extender, $simples[0], ! empty($statement[2]), $requires, $event[2]);
            }

            $replayed[$event[2]] = [$moduleId, $simples];
        }

        // a rule in a media query only extends the rules of the same media query
        $boxesBySimple = null;

        foreach ($replayed as $i => list($moduleId, $simples)) {
            $ruleBlock = isset($this->extends[$i][6]) ? $this->extends[$i][6] : null;
            $context = $ruleBlock instanceof OutputBlock ? $this->mediaContextOf($ruleBlock) : null;

            if ($context === null) {
                continue;
            }

            if ($boxesBySimple === null) {
                // the compound selectors of the rules, by the simple selectors they have
                $boxesBySimple = [];

                foreach ($boxes as $index => list(, , $list)) {
                    foreach ($list as $complex) {
                        foreach ($complex[1] as $component) {
                            $keys = [];

                            foreach ($component[0] as $simple) {
                                $keys[$simple->key()] = true;
                            }

                            foreach ($keys as $key => $_) {
                                $boxesBySimple[$key][] = [$index, $keys];
                            }
                        }
                    }
                }
            }

            $targetKeys = [];

            foreach ($simples as $simple) {
                $targetKeys[] = $simple->key();
            }

            if (! isset($boxesBySimple[$targetKeys[0]])) {
                continue;
            }

            foreach ($boxesBySimple[$targetKeys[0]] as list($index, $keys)) {
                $block = $boxes[$index][0];

                if ($block === $ruleBlock || (int) $block->moduleId !== (int) $moduleId) {
                    continue;
                }

                foreach ($targetKeys as $key) {
                    if (! isset($keys[$key])) {
                        continue 2;
                    }
                }

                if ($this->mediaContextOf($block) !== $context) {
                    throw $this->compiler->error('You may not @extend selectors across media queries.');
                }
            }
        }

        // the simple selectors of each module, before the `@extend` rules of the other modules
        $simpleSelectors = [];

        foreach ($stores as $key => $store) {
            $simpleSelectors[$key] = $store->getSimpleSelectorKeys();
        }

        if ($this->usesModules) {
            $this->propagateExtensions($stores);
        }

        // The modules whose CSS is written: a module loaded by `meta.load()` only
        // is not one of them, and its `@extend` rules do not have to extend something.
        $writtenModules = null;

        if ($this->usesModules && $this->entryModule !== null) {
            $writtenModules = $this->entryModule->getUpstreamIds();

            foreach ($this->cssGroups as $group) {
                $writtenModules += $group['modules'];
                $writtenModules[$group['host']] = true;
            }
        }

        // the `@extend` rules which are not optional have to extend something
        foreach ($replayed as $i => list($moduleId, $simples)) {
            list($target, , $statement) = $this->extends[$i];

            if (! empty($statement[2])) {
                continue;
            }

            if ($writtenModules !== null && $moduleId !== 0 && ! isset($writtenModules[$moduleId])) {
                continue;
            }

            $moduleIds = [$moduleId => true];
            $isPrivate = false;

            foreach ($simples as $simple) {
                if (
                    $simple->kind === SimpleSelector::PLACEHOLDER
                    && isset($simple->name[0]) && ($simple->name[0] === '-' || $simple->name[0] === '_')
                ) {
                    $isPrivate = true;
                }
            }

            if ($this->usesModules && ! $isPrivate) {
                foreach ($this->modules as $id => $module) {
                    if ($id === $moduleId) {
                        $moduleIds += $module->getUpstreamIds();
                    }
                }
            }

            $found = false;

            foreach ($simpleSelectors as $key => $keys) {
                $separator = strpos($key, ':');
                assert($separator !== false);
                $storeModuleId = (int) substr($key, $separator + 1);
                $storeGroup = substr($key, 0, $separator);

                if ($storeGroup !== '-') {
                    // a copy: of a module the rule is copied with, or included in the module of the rule
                    $group = $this->cssGroups[(int) $storeGroup];

                    if (
                        $group['host'] !== $moduleId
                        && ! (isset($group['modules'][$moduleId]) && isset($moduleIds[$storeModuleId]))
                    ) {
                        continue;
                    }
                } elseif (! isset($moduleIds[$storeModuleId])) {
                    continue;
                }

                $hasAll = true;

                foreach ($simples as $simple) {
                    if (! isset($keys[$simple->key()])) {
                        $hasAll = false;
                        break;
                    }
                }

                if ($hasAll) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                $target = implode(' ', $target);

                throw $this->compiler->errorAtLine($statement[Parser::SOURCE_LINE], "The target selector was not found.\nUse \"@extend $target !optional\" to avoid this error.");
            }
        }

        foreach ($boxes as list($block, $box, $list)) {
            if ($box->value !== $list) {
                $this->extendedSelectors[spl_object_id($block)] = $box->value;
            }
        }
    }

    /**
     * @param OutputBlock   $block
     * @param OutputBlock[] $blocks
     *
     * @return void
     */
    private function collectRuleBlocks(OutputBlock $block, array &$blocks)
    {
        if ($block->selectors && \is_array(reset($block->selectors))) {
            $blocks[] = $block;
        }

        foreach ($block->children as $child) {
            $this->collectRuleBlocks($child, $blocks);
        }
    }

    /**
     * Apply the `@extend` rules of the modules to the modules they depend on.
     *
     * @param array<string, SelectorExtender> $stores indexed by group of copies and module id
     *
     * @return void
     */
    private function propagateExtensions(array &$stores)
    {
        $modules = $this->modules;

        $propagate = function (array $sortedModules, $prefix) use (&$stores) {
            $downstreamStores = [];

            foreach ($sortedModules as $module) {
                $key = $prefix . ':' . $module->id;

                if (isset($downstreamStores[$module->id])) {
                    if (! isset($stores[$key])) {
                        $stores[$key] = new SelectorExtender(sassVersion: $this->compiler->getSassVersion());
                    }

                    $stores[$key]->addExtensions($downstreamStores[$module->id]);
                }

                if (! isset($stores[$key]) || $stores[$key]->isEmpty()) {
                    continue;
                }

                foreach ($module->upstream as $upstream) {
                    $downstreamStores[$upstream->id][] = $stores[$key];
                }
            }
        };

        // the modules whose CSS is output with the one of the entrypoint, each of them
        // coming before the modules it depends on
        if ($this->entryModule !== null) {
            $seen = [];
            $propagate(array_reverse($this->entryModule->withUpstream($seen)), '-');
        }

        // the copies of the CSS of modules are extended by the modules they were copied
        // with, then by the module they were included in
        foreach ($this->cssGroups as $groupId => $group) {
            $groupModules = array_intersect_key($modules, $group['modules']);
            $roots = $groupModules;

            foreach ($groupModules as $module) {
                foreach ($module->upstream as $upstream) {
                    unset($roots[$upstream->id]);
                }
            }

            $seen = [];
            $sorted = [];

            foreach ($roots as $root) {
                foreach ($root->withUpstream($seen) as $module) {
                    $sorted[] = $module;
                }
            }

            $propagate(array_reverse($sorted), $groupId);

            $hostKey = '-:' . $group['host'];

            if (isset($stores[$hostKey])) {
                foreach ($groupModules as $module) {
                    $key = $groupId . ':' . $module->id;

                    if (isset($stores[$key])) {
                        $stores[$key]->addExtensions([$stores[$hostKey]]);
                    }
                }
            }
        }
    }

    /**
     * Marks the selectors of a list which are written on a line of their own.
     *
     * @param array<mixed>          $list
     * @param array<int, true>|null $lineBreaks by position in the list
     *
     * @return array<mixed>
     */
    private static function withLineBreaks(array $list, $lineBreaks)
    {
        if ($lineBreaks !== null) {
            foreach ($lineBreaks as $index => $_) {
                if (isset($list[$index])) {
                    $list[$index][2] = true;
                }
            }
        }

        return $list;
    }

    /**
     * @param OutputBlock $block
     * @param int|string  $parentKey
     *
     * @return void
     */
    private function flattenSelectors(OutputBlock $block, $parentKey = null)
    {
        $blockId = spl_object_id($block);
        $lineBreaks = $block->selectorLineBreaks;
        $block->selectorLineBreaks = null;

        if (isset($this->extendedSelectors[$blockId])) {
            // selector which was extended: see applyExtensions()
            $selectors = SelectorParser::serializeVisible($this->extendedSelectors[$blockId], $lineBreaks);

            if ($lineBreaks === null) {
                $block->selectors = array_values(array_unique($selectors));
            } else {
                $block->selectors = [];
                $seen = [];

                foreach ($selectors as $index => $selector) {
                    if (isset($seen[$selector])) {
                        continue;
                    }

                    $seen[$selector] = true;

                    if (isset($lineBreaks[$index])) {
                        $block->selectorLineBreaks[\count($block->selectors)] = true;
                    }

                    $block->selectors[] = $selector;
                }
            }

            if ($block->selectors === [] && null !== $parentKey) {
                assert($block->parent !== null);
                unset($block->parent->children[$parentKey]);

                return;
            }
        } elseif ($block->selectors) {
            $selectors = $block->selectors;
            $block->selectors = [];
            $placeholderSelector = false;
            $compiled = [];

            foreach ($selectors as $selector) {
                $compiled[] = $this->compiler->compileSelector($selector);
            }

            $text = \count($compiled) === 1 ? $compiled[0] : implode(', ', $compiled);

            // Fast path: rules whose compiled selector contains none of the special
            // characters (`%`, `[`, `(`, `!`, `|`, `>`, `+`, `~`) cannot match the
            // regex below and cannot contain a `%placeholder`, so skip both checks.
            if (strpbrk($text, '%[(!|>+~') === false) {
                $block->selectors = $compiled;
                $block->selectorLineBreaks = $lineBreaks;
            } else {
                $list = null;

                if (
                    \is_array(reset($selectors)) && preg_match(
                        '/[%\\[(!|]|[>+~]\\s*(?:[>+~,)]|$)|(?:^|[,(])\\s*[>+~]/',
                        $text
                    )
                ) {
                    // the selectors which need the rules of Dart Sass about what is written
                    $list = SelectorParser::parse($text);

                    if ($list === null) {
                        // not a selector: `!x`, `a || b`
                        throw $block->sourceLine !== null
                            ? $this->compiler->errorAtLine($block->sourceLine, 'expected selector.')
                            : $this->compiler->error('expected selector.');
                    }

                    if (SelectorParser::$invalidAttribute) {
                        throw $this->compiler->error(SelectorParser::$invalidAttributeMessage);
                    }
                }

                if ($list !== null) {
                    if ($lineBreaks !== null && \count($list) === \count($selectors)) {
                        $list = self::withLineBreaks($list, $lineBreaks);
                    }

                    $block->selectors = SelectorParser::serializeVisible($list, $block->selectorLineBreaks);
                    $placeholderSelector = true;
                } elseif (strpos($text, '%') === false) {
                    // no placeholder selector to leave out
                    $block->selectors = $compiled;
                    $block->selectorLineBreaks = $lineBreaks;
                } else {
                    foreach ($selectors as $k => $selector) {
                        if ($this->hasSelectorPlaceholder($selector)) {
                            $placeholderSelector = true;
                            continue;
                        }

                        if (isset($lineBreaks[$k])) {
                            $block->selectorLineBreaks[\count($block->selectors)] = true;
                        }

                        $block->selectors[] = $compiled[$k];
                    }
                }
            }

            if ($placeholderSelector && 0 === \count($block->selectors) && null !== $parentKey) {
                assert($block->parent !== null);
                unset($block->parent->children[$parentKey]);

                return;
            }
        }

        foreach ($block->children as $key => $child) {
            $this->flattenSelectors($child, $key);
        }
    }

    /**
     * Glue parts of :not( or :nth-child( ... that are in general split in selectors parts
     *
     * @param array $parts
     *
     * @return array
     *
     * @phpstan-param array<mixed> $parts
     * @phpstan-return array<mixed>
     */
    public function glueFunctionSelectors($parts)
    {
        $new = [];

        foreach ($parts as $part) {
            if (\is_array($part)) {
                $part = $this->glueFunctionSelectors($part);
                $new[] = $part;
            } else {
                // a selector part finishing with a ) is the last part of a :not( or :nth-child(
                // and need to be joined to this
                if (
                    \count($new) && \is_string($new[\count($new) - 1]) &&
                    \strlen($part) && substr($part, -1) === ')' && strpos($part, '(') === false
                ) {
                    while (\count($new) > 1 && substr($new[\count($new) - 1], -1) !== '(') {
                        $part = array_pop($new) . $part;
                    }
                    $new[\count($new) - 1] .= $part;
                } else {
                    $new[] = $part;
                }
            }
        }

        return $new;
    }

    /**
     * The media queries a rule is in
     *
     * @param OutputBlock $block
     *
     * @return string|null null outside of any media query
     */
    private function mediaContextOf(OutputBlock $block)
    {
        for ($parent = $block->parent; $parent !== null; $parent = $parent->parent) {
            if ($parent->type === Type::T_MEDIA && $parent->selectors) {
                return implode(', ', $parent->selectors);
            }
        }

        return null;
    }

    /**
     * Has selector placeholder?
     *
     * @param array $selector
     *
     * @return bool
     *
     * @phpstan-param ResolvedSelector $selector
     */
    private function hasSelectorPlaceholder($selector)
    {
        if (! \is_array($selector)) {
            return false;
        }

        foreach ($selector as $parts) {
            foreach ($parts as $part) {
                if (\strlen($part) && '%' === $part[0]) {
                    return true;
                }
            }
        }

        return false;
    }
}
