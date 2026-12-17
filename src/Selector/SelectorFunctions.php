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

/**
 * Operations on selectors: whether a selector matches everything another one
 * does, and how to combine selectors so that the result matches what both do.
 *
 * These are ports of the algorithms of the reference implementation of Sass.
 *
 * A compound selector is a list of {@see SimpleSelector}, a complex selector is
 * a list of compound selectors and combinators (strings), and a selector list
 * is a list of complex selectors.
 *
 * @internal
 */
final class SelectorFunctions
{
    /**
     * The pseudo-classes whose selector argument can stand for the selectors it lists.
     */
    private const SUBSELECTOR_PSEUDOS = [
        'is' => true, 'matches' => true, 'where' => true, 'any' => true,
        'nth-child' => true, 'nth-last-child' => true,
    ];

    // ---------------------------------------------------------------------
    // superselectors
    // ---------------------------------------------------------------------

    /**
     * Whether a selector list matches all the elements another one does.
     *
     * @param array<mixed> $list1
     * @param array<mixed> $list2
     *
     * @return bool
     */
    public static function listIsSuperselector(array $list1, array $list2)
    {
        foreach ($list2 as $complex2) {
            $found = false;

            foreach ($list1 as $complex1) {
                if (self::complexIsSuperselector($complex1, $complex2)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a complex selector matches all the elements another one does.
     *
     * @param array<mixed> $complex1
     * @param array<mixed> $complex2
     *
     * @return bool
     */
    public static function complexIsSuperselector(array $complex1, array $complex2)
    {
        // Selectors with leading combinators are neither superselectors nor subselectors.
        if ($complex1[0] !== [] || $complex2[0] !== []) {
            return false;
        }

        return self::componentsAreSuperselector($complex1[1], $complex2[1]);
    }

    /**
     * Like componentsAreSuperselector(), but for the parents of a selector: both
     * are considered to be followed by the same compound selector.
     *
     * @param array<mixed> $components1
     * @param array<mixed> $components2
     *
     * @return bool
     */
    private static function componentsAreParentSuperselector(array $components1, array $components2)
    {
        if (\count($components1) > \count($components2)) {
            return false;
        }

        $base = [[new SimpleSelector(SimpleSelector::PLACEHOLDER, '<temp>')], []];
        $components1[] = $base;
        $components2[] = $base;

        return self::componentsAreSuperselector($components1, $components2);
    }

    /**
     * @param array<mixed> $complex1 components
     * @param array<mixed> $complex2 components
     *
     * @return bool
     */
    public static function componentsAreSuperselector(array $complex1, array $complex2)
    {
        $complex1 = array_values($complex1);
        $complex2 = array_values($complex2);
        $length1 = \count($complex1);
        $length2 = \count($complex2);

        if ($length1 === 0 || $length2 === 0) {
            return false;
        }

        // Selectors with trailing operators are neither superselectors nor subselectors.
        if ($complex1[$length1 - 1][1] !== [] || $complex2[$length2 - 1][1] !== []) {
            return false;
        }

        $i1 = 0;
        $i2 = 0;
        $previousCombinator = null;

        for (;;) {
            $remaining1 = $length1 - $i1;
            $remaining2 = $length2 - $i2;

            if ($remaining1 === 0 || $remaining2 === 0) {
                return false;
            }

            // More complex selectors are never superselectors of less complex ones.
            if ($remaining1 > $remaining2) {
                return false;
            }

            $component1 = $complex1[$i1];

            if (\count($component1[1]) > 1) {
                return false;
            }

            if ($remaining1 === 1) {
                $parents = \array_slice($complex2, $i2, $length2 - 1 - $i2);

                foreach ($parents as $parent) {
                    if (\count($parent[1]) > 1) {
                        return false;
                    }
                }

                return self::compoundIsSuperselector($component1[0], $complex2[$length2 - 1][0], $parents);
            }

            // Find the first index such that `complex2[i2..endOfSubselector]` is a
            // subselector of the compound selector of component1.
            $endOfSubselector = $i2;
            $parents = [];

            for (;;) {
                $component2 = $complex2[$endOfSubselector];

                if (\count($component2[1]) > 1) {
                    return false;
                }

                if (self::compoundIsSuperselector($component1[0], $component2[0], $parents)) {
                    break;
                }

                $endOfSubselector++;

                if ($endOfSubselector === $length2 - 1) {
                    // Stop before the superselector would encompass all of complex2, because
                    // complex1 has more than one element, and consuming all of complex2
                    // would not leave anything for the rest of complex1 to match.
                    return false;
                }

                $parents[] = $component2;
            }

            if (! self::compatibleWithPreviousCombinator($previousCombinator, $parents)) {
                return false;
            }

            $component2 = $complex2[$endOfSubselector];
            $combinator1 = isset($component1[1][0]) ? $component1[1][0] : null;
            $combinator2 = isset($component2[1][0]) ? $component2[1][0] : null;

            if (! self::isSupercombinator($combinator1, $combinator2)) {
                return false;
            }

            $i1++;
            $i2 = $endOfSubselector + 1;
            $previousCombinator = $combinator1;

            if ($length1 - $i1 === 1) {
                if ($combinator1 === '~') {
                    // `.foo ~ .bar` is only a superselector of selectors that exclusively
                    // contain subcombinators of `~`.
                    for ($k = $i2; $k < $length2 - 1; $k++) {
                        $combinator = isset($complex2[$k][1][0]) ? $complex2[$k][1][0] : null;

                        if (! self::isSupercombinator($combinator1, $combinator)) {
                            return false;
                        }
                    }
                } elseif ($combinator1 !== null) {
                    // `.foo > .bar` and `.foo + bar` are not superselectors of any selector
                    // with intervening selectors between `.foo` and `.bar`, even if they
                    // are at the same level.
                    if ($length2 - $i2 > 1) {
                        return false;
                    }
                }
            }
        }
    }

    /**
     * Whether the components skipped to find a subselector can follow a combinator.
     *
     * @param string|null $previous
     * @param array<mixed>     $parents
     *
     * @return bool
     */
    private static function compatibleWithPreviousCombinator($previous, array $parents)
    {
        if ($parents === [] || $previous === null) {
            return true;
        }

        // The child and next sibling combinators require that the immediate
        // following component be a superselector.
        if ($previous !== '~') {
            return false;
        }

        // The following sibling combinator does allow intermediate components, but
        // only if they are all siblings.
        foreach ($parents as $component) {
            $combinator = isset($component[1][0]) ? $component[1][0] : null;

            if ($combinator !== '~' && $combinator !== '+') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a combinator matches everything another one does.
     *
     * @param string|null $combinator1
     * @param string|null $combinator2
     *
     * @return bool
     */
    private static function isSupercombinator($combinator1, $combinator2)
    {
        return $combinator1 === $combinator2
            || ($combinator1 === null && $combinator2 === '>')
            || ($combinator1 === '~' && $combinator2 === '+');
    }

    /**
     * Whether a compound selector matches all the elements another one does.
     *
     * @param SimpleSelector[] $compound1
     * @param SimpleSelector[] $compound2
     * @param array<mixed>          $parents   the components before $compound2 in its complex selector
     *
     * @return bool
     */
    public static function compoundIsSuperselector(array $compound1, array $compound2, array $parents = [])
    {
        $compound1 = array_values($compound1);
        $compound2 = array_values($compound2);

        // Pseudo-elements change the target of a compound selector rather than
        // narrowing the set of elements it applies to. As such, if either selector
        // has a pseudo-element, they both must have the same one. The order matters
        // as well: what comes before and after it are compared separately.
        $index1 = self::findPseudoElement($compound1);
        $index2 = self::findPseudoElement($compound2);

        if ($index1 !== null && $index2 !== null) {
            return self::simpleIsSuperselector($compound1[$index1], $compound2[$index2])
                && self::compoundPartsAreSuperselector(
                    \array_slice($compound1, 0, $index1),
                    \array_slice($compound2, 0, $index2),
                    $parents
                )
                && self::compoundPartsAreSuperselector(
                    \array_slice($compound1, $index1 + 1),
                    \array_slice($compound2, $index2 + 1),
                    $parents
                );
        }

        if ($index1 !== null || $index2 !== null) {
            return false;
        }

        // Every selector of compound1 must have a matching selector in compound2.
        foreach ($compound1 as $simple1) {
            if ($simple1->kind === SimpleSelector::PSEUDO && $simple1->selector !== null) {
                if (! self::selectorPseudoIsSuperselector($simple1, $compound2, $parents)) {
                    return false;
                }

                continue;
            }

            $found = false;

            foreach ($compound2 as $simple2) {
                if (self::simpleIsSuperselector($simple1, $simple2)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param SimpleSelector[] $compound1
     * @param SimpleSelector[] $compound2
     * @param array<mixed>          $parents
     *
     * @return bool
     */
    private static function compoundPartsAreSuperselector(array $compound1, array $compound2, array $parents)
    {
        if ($compound1 === []) {
            return true;
        }

        if ($compound2 === []) {
            $compound2 = [new SimpleSelector(SimpleSelector::UNIVERSAL, '*', '*')];
        }

        return self::compoundIsSuperselector($compound1, $compound2, $parents);
    }

    /**
     * Returns the index of the first pseudo-element of a compound selector.
     *
     * @param SimpleSelector[] $compound
     *
     * @return int|null
     */
    private static function findPseudoElement(array $compound)
    {
        foreach ($compound as $i => $simple) {
            if ($simple->isElement()) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Whether a simple selector matches all the elements another one does.
     *
     * @param SimpleSelector $simple1
     * @param SimpleSelector $simple2
     *
     * @return bool
     */
    public static function simpleIsSuperselector(SimpleSelector $simple1, SimpleSelector $simple2)
    {
        if ($simple1->equals($simple2)) {
            return true;
        }

        if ($simple1->kind === SimpleSelector::PSEUDO && $simple1->selector !== null) {
            if ($simple1->isElement()) {
                // `::slotted(a, b)` matches everything `::slotted(a)` does
                return $simple2->isElement() && $simple1->normalizedName() === 'slotted'
                    && $simple2->name === $simple1->name && $simple2->selector !== null
                    && self::listIsSuperselector($simple1->selector, $simple2->selector);
            }

            if (! $simple2->isElement()) {
                // the pseudo-classes taking selectors are compared with what they contain
                return self::compoundIsSuperselector([$simple1], [$simple2]);
            }

            return false;
        }

        if ($simple1->kind === SimpleSelector::TYPE) {
            if (
                $simple2->kind === SimpleSelector::TYPE && $simple1->name === $simple2->name
                && ($simple1->namespace === '*' || $simple1->namespace === $simple2->namespace)
            ) {
                return true;
            }
        } elseif ($simple1->kind === SimpleSelector::UNIVERSAL) {
            if ($simple1->namespace === '*') {
                return true;
            }

            if ($simple2->kind === SimpleSelector::TYPE || $simple2->kind === SimpleSelector::UNIVERSAL) {
                return $simple1->namespace === $simple2->namespace;
            }

            if ($simple1->namespace === null) {
                return true;
            }
        }

        // Some selector pseudo-classes can match normal selectors.
        if (
            $simple2->kind === SimpleSelector::PSEUDO && $simple2->isClass && $simple2->selector !== null
            && isset(self::SUBSELECTOR_PSEUDOS[$simple2->normalizedName()])
        ) {
            foreach ($simple2->selector as $complex) {
                if ($complex[1] === []) {
                    return false;
                }

                $last = end($complex[1]);
                $found = false;

                foreach ($last[0] as $simple) {
                    if (self::simpleIsSuperselector($simple1, $simple)) {
                        $found = true;
                        break;
                    }
                }

                if (! $found) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param SimpleSelector   $pseudo1
     * @param SimpleSelector[] $compound2
     * @param array<mixed>            $parents
     *
     * @return bool
     */
    private static function selectorPseudoIsSuperselector(SimpleSelector $pseudo1, array $compound2, array $parents)
    {
        $selector1 = $pseudo1->selector;
        assert($selector1 !== null);

        switch ($pseudo1->normalizedName()) {
            case 'is':
            case 'matches':
            case 'any':
            case 'where':
                foreach (self::selectorPseudoArgs($compound2, $pseudo1->name, true) as $selector2) {
                    if (self::listIsSuperselector($selector1, $selector2)) {
                        return true;
                    }
                }

                $components2 = $parents;
                $components2[] = [$compound2, []];

                foreach ($selector1 as $complex1) {
                    if ($complex1[0] === [] && self::componentsAreSuperselector($complex1[1], $components2)) {
                        return true;
                    }
                }

                return false;

            case 'has':
            case 'host':
            case 'host-context':
                foreach (self::selectorPseudoArgs($compound2, $pseudo1->name, true) as $selector2) {
                    if (self::listIsSuperselector($selector1, $selector2)) {
                        return true;
                    }
                }

                return false;

            case 'slotted':
                foreach (self::selectorPseudoArgs($compound2, $pseudo1->name, false) as $selector2) {
                    if (self::listIsSuperselector($selector1, $selector2)) {
                        return true;
                    }
                }

                return false;

            case 'not':
                foreach ($selector1 as $complex) {
                    $found = false;

                    foreach ($compound2 as $simple2) {
                        if ($simple2->kind === SimpleSelector::TYPE || $simple2->kind === SimpleSelector::ID) {
                            $last = end($complex[1]);

                            if ($last !== false) {
                                foreach ($last[0] as $simple1) {
                                    if ($simple1->kind === $simple2->kind && ! $simple1->equals($simple2)) {
                                        $found = true;
                                        break 2;
                                    }
                                }
                            }
                        } elseif (
                            $simple2->kind === SimpleSelector::PSEUDO && $simple2->name === $pseudo1->name
                            && $simple2->selector !== null
                            && self::listIsSuperselector($simple2->selector, [$complex])
                        ) {
                            $found = true;
                            break;
                        }
                    }

                    if (! $found) {
                        return false;
                    }
                }

                return true;

            case 'current':
                foreach (self::selectorPseudoArgs($compound2, $pseudo1->name, true) as $selector2) {
                    if (SelectorParser::serialize($selector1) === SelectorParser::serialize($selector2)) {
                        return true;
                    }
                }

                return false;

            case 'nth-child':
            case 'nth-last-child':
                foreach ($compound2 as $pseudo2) {
                    if (
                        $pseudo2->kind === SimpleSelector::PSEUDO && $pseudo2->name === $pseudo1->name
                        && $pseudo2->argument === $pseudo1->argument && $pseudo2->selector !== null
                        && self::listIsSuperselector($selector1, $pseudo2->selector)
                    ) {
                        return true;
                    }
                }

                return false;

            default:
                return false;
        }
    }

    /**
     * Returns the selector arguments of the pseudo selectors of a compound
     * selector having a given name.
     *
     * @param SimpleSelector[] $compound
     * @param string           $name
     * @param bool             $isClass
     *
     * @return array<mixed>
     */
    private static function selectorPseudoArgs(array $compound, $name, $isClass)
    {
        $selectors = [];

        foreach ($compound as $simple) {
            if (
                $simple->kind === SimpleSelector::PSEUDO && $simple->isClass === $isClass
                && $simple->name === $name && $simple->selector !== null
            ) {
                $selectors[] = $simple->selector;
            }
        }

        return $selectors;
    }

    /**
     * @param SimpleSelector[] $compound
     * @param SimpleSelector   $simple
     *
     * @return bool
     */
    public static function compoundContains(array $compound, SimpleSelector $simple)
    {
        foreach ($compound as $other) {
            if ($simple->equals($other)) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // unification
    // ---------------------------------------------------------------------

    /**
     * Whether a selector list contains the parent selector `&`.
     *
     * @param array<mixed> $list
     * @param bool         $withSuffix whether only `&` with a suffix (`&-a`) counts
     *
     * @return bool
     */
    public static function containsParentSelector(array $list, $withSuffix = false)
    {
        foreach ($list as $complex) {
            foreach ($complex[1] as $component) {
                foreach ($component[0] as $simple) {
                    if ($simple->kind === SimpleSelector::PARENT && (! $withSuffix || $simple->name !== '')) {
                        return true;
                    }

                    if (
                        $simple->selector !== null
                        && self::containsParentSelector($simple->selector, $withSuffix)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Returns a selector list in which the parent selectors of a list are
     * replaced by a parent selector list, the way a nested rule is resolved.
     *
     * @param array<mixed> $list
     * @param array<mixed> $parent
     * @param bool         $implicitParent whether the selectors without parent selector are nested
     *                                     in the parent
     *
     * @return array<mixed>
     *
     * @throws \InvalidArgumentException when the parent cannot be used in the selector
     */
    public static function resolveParentSelectors(array $list, array $parent, $implicitParent = true)
    {
        $groups = [];

        foreach ($list as $complex) {
            if (! self::containsParentSelector([$complex])) {
                if (! $implicitParent) {
                    $groups[] = [$complex];
                    continue;
                }

                $group = [];

                foreach ($parent as $parentComplex) {
                    $group[] = self::concatenate($parentComplex, $complex);
                }

                $groups[] = $group;
                continue;
            }

            $newComplexes = [];

            foreach ($complex[1] as $component) {
                $resolved = self::resolveParentInCompound($component, $parent);

                if ($resolved === null) {
                    if (! $newComplexes) {
                        $newComplexes[] = [$complex[0], [$component]];
                    } else {
                        foreach ($newComplexes as $i => $newComplex) {
                            $newComplexes[$i][1][] = $component;
                        }
                    }
                } elseif (! $newComplexes) {
                    foreach ($resolved as $resolvedComplex) {
                        if ($complex[0]) {
                            $resolvedComplex[0] = $resolvedComplex[0]
                                ? array_merge($complex[0], $resolvedComplex[0])
                                : $complex[0];
                        }

                        $newComplexes[] = $resolvedComplex;
                    }
                } else {
                    $previousComplexes = $newComplexes;
                    $newComplexes = [];

                    foreach ($previousComplexes as $newComplex) {
                        foreach ($resolved as $resolvedComplex) {
                            $newComplexes[] = self::concatenate($newComplex, $resolvedComplex);
                        }
                    }
                }
            }

            $groups[] = $newComplexes;
        }

        // the first selector of each group, then the second ones...
        $result = [];

        for ($i = 0, $added = true; $added; $i++) {
            $added = false;

            foreach ($groups as $group) {
                if (isset($group[$i])) {
                    $result[] = $group[$i];
                    $added = true;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<mixed> $component a compound selector and its combinators
     * @param array<mixed> $parent
     *
     * @return list<array<mixed>>|null null when the compound selector has no parent selector
     */
    private static function resolveParentInCompound(array $component, array $parent)
    {
        $simples = $component[0];
        $containsSelectorPseudo = false;

        foreach ($simples as $simple) {
            if ($simple->selector !== null && self::containsParentSelector($simple->selector)) {
                $containsSelectorPseudo = true;
            }
        }

        if (! $containsSelectorPseudo && $simples[0]->kind !== SimpleSelector::PARENT) {
            return null;
        }

        $resolvedSimples = $simples;

        if ($containsSelectorPseudo) {
            foreach ($resolvedSimples as $i => $simple) {
                if ($simple->selector !== null && self::containsParentSelector($simple->selector)) {
                    $resolvedSimples[$i] = $simple->withSelector(
                        self::resolveParentSelectors($simple->selector, $parent, false)
                    );
                }
            }
        }

        $parentSelector = $simples[0];

        if ($parentSelector->kind !== SimpleSelector::PARENT) {
            return [[[], [[$resolvedSimples, $component[1]]]]];
        }

        if (\count($simples) === 1 && $parentSelector->name === '') {
            // the parent, followed by the combinators of the component
            $result = [];

            foreach ($parent as $complex) {
                if ($component[1]) {
                    if (! $complex[1]) {
                        $complex[0] = array_merge($complex[0], $component[1]);
                    } else {
                        $last = \count($complex[1]) - 1;
                        $complex[1][$last][1] = array_merge($complex[1][$last][1], $component[1]);
                    }
                }

                $result[] = $complex;
            }

            return $result;
        }

        $result = [];

        foreach ($parent as $complex) {
            $components = $complex[1];
            $lastComponent = array_pop($components);

            if ($lastComponent === null || $lastComponent[1]) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Selector "%s" can\'t be used as a parent in a compound selector.',
                        SelectorParser::serializeComplex($complex)
                    )
                );
            }

            $lastSimples = $lastComponent[0];

            if ($parentSelector->name !== '') {
                $lastSimple = array_pop($lastSimples);
                assert($lastSimple !== null);
                $lastSimples[] = self::addSuffix($lastSimple, $parentSelector->name);
            }

            foreach (\array_slice($resolvedSimples, 1) as $simple) {
                $lastSimples[] = $simple;
            }

            $components[] = [$lastSimples, $component[1]];
            $complex[1] = $components;
            $result[] = $complex;
        }

        return $result;
    }

    /**
     * @param SimpleSelector $simple
     * @param string         $suffix
     *
     * @return SimpleSelector
     */
    private static function addSuffix(SimpleSelector $simple, $suffix)
    {
        switch ($simple->kind) {
            case SimpleSelector::TYPE:
            case SimpleSelector::CLASS_NAME:
            case SimpleSelector::ID:
            case SimpleSelector::PLACEHOLDER:
                return $simple->withName($simple->name . $suffix);

            case SimpleSelector::PSEUDO:
                if ($simple->argument === null && $simple->selector === null) {
                    return $simple->withName($simple->name . $suffix);
                }
                break;
        }

        throw new \InvalidArgumentException(sprintf('Invalid parent selector "%s"', $simple));
    }

    /**
     * Whether a complex selector is invalid CSS that Sass still accepts: it
     * has leading or trailing combinators, or several combinators in a row.
     *
     * @param array<mixed> $complex
     * @param bool         $includeLeadingCombinator whether a single leading combinator makes it bogus
     *
     * @return bool
     */
    public static function isBogus(array $complex, $includeLeadingCombinator = true)
    {
        if (! $complex[1]) {
            return (bool) $complex[0];
        }

        if (\count($complex[0]) > ($includeLeadingCombinator ? 0 : 1)) {
            return true;
        }

        $last = $complex[1][\count($complex[1]) - 1];

        if ($last[1]) {
            return true;
        }

        foreach ($complex[1] as $component) {
            if (\count($component[1]) > 1) {
                return true;
            }

            foreach ($component[0] as $simple) {
                if ($simple->selector === null) {
                    continue;
                }

                // CSS allows leading combinators in `:has()`
                $includeLeading = $simple->normalizedName() !== 'has';

                foreach ($simple->selector as $inner) {
                    if (self::isBogus($inner, $includeLeading)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether a complex selector is not written in the CSS: it contains a
     * placeholder, or it is bogus.
     *
     * @param array<mixed> $complex
     *
     * @return bool
     */
    public static function isInvisible(array $complex)
    {
        foreach ($complex[1] as $component) {
            foreach ($component[0] as $simple) {
                if (self::simpleIsInvisible($simple)) {
                    return true;
                }
            }
        }

        return self::isBogus($complex, false);
    }

    /**
     * @param SimpleSelector $simple
     *
     * @return bool
     */
    public static function simpleIsInvisible(SimpleSelector $simple)
    {
        if ($simple->kind === SimpleSelector::PLACEHOLDER) {
            return true;
        }

        if ($simple->selector === null) {
            return false;
        }

        if ($simple->normalizedName() === 'not') {
            // `:not(%a)` matches everything: it is the bogus selectors which make it invisible
            foreach ($simple->selector as $inner) {
                if (self::isBogus($inner)) {
                    return true;
                }
            }

            return false;
        }

        foreach ($simple->selector as $inner) {
            if (! self::isInvisible($inner)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a complex selector cannot match anything and cannot be made
     * meaningful by being extended: it has several leading combinators, or
     * several combinators in a row.
     *
     * @param array<mixed> $complex
     *
     * @return bool
     */
    public static function isUseless(array $complex)
    {
        if (\count($complex[0]) > 1) {
            return true;
        }

        foreach ($complex[1] as $component) {
            if (\count($component[1]) > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the selector list matching the elements matched by both lists,
     * or null if no element can be matched by both.
     *
     * @param array<mixed> $list1
     * @param array<mixed> $list2
     *
     * @return array<mixed>|null
     */
    public static function unifyLists(array $list1, array $list2)
    {
        $contents = [];

        foreach ($list1 as $complex1) {
            foreach ($list2 as $complex2) {
                $unified = self::unifyComplex([$complex1, $complex2]);

                if ($unified !== null) {
                    foreach ($unified as $complex) {
                        $contents[] = $complex;
                    }
                }
            }
        }

        return $contents === [] ? null : $contents;
    }

    /**
     * Returns the complex selectors matching the elements matched by all the
     * given complex selectors, or null if there cannot be any.
     *
     * @param array<mixed> $complexes
     *
     * @return array<mixed>|null
     */
    public static function unifyComplex(array $complexes)
    {
        $complexes = array_values($complexes);

        if (\count($complexes) === 1) {
            return $complexes;
        }

        $unifiedBase = null;
        $leadingCombinator = null;
        $trailingCombinator = null;

        foreach ($complexes as $complex) {
            if (self::isUseless($complex) || $complex[1] === []) {
                return null;
            }

            if (\count($complex[1]) === 1 && $complex[0] !== []) {
                $newLeadingCombinator = $complex[0][0];

                if ($leadingCombinator !== null && $leadingCombinator !== $newLeadingCombinator) {
                    return null;
                }

                $leadingCombinator = $newLeadingCombinator;
            }

            $base = end($complex[1]);

            if ($base[1] !== []) {
                $newTrailingCombinator = $base[1][0];

                if ($trailingCombinator !== null && $trailingCombinator !== $newTrailingCombinator) {
                    return null;
                }

                $trailingCombinator = $newTrailingCombinator;
            }

            if ($unifiedBase === null) {
                $unifiedBase = $base[0];
            } else {
                $unifiedBase = self::unifyCompound($unifiedBase, $base[0]);

                if ($unifiedBase === null) {
                    return null;
                }
            }
        }

        $withoutBases = [];
        $lineBreak = false;

        foreach ($complexes as $complex) {
            $lineBreak = $lineBreak || ! empty($complex[2]);

            if (\count($complex[1]) > 1) {
                array_pop($complex[1]);
                $withoutBases[] = $complex;
            }
        }

        $base = [
            $leadingCombinator === null ? [] : [$leadingCombinator],
            [[$unifiedBase, $trailingCombinator === null ? [] : [$trailingCombinator]]],
        ];

        if ($lineBreak) {
            $base[2] = true;
        }

        if ($withoutBases === []) {
            return self::weave([$base]);
        }

        $last = array_pop($withoutBases);
        $withoutBases[] = self::concatenate($last, $base);

        return self::weave($withoutBases);
    }

    /**
     * Returns the complex selector made of a complex selector followed by another.
     *
     * @param array<mixed> $complex
     * @param array<mixed> $child
     *
     * @return array<mixed>
     */
    public static function concatenate(array $complex, array $child)
    {
        if ($child[0] === []) {
            $result = [$complex[0], array_merge($complex[1], $child[1])];
        } elseif ($complex[1] === []) {
            $result = [array_merge($complex[0], $child[0]), $child[1]];
        } else {
            // the leading combinators of the child follow the last component
            $components = $complex[1];
            $last = array_pop($components);
            $last[1] = array_merge($last[1], $child[0]);
            $components[] = $last;

            $result = [$complex[0], array_merge($components, $child[1])];
        }

        // written on a line of its own when one of them is
        if (! empty($complex[2]) || ! empty($child[2])) {
            $result[2] = true;
        }

        return $result;
    }

    /**
     * Returns the compound selector matching the elements matched by both
     * compound selectors, or null if there cannot be any.
     *
     * @param SimpleSelector[] $compound1
     * @param SimpleSelector[] $compound2
     *
     * @return SimpleSelector[]|null
     */
    public static function unifyCompound(array $compound1, array $compound2)
    {
        $result = $compound1;
        $pseudoResult = [];
        $pseudoElementFound = false;

        foreach ($compound2 as $simple) {
            // All pseudo-classes are unified separately after a pseudo-element to
            // preserve their relative order with the pseudo-element.
            if ($pseudoElementFound && $simple->kind === SimpleSelector::PSEUDO) {
                $pseudoResult = self::unifySimple($simple, $pseudoResult);

                if ($pseudoResult === null) {
                    return null;
                }
            } else {
                $pseudoElementFound = $pseudoElementFound || $simple->isElement();
                $result = self::unifySimple($simple, $result);

                if ($result === null) {
                    return null;
                }
            }
        }

        return array_merge($result, $pseudoResult);
    }

    /**
     * Adds a simple selector to a compound selector. Returns null when no
     * element can match both.
     *
     * @param SimpleSelector   $simple
     * @param SimpleSelector[] $compound
     *
     * @return SimpleSelector[]|null
     */
    public static function unifySimple(SimpleSelector $simple, array $compound)
    {
        $compound = array_values($compound);

        switch ($simple->kind) {
            case SimpleSelector::TYPE:
                if (isset($compound[0]) && ($compound[0]->kind === SimpleSelector::UNIVERSAL || $compound[0]->kind === SimpleSelector::TYPE)) {
                    $unified = self::unifyUniversalAndElement($simple, $compound[0]);

                    if ($unified === null) {
                        return null;
                    }

                    $compound[0] = $unified;

                    return $compound;
                }

                array_unshift($compound, $simple);

                return $compound;

            case SimpleSelector::UNIVERSAL:
                if (isset($compound[0]) && ($compound[0]->kind === SimpleSelector::UNIVERSAL || $compound[0]->kind === SimpleSelector::TYPE)) {
                    $unified = self::unifyUniversalAndElement($simple, $compound[0]);

                    if ($unified === null) {
                        return null;
                    }

                    $compound[0] = $unified;

                    return $compound;
                }

                if (\count($compound) === 1 && self::isHost($compound[0])) {
                    return null;
                }

                if ($simple->namespace !== null && $simple->namespace !== '*') {
                    array_unshift($compound, $simple);

                    return $compound;
                }

                return $compound !== [] ? $compound : [$simple];

            case SimpleSelector::ID:
                // A compound selector can only have one id.
                foreach ($compound as $other) {
                    if ($other->kind === SimpleSelector::ID && ! $other->equals($simple)) {
                        return null;
                    }
                }
                break;

            case SimpleSelector::PSEUDO:
                if (self::isHost($simple)) {
                    // `:host` only goes with other `:host` selectors, and with
                    // pseudo-classes taking selectors
                    foreach ($compound as $other) {
                        if ($other->kind !== SimpleSelector::PSEUDO || (! self::isHost($other) && $other->selector === null)) {
                            return null;
                        }
                    }
                } elseif (
                    \count($compound) === 1
                    && ($compound[0]->kind === SimpleSelector::UNIVERSAL || self::isHost($compound[0]))
                ) {
                    return self::unifySimple($compound[0], [$simple]);
                }

                if (self::compoundContains($compound, $simple)) {
                    return $compound;
                }

                $result = [];
                $addedThis = false;

                foreach ($compound as $other) {
                    if ($other->isElement()) {
                        // A compound selector can only have one pseudo-element.
                        if ($simple->isElement()) {
                            return null;
                        }

                        // Pseudo-classes come before the pseudo-element.
                        if (! $addedThis) {
                            $result[] = $simple;
                            $addedThis = true;
                        }
                    }

                    $result[] = $other;
                }

                if (! $addedThis) {
                    $result[] = $simple;
                }

                return $result;
        }

        if (\count($compound) === 1 && ($compound[0]->kind === SimpleSelector::UNIVERSAL || self::isHost($compound[0]))) {
            return self::unifySimple($compound[0], [$simple]);
        }

        if (self::compoundContains($compound, $simple)) {
            return $compound;
        }

        $result = [];
        $addedThis = false;

        foreach ($compound as $other) {
            // Pseudo selectors always come last.
            if (! $addedThis && $other->kind === SimpleSelector::PSEUDO) {
                $result[] = $simple;
                $addedThis = true;
            }

            $result[] = $other;
        }

        if (! $addedThis) {
            $result[] = $simple;
        }

        return $result;
    }

    /**
     * Whether a selector is `:host` or `:host-context`, which select the element
     * hosting a shadow tree.
     *
     * @param SimpleSelector $simple
     *
     * @return bool
     */
    private static function isHost(SimpleSelector $simple)
    {
        return $simple->kind === SimpleSelector::PSEUDO && $simple->isClass
            && ($simple->name === 'host' || $simple->name === 'host-context');
    }

    /**
     * @param SimpleSelector $selector1
     * @param SimpleSelector $selector2
     *
     * @return SimpleSelector|null
     */
    private static function unifyUniversalAndElement(SimpleSelector $selector1, SimpleSelector $selector2)
    {
        $namespace1 = $selector1->namespace;
        $name1 = $selector1->kind === SimpleSelector::TYPE ? $selector1->name : null;
        $namespace2 = $selector2->namespace;
        $name2 = $selector2->kind === SimpleSelector::TYPE ? $selector2->name : null;

        if ($namespace1 === $namespace2 || $namespace2 === '*') {
            $namespace = $namespace1;
        } elseif ($namespace1 === '*') {
            $namespace = $namespace2;
        } else {
            return null;
        }

        if ($name1 === $name2 || $name2 === null) {
            $name = $name1;
        } elseif ($name1 === null) {
            $name = $name2;
        } else {
            return null;
        }

        return $name === null
            ? new SimpleSelector(SimpleSelector::UNIVERSAL, '*', $namespace)
            : new SimpleSelector(SimpleSelector::TYPE, $name, $namespace);
    }

    /**
     * Expands "parenthesized selectors" in complexes.
     *
     * That is, if we have `.A .B {@extend .C}` and `.D .C {...}`, this conceptually
     * expands into `.D .C, .D (.A .B)`, and this function translates
     * `.D (.A .B)` into `.D .A .B, .A .D .B`. For thoroughness, `.A.D .B` would
     * also be required, but including merged selectors results in exponential
     * output for very little gain.
     *
     * @param array<mixed> $complexes
     * @param bool         $forceLineBreak whether the results are written on a line of their own
     *
     * @return array<mixed>
     */
    public static function weave(array $complexes, $forceLineBreak = false)
    {
        $complexes = array_values($complexes);

        if (\count($complexes) === 1) {
            if ($forceLineBreak) {
                $complexes[0][2] = true;
            }

            return $complexes;
        }

        $prefixes = [$complexes[0]];

        for ($i = 1; $i < \count($complexes); $i++) {
            $complex = $complexes[$i];

            if (\count($complex[1]) === 1) {
                foreach ($prefixes as $k => $prefix) {
                    $prefixes[$k] = self::concatenate($prefix, $complex);
                }

                continue;
            }

            if ($complex[1] === []) {
                // a selector of combinators only (`> { @extend .a }`): there is no
                // compound selector to put after the parents
                return [];
            }

            $newPrefixes = [];

            foreach ($prefixes as $prefix) {
                $parentPrefixes = self::weaveParents($prefix, $complex);

                if ($parentPrefixes === null) {
                    continue;
                }

                $target = end($complex[1]);

                foreach ($parentPrefixes as $parentPrefix) {
                    $parentPrefix[1][] = $target;
                    $newPrefixes[] = $parentPrefix;
                }
            }

            $prefixes = $newPrefixes;
        }

        if ($forceLineBreak) {
            foreach ($prefixes as $k => $prefix) {
                $prefixes[$k][2] = true;
            }
        }

        return $prefixes;
    }

    /**
     * Interweaves the parents of a selector with the ones of another so that the
     * result matches the elements matched by both, in every possible order.
     *
     * @param array<mixed> $prefix the parents of a selector
     * @param array<mixed> $base   a selector whose last component is not a parent
     *
     * @return array<mixed>|null
     */
    private static function weaveParents(array $prefix, array $base)
    {
        $leadingCombinators = self::mergeLeadingCombinators($prefix[0], $base[0]);
        $lineBreak = ! empty($prefix[2]) || ! empty($base[2]);

        if ($leadingCombinators === null) {
            return null;
        }

        // Queues of only the parent selectors: the prefix only contains parents, but
        // the base has a target which must not be woven in.
        $queue1 = array_values($prefix[1]);
        $queue2 = array_values($base[1]);
        array_pop($queue2);

        $trailingCombinators = self::mergeTrailingCombinators($queue1, $queue2);

        if ($trailingCombinators === null) {
            return null;
        }

        // Make sure the selectors which have to be at the root are.
        $rootish1 = self::firstIfRootish($queue1);
        $rootish2 = self::firstIfRootish($queue2);

        if ($rootish1 !== null && $rootish2 !== null) {
            $rootish = self::unifyCompound($rootish1[0], $rootish2[0]);

            if ($rootish === null) {
                return null;
            }

            array_unshift($queue1, [$rootish, $rootish1[1]]);
            array_unshift($queue2, [$rootish, $rootish2[1]]);
        } elseif ($rootish1 !== null || $rootish2 !== null) {
            // If there is only one rootish selector, it should only appear in the first
            // position of the result, which is ensured by adding it to both queues.
            $rootish = $rootish1 !== null ? $rootish1 : $rootish2;
            array_unshift($queue1, $rootish);
            array_unshift($queue2, $rootish);
        }

        $groups1 = self::groupSelectors($queue1);
        $groups2 = self::groupSelectors($queue2);

        $lcs = self::longestCommonSubsequence($groups2, $groups1, function ($group1, $group2) {
            if (SelectorParser::serializeComponents($group1) === SelectorParser::serializeComponents($group2)) {
                return $group1;
            }

            if (self::componentsAreParentSuperselector($group1, $group2)) {
                return $group2;
            }

            if (self::componentsAreParentSuperselector($group2, $group1)) {
                return $group1;
            }

            if (! self::mustUnify($group1, $group2)) {
                return null;
            }

            $unified = self::unifyComplex([[[], $group1], [[], $group2]]);

            if ($unified === null || \count($unified) > 1) {
                return null;
            }

            return $unified[0][1];
        });

        $choices = [];

        foreach ($lcs as $group) {
            $chunks = self::chunks($groups1, $groups2, function ($sequence) use ($group) {
                return self::componentsAreParentSuperselector($sequence[0], $group);
            });

            $choice = [];

            foreach ($chunks as $chunk) {
                $choice[] = $chunk === [] ? [] : array_merge(...$chunk);
            }

            $choices[] = $choice;
            $choices[] = [$group];

            array_shift($groups1);
            array_shift($groups2);
        }

        $chunks = self::chunks($groups1, $groups2, function ($sequence) {
            return $sequence === [];
        });

        $choice = [];

        foreach ($chunks as $chunk) {
            $choice[] = $chunk === [] ? [] : array_merge(...$chunk);
        }

        $choices[] = $choice;

        foreach ($trailingCombinators as $trailing) {
            $choices[] = $trailing;
        }

        $nonEmptyChoices = [];

        foreach ($choices as $choice) {
            if ($choice !== []) {
                $nonEmptyChoices[] = $choice;
            }
        }

        $result = [];

        foreach (self::paths($nonEmptyChoices) as $path) {
            $result[] = $lineBreak
                ? [$leadingCombinators, $path === [] ? [] : array_merge(...$path), true]
                : [$leadingCombinators, $path === [] ? [] : array_merge(...$path)];
        }

        return $result;
    }

    /**
     * If the first component of the queue has a selector which has to be at the
     * root of the document (like `:root`), removes and returns it.
     *
     * @param array<mixed> $queue
     *
     * @return array<mixed>|null
     */
    private static function firstIfRootish(array &$queue)
    {
        if ($queue === []) {
            return null;
        }

        foreach ($queue[0][0] as $simple) {
            if (
                $simple->kind === SimpleSelector::PSEUDO && $simple->isClass
                && \in_array($simple->normalizedName(), ['root', 'scope', 'host', 'host-context'], true)
            ) {
                return array_shift($queue);
            }
        }

        return null;
    }

    /**
     * Returns the leading combinators of the selector combining two selectors,
     * or null if they cannot be combined.
     *
     * @param string[] $combinators1
     * @param string[] $combinators2
     *
     * @return string[]|null
     */
    private static function mergeLeadingCombinators(array $combinators1, array $combinators2)
    {
        if (\count($combinators1) > 1 || \count($combinators2) > 1) {
            return null;
        }

        if ($combinators1 === []) {
            return $combinators2;
        }

        if ($combinators2 === []) {
            return $combinators1;
        }

        return $combinators1 === $combinators2 ? $combinators1 : null;
    }

    /**
     * Extracts the components followed by combinators at the end of two lists
     * of components, and merges them into choices of components.
     *
     * @param array<mixed> $components1
     * @param array<mixed> $components2
     * @param array<mixed>   $result
     *
     * @return array<mixed>|null
     */
    private static function mergeTrailingCombinators(array &$components1, array &$components2, array $result = [])
    {
        $combinators1 = $components1 === [] ? [] : end($components1)[1];
        $combinators2 = $components2 === [] ? [] : end($components2)[1];

        if ($combinators1 === [] && $combinators2 === []) {
            return $result;
        }

        if (\count($combinators1) > 1 || \count($combinators2) > 1) {
            return null;
        }

        // This code looks complicated, but it is just a bunch of special cases for
        // the interactions between the different combinators.
        $combinator1 = isset($combinators1[0]) ? $combinators1[0] : null;
        $combinator2 = isset($combinators2[0]) ? $combinators2[0] : null;

        if ($combinator1 !== null && $combinator2 !== null) {
            $component1 = array_pop($components1);
            $component2 = array_pop($components2);

            if ($combinator1 === '~' && $combinator2 === '~') {
                if (self::compoundIsSuperselector($component1[0], $component2[0])) {
                    array_unshift($result, [[$component2]]);
                } elseif (self::compoundIsSuperselector($component2[0], $component1[0])) {
                    array_unshift($result, [[$component1]]);
                } else {
                    $choices = [[$component1, $component2], [$component2, $component1]];
                    $unified = self::unifyCompound($component1[0], $component2[0]);

                    if ($unified !== null) {
                        $choices[] = [[$unified, ['~']]];
                    }

                    array_unshift($result, $choices);
                }
            } elseif (
                ($combinator1 === '~' && $combinator2 === '+')
                || ($combinator1 === '+' && $combinator2 === '~')
            ) {
                $followingSibling = $combinator1 === '~' ? $component1 : $component2;
                $nextSibling = $combinator1 === '~' ? $component2 : $component1;

                if (self::compoundIsSuperselector($followingSibling[0], $nextSibling[0])) {
                    array_unshift($result, [[$nextSibling]]);
                } else {
                    $choices = [[$followingSibling, $nextSibling]];
                    $unified = self::unifyCompound($followingSibling[0], $nextSibling[0]);

                    if ($unified !== null) {
                        $choices[] = [[$unified, ['+']]];
                    }

                    array_unshift($result, $choices);
                }
            } elseif ($combinator1 === '>' && ($combinator2 === '+' || $combinator2 === '~')) {
                array_unshift($result, [[$component2]]);
                $components1[] = $component1;
            } elseif ($combinator2 === '>' && ($combinator1 === '+' || $combinator1 === '~')) {
                array_unshift($result, [[$component1]]);
                $components2[] = $component2;
            } elseif ($combinator1 === $combinator2) {
                $unified = self::unifyCompound($component1[0], $component2[0]);

                if ($unified === null) {
                    return null;
                }

                array_unshift($result, [[[$unified, [$combinator1]]]]);
            } else {
                return null;
            }

            return self::mergeTrailingCombinators($components1, $components2, $result);
        }

        if ($combinator1 !== null) {
            if (
                $combinator1 === '>' && $components2 !== []
                && self::compoundIsSuperselector(end($components2)[0], end($components1)[0])
            ) {
                array_pop($components2);
            }

            array_unshift($result, [[array_pop($components1)]]);

            return self::mergeTrailingCombinators($components1, $components2, $result);
        }

        if (
            $combinator2 === '>' && $components1 !== []
            && self::compoundIsSuperselector(end($components1)[0], end($components2)[0])
        ) {
            array_pop($components1);
        }

        array_unshift($result, [[array_pop($components2)]]);

        return self::mergeTrailingCombinators($components1, $components2, $result);
    }

    /**
     * Whether two lists of components have to be unified to produce a valid
     * combined selector: they have an id or a pseudo-element in common.
     *
     * @param array<mixed> $complex1
     * @param array<mixed> $complex2
     *
     * @return bool
     */
    private static function mustUnify(array $complex1, array $complex2)
    {
        $uniqueSelectors = [];

        foreach ($complex1 as $component) {
            foreach ($component[0] as $simple) {
                if (self::isUnique($simple)) {
                    $uniqueSelectors[$simple->key()] = true;
                }
            }
        }

        if ($uniqueSelectors === []) {
            return false;
        }

        foreach ($complex2 as $component) {
            foreach ($component[0] as $simple) {
                if (self::isUnique($simple) && isset($uniqueSelectors[$simple->key()])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param SimpleSelector $simple
     *
     * @return bool
     */
    private static function isUnique(SimpleSelector $simple)
    {
        return $simple->kind === SimpleSelector::ID || $simple->isElement();
    }

    /**
     * Returns all the orderings of the initial subsequences of two queues, up
     * to the point where the callback says a queue is done.
     *
     * @param array<mixed>    $queue1
     * @param array<mixed>    $queue2
     * @param callable $done
     *
     * @return array<mixed>
     */
    private static function chunks(array &$queue1, array &$queue2, callable $done)
    {
        $chunk1 = [];

        while ($queue1 !== [] && ! $done($queue1)) {
            $chunk1[] = array_shift($queue1);
        }

        $chunk2 = [];

        while ($queue2 !== [] && ! $done($queue2)) {
            $chunk2[] = array_shift($queue2);
        }

        if ($chunk1 === [] && $chunk2 === []) {
            return [];
        }

        if ($chunk1 === []) {
            return [$chunk2];
        }

        if ($chunk2 === []) {
            return [$chunk1];
        }

        return [array_merge($chunk1, $chunk2), array_merge($chunk2, $chunk1)];
    }

    /**
     * Returns all the ways of picking one option of each choice.
     *
     * `[[1, 2], [3, 4], [5]]` gives `[[1, 3, 5], [2, 3, 5], [1, 4, 5], [2, 4, 5]]`.
     *
     * @param array<mixed> $choices
     *
     * @return array<mixed>
     */
    public static function paths(array $choices)
    {
        $paths = [[]];

        foreach ($choices as $choice) {
            $newPaths = [];

            foreach ($choice as $option) {
                foreach ($paths as $path) {
                    $path[] = $option;
                    $newPaths[] = $path;
                }
            }

            $paths = $newPaths;
        }

        return $paths;
    }

    /**
     * Groups the components of a complex selector so that the ones connected by
     * combinators stay together.
     *
     * `(A B > C D + E ~ G)` gives `[(A) (B > C) (D + E ~ G)]`.
     *
     * @param array<mixed> $components
     *
     * @return array<mixed>
     */
    private static function groupSelectors(array $components)
    {
        $groups = [];
        $group = [];

        foreach ($components as $component) {
            $group[] = $component;

            if ($component[1] === []) {
                $groups[] = $group;
                $group = [];
            }
        }

        if ($group !== []) {
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * @param array<mixed>         $list1
     * @param array<mixed>         $list2
     * @param callable|null $select returns the element standing for two elements which
     *                              are considered equal, or null when they are not
     *
     * @return array<mixed>
     */
    private static function longestCommonSubsequence(array $list1, array $list2, $select = null)
    {
        if ($select === null) {
            $select = function ($element1, $element2) {
                return $element1 === $element2 ? $element1 : null;
            };
        }

        $list1 = array_values($list1);
        $list2 = array_values($list2);
        $count1 = \count($list1);
        $count2 = \count($list2);

        $lengths = array_fill(0, $count1 + 1, array_fill(0, $count2 + 1, 0));
        $selections = [];

        for ($i = 0; $i < $count1; $i++) {
            for ($j = 0; $j < $count2; $j++) {
                $selection = $select($list1[$i], $list2[$j]);
                $selections[$i][$j] = $selection;
                $lengths[$i + 1][$j + 1] = $selection === null
                    ? max($lengths[$i + 1][$j], $lengths[$i][$j + 1])
                    : $lengths[$i][$j] + 1;
            }
        }

        $result = [];
        $i = $count1 - 1;
        $j = $count2 - 1;

        while ($i >= 0 && $j >= 0) {
            if ($selections[$i][$j] !== null) {
                array_unshift($result, $selections[$i][$j]);
                $i--;
                $j--;
            } elseif ($lengths[$i + 1][$j] > $lengths[$i][$j + 1]) {
                $j--;
            } else {
                $i--;
            }
        }

        return $result;
    }

    // ---------------------------------------------------------------------
    // specificity
    // ---------------------------------------------------------------------

    /**
     * Returns the minimum and the maximum specificity of a complex selector.
     *
     * @param array<mixed> $complex
     *
     * @return array{0: int, 1: int}
     */
    public static function complexSpecificity(array $complex)
    {
        $min = 0;
        $max = 0;

        foreach ($complex[1] as $component) {
            list($compoundMin, $compoundMax) = self::compoundSpecificity($component[0]);
            $min += $compoundMin;
            $max += $compoundMax;
        }

        return [$min, $max];
    }

    /**
     * @param SimpleSelector[] $compound
     *
     * @return array{0: int, 1: int}
     */
    public static function compoundSpecificity(array $compound)
    {
        $min = 0;
        $max = 0;

        foreach ($compound as $simple) {
            list($simpleMin, $simpleMax) = self::simpleSpecificity($simple);
            $min += $simpleMin;
            $max += $simpleMax;
        }

        return [$min, $max];
    }

    /**
     * @param SimpleSelector $simple
     *
     * @return array{0: int, 1: int}
     */
    public static function simpleSpecificity(SimpleSelector $simple)
    {
        switch ($simple->kind) {
            case SimpleSelector::UNIVERSAL:
                return [0, 0];

            case SimpleSelector::TYPE:
                return [1, 1];

            case SimpleSelector::ID:
                return [1000000, 1000000];

            case SimpleSelector::PSEUDO:
                if ($simple->isElement()) {
                    return [1, 1];
                }

                if ($simple->selector === null) {
                    return [1000, 1000];
                }

                if ($simple->normalizedName() === 'not') {
                    $min = 0;
                    $max = 0;

                    foreach ($simple->selector as $complex) {
                        list($complexMin, $complexMax) = self::complexSpecificity($complex);
                        $min = max($min, $complexMin);
                        $max = max($max, $complexMax);
                    }

                    return [$min, $max];
                }

                // This is higher than any selector's specificity can actually be.
                $min = 1000000000;
                $max = 0;

                foreach ($simple->selector as $complex) {
                    list($complexMin, $complexMax) = self::complexSpecificity($complex);
                    $min = min($min, $complexMin);
                    $max = max($max, $complexMax);
                }

                return [$min, $max];

            default:
                return [1000, 1000];
        }
    }
}
