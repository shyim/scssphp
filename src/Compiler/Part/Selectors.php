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
use Shyim\ScssPhp\Exception\ParserException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Selector\SelectorFunctions;
use Shyim\ScssPhp\Selector\SelectorParser;
use Shyim\ScssPhp\Type;

/**
 * The selectors of the rules: their evaluation, the resolution of the parent selector, what they are written like.
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 * @phpstan-import-type ComplexSelector from \Shyim\ScssPhp\Type
 * @phpstan-import-type CompoundSelector from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassList from \Shyim\ScssPhp\Type
 */
trait Selectors
{
    /**
     * Whether selectors hold nothing to evaluate: no interpolation
     *
     * @param array<mixed> $selectors
     *
     * @return bool
     */
    private static function selectorsAreWrittenAsTheyAre(array $selectors)
    {
        foreach ($selectors as $selector) {
            if (! \is_array($selector)) {
                return false;
            }

            foreach ($selector as $compound) {
                if (! \is_array($compound)) {
                    return false;
                }

                foreach ($compound as $part) {
                    if (\is_array($part) && $part !== [Type::T_SELF] && ! self::isStringWithoutInterpolation($part)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Whether a part of a selector is a string holding nothing to evaluate: the
     * value of an attribute selector
     *
     * @param array<mixed> $part
     *
     * @return bool
     */
    private static function isStringWithoutInterpolation(array $part)
    {
        if (! isset($part[0]) || $part[0] !== Type::T_STRING || ! isset($part[2]) || ! \is_array($part[2])) {
            return false;
        }

        foreach ($part[2] as $item) {
            if (! \is_string($item) && ! (\is_array($item) && self::isStringWithoutInterpolation($item))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate selectors
     *
     * @param array                 $selectors
     * @param array<int, true>|null $lineBreaks the selectors which are written on a line of their
     *                                          own, by their position: the ones of the result afterwards
     *
     * @return array
     *
     * @phpstan-param SelectorList $selectors
     * @phpstan-return SelectorList
     */
    private function evalSelectors($selectors, &$lineBreaks = null)
    {
        $this->shouldEvaluate = false;

        $evaluatedSelectors = [];
        foreach ($selectors as $selector) {
            $evaluatedSelectors[] = $this->evalSelector($selector);
        }
        $selectors = $evaluatedSelectors;

        // after evaluating interpolates, we might need a second pass
        if ($this->shouldEvaluate) {
            $selectors = $this->replaceSelfSelector($selectors, '&');

            if ($lineBreaks === null) {
                $buffer = $this->collapseSelectors($selectors);
            } else {
                // the line breaks between the selectors are the ones of the text
                $buffer = '';

                foreach ($selectors as $index => $selector) {
                    $buffer .= ($index === 0 ? '' : (isset($lineBreaks[$index]) ? ",\n" : ', '))
                        . $this->collapseSelectors([$selector]);
                }
            }

            if (isset($this->parsedSelectors[$buffer])) {
                // the same text gives the same selectors
                list($selectors, $lineBreaks) = $this->parsedSelectors[$buffer];

                return $selectors;
            }

            if ($this->selectorParser === null) {
                $this->selectorParser = $this->parserFactory(__METHOD__);
            }

            try {
                $isValid = $this->selectorParser->parseSelector($buffer, $newSelectors, true, $newLineBreaks);
            } catch (ParserException $e) {
                throw $this->error($e->getMessage());
            }

            if ($isValid) {
                $selectors = array_map([$this, 'evalSelector'], $newSelectors);
                $lineBreaks = $newLineBreaks;

                if (\count($this->parsedSelectors) < 5000) {
                    $this->parsedSelectors[$buffer] = [$selectors, $lineBreaks];
                }
            }
        }

        return $selectors;
    }

    /**
     * Evaluate selector
     *
     * @param array $selector
     *
     * @return array
     *
     * @phpstan-impure
     * @phpstan-param ComplexSelector $selector
     * @phpstan-return ComplexSelector
     */
    private function evalSelector($selector)
    {
        $parts = [];

        foreach ($selector as $key => $part) {
            $parts[$key] = $this->evalSelectorPart($part);
        }

        // an interpolation which gives nothing is not a part of the selector
        foreach ($parts as $part) {
            if ($part === ['']) {
                return array_values(array_filter($parts, function ($part) {
                    return $part !== [''];
                }));
            }
        }

        return $parts;
    }

    /**
     * Evaluate selector part; replaces all the interpolates, stripping quotes
     *
     * @param array $part
     *
     * @return array
     *
     * @phpstan-impure
     * @phpstan-param CompoundSelector $part
     * @phpstan-return CompoundSelector
     */
    private function evalSelectorPart($part)
    {
        // The parts are evaluated and joined in one pass: see flattenSelectorSingle()
        // for the way they are joined.
        $joined = [];
        $last = -1;
        $lastIsArray = false;

        foreach ($part as $p) {
            if (\is_array($p)) {
                if ($p[0] !== Type::T_INTERPOLATE && $p[0] !== Type::T_STRING) {
                    // the parent selector
                    $joined[] = $p;
                    $last++;
                    $lastIsArray = true;
                    continue;
                }

                if ($p[0] === Type::T_INTERPOLATE) {
                    $inner = $p[1];

                    if ($this->warnsAboutSelectorColors && isset($p['span'])) {
                        $source = $inner;

                        if (
                            ! $source instanceof Number
                            && ! isset(self::FINAL_TYPES[$source[0]])
                            && ! ($source[0] === Type::T_STRING && (\count($source[2]) === 0 || (\count($source[2]) === 1 && \is_string($source[2][0]))))
                        ) {
                            $inner = $this->reduce($source);
                        }

                        $p[1] = $inner;

                        if (
                            ! $inner instanceof Number
                            && ($inner[0] === Type::T_COLOR
                                || ($inner[0] === Type::T_KEYWORD && (! isset(self::$keywordKeyCache[$inner[1]]) || self::$keywordKeyCache[$inner[1]] === false)))
                        ) {
                            $this->warnAboutInterpolatedColor($p, $source);
                        }
                    }

                    if (! $this->inSupportsDeclaration) {
                        if ($inner instanceof Number) {
                            $p = $inner->getSlash() === null ? $inner->output($this) : $this->compileValue($p);
                        } elseif ($inner[0] === Type::T_STRING && \count($inner[2]) === 1 && \is_string($inner[2][0])) {
                            $p = $inner[2][0];
                        } elseif ($inner[0] === Type::T_KEYWORD) {
                            $p = self::$escapedKeywords[$inner[1]] ?? $this->escapeNonPrintableChars($inner[1], true);
                        } else {
                            $p = $this->compileValue($p);
                        }
                    } else {
                        $p = $this->compileValue($p);
                    }
                } else {
                    $p = $this->compileValue($p);
                }

                // force re-evaluation if self char or non standard char
                if (strspn($p, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-') !== \strlen($p)) {
                    $this->shouldEvaluate = true;
                }
            } elseif (! \is_string($p)) {
                $joined[] = $p;
                $last++;
                $lastIsArray = false;
                continue;
            } elseif (isset($p[1]) && ($p[0] === '"' || $p[0] === "'") && $p[-1] === $p[0]) {
                $p = substr($p, 1, -1);
            }

            if ($last < 0 || $lastIsArray || strpbrk($p, '[.:#%') !== false) {
                $joined[] = $p;
                $last++;
                $lastIsArray = false;
            } else {
                $joined[$last] .= $p;
            }
        }

        return $joined;
    }

    /**
     * @internal
     *
     * Collapse selectors
     *
     * @param array $selectors
     *
     * @return string
     *
     * @phpstan-param SelectorList $selectors
     */
    public function collapseSelectors($selectors)
    {
        $parts = [];

        foreach ($selectors as $selector) {
            $output = [];

            foreach ($selector as $node) {
                if (! \is_array($node)) {
                    $output[] = $node;
                    continue;
                }

                $compound = '';

                foreach ($node as $value) {
                    if (\is_array($value)) {
                        // (rare: the parent selector, a value not written yet)
                        array_walk_recursive(
                            $value,
                            function ($item) use (&$compound) {
                                $compound .= $item;
                            }
                        );
                    } else {
                        $compound .= $value;
                    }
                }

                $output[] = $compound;
            }

            $parts[] = implode(' ', $output);
        }

        return implode(', ', $parts);
    }

    /**
     * Collapse selectors
     *
     * @param array $selectors
     *
     * @return array
     *
     * @phpstan-param SelectorList $selectors
     * @phpstan-return SassList
     */
    private function collapseSelectorsAsList($selectors)
    {
        $parts = [];

        foreach ($selectors as $selector) {
            $output = [];
            $glueNext = false;

            foreach ($selector as $node) {
                $compound = '';

                if (!is_array($node)) {
                    $compound .= $node;
                } else {
                    array_walk_recursive(
                        $node,
                        function ($value, $key) use (&$compound) {
                            $compound .= $value;
                        }
                    );
                }

                if ($this->isImmediateRelationshipCombinator($compound)) {
                    if (\count($output)) {
                        $output[\count($output) - 1] .= ' ' . $compound;
                    } else {
                        $output[] = $compound;
                    }

                    $glueNext = true;
                } elseif ($glueNext) {
                    $output[\count($output) - 1] .= ' ' . $compound;
                    $glueNext = false;
                } else {
                    $output[] = $compound;
                }
            }

            foreach ($output as &$o) {
                $o = [Type::T_STRING, '', [$o]];
            }

            $parts[] = [Type::T_LIST, ' ', $output];
        }

        return [Type::T_LIST, ',', $parts];
    }

    /**
     * Parse down the selector and revert [self] to "&" before a reparsing
     *
     * @param array       $selectors
     * @param string|null $replace
     *
     * @return array
     *
     * @phpstan-param array<mixed> $selectors
     * @phpstan-return array<mixed>
     */
    private function replaceSelfSelector($selectors, $replace = null)
    {
        foreach ($selectors as &$part) {
            if (\is_array($part)) {
                if ($part === [Type::T_SELF]) {
                    if (\is_null($replace)) {
                        $replace = $this->reduce([Type::T_SELF]);
                        $replace = $this->compileValue($replace);
                    }
                    $part = $replace;
                } else {
                    $part = $this->replaceSelfSelector($part, $replace);
                }
            }
        }

        return $selectors;
    }

    /**
     * @internal
     *
     * Compile selector to string; self(&) should have been replaced by now
     *
     * @param string|array $selector
     *
     * @return string
     *
     * @phpstan-param string|ComplexSelector $selector
     */
    public function compileSelector($selector)
    {
        if (! \is_array($selector)) {
            return $selector; // media and the like
        }

        if (\count($selector) === 1) {
            $piece = $selector[0];
            $c = \count($piece);

            if ($c === 2 && \is_string($piece[0]) && \is_string($piece[1])) {
                return $piece[0] . $piece[1];
            }

            if ($c === 1 && \is_string($piece[0])) {
                return $piece[0];
            }

            return $this->compileSelectorPart($piece);
        }

        $parts = [];

        foreach ($selector as $piece) {
            $c = \count($piece);

            if ($c === 2 && \is_string($piece[0]) && \is_string($piece[1])) {
                $parts[] = $piece[0] . $piece[1];
            } elseif ($c === 1 && \is_string($piece[0])) {
                $parts[] = $piece[0];
            } else {
                $parts[] = $this->compileSelectorPart($piece);
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Compile selector part
     *
     * @param array $piece
     *
     * @return string
     *
     * @phpstan-param CompoundSelector $piece
     */
    private function compileSelectorPart($piece)
    {
        $text = '';

        foreach ($piece as $p) {
            if (! \is_array($p)) {
                $text .= $p;
            } elseif ($p[0] === Type::T_SELF) {
                $text .= '&';
            } else {
                $text .= $this->compileValue($p);
            }
        }

        return $text;
    }

    /**
     * @internal
     *
     * Is the value a direct relationship combinator?
     *
     * @param string $value
     *
     * @return bool
     */
    public function isImmediateRelationshipCombinator($value)
    {
        return $value === '>' || $value === '+' || $value === '~';
    }

    /**
     * Whether selectors may have combinators where CSS has none: before the
     * first compound selector, after the last one, or next to another one
     *
     * @param array<mixed> $selectors
     *
     * @return bool
     */
    private function selectorsMayBeBogus(array $selectors)
    {
        foreach ($selectors as $selector) {
            if (! \is_array($selector)) {
                continue;
            }

            $wasCombinator = true;

            foreach ($selector as $compound) {
                $isCombinator = \is_array($compound) && \count($compound) === 1
                    && ($compound[0] === '>' || $compound[0] === '+' || $compound[0] === '~');

                if ($isCombinator && $wasCombinator) {
                    return true;
                }

                if (! $isCombinator && \is_array($compound)) {
                    foreach ($compound as $part) {
                        // in the argument of a pseudo-class
                        if (\is_string($part) && strpbrk($part, '>+~') !== false) {
                            return true;
                        }
                    }
                }

                $wasCombinator = $isCombinator;
            }

            if ($wasCombinator) {
                return true;
            }
        }

        return false;
    }

    /**
     * The complex selectors of selectors which are not valid CSS, with where
     * each one is written in the selector of a rule
     *
     * @param array<mixed> $selectors the selectors of the rule, with their parents
     * @param Block|null   $block     the rule
     *
     * @return list<array{array<mixed>, array{int, int, int}|null}>
     */
    private function bogusComplexSelectors(array $selectors, $block)
    {
        $list = SelectorParser::parse($this->collapseSelectors($selectors));

        if ($list === null) {
            return [];
        }

        // where the complex selectors are written
        $spans = [];

        if (
            $block !== null && $block->sourceOffset !== null && $block->sourceBrace !== null
            && isset($this->sourceTexts[$block->sourceIndex])
        ) {
            $text = substr(
                $this->sourceTexts[$block->sourceIndex],
                $block->sourceOffset,
                $block->sourceBrace - $block->sourceOffset
            );
            $offset = $block->sourceOffset;

            foreach (strpbrk($text, '([#"\'') === false ? explode(',', $text) : [$text] as $part) {
                // As in Dart Sass, the complex selector without the whitespace around it.
                $spans[] = [
                    $offset + \strlen($part) - \strlen(ltrim($part)),
                    $offset + \strlen(rtrim($part)),
                    $block->sourceIndex,
                ];
                $offset += \strlen($part) + 1;
            }
        }

        $bogus = [];

        foreach ($list as $i => $complex) {
            if (! SelectorFunctions::isBogus($complex)) {
                continue;
            }

            $span = null;

            if ($spans) {
                $span = \count($list) % \count($spans) === 0 ? $spans[$i % \count($spans)] : $spans[0];
            }

            $bogus[] = [$complex, $span];
        }

        return $bogus;
    }

    /**
     * Nesting can join two otherwise valid combinators, also inside a pseudo-class.
     *
     * @param array<mixed> $complex
     */
    private function assertValidNesting(array $complex): void
    {
        if (SelectorFunctions::isUseless($complex)) {
            throw $this->error('The selector "%s" is invalid CSS.', SelectorParser::serializeComplex($complex));
        }

        foreach ($complex[1] as $component) {
            foreach ($component[0] as $simple) {
                foreach ($simple->selector ?? [] as $inner) {
                    $this->assertValidNesting($inner);
                }
            }
        }
    }

    /**
     * Whether a complex selector matches nothing: several combinators in a
     * row, or a pseudo-class whose argument is not valid
     *
     * @param array<mixed> $complex
     *
     * @return bool
     */
    private function isUselessSelector(array $complex)
    {
        if (SelectorFunctions::isUseless($complex)) {
            return true;
        }

        foreach ($complex[1] as $component) {
            foreach ($component[0] as $simple) {
                if ($simple->selector === null) {
                    continue;
                }

                foreach ($simple->selector as $inner) {
                    if (SelectorFunctions::isBogus($inner, $simple->normalizedName() !== 'has')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @internal
     *
     * Find the final set of selectors
     *
     * @param \Shyim\ScssPhp\Compiler\Environment $env
     * @param \Shyim\ScssPhp\Block                $selfParent
     * @param bool|null                                  $hasSelf    whether the selectors of the rule have a parent
     *                                                               selector, when it is known
     *
     * @return array
     *
     * @phpstan-return SelectorList
     */
    public function multiplySelectors(Environment $env, $selfParent = null, $hasSelf = null)
    {
        $selectors       = [];
        $parentSelectors = [[]];
        // the selectors which are written on a line of their own, by their position
        $lineBreaks = null;
        $parentLineBreaks = null;

        $selfParentSelectors = null;
        $selfParentLineBreaks = null;

        if (! \is_null($selfParent) && $selfParent->selectors) {
            $selfParentLineBreaks = $selfParent->selectorLineBreaks;
            $selfParentSelectors = $this->evalSelectors($selfParent->selectors, $selfParentLineBreaks);
        }

        // The rules the rule is in, from the outermost one: starting after the
        // closest one whose selector was already multiplied by its parents (which
        // it was to be written itself).
        $envs = [];

        for ($ancestor = $env; $ancestor; $ancestor = $ancestor->parent) {
            if (empty($ancestor->selectors)) {
                continue;
            }

            if (
                $selfParentSelectors === null && $ancestor->multipliedSelectors !== null
                && $ancestor->multipliedSelectors[0] === $ancestor->selectors
            ) {
                $selectors = $parentSelectors = $ancestor->multipliedSelectors[1];
                $lineBreaks = $parentLineBreaks = $ancestor->multipliedSelectors[2];
                break;
            }

            $envs[] = $ancestor;
        }

        if ($hasSelf === false && $selfParentSelectors === null && \count($envs) === 1) {
            $ownSelectors = $envs[0]->selectors ?: [];
            $ownLineBreaks = $envs[0]->selectorLineBreaks;

            if ($parentSelectors === [[]]) {
                // a rule which is in no other rule, and has no parent selector to replace
                $envs[0]->multipliedSelectors = [$ownSelectors, $ownSelectors, $ownLineBreaks];
                $this->multipliedLineBreaks = $ownLineBreaks;

                return $ownSelectors;
            }

            // Nested rule with no `&` parent selector: prepend each parent directly
            // without allocating intermediate pair arrays or calling joinSelectors().
            $selectors = [];
            $lineBreaks = null;
            $hasBreaks = $ownLineBreaks !== null || $parentLineBreaks !== null;

            foreach ($parentSelectors as $p => $parent) {
                $parentBreak = $hasBreaks && isset($parentLineBreaks[$p]);

                foreach ($ownSelectors as $index => $selector) {
                    if ($hasBreaks && ($parentBreak || isset($ownLineBreaks[$index]))) {
                        $lineBreaks[\count($selectors)] = true;
                    }

                    $selectors[] = array_merge($parent, $selector);
                }
            }

            $envs[0]->multipliedSelectors = [$ownSelectors, $selectors, $lineBreaks];
            $this->multipliedLineBreaks = $lineBreaks;

            return $selectors;
        }

        while ($env = array_pop($envs)) {
            $selectors = $env->selectors ?: [];
            $ownSelectors = $selectors;
            $lineBreaks = $env->selectorLineBreaks;
            // nothing to track most of the time
            $tracksLineBreaks = $lineBreaks !== null || $parentLineBreaks !== null || $selfParentLineBreaks !== null;

            $pass = 0;

            do {
                $stillHasSelf  = false;
                $prevSelectors = $selectors;
                $prevLineBreaks = $lineBreaks;
                $selectors     = [];
                $lineBreaks    = null;

                // The selectors are not deduplicated: Sass writes them as many times
                // as they are there. The first parent selector of each selector is
                // replaced by each parent in turn, then the next one for each result.
                //
                // A selector is on a line of its own when its parent is, or when it
                // has no parent selector and is itself.
                $pairs = [];

                if ($pass === 0) {
                    $ownBreaks = [];

                    if ($prevLineBreaks !== null) {
                        foreach ($prevLineBreaks as $index => $_) {
                            if (isset($prevSelectors[$index]) && ! $this->selectorHasSelf($prevSelectors[$index])) {
                                $ownBreaks[$index] = true;
                            }
                        }
                    }

                    foreach ($parentSelectors as $p => $parent) {
                        $parentBreak = isset($parentLineBreaks[$p]);

                        foreach ($prevSelectors as $index => $selector) {
                            $pairs[] = [$parent, $selector, $parentBreak || isset($ownBreaks[$index]), $parentBreak];
                        }
                    }
                } else {
                    foreach ($prevSelectors as $index => $selector) {
                        $break = isset($prevLineBreaks[$index]);

                        if (! $this->selectorHasSelf($selector)) {
                            $pairs[] = [null, $selector, $break, $break];
                            continue;
                        }

                        foreach ($parentSelectors as $p => $parent) {
                            $withParent = $break || isset($parentLineBreaks[$p]);
                            $pairs[] = [$parent, $selector, $withParent, $withParent];
                        }
                    }
                }

                foreach ($pairs as list($parent, $selector, $break, $parentBreak)) {
                    if ($parent === null) {
                        if ($break) {
                            $lineBreaks[\count($selectors)] = true;
                        }

                        $selectors[] = $selector;
                    } elseif ($selfParentSelectors) {
                        $seen = [];
                        $hasSelf = $tracksLineBreaks && $this->selectorHasSelf($selector);

                        foreach ($selfParentSelectors as $k => $selfParent) {
                            // if no '&' in the selector, each call will give same result, only add once
                            $s = $this->joinSelectors($parent, $selector, $stillHasSelf, $selfParent);
                            $key = serialize($s);

                            if (! isset($seen[$key])) {
                                $seen[$key] = true;

                                if ($hasSelf ? ($parentBreak && $pass > 0) || isset($selfParentLineBreaks[$k]) : $break) {
                                    $lineBreaks[\count($selectors)] = true;
                                }

                                $selectors[] = $s;
                            }
                        }
                    } else {
                        if ($break) {
                            $lineBreaks[\count($selectors)] = true;
                        }

                        $selectors[] = $this->joinSelectors($parent, $selector, $stillHasSelf);
                    }
                }

                $pass++;
            } while ($stillHasSelf);

            $parentSelectors = $selectors;
            $parentLineBreaks = $lineBreaks;

            if ($selfParentSelectors === null) {
                $env->multipliedSelectors = [$ownSelectors, $selectors, $lineBreaks];
            }
        }

        // case we are just starting a at-root : nothing to multiply but parentSelectors
        if (! $selectors && $selfParentSelectors) {
            $selectors = $selfParentSelectors;
            $lineBreaks = $selfParentLineBreaks;
        }

        $this->multipliedLineBreaks = $lineBreaks;

        return $selectors;
    }

    /**
     * Resolves the parent selectors which are in the arguments of the
     * pseudo-classes of selectors, with the selector engine
     *
     * @param array<mixed> $selectors
     * @param array<mixed> $parentSelectors
     *
     * @return array<mixed>|null null when the engine cannot handle the selectors
     */
    private function resolveNestedParentSelectors(array $selectors, array $parentSelectors)
    {
        $list = SelectorParser::parse($this->collapseSelectors($this->replaceSelfSelector($selectors, '&')));
        $parent = SelectorParser::parse($this->collapseSelectors($parentSelectors));

        if ($list === null || $parent === null) {
            return null;
        }

        try {
            $resolved = SelectorFunctions::resolveParentSelectors($list, $parent);
        } catch (\InvalidArgumentException $e) {
            return null;
        }

        $result = [];

        foreach ($resolved as $complex) {
            $result[] = [[SelectorParser::serializeComplex($complex)]];
        }

        return $result ?: null;
    }

    /**
     * Whether a selector still has a parent selector to replace
     *
     * @param array<mixed> $selector
     *
     * @return bool
     */
    private function selectorHasSelf(array $selector)
    {
        foreach ($selector as $part) {
            foreach ($part as $p) {
                if ($p === static::$selfSelector) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @internal
     *
     * Join selectors; looks for & to replace, or append parent before child
     *
     * @param array $parent
     * @param array $child
     * @param bool  $stillHasSelf
     * @param array $selfParentSelectors

     * @return array
     *
     * @phpstan-param ComplexSelector $parent
     * @phpstan-param ComplexSelector $child
     * @phpstan-param ComplexSelector|null $selfParentSelectors
     * @phpstan-return ComplexSelector
     */
    public function joinSelectors($parent, $child, &$stillHasSelf, $selfParentSelectors = null)
    {
        $setSelf = false;
        $out = [];

        foreach ($child as $part) {
            if ($this->sassVersion === SassVersion::V2 && $setSelf && isset($part[0]) && \in_array($part[0], ['>', '+', '~'], true)) {
                $previous = end($out);
                if (\is_array($previous) && \in_array($previous[0] ?? null, ['>', '+', '~'], true)) {
                    throw $this->error('The selector "%s" is invalid CSS.', $this->collapseSelectors([array_merge($out, [$part])]));
                }
            }

            $newPart = [];

            foreach ($part as $p) {
                // only replace & once and should be recalled to be able to make combinations
                if ($p === static::$selfSelector && $setSelf) {
                    $stillHasSelf = true;
                }

                if ($p === static::$selfSelector && ! $setSelf) {
                    $setSelf = true;

                    if (\is_null($selfParentSelectors)) {
                        $selfParentSelectors = $parent;
                    }

                    if (\count($part) > 1 && $selfParentSelectors) {
                        $last = end($selfParentSelectors);

                        if (\is_array($last) && \count($last) === 1 && \in_array($last[0], ['>', '+', '~'], true)) {
                            // a parent ending with a combinator cannot be the beginning of a compound selector
                            throw $this->error(
                                'Selector "%s" can\'t be used as a parent in a compound selector.',
                                $this->collapseSelectors([$selfParentSelectors])
                            );
                        }
                    }

                    foreach ($selfParentSelectors as $i => $parentPart) {
                        if ($i > 0) {
                            $out[] = $newPart;
                            $newPart = [];
                        }

                        foreach ($parentPart as $pp) {
                            if (\is_array($pp)) {
                                $flatten = [];

                                array_walk_recursive($pp, function ($a) use (&$flatten) {
                                    $flatten[] = $a;
                                });

                                $pp = implode($flatten);
                            }

                            $newPart[] = $pp;
                        }
                    }
                } else {
                    $newPart[] = $p;
                }
            }

            $out[] = $newPart;
        }

        return $setSelf ? $out : array_merge($parent, $child);
    }
}
