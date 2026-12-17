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

use Shyim\ScssPhp\Compiler\ColorSpaces;
use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Colors;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * Sass values: comparing them, converting them, checking what they are, and writing them apart from compileValue().
 *
 * A part of the compiler: its methods are methods of the Compiler class.
 *
 * @internal
 *
 * @phpstan-import-type SassKeyword from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassString from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassList from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassMap from \Shyim\ScssPhp\Type
 * @phpstan-import-type SassColor from \Shyim\ScssPhp\Type
 */
trait Values
{
    /**
     * The keys of a map literal are all different
     *
     * @param array<array<mixed>|Number> $keys
     *
     * @return void
     */
    private function assertDistinctMapKeys(array $keys)
    {
        $seen = [];

        foreach ($keys as $key) {
            if ($key instanceof Number) {
                $id = 'number:' . $key->output($this);
            } elseif ($key[0] === Type::T_STRING) {
                $id = 'string:' . $this->compileStringContent($key);
            } elseif ($key[0] === Type::T_KEYWORD && ! $this->coerceColor($key)) {
                $id = 'string:' . $key[1];
            } elseif ($color = $this->coerceColor($key)) {
                $id = 'color:' . $color[1] . ',' . $color[2] . ',' . $color[3] . ','
                    . (isset($color[4]) ? $color[4] : 1);
            } else {
                $id = $key[0] . ':' . $this->compileValue($key);
            }

            if (isset($seen[$id])) {
                throw $this->error('Duplicate key.');
            }

            $seen[$id] = true;
        }
    }

    /**
     * Reduce expression to string
     *
     * @param array<mixed> $exp
     * @param bool         $keepParens
     *
     * @return array<mixed>
     */
    private function expToString($exp, $keepParens = false)
    {
        list(, $op, $left, $right, $inParens, $whiteLeft, $whiteRight) = $exp;

        $content = [];

        if ($keepParens && $inParens) {
            $content[] = '(';
        }

        $content[] = $this->reduce($left);

        if ($whiteLeft) {
            $content[] = ' ';
        }

        $content[] = $op;

        if ($whiteRight) {
            $content[] = ' ';
        }

        $content[] = $this->reduce($right);

        if ($keepParens && $inParens) {
            $content[] = ')';
        }

        return [Type::T_STRING, '', $content];
    }

    /**
     * @internal
     *
     * The text of a string, without its quotes
     *
     * @param array<mixed> $string a string or a keyword
     *
     * @return string
     */
    public function stringText(array $string)
    {
        if ($string[0] === Type::T_KEYWORD) {
            // an escaped control character is part of the text in its escaped form
            $raw = $string[1];

            return self::$escapedKeywords[$raw] ?? $this->escapeNonPrintableChars($raw, true);
        }

        if ($string[0] === Type::T_FUNCTION) {
            // a plain CSS function is an unquoted string
            return $this->compileValue($string);
        }

        $content = $string[2];
        $count = \count($content);

        if ($count === 1 && \is_string($content[0])) {
            return $content[0];
        }

        if ($count === 0) {
            return '';
        }

        return $this->compileStringContent($string);
    }

    /**
     * Removes the quotes of the strings of a value, as an interpolation does
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>|Number
     */
    private function withoutQuotes($value)
    {
        if ($value instanceof Number) {
            return $value;
        }

        if ($value[0] === Type::T_STRING) {
            return [Type::T_STRING, '', [$this->compileStringContent($value)]];
        }

        if ($value[0] === Type::T_LIST) {
            foreach ($value[2] as $i => $item) {
                $value[2][$i] = $this->withoutQuotes($item);
            }
        }

        return $value;
    }

    /**
     * Writes the operand of an operation which makes a string, as CSS
     *
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    private function operandToCss($value)
    {
        if (! $value instanceof Number) {
            if (
                $value[0] === Type::T_MAP || $value[0] === Type::T_FUNCTION_REFERENCE
                || $value[0] === Type::T_MIXIN_REFERENCE || $value[0] === Type::T_MODULE_REFERENCE
                || ($value[0] === Type::T_LIST && ! $value[2] && (empty($value['enclosing']) || $value['enclosing'] !== 'bracket'))
            ) {
                throw $this->error("%s isn't a valid CSS value.", $this->compileValue($this->inspectFormatValue($value)));
            }

            if ($value[0] === Type::T_NULL) {
                return '';
            }
        }

        return $this->compileValue($value);
    }

    /**
     * Divide numbers
     *
     * @param Number $left
     * @param Number $right
     *
     * @return Number
     */
    private function opDivNumberNumber(Number $left, Number $right)
    {
        return $left->dividedBy($right);
    }

    /**
     * Mod numbers
     *
     * @param Number $left
     * @param Number $right
     *
     * @return Number
     */
    private function opModNumberNumber(Number $left, Number $right)
    {
        return $left->modulo($right);
    }

    /**
     * @internal
     *
     * Compare number1 == number2
     *
     * @param array<mixed>|Number $left
     * @param array<mixed>|Number $right
     *
     * @return array
     *
     * @phpstan-return SassKeyword
     */
    public function opEq($left, $right)
    {
        return $this->toBool($this->sassEquals($left, $right));
    }

    /**
     * Compare two values (!=)
     *
     * @param array<mixed>|Number $left
     * @param array<mixed>|Number $right
     *
     * @return array
     *
     * @phpstan-return SassKeyword
     */
    private function opNeq($left, $right)
    {
        return $this->toBool(! $this->sassEquals($left, $right));
    }

    /**
     * @internal
     *
     * Whether two values are equal for Sass: values of different types are
     * never equal, and strings are compared without their quotes.
     *
     * @param array<mixed>|Number $left
     * @param array<mixed>|Number $right
     *
     * @return bool
     */
    public function sassEquals($left, $right)
    {
        if ($left instanceof Number) {
            return $right instanceof Number && $left->equals($right);
        }

        if ($right instanceof Number) {
            return false;
        }

        $leftType = $left[0];
        $rightType = $right[0];

        if ($leftType === Type::T_NULL || $rightType === Type::T_NULL) {
            return $leftType === $rightType;
        }

        if ($leftType === Type::T_KEYWORD && $rightType === Type::T_KEYWORD && $left[1] === $right[1]) {
            return true;
        }

        if ($leftType === Type::T_STRING && $rightType === Type::T_STRING) {
            $lc = $left[2];
            $rc = $right[2];
            $lt = $lc === [] ? '' : (\count($lc) === 1 && \is_string($lc[0]) ? $lc[0] : $this->compileStringContent($left));
            $rt = $rc === [] ? '' : (\count($rc) === 1 && \is_string($rc[0]) ? $rc[0] : $this->compileStringContent($right));

            return $lt === $rt;
        }

        // `true` and `false` are booleans: not colors and not strings
        if (
            ($leftType === Type::T_KEYWORD && ($left[1] === 'true' || $left[1] === 'false'))
            || ($rightType === Type::T_KEYWORD && ($right[1] === 'true' || $right[1] === 'false'))
        ) {
            return false;
        }

        // Fast path: keyword compared against string (e.g. `type-of($x) == "map"`).
        // Uses keywordKeyCache so a single lookup both rejects colors and yields stringText().
        if ($leftType === Type::T_KEYWORD && $rightType === Type::T_STRING) {
            $leftRaw = $left[1];
            $leftText = self::$keywordKeyCache[$leftRaw] ?? $this->keywordTextOrColor($leftRaw);

            if ($leftText === false) {
                return false;
            }

            $rc = $right[2];
            $rightText = $rc === [] ? '' : (\count($rc) === 1 && \is_string($rc[0]) ? $rc[0] : $this->compileStringContent($right));

            return $leftText === $rightText;
        }

        if ($rightType === Type::T_KEYWORD && $leftType === Type::T_STRING) {
            $rightRaw = $right[1];
            $rightText = self::$keywordKeyCache[$rightRaw] ?? $this->keywordTextOrColor($rightRaw);

            if ($rightText === false) {
                return false;
            }

            $lc = $left[2];
            $leftText = $lc === [] ? '' : (\count($lc) === 1 && \is_string($lc[0]) ? $lc[0] : $this->compileStringContent($left));

            return $leftText === $rightText;
        }

        $leftColor = $leftType === Type::T_COLOR
            ? $left
            : ($leftType === Type::T_KEYWORD ? $this->coerceColor($left) : null);
        $rightColor = $rightType === Type::T_COLOR
            ? $right
            : ($rightType === Type::T_KEYWORD ? $this->coerceColor($right) : null);

        if ($leftColor || $rightColor) {
            if (! $leftColor || ! $rightColor) {
                return false;
            }

            return ColorSpaces::equals($leftColor, $rightColor);
        }

        $leftIsString = $leftType === Type::T_STRING || $leftType === Type::T_KEYWORD
            || $leftType === Type::T_FUNCTION;
        $rightIsString = $rightType === Type::T_STRING || $rightType === Type::T_KEYWORD
            || $rightType === Type::T_FUNCTION;

        if ($leftIsString || $rightIsString) {
            if (! $leftIsString || ! $rightIsString) {
                return false;
            }

            return $this->stringText($left) === $this->stringText($right);
        }

        $leftIsList = $leftType === Type::T_LIST || $leftType === Type::T_MAP;
        $rightIsList = $rightType === Type::T_LIST || $rightType === Type::T_MAP;

        if ($leftIsList && $rightIsList && ! $left[2] && ! $right[2]) {
            // the empty map and the empty list are the same value
            $leftBracket = isset($left['enclosing']) && $left['enclosing'] === 'bracket';
            $rightBracket = isset($right['enclosing']) && $right['enclosing'] === 'bracket';

            return $leftBracket === $rightBracket;
        }

        if ($leftType !== $rightType) {
            return false;
        }

        if ($leftType === Type::T_LIST) {
            if (\count($left[2]) !== \count($right[2])) {
                return false;
            }

            $leftSeparator = $left[1] === '' ? ' ' : $left[1];
            $rightSeparator = $right[1] === '' ? ' ' : $right[1];

            if ($leftSeparator !== $rightSeparator && \count($left[2]) > 1) {
                return false;
            }

            $leftBracket = isset($left['enclosing']) && $left['enclosing'] === 'bracket';
            $rightBracket = isset($right['enclosing']) && $right['enclosing'] === 'bracket';

            if ($leftBracket !== $rightBracket) {
                return false;
            }

            $rightItems = array_values($right[2]);

            foreach (array_values($left[2]) as $i => $item) {
                if (! $this->sassEquals($item, $rightItems[$i])) {
                    return false;
                }
            }

            return true;
        }

        if ($leftType === Type::T_MAP) {
            if (\count($left[1]) !== \count($right[1])) {
                return false;
            }

            foreach ($left[1] as $i => $key) {
                $found = false;

                foreach ($right[1] as $j => $otherKey) {
                    if ($this->sassEquals($key, $otherKey)) {
                        $found = $this->sassEquals($left[2][$i], $right[2][$j]);
                        break;
                    }
                }

                if (! $found) {
                    return false;
                }
            }

            return true;
        }

        if ($leftType === Type::T_FUNCTION_REFERENCE) {
            if ($left[1] !== $right[1] || $this->normalizeName($left[2]) !== $this->normalizeName($right[2])) {
                return false;
            }

            if ($left[1] === 'scss' && $left[3] instanceof Block && $right[3] instanceof Block) {
                // the function was not defined again in between
                return $left[3]->sourceIndex === $right[3]->sourceIndex
                    && $left[3]->sourceLine === $right[3]->sourceLine
                    && $left[3]->sourceColumn === $right[3]->sourceColumn;
            }

            return true;
        }

        return $this->normalizeForComparison($left) === $this->normalizeForComparison($right);
    }

    /**
     * Compare number1 == number2
     *
     * @param Number $left
     * @param Number $right
     *
     * @return array
     *
     * @phpstan-return SassKeyword
     */
    private function opEqNumberNumber(Number $left, Number $right)
    {
        return $this->toBool($left->equals($right));
    }

    /**
     * Compare number1 != number2
     *
     * @param Number $left
     * @param Number $right
     *
     * @return array
     *
     * @phpstan-return SassKeyword
     */
    private function opNeqNumberNumber(Number $left, Number $right)
    {
        return $this->toBool(!$left->equals($right));
    }

    /**
     * @internal
     *
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    public function compileDebugValue($value)
    {
        $value = $this->reduce($value, true);

        if ($value instanceof Number) {
            return $this->compileValue($value);
        }

        switch ($value[0]) {
            case Type::T_STRING:
                return $this->compileStringContent($value);

            default:
                return $this->compileValue($value);
        }
    }

    /**
     * @internal
     *
     * Compile string content
     *
     * @param array<mixed> $string
     * @param bool         $quote
     *
     * @return string
     */
    public function compileStringContent($string, $quote = true)
    {
        $content = $string[2];
        $count = \count($content);

        if ($count === 1 && \is_string($content[0])) {
            return $content[0];
        }

        if ($count === 0) {
            return '';
        }

        $result = '';

        foreach ($content as $part) {
            if (\is_string($part)) {
                $result .= $part;
            } elseif ($part instanceof Number) {
                $result .= $part->output($this);
            } else {
                $result .= $this->compileValue($part, $quote);
            }
        }

        return $result;
    }

    /**
     * Extract interpolation; it doesn't need to be recursive, compileValue will handle that
     *
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function extractInterpolation($list)
    {
        $items = $list[2];

        foreach ($items as $i => $item) {
            if (! $item instanceof Number && $item[0] === Type::T_INTERPOLATE) {
                $before = [Type::T_LIST, $list[1], \array_slice($items, 0, $i)];
                $after  = [Type::T_LIST, $list[1], \array_slice($items, $i + 1)];

                return [Type::T_INTERPOLATED, $item, $before, $after];
            }
        }

        return $list;
    }

    /**
     * Checks that a value written in the CSS has no number with units which
     * do not exist in CSS (`10px*in`).
     *
     * @param array<mixed>|Number $value
     *
     * @return void
     */
    private function assertValidCssValue($value)
    {
        if (
            ! $value instanceof Number
            && (
                $value[0] === Type::T_MAP || $value[0] === Type::T_FUNCTION_REFERENCE
                || $value[0] === Type::T_MIXIN_REFERENCE || $value[0] === Type::T_MODULE_REFERENCE
            )
        ) {
            $error = $this->error("%s isn't a valid CSS value.", $this->compileValue($this->inspectFormatValue($value)));

            if ($this->cssErrorModule !== null) {
                // the CSS is not written: no error unless it is
                if ($this->cssErrorModule->cssError === null) {
                    $this->cssErrorModule->cssError = $error;
                }

                return;
            }

            throw $error;
        }

        if ($value instanceof Number) {
            // a number with several units is written as a calculation
            return;
        }

        if ($value[0] === Type::T_LIST) {
            foreach ($value[2] as $item) {
                $this->assertValidCssValue($item);
            }
        }
    }

    /**
     * Reduces the value assigned to a variable: a number written as a division
     * (`1/2`) is a plain number from then on.
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>|Number
     */
    private function reduceWithoutSlash($value)
    {
        $reduced = $this->reduce($value);

        return $reduced instanceof Number && $reduced->getSlash() !== null
            ? $this->withoutSlash($reduced, $value)
            : $reduced;
    }

    /**
     * Makes a plain number of a number written as a division (`1/2`), with the
     * deprecation warning of Dart Sass about this way to divide
     *
     * @internal
     *
     * @param array<mixed>|Number $value
     * @param array<mixed>|Number $node  the expression the value is the result of
     *
     * @return array<mixed>|Number
     */
    public function withoutSlash($value, $node)
    {
        if (! $value instanceof Number || $value->getSlash() === null) {
            return $value;
        }

        if (! $this->isQuiet) {
            $this->warnWithTrace(
                "Using / for division is deprecated and will be removed in Dart Sass 2.0.0.\n\n"
                . 'Recommendation: ' . $this->divisionOfNumber($value) . "\n\n"
                . 'More info and automated migrator: https://sass-lang.com/d/slash-div',
                'slash-div',
                \is_array($node) && isset($node['span']) ? $node['span'] : null
            );
        }

        return $value->withoutSlash();
    }

    /**
     * @internal
     *
     * Tries to convert an item to a Sass map
     *
     * @param Number|array<mixed> $item
     *
     * @return array|null
     *
     * @phpstan-return SassMap|null
     */
    public function tryMap($item)
    {
        if ($item instanceof Number) {
            return null;
        }

        if ($item[0] === Type::T_MAP) {
            /** @var SassMap $item */
            return $item;
        }

        if (
            $item[0] === Type::T_LIST &&
            $item[2] === []
        ) {
            return static::$emptyMap;
        }

        return null;
    }

    /**
     * @internal
     *
     * Coerce something to list
     *
     * @param array<mixed>|Number $item
     *
     * @return array
     *
     * @phpstan-return SassList
     */
    public function coerceList($item)
    {
        if ($item instanceof Number) {
            return [Type::T_LIST, '', [$item]];
        }

        if ($item[0] === Type::T_LIST) {
            /** @var SassList $item */
            return $item;
        }

        if ($item[0] === Type::T_MAP) {
            $keys = $item[1];
            $values = $item[2];
            $list = [];

            for ($i = 0, $s = \count($keys); $i < $s; $i++) {
                $key = $keys[$i];
                $value = $values[$i];

                $list[] = [
                    Type::T_LIST,
                    ' ',
                    [$key, $value]
                ];
            }

            return [Type::T_LIST, $list ? ',' : '', $list];
        }

        return [Type::T_LIST, '', [$item]];
    }

    /**
     * @internal
     *
     * Coerce color for expression
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>|Number
     */
    public function coerceForExpression($value)
    {
        // Only keywords can coerce to a color here (T_COLOR is already a color and
        // T_LIST only coerces when $inRGBFunction is true).
        if (! $value instanceof Number && $value[0] === Type::T_KEYWORD) {
            if ($color = $this->coerceColor($value)) {
                return $color;
            }
        }

        return $value;
    }

    /**
     * @internal
     *
     * Coerce value to color
     *
     * @param array<mixed>|Number $value
     * @param bool                $inRGBFunction
     *
     * @return array|null
     *
     * @phpstan-return SassColor|null
     */
    public function coerceColor($value, $inRGBFunction = false)
    {
        if ($value instanceof Number) {
            return null;
        }

        switch ($value[0]) {
            case Type::T_COLOR:
                /** @var SassColor $value */
                return $value;

            case Type::T_LIST:
                if ($inRGBFunction) {
                    if (\count($value[2]) == 3 || \count($value[2]) == 4) {
                        $color = $value[2];
                        array_unshift($color, Type::T_COLOR);

                        return $this->coerceColor($color);
                    }
                }

                return null;

            case Type::T_KEYWORD:
                $raw = $value[1];

                if (! \is_string($raw) || $raw === '') {
                    return null;
                }

                if (isset(self::$keywordKeyCache[$raw]) && self::$keywordKeyCache[$raw] !== false) {
                    return null;
                }

                // hexa color? (cheap first-char guard)
                if ($raw[0] === '#') {
                    $len = \strlen($raw);

                    if ($len === 7 || $len === 4 || $len === 9 || $len === 5) {
                        $hex = substr($raw, 1);

                        if (ctype_xdigit($hex)) {
                            if ($len === 7) {
                                $num = (int) hexdec($hex);

                                return [Type::T_COLOR, ($num >> 16) & 0xff, ($num >> 8) & 0xff, $num & 0xff];
                            }

                            if ($len === 4) {
                                $num = (int) hexdec($hex);
                                $r = ($num >> 8) & 0xf;
                                $g = ($num >> 4) & 0xf;
                                $b = $num & 0xf;

                                return [Type::T_COLOR, ($r << 4) | $r, ($g << 4) | $g, ($b << 4) | $b];
                            }

                            if ($len === 9) {
                                $r = (int) hexdec(substr($hex, 0, 2));
                                $g = (int) hexdec(substr($hex, 2, 2));
                                $b = (int) hexdec(substr($hex, 4, 2));
                                $a = (int) hexdec(substr($hex, 6, 2));

                                return [Type::T_COLOR, $r, $g, $b, $a === 255 ? 1 : $a / 255];
                            }

                            $num = (int) hexdec($hex);
                            $r = ($num >> 12) & 0xf;
                            $g = ($num >> 8) & 0xf;
                            $b = ($num >> 4) & 0xf;
                            $a = $num & 0xf;
                            $a = ($a << 4) | $a;

                            return [Type::T_COLOR, ($r << 4) | $r, ($g << 4) | $g, ($b << 4) | $b, $a === 255 ? 1 : $a / 255];
                        }
                    }

                    return null;
                }

                $name = strtolower($raw);

                if (isset(Colors::$colorNodes[$name])) {
                    return Colors::$colorNodes[$name];
                }

                return null;
        }

        return null;
    }

    /**
     * @internal
     *
     * Coerce value to string
     *
     * @param array<mixed>|Number $value
     *
     * @return array
     *
     * @phpstan-return SassString
     */
    public function coerceString($value)
    {
        if (\is_array($value) && $value[0] === Type::T_STRING) {
            /** @var SassString $value */
            return $value;
        }

        return [Type::T_STRING, '', [$this->compileValue($value)]];
    }

    /**
     * @internal
     *
     * Extract the  ... / alpha on the last argument of channel arg
     * in color functions
     *
     * @param array<mixed> $args
     * @return array<mixed>
     */
    public function extractSlashAlphaInColorFunction($args)
    {
        $last = end($args);
        if (\count($args) === 3 && $last[0] === Type::T_EXPRESSION && $last[1] === '/') {
            array_pop($args);
            $args[] = $last[2];
            $args[] = $last[3];
        }
        return $args;
    }

    /**
     * Turns the division of the last channel by the alpha channel of the
     * argument of a color function (`1 2 3 / 0.4`) into a slash-separated list.
     *
     * @param array<mixed>|Number $channels
     *
     * @return array<mixed>|Number
     */
    private function markSlashAlphaInColorFunction($channels)
    {
        if ($channels instanceof Number) {
            return $channels;
        }

        if ($channels[0] === Type::T_EXPRESSION && $channels[1] === '/' && empty($channels[4])) {
            // not a list of channels: only meaningful with `var()`
            return [Type::T_STRING, '', [$channels[2], '/', $channels[3]]];
        }

        if ($channels[0] === Type::T_LIST && $channels[1] === '' && empty($channels['enclosing']) && $channels[2]) {
            $last = end($channels[2]);

            if (! $last instanceof Number && $last[0] === Type::T_EXPRESSION && $last[1] === '/' && empty($last[4])) {
                $channels[2][\count($channels[2]) - 1] = [Type::T_LIST, '/', [$last[2], $last[3]]];
            }
        }

        return $channels;
    }

    /**
     * Round a value the way Dart Sass does, tolerating the tiny floating-point
     * errors that the HSL/HWB conversions introduce.
     *
     * A value within 1e-11 of a half (e.g. 229.49999999999997, which is really
     * 229.5) is treated as that half and rounded away from zero, instead of
     * being truncated. Mirrors Dart Sass' `fuzzyRound`.
     *
     * @internal
     *
     * @param float $value
     *
     * @return float
     */
    public static function fuzzyRound($value)
    {
        $fraction = fmod($value, 1);

        if ($value > 0) {
            // fuzzyLessThan(fraction, 0.5): below 0.5 and not fuzzy-equal to it.
            return $fraction < 0.5 && abs($fraction - 0.5) >= 1e-11 ? floor($value) : ceil($value);
        }

        // fuzzyLessThanOrEquals(fraction, 0.5): below 0.5 or fuzzy-equal to it.
        return $fraction < 0.5 || abs($fraction - 0.5) < 1e-11 ? floor($value) : ceil($value);
    }
}
