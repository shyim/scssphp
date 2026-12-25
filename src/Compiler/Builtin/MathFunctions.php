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

use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassModule\MathModule;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about numbers. (The ones only `sass:math` has are in MathModule.)
 *
 * Each function is a method named after it (`map-get()` is `libMapGet()`),
 * next to the list of its parameters. What it takes from the compiler is
 * what it calls on it.
 *
 * @internal
 */
final class MathFunctions
{
    /**
     * @var Compiler
     */
    private $compiler;

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    /** @var list<string> */
    public static $libPercentage = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libPercentage($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');
        $num->assertNoUnits('number');

        return new Number($num->getDimension() * 100, '%');
    }

    /** @var list<string> */
    public static $libRound = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libRound($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');

        $value = $num->getNumericDimension();

        if (is_finite($value)) {
            // half away from zero, and never the negative zero
            $value = round($value) + 0.0;
        }

        return new Number($value, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /** @var list<string> */
    public static $libFloor = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libFloor($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');

        // never the negative zero
        return new Number(floor($num->getNumericDimension()) + 0.0, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /** @var list<string> */
    public static $libCeil = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libCeil($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');

        // never the negative zero
        return new Number(ceil($num->getNumericDimension()) + 0.0, $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /** @var list<string> */
    public static $libAbs = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libAbs($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');

        if ($this->compiler->isGlobalBuiltInCall()) {
            if ($num->hasUnit('%')) {
                $this->compiler->warnWithTrace(
                    "Passing percentage units to the global abs() function is deprecated.\n"
                    . "In the future, this will emit a CSS abs() function to be resolved by the browser.\n"
                    . 'To preserve current behavior: math.abs(' . $num->output($this->compiler) . ")\n"
                    . 'To emit a CSS abs() now: abs(#{' . $num->output($this->compiler) . "})\n"
                    . 'More info: https://sass-lang.com/d/abs-percent',
                    'abs-percent',
                    $this->compiler->getCallSpan()
                );
            } else {
                $this->compiler->warnForGlobalBuiltIn('math', 'abs');
            }
        }

        return new Number(abs($num->getNumericDimension()), $num->getNumeratorUnits(), $num->getDenominatorUnits());
    }

    /** @var list<string> */
    public static $libMin = ['numbers...'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libMin($args)
    {
        /**
         * @var Number|null
         */
        $min = null;

        foreach ($args[0][2] as $arg) {
            $number = $this->compiler->assertNumber($arg);

            if (\is_null($min) || $min->greaterThan($number)) {
                $min = $number;
            }
        }

        if (!\is_null($min)) {
            return $min;
        }

        throw $this->compiler->error('At least one argument must be passed.');
    }

    /** @var list<string> */
    public static $libMax = ['numbers...'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libMax($args)
    {
        /**
         * @var Number|null
         */
        $max = null;

        foreach ($args[0][2] as $arg) {
            $number = $this->compiler->assertNumber($arg);

            if (\is_null($max) || $max->lessThan($number)) {
                $max = $number;
            }
        }

        if (!\is_null($max)) {
            return $max;
        }

        throw $this->compiler->error('At least one argument must be passed.');
    }

    /** @var list<string> */
    public static $libUnit = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libUnit($args)
    {
        $num = $this->compiler->assertNumber($args[0], 'number');

        return [Type::T_STRING, '"', [$num->unitStr()]];
    }

    /** @var list<string> */
    public static $libUnitless = ['number'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libUnitless($args)
    {
        $value = $this->compiler->assertNumber($args[0], 'number');

        return $this->compiler->toBool($value->unitless());
    }

    /** @var list<list<string>> */
    public static $libComparable = [
        ['number1', 'number2'],
        ['number-1', 'number-2']
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libComparable($args)
    {
        list($number1, $number2) = $args;

        if (
            ! $number1 instanceof Number ||
            ! $number2 instanceof Number
        ) {
            throw $this->compiler->error('Invalid argument(s) for "comparable"');
        }

        return $this->compiler->toBool($number1->isComparableTo($number2));
    }

    /** @var list<list<string>> */
    public static $libRandom = [
        ['limit:null'],
        ['args...'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return Number|array<mixed>
     */
    public function libRandom($args)
    {
        $argument = $args[0] ?? null;
        $isRestList = ! $argument instanceof Number && \is_array($argument)
            && $argument[0] === Type::T_LIST && isset($argument[3]) && \is_array($argument[3]);

        if ($isRestList && $this->compiler->getSassVersion() === SassVersion::V2) {
            if ($argument[3] !== []) {
                $unknownNames = array_keys($argument[3]);
                $lastName = array_pop($unknownNames);
                $message = sprintf(
                    'No parameter%s named $%s%s.',
                    $unknownNames ? 's' : '',
                    $unknownNames ? implode(', $', $unknownNames) . ' or $' : '',
                    $lastName
                );

                throw new SassScriptException($message);
            }

            $compiled = [];

            foreach ($argument[2] as $value) {
                $compiled[] = $this->compiler->compileValue($value);
            }

            return [Type::T_STRING, '', ['random(' . implode(', ', $compiled) . ')']];
        }

        if ($this->compiler->isGlobalBuiltInCall()) {
            $this->compiler->warnForGlobalBuiltIn('math', 'random');
        }

        if ($this->compiler->getSassVersion() === SassVersion::V2) {
            return MathModule::random($this->compiler, $args);
        }

        if (isset($args[0]) && $args[0] !== Compiler::$null) {
            $limit = $this->compiler->assertNumber($args[0], 'limit');

            if ($limit->hasUnits()) {
                $unitString = $limit->unitStr();

                $this->compiler->warnWithTrace(
                    'math.random() will no longer ignore $limit units (' . $limit->output($this->compiler)
                    . ") in a future release.\n\n"
                    . 'Recommendation: math.random(math.div($limit, 1' . $unitString . ')) * 1' . $unitString . "\n\n"
                    . 'To preserve current behavior: math.random(math.div($limit, 1' . $unitString . "))\n\n"
                    . 'More info: https://sass-lang.com/d/function-units',
                    'function-units',
                    $this->compiler->getCallSpan()
                );
            }

            $n = $this->compiler->assertInteger($limit, 'limit');

            if ($n < 1) {
                throw new SassScriptException("\$limit: Must be greater than 0, was $n.");
            }

            return new Number(mt_rand(1, $n), '');
        }

        $max = mt_getrandmax();
        return new Number(mt_rand(0, $max - 1) / $max, '');
    }
}
