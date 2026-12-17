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

use Shyim\ScssPhp\Exception\SassScriptException;

/**
 * A plain CSS media query, as Dart Sass represents it once the SassScript it
 * contains is evaluated.
 *
 * @internal
 */
final class MediaQuery
{
    /**
     * The modifier (`not` or `only`), if any.
     *
     * @var string|null
     */
    public $modifier;

    /**
     * The media type (`screen`, `print`...), if any.
     *
     * @var string|null
     */
    public $type;

    /**
     * The conditions, each one in parentheses.
     *
     * @var list<string>
     */
    public $conditions;

    /**
     * Whether the conditions are joined with `and` (rather than with `or`).
     *
     * @var bool
     */
    public $conjunction;

    /**
     * @param string|null  $modifier
     * @param string|null  $type
     * @param list<string> $conditions
     * @param bool         $conjunction
     */
    public function __construct($modifier, $type, array $conditions, $conjunction = true)
    {
        $this->modifier = $modifier;
        $this->type = $type;
        $this->conditions = $conditions;
        $this->conjunction = $conjunction;
    }

    /**
     * Parses a list of media queries.
     *
     * @param string $text
     *
     * @return list<MediaQuery>
     *
     * @throws SassScriptException when the text is not a valid list of queries
     */
    public static function parseList($text)
    {
        $queries = [];
        $position = 0;

        do {
            self::whitespace($text, $position);
            $queries[] = self::parseQuery($text, $position);
            self::whitespace($text, $position);
        } while (self::scanChar($text, $position, ','));

        if ($position < \strlen($text)) {
            throw new SassScriptException('expected no more input.');
        }

        return $queries;
    }

    /**
     * Merges two lists of queries: the result matches what both lists match.
     *
     * @param list<MediaQuery> $queries1
     * @param list<MediaQuery> $queries2
     *
     * @return list<MediaQuery>|null null when the result cannot be written as a list of queries
     */
    public static function mergeLists(array $queries1, array $queries2)
    {
        $queries = [];

        foreach ($queries1 as $query1) {
            foreach ($queries2 as $query2) {
                $result = $query1->merge($query2);

                if ($result === false) {
                    // matches nothing
                    continue;
                }

                if ($result === null) {
                    return null;
                }

                $queries[] = $result;
            }
        }

        return $queries;
    }

    /**
     * Whether the query matches all the media types.
     *
     * @return bool
     */
    public function matchesAllTypes()
    {
        return $this->type === null || strtolower($this->type) === 'all';
    }

    /**
     * Merges this query with another one.
     *
     * @param MediaQuery $other
     *
     * @return MediaQuery|false|null false when the result matches nothing, null when it cannot be
     *                               written as a query
     */
    public function merge(MediaQuery $other)
    {
        if (! $this->conjunction || ! $other->conjunction) {
            return null;
        }

        $ourModifier = $this->modifier !== null ? strtolower($this->modifier) : null;
        $ourType = $this->type !== null ? strtolower($this->type) : null;
        $theirModifier = $other->modifier !== null ? strtolower($other->modifier) : null;
        $theirType = $other->type !== null ? strtolower($other->type) : null;

        if ($ourType === null && $theirType === null) {
            return new MediaQuery(null, null, array_merge($this->conditions, $other->conditions));
        }

        if (($ourModifier === 'not') !== ($theirModifier === 'not')) {
            if ($ourType === $theirType) {
                $negativeConditions = $ourModifier === 'not' ? $this->conditions : $other->conditions;
                $positiveConditions = $ourModifier === 'not' ? $other->conditions : $this->conditions;

                // If the negative conditions are a subset of the positive conditions, the
                // query is empty: `not screen and (color)` has no intersection with
                // `screen and (color) and (grid)`. However, `not screen and (color)` does
                // intersect with `screen and (grid)`, as it means `not (screen and
                // (color))` and so it allows a screen with no color but with a grid.
                if (! array_diff($negativeConditions, $positiveConditions)) {
                    return false;
                }

                return null;
            }

            if ($this->matchesAllTypes() || $other->matchesAllTypes()) {
                return null;
            }

            if ($ourModifier === 'not') {
                $modifier = $theirModifier;
                $type = $theirType;
                $conditions = $other->conditions;
            } else {
                $modifier = $ourModifier;
                $type = $ourType;
                $conditions = $this->conditions;
            }
        } elseif ($ourModifier === 'not') {
            // CSS has no way of representing "neither screen nor print".
            if ($ourType !== $theirType) {
                return null;
            }

            $moreConditions = \count($this->conditions) > \count($other->conditions)
                ? $this->conditions
                : $other->conditions;
            $fewerConditions = \count($this->conditions) > \count($other->conditions)
                ? $other->conditions
                : $this->conditions;

            // If one set of conditions is a superset of the other, use those.
            if (array_diff($fewerConditions, $moreConditions)) {
                return null;
            }

            $modifier = $ourModifier;
            $type = $ourType;
            $conditions = $moreConditions;
        } elseif ($this->matchesAllTypes()) {
            $modifier = $theirModifier;
            // Omit the type if either input query did, since that indicates that they
            // are not targeting a browser that requires "all and".
            $type = ($other->matchesAllTypes() && $ourType === null) ? null : $theirType;
            $conditions = array_merge($this->conditions, $other->conditions);
        } elseif ($other->matchesAllTypes()) {
            $modifier = $ourModifier;
            $type = $ourType;
            $conditions = array_merge($this->conditions, $other->conditions);
        } elseif ($ourType !== $theirType) {
            return false;
        } else {
            $modifier = $ourModifier !== null ? $ourModifier : $theirModifier;
            $type = $ourType;
            $conditions = array_merge($this->conditions, $other->conditions);
        }

        return new MediaQuery(
            $modifier === $ourModifier ? $this->modifier : $other->modifier,
            $type === $ourType ? $this->type : $other->type,
            $conditions
        );
    }

    /**
     * @return string
     */
    public function __toString()
    {
        $text = '';

        if ($this->modifier !== null) {
            $text .= $this->modifier . ' ';
        }

        if ($this->type !== null) {
            $text .= $this->type;

            if ($this->conditions) {
                $text .= ' and ';
            }
        }

        if (\count($this->conditions) === 1 && strncmp($this->conditions[0], '(not ', 5) === 0) {
            return $text . 'not ' . substr($this->conditions[0], 5, -1);
        }

        return $text . implode($this->conjunction ? ' and ' : ' or ', $this->conditions);
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return MediaQuery
     */
    private static function parseQuery($text, &$position)
    {
        if (isset($text[$position]) && $text[$position] === '(') {
            $conditions = [self::mediaInParens($text, $position)];
            self::whitespace($text, $position);
            $conjunction = true;

            if (self::scanIdentifier($text, $position, 'and')) {
                self::expectWhitespace($text, $position);
                $conditions = array_merge($conditions, self::mediaLogicSequence($text, $position, 'and'));
            } elseif (self::scanIdentifier($text, $position, 'or')) {
                self::expectWhitespace($text, $position);
                $conjunction = false;
                $conditions = array_merge($conditions, self::mediaLogicSequence($text, $position, 'or'));
            }

            return new MediaQuery(null, null, $conditions, $conjunction);
        }

        $modifier = null;
        $identifier1 = self::identifier($text, $position);

        if (strtolower($identifier1) === 'not') {
            self::expectWhitespace($text, $position);

            if (! self::lookingAtIdentifier($text, $position)) {
                // for example, `@media not (...) {`
                return new MediaQuery(null, null, ['(not ' . self::mediaInParens($text, $position) . ')']);
            }
        }

        self::whitespace($text, $position);

        if (! self::lookingAtIdentifier($text, $position)) {
            // for example, `@media screen {`
            return new MediaQuery(null, $identifier1, []);
        }

        $identifier2 = self::identifier($text, $position);

        if (strtolower($identifier2) === 'and') {
            // for example, `@media screen and ...`
            self::expectWhitespace($text, $position);
            $type = $identifier1;
        } else {
            self::whitespace($text, $position);
            $modifier = $identifier1;
            $type = $identifier2;

            if (! self::scanIdentifier($text, $position, 'and')) {
                // for example, `@media only screen {`
                return new MediaQuery($modifier, $type, []);
            }

            // for example, `@media only screen and ...`
            self::expectWhitespace($text, $position);
        }

        if (self::scanIdentifier($text, $position, 'not')) {
            // for example, `@media screen and not (...) {`
            self::expectWhitespace($text, $position);

            return new MediaQuery($modifier, $type, ['(not ' . self::mediaInParens($text, $position) . ')']);
        }

        return new MediaQuery($modifier, $type, self::mediaLogicSequence($text, $position, 'and'));
    }

    /**
     * @param string $text
     * @param int    $position
     * @param string $operator
     *
     * @return list<string>
     */
    private static function mediaLogicSequence($text, &$position, $operator)
    {
        $result = [];

        for (;;) {
            $result[] = self::mediaInParens($text, $position);
            self::whitespace($text, $position);

            if (! self::scanIdentifier($text, $position, $operator)) {
                return $result;
            }

            self::expectWhitespace($text, $position);
        }
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return string
     */
    private static function mediaInParens($text, &$position)
    {
        if (! self::scanChar($text, $position, '(')) {
            throw new SassScriptException('expected media condition in parentheses.');
        }

        $start = $position;
        $length = \strlen($text);
        $brackets = [];

        while ($position < $length) {
            $char = $text[$position];

            if ($char === '\\') {
                $position += 2;
                continue;
            }

            if ($char === '"' || $char === "'") {
                $position++;

                while ($position < $length && $text[$position] !== $char) {
                    $position += $text[$position] === '\\' ? 2 : 1;
                }

                $position++;
                continue;
            }

            if ($char === '(' || $char === '[' || $char === '{') {
                $brackets[] = $char === '(' ? ')' : ($char === '[' ? ']' : '}');
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                if (! $brackets) {
                    break;
                }

                if (array_pop($brackets) !== $char) {
                    throw new SassScriptException('expected ")".');
                }
            }

            $position++;
        }

        if ($position > $start && $position <= $length && ! $brackets) {
            $content = substr($text, $start, $position - $start);

            if (self::scanChar($text, $position, ')')) {
                return '(' . trim($content) . ')';
            }
        }

        throw new SassScriptException($position === $start ? 'Expected token.' : 'expected ")".');
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return void
     */
    private static function whitespace($text, &$position)
    {
        if (preg_match('/\G(?:\s+|\/\*.*?\*\/)+/s', $text, $m, 0, $position)) {
            $position += \strlen($m[0]);
        }
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return void
     */
    private static function expectWhitespace($text, &$position)
    {
        $start = $position;
        self::whitespace($text, $position);

        if ($position === $start) {
            throw new SassScriptException('Expected whitespace.');
        }
    }

    /**
     * @param string $text
     * @param int    $position
     * @param string $char
     *
     * @return bool
     */
    private static function scanChar($text, &$position, $char)
    {
        if (isset($text[$position]) && $text[$position] === $char) {
            $position++;

            return true;
        }

        return false;
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return bool
     */
    private static function lookingAtIdentifier($text, $position)
    {
        return preg_match('/\G(?:--|-?(?:[a-zA-Z_\\\\]|[^\x00-\x7f]))/', $text, $m, 0, $position) === 1;
    }

    /**
     * @param string $text
     * @param int    $position
     *
     * @return string
     */
    private static function identifier($text, &$position)
    {
        if (
            ! self::lookingAtIdentifier($text, $position)
            || ! preg_match('/\G(?:[a-zA-Z0-9_-]|[^\x00-\x7f]|\\\\[0-9a-fA-F]{1,6}[ \t\n\r\f]?|\\\\.)+/s', $text, $m, 0, $position)
        ) {
            throw new SassScriptException('Expected identifier.');
        }

        $position += \strlen($m[0]);

        return $m[0];
    }

    /**
     * @param string $text
     * @param int    $position
     * @param string $name
     *
     * @return bool
     */
    private static function scanIdentifier($text, &$position, $name)
    {
        if (! preg_match('/\G' . $name . '(?![a-zA-Z0-9_\\\\-]|[^\x00-\x7f])/i', $text, $m, 0, $position)) {
            return false;
        }

        $position += \strlen($name);

        return true;
    }
}
