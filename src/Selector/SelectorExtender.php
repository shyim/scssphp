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

use Shyim\ScssPhp\SassVersion;

/**
 * Extends selectors: makes the selectors of rules match the elements matched
 * by the selectors which extend them.
 *
 * This is a port of the algorithm of the reference implementation of Sass.
 *
 * @internal
 */
final class SelectorExtender
{
    const MODE_NORMAL = 'normal';
    // all the targets have to be in the same compound selector to be extended
    const MODE_ALL_TARGETS = 'allTargets';
    const MODE_REPLACE = 'replace';

    /**
     * @var string
     */
    private $mode;

    /**
     * The selectors whose list was trimmed by this extender, by their id (held
     * so that no other object gets the id)
     *
     * @var array<int, SelectorBox>
     */
    private $trimmedBoxes = [];

    /**
     * The complex selectors which were written by the author of the stylesheet
     * (as opposed to the generated ones), indexed by their text.
     *
     * @var array<string, true>
     */
    private $originals = [];

    /**
     * The maximum specificity of the complex selectors containing each simple
     * selector, indexed by key of the simple selector.
     *
     * @var array<string, int>
     */
    private $sourceSpecificity = [];

    /**
     * The selectors of the style rules containing each simple selector, indexed
     * by key of the simple selector then by id of the box.
     *
     * @var array<string, array<int, SelectorBox>>
     */
    private $selectors = [];

    /**
     * The extensions of each simple selector, indexed by key of the simple
     * selector then by text of the selector which extends.
     *
     * @var array<string, array<string, Extension>>
     */
    private $extensions = [];

    /**
     * The extensions whose extender contains each simple selector, indexed by
     * key of the simple selector.
     *
     * @var array<string, list<Extension>>
     */
    private $extensionsByExtender = [];

    /**
     * @param string $mode
     */
    public function __construct($mode = self::MODE_NORMAL, private readonly SassVersion $sassVersion = SassVersion::V1)
    {
        $this->mode = $mode;
    }

    /**
     * Whether the store has no extension.
     *
     * @return bool
     */
    public function isEmpty()
    {
        return $this->extensions === [];
    }

    /**
     * Returns the keys of the simple selectors used by the selectors of the rules.
     *
     * @return array<string, true>
     */
    public function getSimpleSelectorKeys()
    {
        return array_fill_keys(array_keys($this->selectors), true);
    }

    /**
     * Returns all the extensions of the store.
     *
     * @return list<Extension>
     */
    public function getExtensions()
    {
        $extensions = [];

        foreach ($this->extensions as $sources) {
            foreach ($sources as $extension) {
                $extensions[] = $extension;
            }
        }

        return $extensions;
    }

    /**
     * Adds the selector of a style rule, which is extended by the extensions
     * registered so far and by the ones registered afterwards.
     *
     * @param array<mixed> $list
     *
     * @return SelectorBox
     */
    public function addSelector(array $list)
    {
        foreach ($list as $complex) {
            $this->originals[SelectorParser::serializeComplex($complex)] = true;
        }

        if ($this->extensions !== []) {
            $list = $this->extendList($list, $this->extensions);
        }

        $box = new SelectorBox($list);
        $this->registerSelector($list, $box);

        return $box;
    }

    /**
     * @param array<mixed> $list
     * @param SelectorBox  $box
     *
     * @return void
     */
    private function registerSelector(array $list, SelectorBox $box)
    {
        $id = spl_object_id($box);

        foreach ($list as $complex) {
            foreach ($complex[1] as $component) {
                foreach ($component[0] as $simple) {
                    $this->selectors[$simple->key()][$id] = $box;

                    if ($simple->kind === SimpleSelector::PSEUDO && $simple->selector !== null) {
                        $this->registerSelector($simple->selector, $box);
                    }
                }
            }
        }
    }

    /**
     * Registers an `@extend` rule: the selectors containing the target (now and
     * later) are extended by the extender.
     *
     * @param array<mixed>   $extender a list of complex selectors
     * @param SimpleSelector $target
     * @param bool           $optional
     * @param list<string>   $requires
     * @param mixed          $source
     *
     * @return void
     */
    public function addExtension(array $extender, SimpleSelector $target, $optional, array $requires = [], $source = null)
    {
        $targetKey = $target->key();
        $selectors = isset($this->selectors[$targetKey]) ? $this->selectors[$targetKey] : null;
        $existingExtensions = isset($this->extensionsByExtender[$targetKey]) ? $this->extensionsByExtender[$targetKey] : null;
        $newExtensions = null;

        if (! isset($this->extensions[$targetKey])) {
            $this->extensions[$targetKey] = [];
        }

        foreach ($extender as $complex) {
            if (SelectorFunctions::isUseless($complex)) {
                continue;
            }

            $text = SelectorParser::serializeComplex($complex) . "\0" . implode("\0", $requires);
            $extension = new Extension($complex, $target, $optional, $requires, $source);

            if (isset($this->extensions[$targetKey][$text])) {
                // There is already an extension from this selector to the target: it does
                // not have to run again, but it may become mandatory.
                if (! $optional) {
                    $this->extensions[$targetKey][$text]->optional = false;
                }

                continue;
            }

            $this->extensions[$targetKey][$text] = $extension;
            list(, $specificity) = SelectorFunctions::complexSpecificity($complex);

            foreach (self::simpleSelectorsOf($complex) as $simple) {
                $key = $simple->key();
                $this->extensionsByExtender[$key][] = $extension;

                // Only the specificity of the original selector is relevant: the
                // selectors generated by `@extend` do not get a new one.
                if (! isset($this->sourceSpecificity[$key])) {
                    $this->sourceSpecificity[$key] = $specificity;
                }
            }

            if ($selectors !== null || $existingExtensions !== null) {
                $newExtensions[$text] = $extension;
            }
        }

        if ($newExtensions === null) {
            return;
        }

        if ($existingExtensions !== null) {
            // the extensions just added whose extender has the target are part of them
            $existingExtensions = $this->extensionsByExtender[$targetKey];
        }

        $newExtensionsByTarget = [$targetKey => $newExtensions];

        if ($existingExtensions !== null) {
            $additionalExtensions = $this->extendExistingExtensions($existingExtensions, $newExtensionsByTarget);

            if ($additionalExtensions !== null) {
                foreach ($additionalExtensions as $key => $sources) {
                    foreach ($sources as $text => $extension) {
                        $newExtensionsByTarget[$key][$text] = $extension;
                    }
                }
            }
        }

        if ($selectors !== null) {
            $this->extendExistingSelectors($selectors, $newExtensionsByTarget);
        }
    }

    /**
     * Extends the extenders of existing extensions with new extensions: if `.b`
     * extends `.a` and `.c` extends `.b`, `.c` extends `.a` as well.
     *
     * @param list<Extension>                         $extensions
     * @param array<string, array<string, Extension>> $newExtensions
     *
     * @return array<string, array<string, Extension>>|null the extensions which were added for
     *                                                      the targets of the new extensions
     */
    private function extendExistingExtensions(array $extensions, array $newExtensions)
    {
        $additionalExtensions = null;

        foreach ($extensions as $extension) {
            $targetKey = $extension->target->key();
            $selectors = $this->extendComplex($extension->extender, $newExtensions);

            if ($selectors === null) {
                continue;
            }

            // If the output contains the original complex selector, there is no need
            // to recreate it.
            $extenderText = SelectorParser::serializeComplex($extension->extender);
            $containsExtension = $selectors !== [] && SelectorParser::serializeComplex($selectors[0]) === $extenderText;
            $first = true;

            foreach ($selectors as $complex) {
                if ($containsExtension && $first) {
                    $first = false;
                    continue;
                }

                $first = false;
                $withExtender = $extension->withExtender($complex);
                $text = SelectorParser::serializeComplex($complex) . "\0" . implode("\0", $extension->requires);

                if (isset($this->extensions[$targetKey][$text])) {
                    if (! $withExtender->optional) {
                        $this->extensions[$targetKey][$text]->optional = false;
                    }

                    continue;
                }

                $this->extensions[$targetKey][$text] = $withExtender;

                foreach (self::simpleSelectorsOf($complex) as $simple) {
                    $this->extensionsByExtender[$simple->key()][] = $withExtender;
                }

                if (isset($newExtensions[$targetKey])) {
                    $additionalExtensions[$targetKey][$text] = $withExtender;
                }
            }
        }

        return $additionalExtensions;
    }

    /**
     * The simple selectors of a complex selector, including the ones of the
     * selectors which are arguments of pseudo-classes.
     *
     * @param array<mixed> $complex
     *
     * @return SimpleSelector[]
     */
    private static function simpleSelectorsOf(array $complex)
    {
        $simples = [];

        foreach ($complex[1] as $component) {
            foreach ($component[0] as $simple) {
                $simples[] = $simple;

                if ($simple->selector !== null) {
                    foreach ($simple->selector as $inner) {
                        foreach (self::simpleSelectorsOf($inner) as $innerSimple) {
                            $simples[] = $innerSimple;
                        }
                    }
                }
            }
        }

        return $simples;
    }

    /**
     * Extends the selectors of existing rules with new extensions.
     *
     * @param array<int, SelectorBox>                 $boxes
     * @param array<string, array<string, Extension>> $newExtensions
     *
     * @return void
     */
    private function extendExistingSelectors(array $boxes, array $newExtensions)
    {
        foreach ($boxes as $box) {
            $oldValue = $box->value;
            $id = spl_object_id($box);
            $box->value = $this->extendList(
                $box->value,
                $newExtensions,
                isset($this->trimmedBoxes[$id]),
                $box->texts !== null ? $box->texts : [],
                $texts
            );
            $box->texts = $texts;
            $this->trimmedBoxes[$id] = $box;

            // If nothing was extended (because unification failed for instance), the
            // selector does not have to be registered again.
            if ($oldValue === $box->value) {
                continue;
            }

            $this->registerSelector($box->value, $box);
        }
    }

    /**
     * Applies the extensions of other stores (the ones of the modules loading
     * the module of this store) to the selectors and extensions of this one.
     *
     * @param SelectorExtender[] $stores
     *
     * @return void
     */
    public function addExtensions(array $stores)
    {
        // The extensions of this store whose extenders are extended.
        $extensionsToExtend = null;
        // The selectors containing simple selectors which are extended.
        $selectorsToExtend = null;
        // The extensions coming from the other stores.
        $newExtensions = null;

        foreach ($stores as $store) {
            if ($store->isEmpty()) {
                continue;
            }

            $this->sourceSpecificity += $store->sourceSpecificity;

            foreach ($store->extensions as $targetKey => $newSources) {
                $firstSource = reset($newSources);

                if ($firstSource === false) {
                    continue;
                }

                $target = $firstSource->target;

                // Private placeholders cannot be extended across modules.
                if (
                    $target->kind === SimpleSelector::PLACEHOLDER
                    && isset($target->name[0]) && ($target->name[0] === '-' || $target->name[0] === '_')
                ) {
                    continue;
                }

                $extensionsForTarget = isset($this->extensionsByExtender[$targetKey]) ? $this->extensionsByExtender[$targetKey] : null;

                if ($extensionsForTarget !== null) {
                    foreach ($extensionsForTarget as $extension) {
                        $extensionsToExtend[] = $extension;
                    }
                }

                $selectorsForTarget = isset($this->selectors[$targetKey]) ? $this->selectors[$targetKey] : null;

                if ($selectorsForTarget !== null) {
                    foreach ($selectorsForTarget as $id => $box) {
                        $selectorsToExtend[$id] = $box;
                    }
                }

                foreach ($newSources as $text => $extension) {
                    // An extension which is already there does not run again.
                    if (isset($this->extensions[$targetKey][$text])) {
                        continue;
                    }

                    $this->extensions[$targetKey][$text] = $extension;

                    if ($extensionsForTarget !== null || $selectorsForTarget !== null) {
                        $newExtensions[$targetKey][$text] = $extension;
                    }
                }
            }
        }

        if ($newExtensions === null) {
            return;
        }

        if ($extensionsToExtend !== null) {
            $this->extendExistingExtensions($extensionsToExtend, $newExtensions);
        }

        if ($selectorsToExtend !== null) {
            $this->extendExistingSelectors($selectorsToExtend, $newExtensions);
        }
    }

    /**
     * Extends (or replaces) the targets with the source in a selector, as the
     * `selector-extend()` and `selector-replace()` functions do.
     *
     * @param array<mixed> $selector the selector list to extend
     * @param array<mixed> $source   the selector list which extends
     * @param array<mixed> $targets  the selector list of the compound selectors to extend
     * @param bool  $replace
     *
     * @return array<mixed>
     *
     * @throws \InvalidArgumentException when a target is a complex selector
     */
    public static function extendOrReplace(
        array $selector,
        array $source,
        array $targets,
        $replace,
        SassVersion $sassVersion = SassVersion::V1
    ) {
        $extender = new SelectorExtender($replace ? self::MODE_REPLACE : self::MODE_ALL_TARGETS, $sassVersion);

        foreach ($selector as $complex) {
            $extender->originals[SelectorParser::serializeComplex($complex)] = true;
        }

        foreach ($targets as $complex) {
            if ($complex[0] !== [] || \count($complex[1]) !== 1 || $complex[1][0][1] !== []) {
                throw new \InvalidArgumentException(
                    sprintf("Can't extend complex selector %s.", SelectorParser::serializeComplex($complex))
                );
            }

            $extensions = [];

            foreach ($complex[1][0][0] as $simple) {
                foreach ($source as $sourceComplex) {
                    $extensions[$simple->key()][] = new Extension($sourceComplex, $simple);
                }
            }

            $selector = $extender->extendList($selector, $extensions);
        }

        return $selector;
    }

    /**
     * Registers a selector written by the author of the stylesheet.
     *
     * @param array<mixed> $list
     *
     * @return void
     */
    public function addOriginal(array $list)
    {
        foreach ($list as $complex) {
            $this->originals[SelectorParser::serializeComplex($complex)] = true;
            $this->registerSpecificity($complex);
        }
    }

    /**
     * Records the specificity of a complex selector for its simple selectors:
     * selectors generated from them are only dropped in favor of selectors
     * which are at least as specific.
     *
     * @param array<mixed> $complex
     *
     * @return void
     */
    public function registerSpecificity(array $complex)
    {
        list(, $max) = SelectorFunctions::complexSpecificity($complex);

        foreach ($complex[1] as $component) {
            foreach ($component[0] as $simple) {
                $key = $simple->key();

                if (! isset($this->sourceSpecificity[$key]) || $this->sourceSpecificity[$key] < $max) {
                    $this->sourceSpecificity[$key] = $max;
                }
            }
        }
    }

    /**
     * Extends a selector list.
     *
     * @param array<mixed>                  $list
     * @param array<string, array<mixed>> $extensions the complex selectors extending each simple selector,
     * @param bool         $isTrimmed  whether the list is one this extender gave before: its selectors
     *                                 are then known not to make each other redundant
     * @param array<int, string>      $texts    what the selectors of the list are written like, by their
     *                                           position, when it is known
     * @param list<string>|null       $newTexts what the selectors of the result are written like
     *                                           indexed by key of the simple selector
     *
     * @return array<mixed> the same list when nothing is extended
     */
    public function extendList(array $list, array $extensions, $isTrimmed = false, array $texts = [], &$newTexts = null)
    {
        $extended = null;
        // the selectors of the list which are left as they are, and what they are written like
        $unchanged = [];
        $knownTexts = [];
        $position = 0;

        foreach ($list as $complex) {
            $result = $this->extendComplex($complex, $extensions);

            if ($result === null) {
                if ($extended !== null) {
                    $index = \count($extended);
                    $unchanged[$index] = true;
                    $knownTexts[$index] = isset($texts[$position]) ? $texts[$position] : null;
                    $extended[] = $complex;
                }
            } else {
                if ($extended === null) {
                    $extended = array_values(\array_slice($list, 0, $position));

                    foreach ($extended as $index => $_) {
                        $unchanged[$index] = true;
                        $knownTexts[$index] = isset($texts[$index]) ? $texts[$index] : null;
                    }
                }

                foreach ($result as $resultComplex) {
                    $extended[] = $resultComplex;
                }
            }

            $position++;
        }

        if ($extended === null) {
            $newTexts = $texts ? array_values($texts) : null;

            return $list;
        }

        return $this->trim($extended, function (array $complex, $text) {
            return isset($this->originals[$text]);
        }, $isTrimmed ? $unchanged : [], $knownTexts, $newTexts);
    }

    /**
     * @param array<mixed>                  $complex
     * @param array<string, array<mixed>> $extensions
     *
     * @return array<mixed>|null null when nothing is extended
     */
    private function extendComplex(array $complex, array $extensions)
    {
        if (\count($complex[0]) > 1) {
            return null;
        }

        // The complex selectors each component of the selector can expand to.
        //
        // For example, given `.a .b {...}` and `.x .y {@extend .b}`, this is
        // [[.a], [.b, .x .y]].
        $extendedNotExpanded = null;
        $components = array_values($complex[1]);

        // Most selectors of a list have nothing the extensions extend, and a list
        // goes through here each time a selector is added to it.
        $hasTarget = false;

        foreach ($components as $component) {
            foreach ($component[0] as $simple) {
                if (
                    isset($extensions[$simple->key()])
                    || ($simple->kind === SimpleSelector::PSEUDO && $simple->selector !== null)
                ) {
                    $hasTarget = true;
                    break 2;
                }
            }
        }

        if (! $hasTarget) {
            return null;
        }

        $isOriginal = isset($this->originals[SelectorParser::serializeComplex($complex)]);
        // whether the selector is written on a line of its own
        $lineBreak = ! empty($complex[2]);

        foreach ($components as $i => $component) {
            $extended = $this->extendCompound($component, $extensions, $isOriginal);

            if ($extended === null) {
                if ($extendedNotExpanded !== null) {
                    $extendedNotExpanded[] = [$lineBreak ? [[], [$component], true] : [[], [$component]]];
                }
            } elseif ($extendedNotExpanded !== null) {
                $extendedNotExpanded[] = $extended;
            } elseif ($i !== 0) {
                $prefix = [$complex[0], \array_slice($components, 0, $i)];

                if ($lineBreak) {
                    $prefix[2] = true;
                }

                $extendedNotExpanded = [[$prefix], $extended];
            } elseif ($complex[0] === []) {
                $extendedNotExpanded = [$extended];
            } else {
                $withLeading = [];

                foreach ($extended as $newComplex) {
                    if ($newComplex[0] === [] || $newComplex[0] === $complex[0]) {
                        $withLeading[] = $lineBreak || ! empty($newComplex[2])
                            ? [$complex[0], $newComplex[1], true]
                            : [$complex[0], $newComplex[1]];
                    }
                }

                $extendedNotExpanded = [$withLeading];
            }
        }

        if ($extendedNotExpanded === null) {
            return null;
        }

        $first = true;
        $result = [];

        foreach (SelectorFunctions::paths($extendedNotExpanded) as $path) {
            foreach (SelectorFunctions::weave($path, $lineBreak) as $outputComplex) {
                // Make sure that copies of the selector retain their status as "original"
                // selectors. This includes selectors that are modified because a :not()
                // was extended into.
                if ($first && $isOriginal) {
                    $this->originals[SelectorParser::serializeComplex($outputComplex)] = true;
                }

                $first = false;
                $result[] = $outputComplex;
            }
        }

        return $result;
    }

    /**
     * @param array<mixed>                  $component  a compound selector and the combinators following it
     * @param array<string, array<mixed>> $extensions
     * @param bool                   $inOriginal
     *
     * @return array<mixed>|null the complex selectors the component expands to
     */
    private function extendCompound(array $component, array $extensions, $inOriginal)
    {
        // If there is more than one target and they all need to match, the targets
        // which are actually extended are tracked.
        $targetsUsed = $this->mode === self::MODE_NORMAL || \count($extensions) < 2 ? null : [];

        // The extenders produced from each simple selector: lists of
        // [complex selector, is original, specificity].
        $options = null;
        $simples = array_values($component[0]);
        $compoundKeys = [];

        foreach ($simples as $simple) {
            $compoundKeys[$simple->key()] = true;
        }

        foreach ($simples as $i => $simple) {
            $extended = $this->extendSimple($simple, $extensions, $targetsUsed, $compoundKeys);

            if ($extended === null) {
                if ($options !== null) {
                    $options[] = [$this->extenderForSimple($simple)];
                }
            } else {
                if ($options === null) {
                    $options = [];

                    if ($i !== 0) {
                        $options[] = [$this->extenderForCompound(\array_slice($simples, 0, $i))];
                    }
                }

                foreach ($extended as $option) {
                    $options[] = $option;
                }
            }
        }

        if ($options === null) {
            return null;
        }

        // If the mode requires all the targets and they were not all used, the
        // extension fails for this compound selector.
        if ($targetsUsed !== null && \count($targetsUsed) !== \count($extensions)) {
            return null;
        }

        // Optimize for the simple case of a single simple selector that does not
        // need any unification.
        if (\count($options) === 1) {
            $result = null;

            foreach ($options[0] as $extender) {
                $complex = self::withAdditionalCombinators($extender[0], $component[1]);

                if (SelectorFunctions::isUseless($complex)) {
                    continue;
                }

                $result[] = $complex;
            }

            return $result;
        }

        // Find all paths through the options. Each path is a different unification
        // of the base selectors. For example, with:
        //
        //     .a.b {...}
        //     .w .x {@extend .a}
        //     .y .z {@extend .b}
        //
        // the options are [[.a, .w .x], [.b, .y .z]] and the paths are
        // [[.a, .b], [.w .x, .b], [.a, .y .z], [.w .x, .y .z]], unified to
        // [[.a.b], [.w .x.b], [.y .a.z], [.w .y .x.z, .y .w .x.z]].
        $extenderPaths = SelectorFunctions::paths($options);
        $result = [];

        if ($this->mode !== self::MODE_REPLACE) {
            // The first path is always the original selector. It cannot be returned as
            // is because pseudo selectors may be modified, but there is nothing to unify.
            $originalSimples = [];

            foreach (array_shift($extenderPaths) as $extender) {
                $last = end($extender[0][1]);

                foreach ($last[0] as $simple) {
                    if ($this->sassVersion === SassVersion::V2 && $simple->kind === SimpleSelector::TYPE) {
                        // Simplifying :is(element) can expose a type after a class.
                        array_unshift($originalSimples, $simple);
                    } else {
                        $originalSimples[] = $simple;
                    }
                }
            }

            $result[] = [[], [[$originalSimples, $component[1]]]];
        }

        foreach ($extenderPaths as $path) {
            $extended = $this->unifyExtenders($path);

            if ($extended === null) {
                continue;
            }

            foreach ($extended as $complex) {
                $withCombinators = self::withAdditionalCombinators($complex, $component[1]);

                if (! SelectorFunctions::isUseless($withCombinators)) {
                    $result[] = $withCombinators;
                }
            }
        }

        // If the original selector is kept and both it and the extended versions have
        // the same specificity, only the original is needed.
        $originalText = $inOriginal && $this->mode !== self::MODE_REPLACE && $result !== []
            ? SelectorParser::serializeComplex($result[0])
            : null;

        return $this->trim($result, function (array $complex, $text) use ($originalText) {
            return $originalText !== null && $text === $originalText;
        });
    }

    /**
     * Returns the complex selectors matching the elements all the extenders match.
     *
     * @param array<mixed> $extenders
     *
     * @return array<mixed>|null
     */
    private function unifyExtenders(array $extenders)
    {
        $toUnify = [];
        $originals = null;
        // the simple selectors replaced by the extension of a compound selector
        $removed = [];
        $originalsLineBreak = false;

        foreach ($extenders as $extender) {
            if (! $extender[1] && isset($extender[3])) {
                foreach ($extender[3] as $key) {
                    $removed[$key] = true;
                }
            }
        }

        foreach ($extenders as $extender) {
            if ($extender[1]) {
                $last = end($extender[0][1]);
                $originalsLineBreak = $originalsLineBreak || ! empty($extender[0][2]);

                foreach ($last[0] as $simple) {
                    if (! isset($removed[$simple->key()])) {
                        $originals[] = $simple;
                    }
                }
            } elseif (SelectorFunctions::isUseless($extender[0])) {
                return null;
            } else {
                $toUnify[] = $extender[0];
            }
        }

        if ($originals !== null) {
            array_unshift(
                $toUnify,
                $originalsLineBreak ? [[], [[$originals, []]], true] : [[], [[$originals, []]]]
            );
        }

        return SelectorFunctions::unifyComplex($toUnify);
    }

    /**
     * Returns a complex selector followed by more combinators.
     *
     * @param array<mixed>    $complex
     * @param string[] $combinators
     *
     * @return array<mixed>
     */
    private static function withAdditionalCombinators(array $complex, array $combinators)
    {
        if ($combinators === []) {
            return $complex;
        }

        if ($complex[1] === []) {
            $complex[0] = array_merge($complex[0], $combinators);

            return $complex;
        }

        $last = array_pop($complex[1]);
        $last[1] = array_merge($last[1], $combinators);
        $complex[1][] = $last;

        return $complex;
    }

    /**
     * @param SimpleSelector              $simple
     * @param array<string, array<mixed>> $extensions
     * @param array<string, true>|null    $targetsUsed
     * @param array<string, true>         $compoundKeys keys of the simple selectors of the compound selector
     *
     * @return array<mixed>|null lists of extenders
     */
    private function extendSimple(SimpleSelector $simple, array $extensions, &$targetsUsed, array $compoundKeys = [], bool $insidePseudo = false)
    {
        if ($simple->kind === SimpleSelector::PSEUDO && $simple->selector !== null) {
            $extended = $insidePseudo
                ? $this->extendSelectorPseudo($simple, $extensions)
                : $this->extendPseudo($simple, $extensions);

            if ($extended !== null) {
                // A nested :is() may have simplified into a compound. It has
                // already been extended, so keep its parts together.
                if ($insidePseudo) {
                    return [[$this->extenderForCompound($extended)]];
                }

                $result = [];

                foreach ($extended as $pseudo) {
                    $withoutPseudo = $this->extendWithoutPseudo($pseudo, $extensions, $targetsUsed, $compoundKeys);
                    $result[] = $withoutPseudo !== null ? $withoutPseudo : [$this->extenderForSimple($pseudo)];
                }

                return $result;
            }
        }

        $result = $this->extendWithoutPseudo($simple, $extensions, $targetsUsed, $compoundKeys);

        return $result === null ? null : [$result];
    }

    /**
     * Extends a simple selector without extending the selectors it contains.
     *
     * @param SimpleSelector              $simple
     * @param array<string, array<mixed>> $extensions
     * @param array<string, true>|null    $targetsUsed
     * @param array<string, true>         $compoundKeys
     *
     * @return array<mixed>|null
     */
    private function extendWithoutPseudo(SimpleSelector $simple, array $extensions, &$targetsUsed, array $compoundKeys = [])
    {
        $key = $simple->key();

        if (! isset($extensions[$key])) {
            return null;
        }

        $extenders = [];

        foreach ($extensions[$key] as $extension) {
            // an extension of a compound selector needs all its simple selectors
            foreach ($extension->requires as $required) {
                if (! isset($compoundKeys[$required])) {
                    continue 2;
                }
            }

            list(, $specificity) = SelectorFunctions::complexSpecificity($extension->extender);
            $extenders[] = [$extension->extender, false, $specificity, $extension->requires];
        }

        if ($extenders === []) {
            return null;
        }

        if ($targetsUsed !== null) {
            $targetsUsed[$key] = true;
        }

        if ($this->mode !== self::MODE_REPLACE) {
            if (
                $this->sassVersion === SassVersion::V2 && $simple->name === 'is'
                && $simple->selector !== null && ($compound = self::singleCompound($simple->selector)) !== null
            ) {
                array_unshift($extenders, $this->extenderForCompound($compound));
            } else {
                array_unshift($extenders, $this->extenderForSimple($simple));
            }
        }

        return $extenders;
    }

    /**
     * @param SimpleSelector $simple
     *
     * @return array{0: array<mixed>, 1: bool, 2: int}
     */
    private function extenderForSimple(SimpleSelector $simple)
    {
        $key = $simple->key();

        return [[[], [[[$simple], []]]], true, isset($this->sourceSpecificity[$key]) ? $this->sourceSpecificity[$key] : 0];
    }

    /**
     * @param SimpleSelector[] $simples
     *
     * @return array{0: array<mixed>, 1: bool, 2: int}
     */
    private function extenderForCompound(array $simples)
    {
        return [[[], [[array_values($simples), []]]], true, $this->sourceSpecificityFor($simples)];
    }

    /**
     * Inside a selector pseudo-class, extend the matching simple selector
     * in place. An :is() group keeps complex alternatives scoped to the
     * matched element without weaving their ancestors into the outer list.
     *
     * @param array<string, array<mixed>> $extensions
     * @return list<SimpleSelector>|null
     */
    private function extendSelectorPseudo(SimpleSelector $pseudo, array $extensions): ?array
    {
        $name = $pseudo->normalizedName();
        $list = $pseudo->selector;
        if (!$list) {
            return null;
        }

        // :where() contributes zero specificity, so its choices may always
        // be trimmed when another alternative matches the same elements.
        $specificity = $name === 'where' ? PHP_INT_MAX : SelectorFunctions::simpleSpecificity($pseudo)[1];
        $changed = false;
        $result = [];
        foreach ($list as $complex) {
            $single = self::singleCompound([$complex]);
            if ($single !== null && \count($single) === 1) {
                $simple = $single[0];
                $targets = null;
                $options = $this->extendSimple($simple, $extensions, $targets, [$simple->key() => true], true);
                if ($options === null) {
                    $result[] = $complex;
                    continue;
                }

                $changed = true;
                foreach ($options[0] as [$choice]) {
                    $inner = self::singleCompound([$choice]);
                    if ($name !== 'has' && $inner !== null && \count($inner) === 1 && $inner[0]->name === 'is' && $inner[0]->selector !== null) {
                        array_push($result, ...$inner[0]->selector);
                    } else {
                        $result[] = $choice;
                    }
                }
                continue;
            }

            foreach ($complex[1] as $index => [$compound]) {
                $keys = [];
                foreach ($compound as $simple) {
                    $keys[$simple->key()] = true;
                }

                $simples = [];
                $groups = [];
                $targets = null;
                foreach ($compound as $simple) {
                    $options = $this->extendSimple($simple, $extensions, $targets, $keys, true);
                    if ($options === null) {
                        $simples[] = $simple;
                        continue;
                    }

                    $changed = true;
                    foreach ($options as $option) {
                        $choices = array_column($option, 0);
                        $choices = $this->trimPseudoChoices($choices, $specificity);
                        $replacement = self::singleCompound($choices);
                        if ($replacement !== null && \count($option) === 1) {
                            array_push($simples, ...$replacement);
                        } elseif ($replacement !== null) {
                            array_push($groups, ...$replacement);
                        } else {
                            $groups[] = SimpleSelector::pseudo('is', false, null, $choices);
                        }
                    }
                }
                $complex[1][$index][0] = array_merge($simples, $groups);
            }
            $result[] = $complex;
        }

        if (!$changed) {
            return null;
        }

        $result = $this->trimPseudoChoices($result, $name === 'where' ? PHP_INT_MAX : 0);
        if ($name === 'is' && ($compound = self::singleCompound($result)) !== null) {
            return $compound;
        }

        return [$pseudo->withSelector($result)];
    }

    /**
     * @param array<mixed> $list
     * @return list<SimpleSelector>|null
     */
    private static function singleCompound(array $list): ?array
    {
        if (\count($list) !== 1 || $list[0][0] || \count($list[0][1]) !== 1 || $list[0][1][0][1]) {
            return null;
        }

        return $list[0][1][0][0];
    }

    /**
     * Remove redundant alternatives only when the enclosing selector
     * retains the specificity required by the extension.
     *
     * @param array<mixed> $choices
     * @return array<mixed>
     */
    private function trimPseudoChoices(array $choices, int $specificity): array
    {
        if (\count($choices) < 2 || \count($choices) > 100) {
            return $choices;
        }

        $weights = [];
        foreach ($choices as $i => $choice) {
            $weights[$i] = SelectorFunctions::complexSpecificity($choice)[1];
        }
        for ($i = \count($choices) - 1; $i >= 0; $i--) {
            $remaining = $weights;
            unset($remaining[$i]);
            $required = $weights[$i];
            if ($this->mode === self::MODE_NORMAL) {
                $required = 0;
                foreach ($choices[$i][1] as $component) {
                    $required = max($required, $this->sourceSpecificityFor($component[0]));
                }
            }
            if (!$remaining || max($specificity, max($remaining)) < $required) {
                continue;
            }
            foreach ($remaining as $j => $_) {
                if (SelectorFunctions::complexIsSuperselector($choices[$j], $choices[$i])) {
                    unset($weights[$i]);
                    break;
                }
            }
        }

        return array_values(array_intersect_key($choices, $weights));
    }

    /**
     * Extends the selector argument of a pseudo selector. Returns null when
     * nothing is extended.
     *
     * @param SimpleSelector         $pseudo
     * @param array<string, array<mixed>> $extensions
     *
     * @return SimpleSelector[]|null
     */
    private function extendPseudo(SimpleSelector $pseudo, array $extensions)
    {
        assert($pseudo->selector !== null);
        if ($this->sassVersion === SassVersion::V2 && \in_array($pseudo->normalizedName(), ['is', 'has', 'where'], true)) {
            return $this->extendSelectorPseudo($pseudo, $extensions);
        }

        $extended = $this->extendList($pseudo->selector, $extensions);

        if ($extended === $pseudo->selector) {
            return null;
        }

        // For `:not()`, complex selectors are usually dropped because they make the
        // selector fail to parse in browsers. They are kept if the original selector
        // had a complex selector, or if the result only has complex selectors, as
        // nothing gets broken that was not already.
        $complexes = $extended;
        $normalizedName = $pseudo->normalizedName();

        if ($normalizedName === 'not') {
            $originalHasComplex = false;

            foreach ($pseudo->selector as $complex) {
                if (\count($complex[1]) > 1) {
                    $originalHasComplex = true;
                }
            }

            $extendedHasSimple = false;

            foreach ($extended as $complex) {
                if (\count($complex[1]) === 1) {
                    $extendedHasSimple = true;
                }
            }

            if (! $originalHasComplex && $extendedHasSimple) {
                $complexes = [];

                foreach ($extended as $complex) {
                    if (\count($complex[1]) <= 1) {
                        $complexes[] = $complex;
                    }
                }
            }
        }

        $expanded = [];

        foreach ($complexes as $complex) {
            $innerPseudo = null;

            if (
                $complex[0] === [] && \count($complex[1]) === 1
                && $complex[1][0][1] === [] && \count($complex[1][0][0]) === 1
            ) {
                $only = $complex[1][0][0][0];

                if ($only->kind === SimpleSelector::PSEUDO && $only->selector !== null) {
                    $innerPseudo = $only;
                }
            }

            if ($innerPseudo === null) {
                $expanded[] = $complex;
                continue;
            }

            switch ($normalizedName) {
                case 'not':
                    // In theory, if there is a `:not` nested within another `:not`, the
                    // contents of the inner one should be unified with the return value.
                    // This is a narrow edge case which is not supported.
                    if (\in_array($innerPseudo->normalizedName(), ['is', 'matches', 'where'], true)) {
                        foreach ($innerPseudo->selector as $innerComplex) {
                            $expanded[] = $innerComplex;
                        }
                    }
                    break;

                case 'is':
                case 'matches':
                case 'where':
                case 'any':
                case 'current':
                case 'nth-child':
                case 'nth-last-child':
                    // As above, `:not` within `:matches` could be supported, but it is
                    // not worth the pain.
                    if ($innerPseudo->name === $pseudo->name && $innerPseudo->argument === $pseudo->argument) {
                        foreach ($innerPseudo->selector as $innerComplex) {
                            $expanded[] = $innerComplex;
                        }
                    }
                    break;

                case 'has':
                case 'host':
                case 'host-context':
                case 'slotted':
                    // Nested selectors cannot be expanded here, because each layer adds
                    // semantics: `:has(:has(img))` does not match `<div><img></div>` but
                    // `:has(img)` does.
                    $expanded[] = $complex;
                    break;
            }
        }

        // Older browsers support `:not`, but only with a single complex selector. In
        // order to support them, the contents of a `:not` are broken up unless it
        // originally contained a selector list.
        if ($normalizedName === 'not' && \count($pseudo->selector) === 1) {
            $result = [];

            foreach ($expanded as $complex) {
                $result[] = $pseudo->withSelector([$complex]);
            }

            return $result === [] ? null : $result;
        }

        return [$pseudo->withSelector($expanded)];
    }

    /**
     * Removes the selectors which are redundant: the generated selectors which
     * match nothing more than another selector at least as specific as the
     * selectors they come from.
     *
     * @param array<mixed>  $selectors
     * @param callable $isOriginal whether a complex selector was written by the author
     * @param array<int, true> $unchanged the indexes of the selectors which were in the list the last time it
     *                                    was trimmed, when that is known
     * @param array<int, string|null> $knownTexts what the selectors are written like, for the ones it is known for
     * @param list<string>|null       $resultTexts what the selectors of the result are written like (null when
     *                                              the list is too long to be trimmed)
     *
     * @return array<mixed>
     */
    private function trim(
        array $selectors,
        callable $isOriginal,
        array $unchanged = [],
        array $knownTexts = [],
        &$resultTexts = null
    ) {
        $selectors = array_values($selectors);

        // Avoid truly horrific quadratic behavior.
        if (\count($selectors) > 100) {
            $resultTexts = null;

            return $selectors;
        }

        // This is quadratic, but only comparing between separate sequences should
        // limit it. The iteration goes from last to first, so that if two selectors
        // are identical, the first one is kept. The result is built from its last
        // selector to its first one: its beginning is the end of these lists.
        $result = [];
        // what the selectors of the result are written like
        $texts = [];
        $numOriginals = 0;

        // Two selectors which were already in the list the last time it was trimmed
        // do not make each other redundant: such a selector is only compared with
        // the new ones (a list grows by one selector for each rule extending it).
        $added = [];
        $kept = [];

        if ($unchanged) {
            foreach ($selectors as $i => $_) {
                if (! isset($unchanged[$i])) {
                    $added[] = $i;
                }
            }
        }

        for ($i = \count($selectors) - 1; $i >= 0; $i--) {
            $complex1 = $selectors[$i];
            $text1 = isset($knownTexts[$i]) ? $knownTexts[$i] : SelectorParser::serializeComplex($complex1);

            if ($isOriginal($complex1, $text1)) {
                // Do not include duplicate originals, which could happen if a rule
                // extends a component of its own selector.
                $last = \count($result) - 1;

                for ($j = 0; $j < $numOriginals; $j++) {
                    if ($texts[$last - $j] === $text1) {
                        // move it to the front
                        $moved = array_splice($result, $last - $j, 1);
                        $result[] = $moved[0];
                        array_splice($texts, $last - $j, 1);
                        $texts[] = $text1;
                        $kept[$i] = true;
                        continue 2;
                    }
                }

                $numOriginals++;
                $result[] = $complex1;
                $texts[] = $text1;
                $kept[$i] = true;
                continue;
            }

            // The maximum specificity of the sources that caused this selector to be
            // generated. For it to be removed, there must be another selector which is
            // a superselector of it and has a specificity greater or equal to this.
            $maxSpecificity = 0;

            foreach ($complex1[1] as $component) {
                $maxSpecificity = max($maxSpecificity, $this->sourceSpecificityFor($component[0]));
            }

            if (isset($unchanged[$i])) {
                foreach ($added as $j) {
                    // (among the selectors after this one, only the ones which were kept)
                    if (
                        ($j < $i || isset($kept[$j]))
                        && $this->makesRedundant($selectors[$j], $complex1, $maxSpecificity)
                    ) {
                        continue 2;
                    }
                }

                $result[] = $complex1;
                $texts[] = $text1;
                $kept[$i] = true;
                continue;
            }

            // Look in the result rather than in the selectors for the selectors after
            // this one, to not compare against a selector which was already trimmed
            // (if two selectors are identical, only one is trimmed).
            foreach ($result as $complex2) {
                if ($this->makesRedundant($complex2, $complex1, $maxSpecificity)) {
                    continue 2;
                }
            }

            for ($j = 0; $j < $i; $j++) {
                if ($this->makesRedundant($selectors[$j], $complex1, $maxSpecificity)) {
                    continue 2;
                }
            }

            $result[] = $complex1;
            $texts[] = $text1;
            $kept[$i] = true;
        }

        $resultTexts = array_reverse($texts);

        return array_reverse($result);
    }

    /**
     * @param array<mixed> $complex2
     * @param array<mixed> $complex1
     * @param int   $maxSpecificity
     *
     * @return bool
     */
    private function makesRedundant(array $complex2, array $complex1, $maxSpecificity)
    {
        list($minSpecificity) = SelectorFunctions::complexSpecificity($complex2);

        return $minSpecificity >= $maxSpecificity && SelectorFunctions::complexIsSuperselector($complex2, $complex1);
    }

    /**
     * @param SimpleSelector[] $compound
     *
     * @return int
     */
    private function sourceSpecificityFor(array $compound)
    {
        $specificity = 0;

        foreach ($compound as $simple) {
            $key = $simple->key();

            if (isset($this->sourceSpecificity[$key])) {
                $specificity = max($specificity, $this->sourceSpecificity[$key]);
            }
        }

        return $specificity;
    }
}
