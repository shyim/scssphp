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
 * Parses selectors (which do not contain SassScript anymore) into lists of
 * complex selectors, and writes them back.
 *
 * A complex selector is an array of its leading combinators (strings) and of
 * its components, each component being an array of a compound selector (a list
 * of {@see SimpleSelector}) and of the combinators following it:
 *
 *     `> a.b + c` is [['>'], [[[a, .b], ['+']], [[c], []]]]
 *
 * @internal
 */
final class SelectorParser
{
    /**
     * The pseudo-classes taking a selector as argument.
     */
    const SELECTOR_PSEUDO_CLASSES = [
        'not' => true, 'is' => true, 'matches' => true, 'where' => true, 'current' => true,
        'any' => true, 'has' => true, 'host' => true, 'host-context' => true,
    ];

    /**
     * The pseudo-elements taking a selector as argument.
     */
    const SELECTOR_PSEUDO_ELEMENTS = ['slotted' => true];

    /**
     * Whether the last selector which was parsed has an attribute selector
     * which is not valid (it is kept as it is written).
     *
     * @var bool
     */
    public static $invalidAttribute = false;

    /**
     * What is wrong with that attribute selector
     *
     * @var string
     */
    public static $invalidAttributeMessage = 'expected "]".';

    /**
     * The compound selectors of the last selector which was parsed that follow
     * another one without whitespace, as pairs of the two (`[a]b`).
     *
     * @var list<array{string, string}>
     */
    public static $adjacentCompounds = [];

    /**
     * Why the last selector could not be parsed
     *
     * @var string|null
     */
    public static $error;

    // an escape is a code point in hexadecimal, which a space may end, or any other character
    const ESCAPE = '\\\\(?:[0-9a-fA-F]{1,6}[ \t\n]?|.)';

    const IDENTIFIER = '(?:--|-?(?:[a-zA-Z_]|[^\x00-\x7f]|' . self::ESCAPE . '))(?:[a-zA-Z0-9_-]|[^\x00-\x7f]|' . self::ESCAPE . ')*';

    /**
     * @var string
     */
    private $buffer;

    /**
     * @var int
     */
    private $position = 0;

    /**
     * @var int
     */
    private $length;

    /**
     * @param string $selector
     */
    private function __construct($selector)
    {
        $this->buffer = $selector;
        $this->length = \strlen($selector);
    }

    /**
     * Parses a selector list. Returns null when it is not a valid selector.
     *
     * @param string $selector
     *
     * @return array<mixed>|null
     */
    public static function parse($selector)
    {
        self::$invalidAttribute = false;
        self::$adjacentCompounds = [];
        $parser = new SelectorParser(trim($selector));

        self::$error = null;

        try {
            $list = $parser->selectorList();
        } catch (\InvalidArgumentException $e) {
            self::$error = $e->getMessage();

            return null;
        }

        if ($parser->position !== $parser->length) {
            self::$error = 'expected selector.';

            return null;
        }

        return $list;
    }

    /**
     * @param array<mixed> $list
     *
     * @return string
     */
    public static function serialize(array $list)
    {
        $complexes = [];

        foreach ($list as $complex) {
            $complexes[] = self::serializeComplex($complex);
        }

        return implode(', ', $complexes);
    }

    /**
     * @param array<mixed> $complex
     *
     * @return string
     */
    public static function serializeComplex(array $complex)
    {
        $parts = $complex[0];

        foreach ($complex[1] as $component) {
            $parts[] = implode('', $component[0]);

            foreach ($component[1] as $combinator) {
                $parts[] = $combinator;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Serializes the complex selectors of a list the way they are written in
     * the CSS: the selectors which match nothing (placeholders, bogus
     * selectors) are left out.
     *
     * @param array<mixed>          $list
     * @param array<int, true>|null $lineBreaks the selectors of the result which are written on a
     *                                          line of their own, by their position
     *
     * @return list<string>
     */
    public static function serializeVisible(array $list, &$lineBreaks = null)
    {
        $selectors = [];
        $lineBreaks = null;

        foreach ($list as $complex) {
            if (SelectorFunctions::isInvisible($complex)) {
                continue;
            }

            if (! empty($complex[2])) {
                $lineBreaks[\count($selectors)] = true;
            }

            $parts = $complex[0];

            foreach ($complex[1] as $component) {
                $compound = '';

                foreach ($component[0] as $simple) {
                    $compound .= self::serializeVisibleSimple($simple);
                }

                // the parts which were left out match everything
                $parts[] = $compound === '' ? '*' : $compound;

                foreach ($component[1] as $combinator) {
                    $parts[] = $combinator;
                }
            }

            $selectors[] = implode(' ', $parts);
        }

        return $selectors;
    }

    /**
     * @param SimpleSelector $simple
     *
     * @return string
     */
    private static function serializeVisibleSimple(SimpleSelector $simple)
    {
        if ($simple->selector === null) {
            return (string) $simple;
        }

        $visible = [];

        foreach ($simple->selector as $inner) {
            if (! SelectorFunctions::isInvisible($inner)) {
                $visible[] = $inner;
            }
        }

        if (\count($visible) === \count($simple->selector)) {
            return (string) $simple;
        }

        if (! $visible && $simple->normalizedName() === 'not') {
            // `:not(%a)` matches everything
            return '';
        }

        return (string) $simple->withSelector($visible);
    }

    /**
     * @param array<mixed> $components
     *
     * @return string
     */
    public static function serializeComponents(array $components)
    {
        return self::serializeComplex([[], $components]);
    }

    /**
     * @return array<mixed>
     */
    private function selectorList()
    {
        $list = [];

        do {
            $this->whitespace();
            $complex = $this->complexSelector();

            if ($complex[0] === [] && $complex[1] === []) {
                throw new \InvalidArgumentException('expected selector.');
            }

            $list[] = $complex;
            $this->whitespace();
        } while ($this->scanChar(','));

        return $list;
    }

    /**
     * @return array<mixed>
     */
    private function complexSelector()
    {
        $leading = [];
        $components = [];
        $end = -1;

        for (;;) {
            $this->whitespace();

            if ($this->position >= $this->length) {
                break;
            }

            $char = $this->buffer[$this->position];

            if ($char === '>' || $char === '+' || $char === '~') {
                $this->position++;

                if ($components === []) {
                    $leading[] = $char;
                } else {
                    $components[\count($components) - 1][1][] = $char;
                }

                continue;
            }

            if ($char === ',' || $char === ')') {
                break;
            }

            $adjacent = $components !== [] && $this->position === $end
                && $components[\count($components) - 1][1] === [];
            $components[] = [$this->compoundSelector(), []];

            if ($adjacent) {
                self::$adjacentCompounds[] = [
                    self::serializeComponents([$components[\count($components) - 2]]),
                    self::serializeComponents([$components[\count($components) - 1]]),
                ];
            }

            $end = $this->position;
        }

        return [$leading, $components];
    }

    /**
     * @return list<SimpleSelector>
     */
    private function compoundSelector()
    {
        $compound = [];

        while ($this->position < $this->length) {
            $char = $this->buffer[$this->position];

            if (ctype_space($char) || $char === ',' || $char === '>' || $char === '+' || $char === '~' || $char === ')') {
                break;
            }

            if ($compound !== [] && strpos('[.#%:&', $char) === false) {
                // an element name starts another compound selector
                break;
            }

            $compound[] = $this->simpleSelector();
        }

        if ($compound === []) {
            throw new \InvalidArgumentException('expected selector.');
        }

        return $compound;
    }

    /**
     * @return SimpleSelector
     */
    private function simpleSelector()
    {
        $char = $this->buffer[$this->position];

        switch ($char) {
            case '#':
                $this->position++;

                return new SimpleSelector(SimpleSelector::ID, $this->identifier());

            case '.':
                $this->position++;

                return new SimpleSelector(SimpleSelector::CLASS_NAME, $this->identifier());

            case '%':
                $this->position++;

                return new SimpleSelector(SimpleSelector::PLACEHOLDER, $this->identifier());

            case '&':
                $this->position++;
                $suffix = '';

                if (preg_match('/\G(?:[a-zA-Z0-9_-]|[^\x00-\x7f]|\\\\.)+/', $this->buffer, $m, 0, $this->position)) {
                    $suffix = $m[0];
                    $this->position += \strlen($suffix);
                }

                return new SimpleSelector(SimpleSelector::PARENT, $suffix);

            case '[':
                return new SimpleSelector(SimpleSelector::ATTRIBUTE, $this->attribute($this->balanced('[', ']')));

            case ':':
                return $this->pseudoSelector();

            case '*':
                $this->position++;

                if ($this->scanChar('|')) {
                    if ($this->scanChar('*')) {
                        return new SimpleSelector(SimpleSelector::UNIVERSAL, '*', '*');
                    }

                    return new SimpleSelector(SimpleSelector::TYPE, $this->identifier(), '*');
                }

                return new SimpleSelector(SimpleSelector::UNIVERSAL, '*');

            case '|':
                $this->position++;

                if ($this->scanChar('*')) {
                    return new SimpleSelector(SimpleSelector::UNIVERSAL, '*', '');
                }

                return new SimpleSelector(SimpleSelector::TYPE, $this->identifier(), '');
        }

        // percentages are selectors in keyframes
        if (preg_match('/\G[0-9.]+(?:[eE][+-]?[0-9]+)?%/', $this->buffer, $m, 0, $this->position)) {
            $this->position += \strlen($m[0]);

            return new SimpleSelector(SimpleSelector::TYPE, $m[0]);
        }

        $name = $this->identifier(true);

        if (
            isset($this->buffer[$this->position]) && $this->buffer[$this->position] === '|'
            && (! isset($this->buffer[$this->position + 1]) || $this->buffer[$this->position + 1] !== '=')
        ) {
            $this->position++;

            if ($this->scanChar('*')) {
                return new SimpleSelector(SimpleSelector::UNIVERSAL, '*', $name);
            }

            return new SimpleSelector(SimpleSelector::TYPE, $this->identifier(), $name);
        }

        return new SimpleSelector(SimpleSelector::TYPE, $name);
    }

    /**
     * @return SimpleSelector
     */
    private function pseudoSelector()
    {
        $this->position++;
        $element = $this->scanChar(':');
        $name = $this->identifier();

        if (! isset($this->buffer[$this->position]) || $this->buffer[$this->position] !== '(') {
            return SimpleSelector::pseudo($name, $element);
        }

        $pseudo = SimpleSelector::pseudo($name, $element);
        $normalized = $pseudo->normalizedName();

        if ($element ? isset(self::SELECTOR_PSEUDO_ELEMENTS[$normalized]) : isset(self::SELECTOR_PSEUDO_CLASSES[$normalized])) {
            $this->position++;
            $selector = $this->selectorList();
            $this->whitespace();

            if (! $this->scanChar(')')) {
                throw new \InvalidArgumentException('expected ")".');
            }

            return SimpleSelector::pseudo($name, $element, null, $selector);
        }

        $argument = trim(substr($this->balanced('(', ')'), 0));

        if (! $element && ($normalized === 'nth-child' || $normalized === 'nth-last-child')) {
            if (preg_match('/^(.*?)\s+of\s+(.+)$/is', $argument, $m)) {
                $selector = self::parse($m[2]);

                if ($selector === null) {
                    throw new \InvalidArgumentException('expected selector.');
                }

                return SimpleSelector::pseudo($name, $element, preg_replace('/\s+/', '', $m[1]) . ' of', $selector);
            }

            if (preg_match('/^([+-]?\d*)\s*n(?:\s*([+-])\s*(\d+))?$/i', $argument, $m)) {
                // `An+B` is written without spaces
                $argument = $m[1] . 'n' . (isset($m[2], $m[3]) ? $m[2] . $m[3] : '');
            }
        } elseif (strpbrk($argument, "\"'") === false) {
            // anything else is kept as it is written, apart from its spaces
            $argument = (string) preg_replace('/\s+/', ' ', $argument);
        }

        return SimpleSelector::pseudo($name, $element, $argument);
    }

    /**
     * Normalizes the content of an attribute selector: `a="b"i` is written `a=b i`.
     *
     * @param string $text
     *
     * @return string
     */
    private function attribute($text)
    {
        $identifier = self::IDENTIFIER;
        $pattern = '/^\s*((?:(?:' . $identifier . '|\*)?\|(?!=))?' . $identifier . ')\s*'
            . '(?:([~|^$*]?=)\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|' . $identifier . ')'
            . '\s*([a-zA-Z](?![a-zA-Z0-9_-]|[^\x00-\x7f]))?\s*)?$/s';

        if (! preg_match($pattern, $text, $m)) {
            // kept as it is written
            self::$invalidAttribute = true;
            // (a name, then something which is not an operator)
            self::$invalidAttributeMessage = preg_match('/^\s*' . $identifier . '\s+[^\s=~|^$*]/', $text)
                ? 'Expected "]".'
                : 'expected "]".';

            return $text;
        }

        if (! isset($m[2]) || $m[2] === '') {
            return $m[1];
        }

        $value = isset($m[3]) ? $m[3] : '';

        if (
            $value !== '' && ($value[0] === '"' || $value[0] === "'")
            && preg_match('/^-?[a-zA-Z_][a-zA-Z0-9_-]*$/', substr($value, 1, -1))
        ) {
            // a string which is an identifier does not need its quotes
            $value = substr($value, 1, -1);
        }

        return $m[1] . $m[2] . $value . (isset($m[4]) ? ' ' . $m[4] : '');
    }

    /**
     * @param string $open
     * @param string $close
     *
     * @return string
     */
    private function balanced($open, $close)
    {
        $start = ++$this->position;
        $depth = 1;

        while ($this->position < $this->length) {
            $char = $this->buffer[$this->position];

            if ($char === '\\') {
                $this->position += 2;
                continue;
            }

            if ($char === '"' || $char === "'") {
                $this->position++;

                while ($this->position < $this->length && $this->buffer[$this->position] !== $char) {
                    $this->position += $this->buffer[$this->position] === '\\' ? 2 : 1;
                }
            } elseif ($char === $open) {
                $depth++;
            } elseif ($char === $close && --$depth === 0) {
                $text = substr($this->buffer, $start, $this->position - $start);
                $this->position++;

                return $text;
            }

            $this->position++;
        }

        // (the end of the selector comes first)
        throw new \InvalidArgumentException('expected more input.');
    }

    /**
     * @param bool $selector whether the identifier is where a selector starts
     *
     * @return string
     */
    private function identifier($selector = false)
    {
        if (! preg_match('/\G' . self::IDENTIFIER . '/', $this->buffer, $m, 0, $this->position)) {
            throw new \InvalidArgumentException($selector ? 'expected selector.' : 'Expected identifier.');
        }

        $this->position += \strlen($m[0]);

        return $m[0];
    }

    /**
     * @return void
     */
    private function whitespace()
    {
        while ($this->position < $this->length && ctype_space($this->buffer[$this->position])) {
            $this->position++;
        }
    }

    /**
     * @param string $char
     *
     * @return bool
     */
    private function scanChar($char)
    {
        if ($this->position < $this->length && $this->buffer[$this->position] === $char) {
            $this->position++;

            return true;
        }

        return false;
    }
}
