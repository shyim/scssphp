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

namespace Shyim\ScssPhp\Compiler\Builtin;

use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Selector\SelectorExtender;
use Shyim\ScssPhp\Selector\SelectorFunctions;
use Shyim\ScssPhp\Selector\SelectorParser;
use Shyim\ScssPhp\Selector\SimpleSelector;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about selectors: the global ones and the ones of `sass:selector`.
 *
 * A part of the compiler: the functions are methods of it, named after
 * the function (`map-get()` is `libMapGet()`), next to the list of their
 * parameters.
 *
 * @internal
 *
 * @phpstan-import-type SelectorList from \Shyim\ScssPhp\Type
 * @phpstan-import-type CompoundSelector from \Shyim\ScssPhp\Type
 */
trait SelectorBuiltins
{
    /**
     * Preprocess selector args
     *
     * @param array       $arg
     * @param string|null $varname
     * @param bool        $allowParent
     *
     * @return array
     *
     * @phpstan-param array<mixed> $arg
     * @phpstan-return SelectorList
     */
    private function getSelectorArg($arg, $varname = null, $allowParent = false)
    {
        static $parser = null;

        if (\is_null($parser)) {
            $parser = $this->parserFactory(__METHOD__);
        }

        if (! $this->checkSelectorArgType($arg)) {
            $var_value = $this->valueToText($arg);
            throw SassScriptException::forArgument("$var_value is not a valid selector: it must be a string,\na list of strings, or a list of lists of strings.", $varname);
        }


        if ($arg[0] === Type::T_STRING) {
            $arg[1] = '';
        }
        $arg = $this->compileValue($arg);

        $parsedSelector = [];

        if ($parser->parseSelector($arg, $parsedSelector, true)) {
            $selector = $this->evalSelectors($parsedSelector);
            $gluedSelector = $this->extendRules->glueFunctionSelectors($selector);

            if (! $allowParent) {
                foreach ($gluedSelector as $selector) {
                    foreach ($selector as $s) {
                        if (in_array(static::$selfSelector, $s)) {
                            throw SassScriptException::forArgument("Parent selectors aren't allowed here.", $varname);
                        }
                    }
                }
            }

            return $gluedSelector;
        }

        throw SassScriptException::forArgument("expected more input, invalid selector.", $varname);
    }

    /**
     * Check variable type for getSelectorArg() function
     * @param array $arg
     * @param int $maxDepth
     * @return bool
     *
     * @phpstan-param array<mixed> $arg
     */
    private function checkSelectorArgType($arg, $maxDepth = 2)
    {
        if ($arg[0] === Type::T_LIST && $maxDepth > 0) {
            foreach ($arg[2] as $elt) {
                if (! $this->checkSelectorArgType($elt, $maxDepth - 1)) {
                    return false;
                }
            }
            return true;
        }
        if (!in_array($arg[0], [Type::T_STRING, Type::T_KEYWORD])) {
            return false;
        }
        return true;
    }

    /**
     * Parses the selector passed to a selector function.
     *
     * @param array<mixed>|Number $arg
     * @param string|null         $varname     null for the selectors which have no name in the messages
     * @param bool                $allowParent whether the selector may contain the parent selector
     *
     * @return array<mixed> a list of complex selectors, see {@see SelectorParser}
     *
     * @throws SassScriptException
     */
    private function parseSelectorArgument($arg, $varname, $allowParent = false)
    {
        // the selector can be written as a string, as a list of strings, or as a
        // comma-separated list of strings and of space-separated lists of strings
        $toText = function ($value, $allowLists = true) use (&$toText) {
            if ($value instanceof Number) {
                return null;
            }

            if ($value[0] === Type::T_STRING) {
                return $this->compileStringContent($value);
            }

            if ($value[0] === Type::T_KEYWORD) {
                return $this->compileValue($value);
            }

            if ($value[0] !== Type::T_LIST || ! $value[2] || $value[1] === '/') {
                return null;
            }

            $isCommaSeparated = $value[1] === ',';
            $parts = [];

            foreach ($value[2] as $item) {
                $isSpaceList = ! $item instanceof Number && $item[0] === Type::T_LIST && $item[1] !== ','
                    && $item[1] !== '/';

                if ($isSpaceList && ! ($isCommaSeparated && $allowLists)) {
                    return null;
                }

                $text = ! $item instanceof Number && $item[0] === Type::T_LIST && ! $isSpaceList
                    ? null
                    : $toText($item, false);

                if ($text === null) {
                    return null;
                }

                $parts[] = $text;
            }

            return implode($isCommaSeparated ? ', ' : ' ', $parts);
        };

        $text = $toText($arg);

        if ($text === null) {
            $value = $this->valueToText($arg);

            throw SassScriptException::forArgument("$value is not a valid selector: it must be a string,\na list of strings, or a list of lists of strings.", $varname);
        }

        $list = SelectorParser::parse($text);

        if ($list === null) {
            throw SassScriptException::forArgument(SelectorParser::$error ?? 'expected selector.', $varname);
        }

        if ($this->sassVersion === SassVersion::V2) {
            foreach ($list as $complex) {
                if ($this->isUselessSelector($complex)) {
                    throw SassScriptException::forArgument('expected selector.', $varname);
                }
            }
        }

        foreach (SelectorParser::$adjacentCompounds as $pair) {
            if ($this->sassVersion === SassVersion::V2) {
                throw SassScriptException::forArgument(
                    "Adjacent compound selectors must be separated by whitespace.\n\n"
                    . $pair[0] . ' ' . $pair[1] . "\n\n"
                    . 'More info: https://sass-lang.com/d/adjacent-compounds',
                    $varname
                );
            }

            $this->warnWithTrace(
                'Adjacent compound selectors must be separated by whitespace. '
                . "This will be an error in Dart Sass 2.0.0. Suggestion:\n\n"
                . $pair[0] . ' ' . $pair[1] . "\n\n"
                . 'More info: https://sass-lang.com/d/adjacent-compounds',
                'adjacent-compounds',
                $this->getCallSpan()
            );
        }

        foreach ($list as $complex) {
            foreach ($complex[1] as $component) {
                foreach ($component[0] as $i => $simple) {
                    if ($simple->kind !== SimpleSelector::PARENT) {
                        continue;
                    }

                    if (! $allowParent) {
                        throw SassScriptException::forArgument("Parent selectors aren't allowed here.", $varname);
                    }

                    if ($i > 0) {
                        throw SassScriptException::forArgument(
                            '"&" may only used at the beginning of a compound selector.',
                            $varname
                        );
                    }
                }
            }
        }

        if (! $allowParent && SelectorFunctions::containsParentSelector($list)) {
            throw SassScriptException::forArgument("Parent selectors aren't allowed here.", $varname);
        }

        return $list;
    }

    /**
     * Returns a selector as a Sass value: a comma-separated list of
     * space-separated lists of unquoted strings.
     *
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function selectorListToValue(array $list)
    {
        $value = [Type::T_LIST, ',', []];

        foreach ($list as $complex) {
            $components = [];

            foreach ($complex[0] as $combinator) {
                $components[] = [Type::T_STRING, '', [$combinator]];
            }

            foreach ($complex[1] as $component) {
                $components[] = [Type::T_STRING, '', [implode('', $component[0])]];

                foreach ($component[1] as $combinator) {
                    $components[] = [Type::T_STRING, '', [$combinator]];
                }
            }

            $value[2][] = [Type::T_LIST, ' ', $components];
        }

        return $value;
    }

    /** @var list<string> */
    private static $libIsSuperselector = ['super', 'sub'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libIsSuperselector($args)
    {
        list($super, $sub) = $args;

        $super = $this->parseSelectorArgument($super, 'super');
        $sub = $this->parseSelectorArgument($sub, 'sub');
        $this->checkSelectorArgument($super, 'super');
        $this->checkSelectorArgument($sub, 'sub');

        return $this->toBool(SelectorFunctions::listIsSuperselector($super, $sub));
    }

    /**
     * @internal
     *
     * Test a $super selector again $sub
     *
     * @param array $super
     * @param array $sub
     *
     * @return bool
     *
     * @phpstan-param SelectorList $super
     * @phpstan-param SelectorList $sub
     */
    public function isSuperSelector($super, $sub)
    {
        // one and only one selector for each arg
        if (! $super) {
            throw $this->error('Invalid super selector for isSuperSelector()');
        }

        if (! $sub) {
            throw $this->error('Invalid sub selector for isSuperSelector()');
        }

        if (count($sub) > 1) {
            foreach ($sub as $s) {
                if (! $this->isSuperSelector($super, [$s])) {
                    return false;
                }
            }
            return true;
        }

        if (count($super) > 1) {
            foreach ($super as $s) {
                if ($this->isSuperSelector([$s], $sub)) {
                    return true;
                }
            }
            return false;
        }

        $super = reset($super);
        $sub = reset($sub);

        $i = 0;
        $nextMustMatch = false;

        foreach ($super as $node) {
            $compound = '';

            array_walk_recursive(
                $node,
                function ($value, $key) use (&$compound) {
                    $compound .= $value;
                }
            );

            if ($this->isImmediateRelationshipCombinator($compound)) {
                if ($node !== $sub[$i]) {
                    return false;
                }

                $nextMustMatch = true;
                $i++;
            } else {
                while ($i < \count($sub) && ! $this->isSuperPart($node, $sub[$i])) {
                    if ($nextMustMatch) {
                        return false;
                    }

                    $i++;
                }

                if ($i >= \count($sub)) {
                    return false;
                }

                $nextMustMatch = false;
                $i++;
            }
        }

        return true;
    }

    /**
     * Test a part of super selector again a part of sub selector
     *
     * @param array $superParts
     * @param array $subParts
     *
     * @return bool
     *
     * @phpstan-param CompoundSelector $superParts
     * @phpstan-param CompoundSelector $subParts
     */
    private function isSuperPart($superParts, $subParts)
    {
        $i = 0;

        foreach ($superParts as $superPart) {
            while ($i < \count($subParts) && $subParts[$i] !== $superPart) {
                $i++;
            }

            if ($i >= \count($subParts)) {
                return false;
            }

            $i++;
        }

        return true;
    }

    /** @var list<string> */
    private static $libSelectorAppend = ['selector...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorAppend($args)
    {
        // get the selector... list
        $args = reset($args);
        $args = $args[2];

        if (\count($args) < 1) {
            throw new SassScriptException('$selectors: At least one selector must be passed.');
        }

        $result = null;

        foreach ($args as $arg) {
            $child = $this->parseSelectorArgument($arg, null);

            if ($result === null) {
                $result = $child;
                continue;
            }

            $parent = $result;
            $withParent = [];

            foreach ($child as $complex) {
                $first = isset($complex[1][0]) ? $complex[1][0][0] : [];
                $firstSimple = isset($first[0]) ? $first[0] : null;

                if (
                    $complex[0] || $firstSimple === null || $firstSimple->kind === SimpleSelector::UNIVERSAL
                    || ($firstSimple->kind === SimpleSelector::TYPE && $firstSimple->namespace !== null)
                ) {
                    throw new SassScriptException(sprintf(
                        "Can't append %s to %s.",
                        SelectorParser::serializeComplex($complex),
                        SelectorParser::serialize($parent)
                    ));
                }

                if ($firstSimple->kind === SimpleSelector::TYPE) {
                    // `&` followed by the name of the element as its suffix
                    $first[0] = new SimpleSelector(SimpleSelector::PARENT, $firstSimple->name);
                } else {
                    array_unshift($first, new SimpleSelector(SimpleSelector::PARENT, ''));
                }

                $complex[1][0][0] = $first;
                $withParent[] = $complex;
            }

            try {
                $result = SelectorFunctions::resolveParentSelectors($withParent, $parent);
            } catch (\InvalidArgumentException $e) {
                throw new SassScriptException($e->getMessage());
            }
        }

        assert($result !== null);

        return $this->selectorListToValue($result);
    }

    /** @var list<list<string>> */
    private static $libSelectorExtend = [
        ['selector', 'extendee', 'extender'],
        ['selectors', 'extendee', 'extender']
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorExtend($args)
    {
        list($selectors, $extendee, $extender) = $args;

        $selectors = $this->parseSelectorArgument($selectors, 'selector');
        $extendee  = $this->parseSelectorArgument($extendee, 'extendee');
        $extender  = $this->parseSelectorArgument($extender, 'extender');
        $this->checkSelectorArgument($selectors, 'selector', true);
        $this->checkSelectorArgument($extendee, 'extendee');
        $this->checkSelectorArgument($extender, 'extender');

        try {
            $extended = SelectorExtender::extendOrReplace($selectors, $extender, $extendee, false, $this->sassVersion);
        } catch (\InvalidArgumentException $e) {
            throw new SassScriptException($e->getMessage());
        }

        return $this->selectorListToValue($extended);
    }

    /** @var list<list<string>> */
    private static $libSelectorReplace = [
        ['selector', 'original', 'replacement'],
        ['selectors', 'original', 'replacement']
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorReplace($args)
    {
        list($selectors, $original, $replacement) = $args;

        $selectors   = $this->parseSelectorArgument($selectors, 'selector');
        $original    = $this->parseSelectorArgument($original, 'original');
        $replacement = $this->parseSelectorArgument($replacement, 'replacement');
        $this->checkSelectorArgument($selectors, 'selector', true);
        $this->checkSelectorArgument($original, 'original');
        $this->checkSelectorArgument($replacement, 'replacement');

        try {
            $replaced = SelectorExtender::extendOrReplace($selectors, $replacement, $original, true, $this->sassVersion);
        } catch (\InvalidArgumentException $e) {
            throw new SassScriptException($e->getMessage());
        }

        return $this->selectorListToValue($replaced);
    }

    /** @var list<string> */
    private static $libSelectorNest = ['selector...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorNest($args)
    {
        // get the selector... list
        $args = reset($args);
        $args = $args[2];

        if (\count($args) < 1) {
            throw new SassScriptException('$selectors: At least one selector must be passed.');
        }

        $result = null;

        foreach ($args as $arg) {
            $child = $this->parseSelectorArgument($arg, null, true);

            if ($result === null) {
                // the first selector has no parent: `&` stays as written
                if (SelectorFunctions::containsParentSelector($child, true)) {
                    throw new SassScriptException(
                        'A top-level selector may not contain a parent selector with a suffix.'
                    );
                }

                $result = $child;
                continue;
            }

            try {
                $result = SelectorFunctions::resolveParentSelectors($child, $result);
                if ($this->sassVersion === SassVersion::V2) {
                    foreach ($result as $complex) {
                        $this->assertValidNesting($complex);
                    }
                }
            } catch (\InvalidArgumentException $e) {
                throw new SassScriptException($e->getMessage());
            }
        }

        assert($result !== null);

        return $this->selectorListToValue($result);
    }

    /** @var list<list<string>> */
    private static $libSelectorParse = [
        ['selectors'],
        ['selector']
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorParse($args)
    {
        return $this->selectorListToValue($this->parseSelectorArgument(reset($args), 'selector'));
    }

    /** @var list<string> */
    private static $libSelectorUnify = ['selectors1', 'selectors2'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSelectorUnify($args)
    {
        list($selectors1, $selectors2) = $args;

        $selectors1 = $this->parseSelectorArgument($selectors1, 'selector1');
        $selectors2 = $this->parseSelectorArgument($selectors2, 'selector2');
        $this->checkSelectorArgument($selectors1, 'selector1', true);
        $this->checkSelectorArgument($selectors2, 'selector2', true);

        $unified = SelectorFunctions::unifyLists($selectors1, $selectors2);

        return $unified === null ? static::$null : $this->selectorListToValue($unified);
    }

    /** @var list<string> */
    private static $libSimpleSelectors = ['selector'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number|null
     */
    private function libSimpleSelectors($args)
    {
        $selector = reset($args);
        $selector = $this->getSelectorArg($selector, 'selector');

        // remove selectors list layer, keeping the first one
        $selector = reset($selector) ?: [];

        // remove parts list layer, keeping the first part
        $part = reset($selector) ?: [];

        $listParts = [];

        foreach ($part as $p) {
            $listParts[] = [Type::T_STRING, '', [$p]];
        }

        return [Type::T_LIST, ',', $listParts];
    }
}
