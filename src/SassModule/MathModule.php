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

namespace Shyim\ScssPhp\SassModule;

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;
use Shyim\ScssPhp\Warn;

/**
 * The built-in `sass:math` module.
 *
 * Implements the functions and constants documented at
 * https://sass-lang.com/documentation/modules/math, to the extent supported by
 * ScssPhp's number model.
 *
 * @internal
 */
final class MathModule
{
    /**
     * Returns the constant variables exposed by the module, keyed by name
     * (without the leading `$`).
     *
     * @return array<string, Number>
     */
    public static function getVariables()
    {
        return [
            'pi'             => new Number(M_PI, ''),
            'e'              => new Number(M_E, ''),
            'epsilon'        => new Number(PHP_FLOAT_EPSILON, ''),
            'max-safe-integer' => new Number((float) (2 ** 53 - 1), ''),
            'min-safe-integer' => new Number((float) (-(2 ** 53 - 1)), ''),
            'max-number'     => new Number(PHP_FLOAT_MAX, ''),
            // the smallest positive float, which is not a normal one
            'min-number'     => new Number(4.9406564584124654e-324, ''),
        ];
    }

    /**
     * Whether the module exposes a function with the given (kebab-case) name.
     *
     * @param string $name
     *
     * @return bool
     */
    public static function hasFunction($name)
    {
        return isset(self::FUNCTIONS[$name]);
    }

    /**
     * The argument prototype for a member, used by the compiler to sort
     * positional and keyword arguments.
     *
     * @param string $name
     *
     * @return list<string>|null
     */
    public static function getPrototype($name)
    {
        return isset(self::FUNCTIONS[$name]) ? self::FUNCTIONS[$name] : null;
    }

    /**
     * Invoke a math module function.
     *
     * @param Compiler            $compiler
     * @param string              $name     kebab-case member name
     * @param array<array<mixed>|Number> $args     positional argument values (already sorted)
     *
     * @return array<mixed>|Number
     */
    public static function call(Compiler $compiler, $name, array $args)
    {
        $method = self::METHODS[$name];

        return self::$method($compiler, $args);
    }

    /**
     * Argument prototypes, keyed by kebab-case member name. The presence of a
     * key here is also what determines whether the member exists.
     */
    const FUNCTIONS = [
        'ceil'       => ['number'],
        'clamp'      => ['min', 'number', 'max'],
        'floor'      => ['number'],
        'max'        => ['numbers...'],
        'min'        => ['numbers...'],
        'round'      => ['number'],
        'abs'        => ['number'],
        'hypot'      => ['numbers...'],
        'log'        => ['number', 'base:null'],
        'pow'        => ['base', 'exponent'],
        'sqrt'       => ['number'],
        'cos'        => ['number'],
        'sin'        => ['number'],
        'tan'        => ['number'],
        'acos'       => ['number'],
        'asin'       => ['number'],
        'atan'       => ['number'],
        'atan2'      => ['y', 'x'],
        'compatible' => ['number1', 'number2'],
        'is-unitless' => ['number'],
        'unit'       => ['number'],
        'div'        => ['number1', 'number2'],
        'percentage' => ['number'],
        'random'     => ['limit:null'],
    ];

    /**
     * Maps kebab-case member names to the static method implementing them.
     */
    const METHODS = [
        'ceil'       => 'ceil',
        'clamp'      => 'clamp',
        'floor'      => 'floor',
        'max'        => 'max',
        'min'        => 'min',
        'round'      => 'round',
        'abs'        => 'abs',
        'hypot'      => 'hypot',
        'log'        => 'log',
        'pow'        => 'pow',
        'sqrt'       => 'sqrt',
        'cos'        => 'cos',
        'sin'        => 'sin',
        'tan'        => 'tan',
        'acos'       => 'acos',
        'asin'       => 'asin',
        'atan'       => 'atan',
        'atan2'      => 'atan2',
        'compatible' => 'compatible',
        'is-unitless' => 'isUnitless',
        'unit'       => 'unit',
        'div'        => 'div',
        'percentage' => 'percentage',
        'random'     => 'random',
    ];

    // --- Bounding ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function ceil(Compiler $compiler, array $args)
    {
        $num = $compiler->assertNumber($args[0], 'number');

        // never the negative zero
        return new Number(ceil($num->getNumericDimension()) + 0.0, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function floor(Compiler $compiler, array $args)
    {
        $num = $compiler->assertNumber($args[0], 'number');

        // never the negative zero
        return new Number(floor($num->getNumericDimension()) + 0.0, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function round(Compiler $compiler, array $args)
    {
        $num = $compiler->assertNumber($args[0], 'number');

        // never the negative zero
        return new Number(round($num->getNumericDimension()) + 0.0, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function abs(Compiler $compiler, array $args)
    {
        $num = $compiler->assertNumber($args[0], 'number');

        return new Number(abs($num->getNumericDimension()), $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function clamp(Compiler $compiler, array $args)
    {
        $min = $compiler->assertNumber($args[0], 'min');
        $number = $compiler->assertNumber($args[1], 'number');
        $max = $compiler->assertNumber($args[2], 'max');

        if ($min->unitless() !== $number->unitless() || $number->unitless() !== $max->unitless()) {
            $other = $min->unitless() !== $number->unitless() ? $number : $max;
            $otherName = $min->unitless() !== $number->unitless() ? 'number' : 'max';

            throw new SassScriptException(sprintf(
                '$%s: %s and $min: %s have incompatible units (one has units and the other doesn\'t).',
                $otherName,
                $other->output($compiler),
                $min->output($compiler)
            ));
        }

        self::coerceToUnitsOf($number, $min, 'number', 'min');
        self::coerceToUnitsOf($max, $min, 'max', 'min');

        if ($min->greaterThanOrEqual($max)) {
            return $min;
        }
        if ($min->greaterThanOrEqual($number)) {
            return $min;
        }
        if ($max->lessThanOrEqual($number)) {
            return $max;
        }

        return $number;
    }

    // --- Distance ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function hypot(Compiler $compiler, array $args)
    {
        $numbers = self::numberList($compiler, $args, 'numbers');

        if (\count($numbers) === 0) {
            throw SassScriptException::forArgument('At least one argument must be passed.', 'numbers');
        }

        $first = $numbers[0];
        $sum = 0.0;

        foreach ($numbers as $i => $number) {
            if ($number->unitless() !== $first->unitless()) {
                throw new SassScriptException(sprintf(
                    '$numbers[%d]: %s and $numbers[1]: %s have incompatible units (one has units and the other doesn\'t).',
                    $i + 1,
                    $number->output($compiler),
                    $first->output($compiler)
                ));
            }

            $coerced = self::coerceToUnitsOf($number, $first, 'numbers[' . ($i + 1) . ']', 'numbers[1]');
            $sum += $coerced ** 2;
        }

        return new Number(sqrt($sum), $first->getNumeratorUnits(), $first->getDenominatorUnits());
    }

    // --- Exponential ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function log(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        if (self::isNull($args[1])) {
            return new Number(log((float) $number->getDimension()), '');
        }

        $base = $compiler->assertNumber($args[1], 'base');
        $base->assertNoUnits('base');

        return new Number(fdiv(log((float) $number->getDimension()), log((float) $base->getDimension())), '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function pow(Compiler $compiler, array $args)
    {
        $base = $compiler->assertNumber($args[0], 'base');
        $base->assertNoUnits('base');
        $exponent = $compiler->assertNumber($args[1], 'exponent');
        $exponent->assertNoUnits('exponent');

        return new Number(self::power((float) $base->getDimension(), (float) $exponent->getDimension()), '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function sqrt(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        return new Number(sqrt((float) $number->getDimension()), '');
    }

    // --- Trigonometric ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function cos(Compiler $compiler, array $args)
    {
        return new Number(cos(self::angleInRadians($compiler, $args[0], 'number')), '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function sin(Compiler $compiler, array $args)
    {
        return new Number(sin(self::angleInRadians($compiler, $args[0], 'number')), '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function tan(Compiler $compiler, array $args)
    {
        return new Number(tan(self::angleInRadians($compiler, $args[0], 'number')), '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function acos(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        return new Number(rad2deg(acos((float) $number->getDimension())), 'deg');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function asin(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        return new Number(rad2deg(asin((float) $number->getDimension())), 'deg');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function atan(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        return new Number(rad2deg(atan((float) $number->getDimension())), 'deg');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function atan2(Compiler $compiler, array $args)
    {
        $y = $compiler->assertNumber($args[0], 'y');
        $x = $compiler->assertNumber($args[1], 'x');

        if ($x->unitless() !== $y->unitless()) {
            throw new SassScriptException(sprintf(
                '$x: %s and $y: %s have incompatible units (one has units and the other doesn\'t).',
                $x->output($compiler),
                $y->output($compiler)
            ));
        }

        return new Number(rad2deg(atan2((float) $y->getDimension(), (float) self::coerceToUnitsOf($x, $y, 'x', 'y'))), 'deg');
    }

    /**
     * A number raised to a power, as floats are: zero raised to a negative
     * power is infinity.
     *
     * @param float $base
     * @param float $exponent
     *
     * @return float
     */
    private static function power($base, $exponent)
    {
        if (\function_exists('fpow')) {
            return fpow($base, $exponent);
        }

        if ($base == 0 && $exponent < 0) {
            // PHP raises an error for the division by zero
            $isOdd = is_finite($exponent) && floor($exponent) == $exponent && fmod($exponent, 2) != 0;

            return $isOdd && fdiv(1, $base) < 0 ? -INF : INF;
        }

        return $base ** $exponent;
    }

    // --- Unit ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return array<mixed>
     */
    private static function compatible(Compiler $compiler, array $args)
    {
        $number1 = $compiler->assertNumber($args[0], 'number1');
        $number2 = $compiler->assertNumber($args[1], 'number2');

        return $compiler->toBool($number1->isComparableTo($number2));
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return array<mixed>
     */
    private static function isUnitless(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');

        return $compiler->toBool($number->unitless());
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return array<mixed>
     */
    private static function unit(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');

        return [\Shyim\ScssPhp\Type::T_STRING, '"', [$number->unitStr()]];
    }

    // --- Other ---

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return array<mixed>|Number
     */
    private static function div(Compiler $compiler, array $args)
    {
        if (! $args[0] instanceof Number || ! $args[1] instanceof Number) {
            if (
                $compiler->getSassVersion() === SassVersion::V2
                && (
                    $args[0][0] === Type::T_MODULE_REFERENCE || $args[1][0] === Type::T_MODULE_REFERENCE
                    || (
                        ($args[0] instanceof Number || $compiler->coerceColor($args[0]) !== null)
                        && ($args[1] instanceof Number || $compiler->coerceColor($args[1]) !== null)
                    )
                )
            ) {
                throw new SassScriptException('Undefined operation "' . $compiler->valueToText($args[0]) . ' / ' . $compiler->valueToText($args[1]) . '".');
            }

            Warn::warning(
                "math.div() will only support number arguments in a future release.\n"
                . 'Use list.slash() instead for a slash separator.'
            );

            return [
                \Shyim\ScssPhp\Type::T_STRING,
                '',
                [$compiler->compileValue($args[0]) . '/' . $compiler->compileValue($args[1])],
            ];
        }

        return $args[0]->dividedBy($args[1]);
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function percentage(Compiler $compiler, array $args)
    {
        $number = $compiler->assertNumber($args[0], 'number');
        $number->assertNoUnits('number');

        return new Number($number->getDimension() * 100, '%');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    public static function random(Compiler $compiler, array $args)
    {
        $limit = self::isNull($args[0]) ? null : $compiler->assertNumber($args[0], 'limit');

        if ($limit === null) {
            $max = mt_getrandmax();

            return new Number(mt_rand(0, $max - 1) / $max, '');
        }

        if ($limit->hasUnits() && $compiler->getSassVersion() === SassVersion::V1) {
            $unitString = $limit->unitStr();

            $compiler->warnWithTrace(
                'math.random() will no longer ignore $limit units (' . $limit->output($compiler)
                . ") in a future release.\n\n"
                . 'Recommendation: math.random(math.div($limit, 1' . $unitString . ')) * 1' . $unitString . "\n\n"
                . 'To preserve current behavior: math.random(math.div($limit, 1' . $unitString . "))\n\n"
                . 'More info: https://sass-lang.com/d/function-units',
                'function-units',
                $compiler->getCallSpan()
            );
        }

        $n = $compiler->assertInteger($limit, 'limit');

        if ($n < 1) {
            throw SassScriptException::forArgument("Must be greater than 0, was $n.", 'limit');
        }

        $value = mt_rand(1, $n);

        return $compiler->getSassVersion() === SassVersion::V2
            ? new Number($value, $limit->getNumeratorUnits(), $limit->getDenominatorUnits())
            : new Number($value, '');
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function min(Compiler $compiler, array $args)
    {
        $numbers = self::numberList($compiler, $args, 'numbers');
        $min = null;

        foreach ($numbers as $number) {
            if ($min === null || $min->greaterThan($number)) {
                $min = $number;
            }
        }

        if ($min === null) {
            throw SassScriptException::forArgument('At least one argument must be passed.', 'numbers');
        }

        return $min;
    }

    /**
     * @param array<array<mixed>|Number> $args
     *
     * @return Number
     */
    private static function max(Compiler $compiler, array $args)
    {
        $numbers = self::numberList($compiler, $args, 'numbers');
        $max = null;

        foreach ($numbers as $number) {
            if ($max === null || $max->lessThan($number)) {
                $max = $number;
            }
        }

        if ($max === null) {
            throw SassScriptException::forArgument('At least one argument must be passed.', 'numbers');
        }

        return $max;
    }

    // --- Helpers ---

    /**
     * Extract a variadic list of numbers from the single rest-argument.
     *
     * @param Compiler          $compiler
     * @param array<array<mixed>|Number> $args the first one is the list of the numbers
     * @param string            $varName
     *
     * @return list<Number>
     */
    private static function numberList(Compiler $compiler, array $args, $varName)
    {
        $numbers = [];

        foreach ($args[0][2] as $arg) {
            $numbers[] = $compiler->assertNumber($arg, $varName);
        }

        return $numbers;
    }

    /**
     * Whether an argument value represents Sass null (missing optional arg).
     *
     * @param array<mixed>|Number|null $value
     *
     * @return bool
     */
    private static function isNull($value)
    {
        return $value === null || (\is_array($value) && isset($value[0]) && $value[0] === \Shyim\ScssPhp\Type::T_NULL);
    }

    /**
     * Convert an angle argument to radians, accepting deg/grad/rad/turn or no unit.
     *
     * @param Compiler            $compiler
     * @param array<mixed>|Number $value
     * @param string              $varName
     *
     * @return float
     */
    private static function angleInRadians(Compiler $compiler, $value, $varName)
    {
        $number = $compiler->assertNumber($value, $varName);

        if ($number->unitless() || $number->hasUnit('rad')) {
            return $number->getNumericDimension();
        }

        if ($number->hasUnit('deg')) {
            return deg2rad($number->getNumericDimension());
        }

        if ($number->hasUnit('grad')) {
            return $number->getDimension() * M_PI / 200;
        }

        if ($number->hasUnit('turn')) {
            return $number->getDimension() * 2 * M_PI;
        }

        throw SassScriptException::forArgument(sprintf('Expected %s to have an angle unit (deg, grad, rad, turn).', $number), $varName);
    }

    /**
     * Return $number's dimension expressed in the units of $reference.
     *
     * @param Number      $number
     * @param Number      $reference
     * @param string|null $name          the name of the argument the number is, for the error
     * @param string|null $referenceName
     *
     * @return float|int
     */
    private static function coerceToUnitsOf(Number $number, Number $reference, $name = null, $referenceName = null)
    {
        try {
            $coerced = $number->coerce($reference->getNumeratorUnits(), $reference->getDenominatorUnits());
        } catch (SassScriptException $e) {
            if ($name === null) {
                throw $e;
            }

            throw new SassScriptException(sprintf(
                '$%s: %s and $%s: %s have incompatible units.',
                $name,
                $number,
                $referenceName,
                $reference
            ));
        }

        return $coerced->getNumericDimension();
    }
}
