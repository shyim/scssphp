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

namespace Shyim\ScssPhp\Node;

use Shyim\ScssPhp\Base\Range;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\RangeException;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node;
use Shyim\ScssPhp\Type;
use Shyim\ScssPhp\Util;

/**
 * Dimension + optional units
 *
 * {@internal
 *     This is a work-in-progress.
 *
 *     The \ArrayAccess interface is temporary until the migration is complete.
 * }}
 *
 * @author Anthon Pang <anthon.pang@gmail.com>
 *
 * @template-implements \ArrayAccess<int, mixed>
 */
final class Number extends Node implements \ArrayAccess, \JsonSerializable
{
    const PRECISION = 10;

    /**
     * @see http://www.w3.org/TR/2012/WD-css3-values-20120308/
     *
     * @var array
     * @phpstan-var array<string, array<string, float|int>>
     */
    private static $unitTable = [
        'in' => [
            'in' => 1,
            'pc' => 6,
            'pt' => 72,
            'px' => 96,
            'cm' => 2.54,
            'mm' => 25.4,
            'q'  => 101.6,
        ],
        'turn' => [
            'deg'  => 360,
            'grad' => 400,
            'rad'  => 6.28318530717958647692528676, // 2 * M_PI
            'turn' => 1,
        ],
        's' => [
            's'  => 1,
            'ms' => 1000,
        ],
        'Hz' => [
            'Hz'  => 1,
            'kHz' => 0.001,
        ],
        'dpi' => [
            'dpi'  => 1,
            'dpcm' => 1 / 2.54,
            'dppx' => 1 / 96,
        ],
    ];

    /**
     * @var int|float|numeric-string
     */
    private $dimension;

    /**
     * @var string[]
     * @phpstan-var list<string>
     */
    private $numeratorUnits;

    /**
     * @var string[]
     * @phpstan-var list<string>
     */
    private $denominatorUnits;

    /**
     * The numbers this number is the quotient of, when it is written as a
     * division of two literal numbers (`1/2`): it is then written the same way
     * in the CSS, until it is used as a number.
     *
     * @var array{Number, Number}|null
     */
    private $slash;

    /**
     * Initialize number
     *
     * @param int|float|numeric-string $dimension
     * @param string[]|string          $numeratorUnits
     * @param string[]                 $denominatorUnits
     *
     * @phpstan-param list<string>|string $numeratorUnits
     * @phpstan-param list<string>        $denominatorUnits
     */
    public function __construct($dimension, $numeratorUnits, array $denominatorUnits = [])
    {
        if ($numeratorUnits !== []) {
            if (\is_string($numeratorUnits)) {
                $numeratorUnits = $numeratorUnits !== '' ? [$numeratorUnits] : [];
            } elseif (! isset($numeratorUnits[0]) && isset($numeratorUnits['numerator_units'], $numeratorUnits['denominator_units'])) {
                // TODO get rid of this once `$number[2]` is not used anymore
                $denominatorUnits = $numeratorUnits['denominator_units'];
                $numeratorUnits = $numeratorUnits['numerator_units'];
            }
        }

        $this->dimension = $dimension;
        $this->numeratorUnits = $numeratorUnits;
        $this->denominatorUnits = $denominatorUnits;
    }

    /**
     * The same number is serialized the same way whether it is held as an
     * integer, as a float or as the text of a literal: the compiler finds the
     * result of a function called before with equal arguments by their
     * serialized form.
     *
     * Integers a float can't hold exactly are left as they are.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $dimension = $this->getNumericDimension();

        if (\is_int($dimension) && $dimension >= -9007199254740992 && $dimension <= 9007199254740992) {
            $dimension = (float) $dimension;
        }

        return [
            'type' => $this->type,
            'sourceIndex' => $this->sourceIndex,
            'sourceLine' => $this->sourceLine,
            'sourceColumn' => $this->sourceColumn,
            'dimension' => $dimension,
            'numeratorUnits' => $this->numeratorUnits,
            'denominatorUnits' => $this->denominatorUnits,
            'slash' => $this->slash,
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return void
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $name => $value) {
            // the properties of a number serialized by an earlier version have the name of the class in their name
            $separator = strrpos((string) $name, "\0");
            $name = $separator === false ? (string) $name : substr((string) $name, $separator + 1);

            if (property_exists($this, $name)) {
                $this->$name = $value;
            }
        }
    }

    /**
     * The properties of the number as they are, for the code generated by the
     * cache of parsed stylesheets.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function exportState()
    {
        return array_filter(get_object_vars($this), static function ($value) {
            return $value !== null;
        });
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return Number
     *
     * @internal
     */
    public static function __set_state(array $state)
    {
        $number = new self($state['dimension'], $state['numeratorUnits'], $state['denominatorUnits']);

        if (\count($state) === 3) {
            return $number;
        }

        foreach ($state as $name => $value) {
            $number->$name = $value;
        }

        return $number;
    }

    /**
     * Returns the number written as the division of two numbers.
     *
     * @param Number $numerator
     * @param Number $denominator
     *
     * @return Number
     *
     * @internal
     */
    public function withSlash(Number $numerator, Number $denominator)
    {
        $number = clone $this;
        $number->slash = [$numerator, $denominator];

        return $number;
    }

    /**
     * Returns the number written as a plain number.
     *
     * @return Number
     *
     * @internal
     */
    public function withoutSlash()
    {
        if ($this->slash === null) {
            return $this;
        }

        $number = clone $this;
        $number->slash = null;

        return $number;
    }

    /**
     * The numerator and the denominator of the number when it is written as a
     * division.
     *
     * @return array{Number, Number}|null
     *
     * @internal
     */
    public function getSlash()
    {
        return $this->slash;
    }

    /**
     * @return float|int|numeric-string
     */
    public function getDimension()
    {
        return $this->dimension;
    }

    /**
     * Convert literal text for math operations while retaining integer precision.
     *
     * @internal
     */
    public function getNumericDimension(): int|float
    {
        return +$this->dimension;
    }

    /**
     * @return list<string>
     */
    public function getNumeratorUnits()
    {
        return $this->numeratorUnits;
    }

    /**
     * @return list<string>
     */
    public function getDenominatorUnits()
    {
        return $this->denominatorUnits;
    }

    /**
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        // Passing a compiler instance makes the method output a Sass representation instead of a CSS one, supporting full units.
        return $this->output(new Compiler());
    }

    /**
     * @return bool
     *
     * @internal
     */
    #[\ReturnTypeWillChange]
    public function offsetExists($offset)
    {
        if ($offset === -3) {
            return ! \is_null($this->sourceColumn);
        }

        if ($offset === -2) {
            return ! \is_null($this->sourceLine);
        }

        if (
            $offset === -1 ||
            $offset === 0 ||
            $offset === 1 ||
            $offset === 2
        ) {
            return true;
        }

        return false;
    }

    /**
     * @return mixed
     *
     * @internal
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        switch ($offset) {
            case -3:
                return $this->sourceColumn;

            case -2:
                return $this->sourceLine;

            case -1:
                return $this->sourceIndex;

            case 0:
                return Type::T_NUMBER;

            case 1:
                return $this->dimension;

            case 2:
                return array('numerator_units' => $this->numeratorUnits, 'denominator_units' => $this->denominatorUnits);
        }
    }

    /**
     * @return void
     *
     * @internal
     */
    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value)
    {
        throw new \BadMethodCallException('Number is immutable');
    }

    /**
     * @return void
     *
     * @internal
     */
    #[\ReturnTypeWillChange]
    public function offsetUnset($offset)
    {
        throw new \BadMethodCallException('Number is immutable');
    }

    /**
     * Returns true if the number is unitless
     *
     * @return bool
     */
    public function unitless()
    {
        return $this->numeratorUnits === [] && $this->denominatorUnits === [];
    }

    /**
     * Returns true if the number has any units
     *
     * @return bool
     */
    public function hasUnits()
    {
        return !$this->unitless();
    }

    /**
     * Checks whether the number has exactly this unit
     *
     * @param string $unit
     *
     * @return bool
     */
    public function hasUnit($unit)
    {
        return \count($this->numeratorUnits) === 1 && \count($this->denominatorUnits) === 0 && $this->numeratorUnits[0] === $unit;
    }

    /**
     * Returns unit(s) as the product of numerator units divided by the product of denominator units
     *
     * @return string
     */
    public function unitStr()
    {
        if ($this->unitless()) {
            return '';
        }

        return self::getUnitString($this->numeratorUnits, $this->denominatorUnits);
    }

    /**
     * @param float|int $min
     * @param float|int $max
     * @param string|null $name
     *
     * @return float|int
     * @throws SassScriptException
     */
    public function valueInRange($min, $max, $name = null)
    {
        try {
            return Util::checkRange('', new Range($min, $max), $this);
        } catch (RangeException $e) {
            throw SassScriptException::forArgument(sprintf('Expected %s to be within %s%s and %s%3$s.', $this, $min, $this->unitStr(), $max), $name);
        }
    }

    /**
     * @param float|int $min
     * @param float|int $max
     * @param string    $name
     * @param string    $unit
     *
     * @return float|int
     * @throws SassScriptException
     *
     * @internal
     */
    public function valueInRangeWithUnit($min, $max, $name, $unit)
    {
        try {
            return Util::checkRange('', new Range($min, $max), $this);
        } catch (RangeException $e) {
            throw SassScriptException::forArgument(sprintf('Expected %s to be within %s%s and %s%3$s.', $this, $min, $unit, $max), $name);
        }
    }

    /**
     * @param string|null $varName
     *
     * @return void
     */
    public function assertNoUnits($varName = null)
    {
        if ($this->unitless()) {
            return;
        }

        throw SassScriptException::forArgument(sprintf('Expected %s to have no units.', $this), $varName);
    }

    /**
     * @param string      $unit
     * @param string|null $varName
     *
     * @return void
     */
    public function assertUnit($unit, $varName = null)
    {
        if ($this->hasUnit($unit)) {
            return;
        }

        throw SassScriptException::forArgument(sprintf('Expected %s to have unit "%s".', $this, $unit), $varName);
    }

    /**
     * @param Number $other
     *
     * @return void
     */
    public function assertSameUnitOrUnitless(Number $other)
    {
        if ($other->unitless()) {
            return;
        }

        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return;
        }

        throw new SassScriptException(sprintf(
            'Incompatible units %s and %s.',
            self::getUnitString($this->numeratorUnits, $this->denominatorUnits),
            self::getUnitString($other->numeratorUnits, $other->denominatorUnits)
        ));
    }

    /**
     * Returns a copy of this number, converted to the units represented by $newNumeratorUnits and $newDenominatorUnits.
     *
     * This does not throw an error if this number is unitless and
     * $newNumeratorUnits/$newDenominatorUnits are not empty, or vice versa. Instead,
     * it treats all unitless numbers as convertible to and from all units without
     * changing the value.
     *
     * @param string[] $newNumeratorUnits
     * @param string[] $newDenominatorUnits
     *
     * @return Number
     *
     * @phpstan-param list<string> $newNumeratorUnits
     * @phpstan-param list<string> $newDenominatorUnits
     *
     * @throws SassScriptException if this number's units are not compatible with $newNumeratorUnits and $newDenominatorUnits
     */
    public function coerce(array $newNumeratorUnits, array $newDenominatorUnits)
    {
        return new Number($this->valueInUnits($newNumeratorUnits, $newDenominatorUnits), $newNumeratorUnits, $newDenominatorUnits);
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function isComparableTo(Number $other)
    {
        if ($this->unitless() || $other->unitless()) {
            return true;
        }

        try {
            $this->greaterThan($other);
            return true;
        } catch (SassScriptException $e) {
            return false;
        }
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function lessThan(Number $other)
    {
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $this->dimension < $other->dimension;
        }

        /** @var callable(int|float, int|float): bool $op */
        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 < $num2;
        };

        return $this->coerceUnits($other, $op);
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function lessThanOrEqual(Number $other)
    {
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $this->dimension <= $other->dimension;
        }

        /** @var callable(int|float, int|float): bool $op */
        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 <= $num2;
        };

        return $this->coerceUnits($other, $op);
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function greaterThan(Number $other)
    {
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $this->dimension > $other->dimension;
        }

        /** @var callable(int|float, int|float): bool $op */
        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 > $num2;
        };

        return $this->coerceUnits($other, $op);
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function greaterThanOrEqual(Number $other)
    {
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $this->dimension >= $other->dimension;
        }

        /** @var callable(int|float, int|float): bool $op */
        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 >= $num2;
        };

        return $this->coerceUnits($other, $op);
    }

    /**
     * @param Number $other
     *
     * @return Number
     */
    public function plus(Number $other)
    {
        // Fast path: identical units (including both unitless) need no conversion.
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return new Number($this->dimension + $other->dimension, $this->numeratorUnits, $this->denominatorUnits);
        }

        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 + $num2;
        };

        return $this->coerceNumber($other, $op);
    }

    /**
     * @param Number $other
     *
     * @return Number
     */
    public function minus(Number $other)
    {
        // Fast path: identical units (including both unitless) need no conversion.
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return new Number($this->dimension - $other->dimension, $this->numeratorUnits, $this->denominatorUnits);
        }

        static $op;
        $op ??= static function ($num1, $num2) {
            return $num1 - $num2;
        };

        return $this->coerceNumber($other, $op);
    }

    /**
     * @return Number
     */
    public function unaryMinus()
    {
        // the opposite of zero is the negative zero, which an integer cannot be
        return new Number($this->dimension == 0 ? -(float) $this->dimension : -$this->dimension, $this->numeratorUnits, $this->denominatorUnits);
    }

    /**
     * @param Number $other
     *
     * @return Number
     */
    public function modulo(Number $other)
    {
        return $this->coerceNumber($other, function ($num1, $num2) {
            $num1 = (float) $num1;
            $num2 = (float) $num2;

            if (is_infinite($num1) || is_nan($num1) || is_nan($num2)) {
                return NAN;
            }

            if (is_infinite($num2)) {
                // the dividend itself when it has the sign of the divisor
                $sign1 = $num1 == 0 ? (fdiv(1, $num1) < 0 ? -1 : 1) : ($num1 < 0 ? -1 : 1);

                return $sign1 === ($num2 < 0 ? -1 : 1) ? $num1 : NAN;
            }

            if ($num2 == 0) {
                return NAN;
            }

            // the remainder which is not negative
            $result = fmod($num1, abs($num2));

            if ($result < 0) {
                $result += abs($num2);
            }

            // never the negative zero
            $result += 0.0;

            if ($num2 > 0) {
                return $result;
            }

            return $result == 0 ? 0 : $result + $num2;
        });
    }

    /**
     * @param Number $other
     *
     * @return Number
     */
    public function times(Number $other)
    {
        $value = $this->dimension * $other->dimension;

        if ($value === 0 && ($this->dimension < 0 || $other->dimension < 0)) {
            // the negative zero, which an integer cannot be
            $value = (float) $this->dimension * (float) $other->dimension;
        }

        if ($other->numeratorUnits === [] && $other->denominatorUnits === []) {
            return new Number($value, $this->numeratorUnits, $this->denominatorUnits);
        }

        if ($this->numeratorUnits === [] && $this->denominatorUnits === []) {
            return new Number($value, $other->numeratorUnits, $other->denominatorUnits);
        }

        return $this->multiplyUnits($value, $this->numeratorUnits, $this->denominatorUnits, $other->numeratorUnits, $other->denominatorUnits);
    }

    /**
     * @param Number $other
     *
     * @return Number
     */
    public function dividedBy(Number $other)
    {
        if ($other->dimension == 0 || $this->dimension == 0) {
            // as floats divide: the sign of a zero counts
            $value = fdiv((float) $this->dimension, (float) $other->dimension);
        } else {
            $value = $this->dimension / $other->dimension;
        }

        if ($other->numeratorUnits === [] && $other->denominatorUnits === []) {
            return new Number($value, $this->numeratorUnits, $this->denominatorUnits);
        }

        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return new Number($value, [], []);
        }

        return $this->multiplyUnits($value, $this->numeratorUnits, $this->denominatorUnits, $other->denominatorUnits, $other->numeratorUnits);
    }

    /**
     * @param Number $other
     *
     * @return bool
     */
    public function equals(Number $other)
    {
        // Unitless numbers are convertable to unit numbers, but not equal, so we special-case unitless here.
        $thisUnitless = $this->numeratorUnits === [] && $this->denominatorUnits === [];
        $otherUnitless = $other->numeratorUnits === [] && $other->denominatorUnits === [];

        if ($thisUnitless !== $otherUnitless) {
            return false;
        }

        $left = $this->getNumericDimension();
        $right = $other->getNumericDimension();

        // NaN is not equal to itself
        if (is_nan($left) || is_nan($right)) {
            return false;
        }

        if (! is_finite($left) || ! is_finite($right)) {
            // an infinity is equal to itself, whatever the units it has
            return $this->dimension == $other->dimension;
        }

        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $this->dimension == $other->dimension
                || round($left, self::PRECISION) == round($right, self::PRECISION);
        }

        try {
            return $this->coerceUnits($other, function ($num1, $num2) {
                return round($num1, self::PRECISION) == round($num2, self::PRECISION);
            });
        } catch (SassScriptException $e) {
            return false;
        }
    }

    /**
     * Output number, as the serializer of Dart Sass writes it
     *
     * @param \Shyim\ScssPhp\Compiler|null $compiler
     * @param bool                             $inspect  whether every digit of the number is written,
     *                                                   as `meta.inspect()` does
     *
     * @return string
     */
    public function output(?Compiler $compiler = null, $inspect = false)
    {
        if ($this->slash !== null) {
            return $this->slash[0]->output($compiler, $inspect) . '/' . $this->slash[1]->output($compiler, $inspect);
        }

        $dimension = $this->dimension;

        if (\is_int($dimension)) {
            // most numbers of a stylesheet have no decimals to format
            if (! isset($this->numeratorUnits[1]) && ! $this->denominatorUnits) {
                $unit = $this->numeratorUnits[0] ?? '';

                return $dimension . (
                    $unit !== '' && isset($unit[1]) && ($unit[0] === 'e' || $unit[0] === 'E')
                    && ($unit[1] === '-' || ($unit[1] >= '0' && $unit[1] <= '9'))
                        ? $this->escapedUnit()
                        : $unit
                );
            }

            return 'calc(' . $dimension . $this->calculationUnits(true) . ')';
        }

        // the parser keeps the text of a number with decimals
        $dimension = (float) $dimension;

        if (! is_finite($dimension)) {
            return 'calc(' . (is_nan($dimension) ? 'NaN' : ($dimension > 0 ? 'infinity' : '-infinity'))
                . $this->calculationUnits(false) . ')';
        }

        if ($dimension == 0) {
            $text = fdiv(1, $dimension) < 0 ? '-0' : '0';
        } elseif (abs($dimension) < 9.2e18 && ($integer = (int) $dimension) == $dimension) {
            $text = (string) $integer;
        } else {
            $text = self::formatDouble($dimension, $inspect);
        }

        if (isset($this->numeratorUnits[1]) || $this->denominatorUnits) {
            return 'calc(' . $text . $this->calculationUnits(true) . ')';
        }

        $unit = $this->numeratorUnits[0] ?? '';

        return $text . (
            $unit !== '' && isset($unit[1]) && ($unit[0] === 'e' || $unit[0] === 'E')
            && ($unit[1] === '-' || ($unit[1] >= '0' && $unit[1] <= '9'))
                ? $this->escapedUnit()
                : $unit
        );
    }

    /**
     * The number as it is written in a calculation: a number which is not
     * finite or has several units is a product there
     *
     * @internal
     *
     * @param \Shyim\ScssPhp\Compiler|null $compiler
     *
     * @return string
     */
    public function outputInCalculation(?Compiler $compiler = null)
    {
        $text = $this->output($compiler);

        if ($this->slash === null && strncmp($text, 'calc(', 5) === 0) {
            return substr($text, 5, -1);
        }

        return $text;
    }

    /**
     * The unit of a number with at most one unit, as it is written after
     * the number
     *
     * @return string
     */
    private function escapedUnit()
    {
        if (! isset($this->numeratorUnits[0])) {
            return '';
        }

        $unit = $this->numeratorUnits[0];

        if (
            isset($unit[1]) && ($unit[0] === 'e' || $unit[0] === 'E')
            && preg_match('/^[eE]-?[0-9]/', $unit)
        ) {
            // without the escape, the unit would be read as an exponent
            return '\\65 ' . substr($unit, 1);
        }

        return $unit;
    }

    /**
     * The units of a number as they are written in a calculation
     *
     * @param bool $firstWithNumber whether the first unit of the numerator is written right after the number
     *
     * @return string
     */
    private function calculationUnits($firstWithNumber)
    {
        $text = '';

        foreach ($this->numeratorUnits as $i => $unit) {
            $text .= $i === 0 && $firstWithNumber ? $unit : ' * 1' . $unit;
        }

        foreach ($this->denominatorUnits as $unit) {
            $text .= ' / 1' . $unit;
        }

        return $text;
    }

    /**
     * A float as Dart Sass writes it: the shortest text which reads back as
     * the same float, rounded to 10 digits after the decimal point
     *
     * @param float $number
     * @param bool  $inspect
     *
     * @return string
     */
    private static function formatDouble($number, $inspect = false)
    {
        if ($number == 0) {
            // a negative zero is written with its sign
            return fdiv(1, $number) < 0 ? '-0' : '0';
        }

        if (abs($number) < 9.2e18) {
            $integer = (int) $number;

            if ($integer == $number) {
                return (string) $integer;
            }

            if ($inspect && abs($number - round($number)) <= 1e-11) {
                return (string) (int) round($number);
            }
        }

        $text = self::shortestText($number);

        // A text shorter than `0.` and the 10 digits is as precise as it gets.
        if ($inspect || \strlen($text) < self::PRECISION + 2) {
            return $text;
        }

        $dot = strpos($text, '.');

        if ($dot === false || \strlen($text) - $dot - 1 <= self::PRECISION) {
            return $text;
        }

        // The digits are rounded as text: this is not the same as rounding the
        // float, which is not exactly the number its text says.
        $negative = $text[0] === '-';
        $digits = ($negative ? substr($text, 1, $dot - 1) : substr($text, 0, $dot)) . substr($text, $dot + 1, self::PRECISION);
        $integerLength = \strlen($digits) - self::PRECISION;

        if ($text[$dot + 1 + self::PRECISION] >= '5') {
            $i = \strlen($digits) - 1;

            while ($i >= 0 && $digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
            }

            if ($i < 0) {
                $digits = '1' . $digits;
                $integerLength++;
            } else {
                $digits[$i] = (string) ((int) $digits[$i] + 1);
            }
        }

        $fraction = rtrim(substr($digits, $integerLength), '0');
        $integerPart = substr($digits, 0, $integerLength);

        if ($fraction === '' && trim($integerPart, '0') === '') {
            // rounded to zero: without sign
            return '0';
        }

        return ($negative ? '-' : '') . $integerPart . ($fraction !== '' ? '.' . $fraction : '');
    }

    /**
     * The shortest decimal text which reads back as the same float, without
     * exponent
     *
     * @param float $number
     *
     * @return string
     */
    private static function shortestText($number)
    {
        static $usesShortest = null;

        if ($usesShortest === null) {
            // `serialize_precision = -1`, the default, writes the shortest text
            $usesShortest = var_export(0.1, true) === '0.1';
        }

        if ($usesShortest) {
            $text = var_export($number, true);
        } else {
            $text = sprintf('%.17E', $number);

            for ($precision = 0; $precision < 17; $precision++) {
                $candidate = sprintf('%.' . $precision . 'E', $number);

                if ((float) $candidate === $number) {
                    $text = $candidate;
                    break;
                }
            }
        }

        $exponentAt = strpos($text, 'E');

        if ($exponentAt === false) {
            // an integer is written with `.0`
            return substr($text, -2) === '.0' ? substr($text, 0, -2) : $text;
        }

        $negative = $text[0] === '-';
        $mantissa = substr($text, $negative ? 1 : 0, $exponentAt - ($negative ? 1 : 0));
        $exponent = (int) substr($text, $exponentAt + 1);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');

        if ($digits === '') {
            $digits = '0';
        }

        if ($exponent >= 0) {
            if (\strlen($digits) <= $exponent + 1) {
                $result = str_pad($digits, $exponent + 1, '0');
            } else {
                $result = substr($digits, 0, $exponent + 1) . '.' . substr($digits, $exponent + 1);
            }
        } else {
            $result = '0.' . str_repeat('0', -$exponent - 1) . $digits;
        }

        return ($negative ? '-' : '') . $result;
    }

    /**
     * {@inheritdoc}
     */
    public function __toString()
    {
        return $this->output();
    }

    /**
     * @param Number   $other
     * @param callable $operation
     *
     * @return Number
     *
     * @phpstan-param callable(int|float, int|float): (int|float) $operation
     */
    private function coerceNumber(Number $other, $operation)
    {
        $result = $this->coerceUnits($other, $operation);

        if (!$this->unitless()) {
            return new Number($result, $this->numeratorUnits, $this->denominatorUnits);
        }

        return new Number($result, $other->numeratorUnits, $other->denominatorUnits);
    }

    /**
     * @param Number $other
     * @param callable $operation
     *
     * @return mixed
     *
     * @phpstan-template T
     * @phpstan-param callable(int|float, int|float): T $operation
     * @phpstan-return T
     */
    private function coerceUnits(Number $other, $operation)
    {
        // Fast path: identical units (including both unitless) need no conversion.
        if ($this->numeratorUnits === $other->numeratorUnits && $this->denominatorUnits === $other->denominatorUnits) {
            return $operation($this->getNumericDimension(), $other->getNumericDimension());
        }

        try {
            if (!$this->unitless()) {
                $num1 = $this->getNumericDimension();
                $num2 = $other->valueInUnits($this->numeratorUnits, $this->denominatorUnits);
            } else {
                $num1 = $this->valueInUnits($other->numeratorUnits, $other->denominatorUnits);
                $num2 = $other->getNumericDimension();
            }
        } catch (SassScriptException $e) {
            throw new SassScriptException(sprintf('%s and %s have incompatible units.', $this, $other));
        }

        return $operation($num1, $num2);
    }

    /**
     * The error of a number which cannot be converted to units
     *
     * @param list<string> $numeratorUnits
     * @param list<string> $denominatorUnits
     *
     * @return SassScriptException
     */
    private function unitError(array $numeratorUnits, array $denominatorUnits)
    {
        return new SassScriptException(sprintf(
            'Expected %s to have unit%s %s.',
            $this,
            \count($numeratorUnits) + \count($denominatorUnits) > 1 ? 's' : '',
            self::getUnitString($numeratorUnits, $denominatorUnits)
        ));
    }

    /**
     * @param string[] $numeratorUnits
     * @param string[] $denominatorUnits
     *
     * @return int|float
     *
     * @phpstan-param list<string> $numeratorUnits
     * @phpstan-param list<string> $denominatorUnits
     *
     * @throws SassScriptException if this number's units are not compatible with $numeratorUnits and $denominatorUnits
     */
    private function valueInUnits(array $numeratorUnits, array $denominatorUnits)
    {
        if (
            $this->unitless()
            || ($numeratorUnits === [] && $denominatorUnits === [])
            || ($this->numeratorUnits === $numeratorUnits && $this->denominatorUnits === $denominatorUnits)
        ) {
            return $this->getNumericDimension();
        }

        $value = $this->getNumericDimension();
        $oldNumerators = $this->numeratorUnits;

        foreach ($numeratorUnits as $newNumerator) {
            foreach ($oldNumerators as $key => $oldNumerator) {
                $conversionFactor = self::getConversionFactor($newNumerator, $oldNumerator);

                if (\is_null($conversionFactor)) {
                    continue;
                }

                $value *= $conversionFactor;
                unset($oldNumerators[$key]);
                continue 2;
            }

            throw $this->unitError($numeratorUnits, $denominatorUnits);
        }

        $oldDenominators = $this->denominatorUnits;

        foreach ($denominatorUnits as $newDenominator) {
            foreach ($oldDenominators as $key => $oldDenominator) {
                $conversionFactor = self::getConversionFactor($newDenominator, $oldDenominator);

                if (\is_null($conversionFactor)) {
                    continue;
                }

                $value /= $conversionFactor;
                unset($oldDenominators[$key]);
                continue 2;
            }

            throw $this->unitError($numeratorUnits, $denominatorUnits);
        }

        if (\count($oldNumerators) || \count($oldDenominators)) {
            throw $this->unitError($numeratorUnits, $denominatorUnits);
        }

        return $value;
    }

    /**
     * @param int|float $value
     * @param string[] $numerators1
     * @param string[] $denominators1
     * @param string[] $numerators2
     * @param string[] $denominators2
     *
     * @return Number
     *
     * @phpstan-param list<string> $numerators1
     * @phpstan-param list<string> $denominators1
     * @phpstan-param list<string> $numerators2
     * @phpstan-param list<string> $denominators2
     */
    private function multiplyUnits($value, array $numerators1, array $denominators1, array $numerators2, array $denominators2)
    {
        // Fast path: without any denominator there is nothing to cancel out, so
        // the result simply carries the numerators of both operands.
        if ($denominators1 === [] && $denominators2 === []) {
            if ($numerators2 === []) {
                return new Number($value, $numerators1, []);
            }

            if ($numerators1 === []) {
                return new Number($value, $numerators2, []);
            }

            return new Number($value, array_merge($numerators1, $numerators2), []);
        }

        $newNumerators = array();

        foreach ($numerators1 as $numerator) {
            foreach ($denominators2 as $key => $denominator) {
                $conversionFactor = self::getConversionFactor($numerator, $denominator);

                if (\is_null($conversionFactor)) {
                    continue;
                }

                $value /= $conversionFactor;
                unset($denominators2[$key]);
                continue 2;
            }

            $newNumerators[] = $numerator;
        }

        foreach ($numerators2 as $numerator) {
            foreach ($denominators1 as $key => $denominator) {
                $conversionFactor = self::getConversionFactor($numerator, $denominator);

                if (\is_null($conversionFactor)) {
                    continue;
                }

                $value /= $conversionFactor;
                unset($denominators1[$key]);
                continue 2;
            }

            $newNumerators[] = $numerator;
        }

        $newDenominators = array_values(array_merge($denominators1, $denominators2));

        return new Number($value, $newNumerators, $newDenominators);
    }

    /**
     * Returns the number of [unit1]s per [unit2].
     *
     * Equivalently, `1unit1 * conversionFactor(unit1, unit2) = 1unit2`.
     *
     * @param string $unit1
     * @param string $unit2
     *
     * @return float|int|null
     */
    private static function getConversionFactor($unit1, $unit2)
    {
        if ($unit1 === $unit2) {
            return 1;
        }

        foreach (self::$unitTable as $unitVariants) {
            if (isset($unitVariants[$unit1]) && isset($unitVariants[$unit2])) {
                return $unitVariants[$unit1] / $unitVariants[$unit2];
            }
        }

        return null;
    }

    /**
     * Returns unit(s) as the product of numerator units divided by the product of denominator units
     *
     * @param string[] $numerators
     * @param string[] $denominators
     *
     * @phpstan-param list<string> $numerators
     * @phpstan-param list<string> $denominators
     *
     * @return string
     */
    private static function getUnitString(array $numerators, array $denominators)
    {
        if (!\count($numerators)) {
            if (\count($denominators) === 0) {
                return 'no units';
            }

            if (\count($denominators) === 1) {
                return $denominators[0] . '^-1';
            }

            return '(' . implode('*', $denominators) . ')^-1';
        }

        if (\count($denominators) > 1) {
            return implode('*', $numerators) . '/(' . implode('*', $denominators) . ')';
        }

        return implode('*', $numerators) . (\count($denominators) ? '/' . $denominators[0] : '');
    }
}
