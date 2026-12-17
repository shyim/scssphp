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

use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassModule\MathModule;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The evaluation of calculations: `calc()`, `min()`, `max()` and `clamp()`.
 *
 * A part of the compiler: the functions are methods of it, named after
 * the function (`map-get()` is `libMapGet()`), next to the list of their
 * parameters.
 *
 * @internal
 */
trait Calculations
{
    /**
     * Returns the name of a calculation (`calc()`, `clamp()`, `min()` or `max()`
     * which could not be reduced to a number), or null for any other value.
     *
     * @param array<mixed>|Number $value
     *
     * @return string|null
     */
    private function getCalculationName($value)
    {
        if ($value instanceof Number || $value[0] !== Type::T_FUNCTION || ! empty($value[3]) || ! isset($value[2][2])) {
            return null;
        }

        $name = $value[1];

        if (\array_key_exists($name, self::CALCULATION_MAX_ARGUMENTS)) {
            return $name;
        }

        $lower = strtolower($name);

        return \array_key_exists($lower, self::CALCULATION_MAX_ARGUMENTS) ? $lower : null;
    }

    /**
     * Returns a value without what does not matter when comparing it to another
     * value: the function its colors were created with, the quotes of the
     * strings and the way the lists were written.
     *
     * @param mixed $value
     * @param bool  $nested
     *
     * @return mixed
     */
    private function normalizeForComparison($value, $nested = false)
    {
        if (! \is_array($value) || ! isset($value[0])) {
            return $value;
        }

        switch ($value[0]) {
            case Type::T_COLOR:
                unset($value['format']);

                return $value;

            case Type::T_STRING:
            case Type::T_KEYWORD:
                if (! $nested || ($value[0] === Type::T_KEYWORD && $this->coerceColor($value))) {
                    return $value;
                }

                return [Type::T_STRING, '', [$value[0] === Type::T_KEYWORD ? $value[1] : $this->compileStringContent($value)]];

            case Type::T_LIST:
                if (! \is_array($value[2])) {
                    return $value;
                }

                foreach ($value[2] as $i => $item) {
                    $value[2][$i] = $this->normalizeForComparison($item, true);
                }

                if ($value[1] === ' ') {
                    $value[1] = '';
                }

                if (isset($value['enclosing']) && $value['enclosing'] !== 'bracket') {
                    unset($value['enclosing']);
                }

                return $value;

            case Type::T_MAP:
                foreach ([1, 2] as $part) {
                    foreach ($value[$part] as $i => $item) {
                        $value[$part][$i] = $this->normalizeForComparison($item, true);
                    }
                }

                return $value;
        }

        return $value;
    }

    /**
     * The units which are known to be compatible with each other in CSS: the
     * units of different groups cannot be used together in a calculation.
     */
    private const CALCULATION_UNITS = [
        'em' => 0, 'ex' => 0, 'ch' => 0, 'rem' => 0, 'vw' => 0, 'vh' => 0, 'vmin' => 0, 'vmax' => 0,
        'cm' => 0, 'mm' => 0, 'q' => 0, 'in' => 0, 'pt' => 0, 'pc' => 0, 'px' => 0,
        'deg' => 1, 'grad' => 1, 'rad' => 1, 'turn' => 1,
        's' => 2, 'ms' => 2,
        'hz' => 3, 'khz' => 3,
        'dpi' => 4, 'dpcm' => 4, 'dppx' => 4,
    ];

    /**
     * Evaluate a calculation: the result is a number when it can be computed
     * now, and the calculation for the browser otherwise.
     *
     * @param array<mixed> $calculation
     *
     * @return array<mixed>|Number
     *
     * @throws CompilerException
     */
    private function evaluateCalculation(array $calculation)
    {
        $name = $calculation[1];

        if ($name === 'parens' || $name === 'list') {
            return $this->evaluateCalculationValue($calculation, null);
        }

        if (isset($calculation['call']) && $this->hasStylesheetFunction($name)) {
            // a function of the stylesheet has this name: it is the one which is called
            return $this->reduce([Type::T_FUNCTION_CALL, $name, $calculation['call']], true);
        }

        $legacy = $name === 'min' || $name === 'max' || $name === 'round' || $name === 'abs' ? $name : null;
        $count = \count($calculation[2]);
        $maxArgs = self::CALCULATION_MAX_ARGUMENTS[$name];

        if ($count === 0) {
            throw $this->error('Missing argument.');
        }

        if ($maxArgs !== null && $count > $maxArgs) {
            throw $this->error(
                'Only %d %s allowed, but %d were passed.',
                $maxArgs,
                $maxArgs === 1 ? 'argument' : 'arguments',
                $count
            );
        }

        $args = [];

        foreach ($calculation[2] as $argument) {
            $args[] = $this->evaluateCalculationValue($argument, $legacy);
        }

        if ($this->inSupportsDeclaration) {
            // the calculations of the declarations of `@supports` are not simplified
            return [Type::T_FUNCTION, $name, [Type::T_LIST, ',', $args]];
        }

        $first = $args[0];
        $second = $args[1] ?? null;

        switch ($name) {
            case 'calc':
                if ($first instanceof Number || $this->getCalculationName($first) !== null) {
                    return $first;
                }
                break;

            case 'min':
            case 'max':
                $result = null;

                foreach ($args as $arg) {
                    if (! $arg instanceof Number || ($result !== null && ! $result->isComparableTo($arg))) {
                        $result = null;
                        break;
                    }

                    if ($result === null || ($name === 'min' ? $result->greaterThan($arg) : $result->lessThan($arg))) {
                        $result = $arg;
                    }
                }

                if ($result !== null) {
                    return $result;
                }

                $this->assertCompatibleCalculationNumbers($args);
                break;

            case 'hypot':
                $this->assertCompatibleCalculationNumbers($args);

                if (! $first instanceof Number || $first->hasUnit('%')) {
                    break;
                }

                $subtotal = 0.0;

                foreach ($args as $arg) {
                    if (! $arg instanceof Number || ! $this->haveCompatibleUnits($arg, $first)) {
                        break 2;
                    }

                    $value = $arg->unitless()
                        ? $arg->getDimension()
                        : $arg->coerce($first->getNumeratorUnits(), $first->getDenominatorUnits())->getDimension();
                    $subtotal += $value * $value;
                }

                return new Number(sqrt($subtotal), $first->getNumeratorUnits(), $first->getDenominatorUnits());

            case 'sqrt':
            case 'atan':
            case 'asin':
            case 'acos':
                if (! $first instanceof Number) {
                    break;
                }

                $first->assertNoUnits();

                return MathModule::call($this, $name, [$first]);

            case 'sin':
            case 'cos':
            case 'tan':
                if (! $first instanceof Number) {
                    break;
                }

                return MathModule::call($this, $name, [$first]);

            case 'abs':
                if (! $first instanceof Number) {
                    break;
                }

                if ($first->hasUnit('%')) {
                    if ($this->sassVersion === SassVersion::V2) {
                        break;
                    }

                    $this->warnWithTrace(
                        "Passing percentage units to the global abs() function is deprecated.\n"
                        . "In the future, this will emit a CSS abs() function to be resolved by the browser.\n"
                        . 'To preserve current behavior: math.abs(' . $first->output($this) . ")\n"
                        . 'To emit a CSS abs() now: abs(#{' . $first->output($this) . "})\n"
                        . 'More info: https://sass-lang.com/d/abs-percent',
                        'abs-percent',
                        $this->callSpan
                    );
                }

                return new Number(abs($first->getNumericDimension()), $first->getNumeratorUnits(), $first->getDenominatorUnits());

            case 'exp':
                if (! $first instanceof Number) {
                    break;
                }

                $first->assertNoUnits();

                return new Number(M_E ** $first->getDimension(), '');

            case 'sign':
                if (! $first instanceof Number) {
                    break;
                }

                $value = $first->getNumericDimension();

                if (is_nan($value) || $value == 0) {
                    return $first;
                }

                if ($first->hasUnit('%')) {
                    break;
                }

                return new Number($value <=> 0, $first->getNumeratorUnits(), $first->getDenominatorUnits());

            case 'clamp':
                $third = $args[2] ?? null;

                if (
                    $first instanceof Number && $second instanceof Number && $third instanceof Number
                    && $this->haveCompatibleUnits($first, $second) && $this->haveCompatibleUnits($first, $third)
                ) {
                    if ($second->lessThanOrEqual($first)) {
                        return $first;
                    }

                    if ($second->greaterThanOrEqual($third)) {
                        return $third;
                    }

                    return $second;
                }

                $this->assertCompatibleCalculationNumbers($args);
                $this->assertCalculationLength($args, 3);
                break;

            case 'pow':
                $this->assertCalculationLength($args, 2);

                if (! $first instanceof Number || ! $second instanceof Number) {
                    break;
                }

                $first->assertNoUnits();
                $second->assertNoUnits();

                return MathModule::call($this, 'pow', [$first, $second]);

            case 'log':
                if (! $first instanceof Number || ($second !== null && ! $second instanceof Number)) {
                    break;
                }

                $first->assertNoUnits();

                if ($second instanceof Number) {
                    $second->assertNoUnits();
                }

                return MathModule::call($this, 'log', [$first, $second ?? static::$null]);

            case 'atan2':
                $this->assertCalculationLength($args, 2);
                $this->assertCompatibleCalculationNumbers($args);

                if (
                    ! $first instanceof Number || ! $second instanceof Number
                    || $first->hasUnit('%') || $second->hasUnit('%') || ! $this->haveCompatibleUnits($first, $second)
                ) {
                    break;
                }

                return MathModule::call($this, 'atan2', [$first, $second]);

            case 'rem':
            case 'mod':
                $this->assertCalculationLength($args, 2);
                $this->assertCompatibleCalculationNumbers($args);

                if (
                    ! $first instanceof Number || ! $second instanceof Number
                    || ! $this->haveCompatibleUnits($first, $second)
                ) {
                    break;
                }

                $result = $first->modulo($second);

                if ($name === 'mod') {
                    return $result;
                }

                $dividendValue = (float) $first->getDimension();
                $modulusValue = (float) $second->getDimension();

                if (self::signIncludingZero($modulusValue) !== self::signIncludingZero($dividendValue)) {
                    if (is_infinite($modulusValue)) {
                        return $first;
                    }

                    if ($result->getDimension() == 0) {
                        return $result->unaryMinus();
                    }

                    return $result->minus($second);
                }

                return $result;

            case 'round':
                return $this->roundCalculation($args, $legacy !== null);

            case 'calc-size':
                $this->assertCalculationLength($args, 2);
                break;
        }

        return [Type::T_FUNCTION, $name, [Type::T_LIST, ',', $args]];
    }

    /**
     * How many arguments each calculation takes at most
     */
    private const CALCULATION_MAX_ARGUMENTS = [
        'calc' => 1, 'sqrt' => 1, 'sin' => 1, 'cos' => 1, 'tan' => 1, 'asin' => 1, 'acos' => 1, 'atan' => 1,
        'abs' => 1, 'exp' => 1, 'sign' => 1,
        'min' => null, 'max' => null, 'hypot' => null,
        'pow' => 2, 'atan2' => 2, 'log' => 2, 'mod' => 2, 'rem' => 2, 'calc-size' => 2,
        'round' => 3, 'clamp' => 3,
    ];

    /**
     * Whether the stylesheet, or the PHP code using the compiler, defines a
     * function with this name
     *
     * @param string $name
     *
     * @return bool
     */
    private function hasStylesheetFunction($name)
    {
        $normalizedName = $this->normalizeName($name);

        if (isset($this->userFunctions[$normalizedName])) {
            return true;
        }

        if (! isset($this->definedFunctions[$normalizedName]) && ! $this->usesModules) {
            return false;
        }

        return (bool) $this->get(static::$namespaces['function'] . $name, false);
    }

    /**
     * @param float $value
     *
     * @return float -1.0 for a negative number and for the negative zero, 1.0 otherwise
     */
    private static function signIncludingZero($value)
    {
        if ($value == 0) {
            return fdiv(1, $value) < 0 ? -1.0 : 1.0;
        }

        return $value < 0 ? -1.0 : ($value > 0 ? 1.0 : NAN);
    }

    /**
     * Checks that a calculation has all its arguments, unless one of them can
     * stand for several
     *
     * @param array<array<mixed>|Number> $args
     * @param int                        $expectedLength
     *
     * @return void
     */
    private function assertCalculationLength(array $args, $expectedLength)
    {
        if (\count($args) === $expectedLength) {
            return;
        }

        foreach ($args as $arg) {
            if (! $arg instanceof Number && $arg[0] === Type::T_STRING) {
                return;
            }
        }

        throw $this->error(
            '%d arguments required, but only %d %s passed.',
            $expectedLength,
            \count($args),
            \count($args) === 1 ? 'was' : 'were'
        );
    }

    /**
     * `round()`: the Sass function, or the calculation of CSS with a rounding
     * strategy and a step
     *
     * @param list<array<mixed>|Number> $args     the values of the arguments
     * @param bool                      $inLegacy
     *
     * @return array<mixed>|Number
     */
    private function roundCalculation(array $args, $inLegacy)
    {
        $strategyOrNumber = $args[0];
        $numberOrStep = $args[1] ?? null;
        $step = $args[2] ?? null;
        $strategies = ['nearest' => true, 'up' => true, 'down' => true, 'to-zero' => true];
        $text = ! $strategyOrNumber instanceof Number && $strategyOrNumber[0] === Type::T_STRING
            ? $this->compileStringContent($strategyOrNumber)
            : null;
        $isStrategy = $text !== null && isset($strategies[$text]);
        $calculation = function (array $arguments) {
            return [Type::T_FUNCTION, 'round', [Type::T_LIST, ',', $arguments]];
        };

        if ($strategyOrNumber instanceof Number && $numberOrStep === null && $step === null) {
            if (! $strategyOrNumber->hasUnits()) {
                return new Number(self::roundHalfAwayFromZero($strategyOrNumber->getNumericDimension()), '');
            }

            if ($inLegacy) {
                $this->warnWithTrace(
                    'In future versions of Sass, round() will be interpreted as a CSS round() calculation. This '
                    . 'requires an explicit modulus when rounding numbers with units. If you want to use the Sass '
                    . "function, call math.round() instead.\n\nSee https://sass-lang.com/d/import",
                    'global-builtin',
                    $this->callSpan
                );

                return new Number(
                    self::roundHalfAwayFromZero($strategyOrNumber->getNumericDimension()),
                    $strategyOrNumber->getNumeratorUnits(),
                    $strategyOrNumber->getDenominatorUnits()
                );
            }
        }

        if ($strategyOrNumber instanceof Number && $numberOrStep instanceof Number && $step === null) {
            $this->assertCompatibleCalculationNumbers([$strategyOrNumber, $numberOrStep]);

            if (! $this->haveCompatibleUnits($strategyOrNumber, $numberOrStep)) {
                return $calculation([$strategyOrNumber, $numberOrStep]);
            }

            return $this->roundWithStep('nearest', $strategyOrNumber, $numberOrStep);
        }

        if ($isStrategy && $numberOrStep instanceof Number && $step instanceof Number) {
            $this->assertCompatibleCalculationNumbers([$numberOrStep, $step]);

            if (! $this->haveCompatibleUnits($numberOrStep, $step)) {
                return $calculation([$strategyOrNumber, $numberOrStep, $step]);
            }

            \assert($text !== null);

            return $this->roundWithStep($text, $numberOrStep, $step);
        }

        if ($isStrategy && $numberOrStep !== null && $step === null) {
            if (! $numberOrStep instanceof Number && $numberOrStep[0] === Type::T_STRING) {
                return $calculation([$strategyOrNumber, $numberOrStep]);
            }

            throw $this->error('If strategy is not null, step is required.');
        }

        if ($isStrategy && $numberOrStep === null) {
            throw $this->error('Number to round and step arguments are required.');
        }

        if ($numberOrStep === null) {
            return $calculation([$strategyOrNumber]);
        }

        if ($step === null) {
            return $calculation([$strategyOrNumber, $numberOrStep]);
        }

        if ($isStrategy || ($text !== null && preg_match('/^(?:attr|var|if)\(/i', $text) && \strlen($text) >= 6)) {
            return $calculation([$strategyOrNumber, $numberOrStep, $step]);
        }

        throw $this->error(
            '%s must be either nearest, up, down or to-zero.',
            $this->compileValue($this->calculationValueAsString($strategyOrNumber))
        );
    }

    /**
     * @param float|int $value
     *
     * @return float|int
     */
    private static function roundHalfAwayFromZero($value)
    {
        return is_finite($value) ? round($value) : $value;
    }

    /**
     * @param string $strategy
     * @param Number $number
     * @param Number $step
     *
     * @return Number
     */
    private function roundWithStep($strategy, Number $number, Number $step)
    {
        $matchUnits = function ($value) use ($number) {
            return new Number($value, $number->getNumeratorUnits(), $number->getDenominatorUnits());
        };
        $value = (float) $number->getDimension();
        $stepValue = (float) $step->getDimension();

        if ((is_infinite($value) && is_infinite($stepValue)) || $stepValue == 0 || is_nan($value) || is_nan($stepValue)) {
            return $matchUnits(NAN);
        }

        if (is_infinite($value)) {
            return $number;
        }

        if (is_infinite($stepValue)) {
            if ($value == 0) {
                return $number;
            }

            switch ($strategy) {
                case 'nearest':
                case 'to-zero':
                    return $matchUnits($value > 0 ? 0.0 : -0.0);

                case 'up':
                    return $matchUnits($value > 0 ? INF : -0.0);

                default:
                    return $matchUnits($value < 0 ? -INF : 0.0);
            }
        }

        $stepWithNumberUnit = $step->unitless() || $number->unitless()
            ? $stepValue
            : (float) $step->coerce($number->getNumeratorUnits(), $number->getDenominatorUnits())->getDimension();
        $quotient = $value / $stepWithNumberUnit;

        switch ($strategy) {
            case 'nearest':
                return $matchUnits(round($quotient) * $stepWithNumberUnit);

            case 'up':
                return $matchUnits(($stepValue < 0 ? floor($quotient) : ceil($quotient)) * $stepWithNumberUnit);

            case 'down':
                return $matchUnits(($stepValue < 0 ? ceil($quotient) : floor($quotient)) * $stepWithNumberUnit);

            default:
                return $matchUnits(($value < 0 ? ceil($quotient) : floor($quotient)) * $stepWithNumberUnit);
        }
    }

    /**
     * A value of a calculation as the unquoted string it is in a list of values
     *
     * @param array<mixed>|Number $value
     *
     * @return array<mixed>
     */
    private function calculationValueAsString($value)
    {
        return [Type::T_STRING, '', [$this->compileCalculationValue($value)]];
    }

    /**
     * @internal
     *
     * The value of a variable used in a calculation, as the generated code
     * gives it: marked as a value, a keyword being otherwise taken as written
     * in the calculation
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public function calculationVariable($value)
    {
        if (\is_array($value) && $value[0] === Type::T_KEYWORD) {
            $value['fromVariable'] = true;
        }

        return $value;
    }

    /**
     * Evaluate a value of a calculation.
     *
     * @param array<mixed>|Number $value
     * @param string|null         $legacy the name of the calculation when it is also a Sass function, which
     *                                    lets numbers without unit be used with numbers with units
     *
     * @return array<mixed>|Number a number, an unquoted string, a calculation or an operation
     *
     * @throws CompilerException
     */
    private function evaluateCalculationValue($value, $legacy)
    {
        if ($value instanceof Number) {
            return $value;
        }

        switch ($value[0]) {
            case Type::T_CALCULATION_OPERATION:
                $left = $this->evaluateCalculationValue($value[2], $legacy);
                $right = $this->evaluateCalculationValue($value[3], $legacy);

                if ($this->inSupportsDeclaration) {
                    // kept as it is written
                    return [Type::T_CALCULATION_OPERATION, $value[1], $left, $right];
                }

                return $this->operateInCalculation($value[1], $left, $right, $legacy, $value['span'] ?? null);

            case Type::T_CALCULATION:
                if ($value[1] === 'parens') {
                    $result = $this->evaluateCalculationValue($value[2][0], $legacy);

                    // what is not known can stand for anything: its parentheses are kept
                    if (! $result instanceof Number && $result[0] === Type::T_STRING) {
                        return [Type::T_STRING, '', ['(' . $this->compileStringContent($result) . ')']];
                    }

                    return $result;
                }

                if ($value[1] === 'list') {
                    $elements = [];

                    foreach ($value[2] as $element) {
                        $elements[] = $this->evaluateCalculationValue($element, $legacy);
                    }

                    $texts = [];

                    foreach ($elements as $i => $element) {
                        $isString = ! $element instanceof Number && $element[0] === Type::T_STRING;

                        if ($i > 0) {
                            $previous = $elements[$i - 1];

                            if (! $isString && ($previous instanceof Number || $previous[0] !== Type::T_STRING)) {
                                $node = $value[2][$i];

                                $dimension = $node instanceof Number ? $node->getDimension() : 0;

                                if ($dimension < 0 || ! empty($value['signed'][$i])) {
                                    throw $this->error('"+" and "-" must be surrounded by whitespace in calculations.');
                                }

                                throw $this->error('Missing math operator.');
                            }
                        }

                        $text = $this->compileCalculationValue($element);
                        $node = $value[2][$i];

                        if (
                            ! $element instanceof Number && $element[0] === Type::T_CALCULATION_OPERATION
                            && ! $node instanceof Number && $node[0] === Type::T_CALCULATION && $node[1] === 'parens'
                        ) {
                            $text = '(' . $text . ')';
                        }

                        $texts[] = $text;
                    }

                    return [Type::T_STRING, '', [implode(' ', $texts)]];
                }
                break;

            case Type::T_KEYWORD:
                switch (strtolower($value[1])) {
                    case 'pi':
                        return new Number(M_PI, '');

                    case 'e':
                        return new Number(M_E, '');

                    case 'infinity':
                        return new Number(INF, '');

                    case '-infinity':
                        return new Number(-INF, '');

                    case 'nan':
                        return new Number(NAN, '');
                }

                if (! empty($value['fromVariable'])) {
                    // the value of a variable: not something written in the calculation
                    unset($value['fromVariable']);

                    if ($value === static::$true || $value === static::$false || $value[1] === 'null' || $this->coerceColor($value)) {
                        throw $this->error('Value %s can\'t be used in a calculation.', $this->valueToText($value));
                    }
                } elseif ($value === static::$true || $value === static::$false || $value[1] === 'null' || $this->coerceColor($value)) {
                    throw $this->error("This expression can't be used in a calculation.");
                }

                return [Type::T_STRING, '', [$value[1]]];

            case Type::T_STRING:
                if ($value[1] === '') {
                    // an identifier with interpolation
                    return [Type::T_STRING, '', [$this->compileValue($this->reduce($value, true))]];
                }
                break;
        }

        $result = $this->reduce($value, true);

        if ($result instanceof Number) {
            return $result;
        }

        $name = $this->getCalculationName($result);

        if ($name === 'calc' && ! $this->inSupportsDeclaration) {
            // the argument of the nested calculation is used directly
            $arguments = isset($result[2][2]) && \is_array($result[2][2]) ? $result[2][2] : [];

            if (\count($arguments) === 1) {
                $argument = $arguments[0];

                if (! $argument instanceof Number && $argument[0] === Type::T_STRING) {
                    $text = $this->compileStringContent($argument);

                    // what can stand for an operation keeps the precedence it has in its calculation
                    if (preg_match('/[\s\/*]/', $text) || stripos($text, 'var(') === 0) {
                        return [Type::T_STRING, '', ['(' . $text . ')']];
                    }
                }

                return $argument;
            }
        }

        if ($name !== null) {
            return $result;
        }

        switch ($result[0]) {
            case Type::T_KEYWORD:
                if (
                    $result === static::$true || $result === static::$false || $result[1] === 'null'
                    || $this->coerceColor($result)
                ) {
                    break;
                }

                return [Type::T_STRING, '', [$result[1]]];

            case Type::T_FUNCTION:
                // plain CSS function
                return [Type::T_STRING, '', [$this->compileValue($result)]];

            case Type::T_STRING:
                if ($result[1] === '' || $result[1] === null) {
                    return [Type::T_STRING, '', [$this->compileStringContent($result)]];
                }
                break;
        }

        throw $this->error('Value %s can\'t be used in a calculation.', $this->valueToText($result));
    }

    /**
     * Do an operation of a calculation, or return it when it has to be left to
     * the browser.
     *
     * @param string              $operator
     * @param array<mixed>|Number $left
     * @param array<mixed>|Number $right
     * @param string|null         $legacy
     * @param array{int, int, int}|null $span   where the operation is written
     *
     * @return array<mixed>|Number
     */
    private function operateInCalculation($operator, $left, $right, $legacy, $span = null)
    {
        if ($operator === '+' || $operator === '-') {
            if ($left instanceof Number && $right instanceof Number) {
                $compatible = $this->haveCompatibleUnits($left, $right);

                if (! $compatible && $legacy !== null && $left->isComparableTo($right)) {
                    $this->warnWithTrace(
                        'In future versions of Sass, ' . $legacy . '() will be interpreted as the CSS ' . $legacy
                        . "() calculation. This doesn't allow unitless numbers to be mixed with numbers with units. "
                        . 'If you want to use the Sass function, call math.' . $legacy . "() instead.\n\n"
                        . 'See https://sass-lang.com/d/import',
                        'global-builtin',
                        $span ?? $this->callSpan
                    );
                    $compatible = true;
                }

                if ($compatible) {
                    return $operator === '+' ? $left->plus($right) : $left->minus($right);
                }
            }

            $this->assertCompatibleCalculationNumbers([$left, $right]);

            if ($right instanceof Number && $right->getNumericDimension() < -1e-11) {
                // `a + -1px` is `a - 1px`
                $right = $right->times(new Number(-1, ''));
                $operator = $operator === '+' ? '-' : '+';
            }

            return [Type::T_CALCULATION_OPERATION, $operator, $left, $right];
        }

        if ($left instanceof Number && $right instanceof Number) {
            return $operator === '*' ? $left->times($right) : $left->dividedBy($right);
        }

        return [Type::T_CALCULATION_OPERATION, $operator, $left, $right];
    }

    /**
     * Whether two numbers can be added at compile time: they are both unitless,
     * or have units which can be converted to each other.
     *
     * @param Number $number1
     * @param Number $number2
     *
     * @return bool
     */
    private function haveCompatibleUnits(Number $number1, Number $number2)
    {
        if ($number1->unitless() !== $number2->unitless()) {
            return false;
        }

        return $number1->isComparableTo($number2);
    }

    /**
     * Check that the numbers used together in a calculation may be compatible
     * for the browser.
     *
     * @param array<array<mixed>|Number> $values
     *
     * @return void
     *
     * @throws CompilerException
     */
    private function assertCompatibleCalculationNumbers(array $values)
    {
        $numbers = [];

        foreach ($values as $value) {
            if (! $value instanceof Number) {
                continue;
            }

            if (\count($value->getNumeratorUnits()) > 1 || \count($value->getDenominatorUnits()) > 0) {
                throw $this->error('Number %s isn\'t compatible with CSS calculations.', $value->output($this));
            }

            $numbers[] = $value;
        }

        foreach ($numbers as $i => $number1) {
            for ($j = $i + 1; $j < \count($numbers); $j++) {
                $number2 = $numbers[$j];

                if ($number1->unitless() !== $number2->unitless()) {
                    $compatible = false;
                } elseif ($number1->unitless()) {
                    $compatible = true;
                } else {
                    $unit1 = strtolower($number1->getNumeratorUnits()[0]);
                    $unit2 = strtolower($number2->getNumeratorUnits()[0]);

                    // units which are not known can be anything
                    $compatible = ! isset(self::CALCULATION_UNITS[$unit1], self::CALCULATION_UNITS[$unit2])
                        || self::CALCULATION_UNITS[$unit1] === self::CALCULATION_UNITS[$unit2];
                }

                if (! $compatible) {
                    throw $this->error('%s and %s are incompatible.', $number1->output($this), $number2->output($this));
                }
            }
        }
    }

    /**
     * Write a calculation: its name and its arguments.
     *
     * @param array<mixed> $calculation the value of a calculation
     *
     * @return string
     */
    private function compileCalculation(array $calculation)
    {
        $texts = [];

        foreach ($calculation[2][2] as $argument) {
            $texts[] = $this->compileCalculationValue($argument);
        }

        return $calculation[1] . '(' . implode(', ', $texts) . ')';
    }

    /**
     * Write a value of a calculation.
     *
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    private function compileCalculationValue($value)
    {
        if ($value instanceof Number) {
            return $value->outputInCalculation($this);
        }

        if ($value[0] === Type::T_CALCULATION_OPERATION) {
            return $this->compileCalculationOperation($value);
        }

        return $this->compileValue($value);
    }

    /**
     * Write an operation of a calculation.
     *
     * @param array<mixed> $operation
     *
     * @return string
     */
    private function compileCalculationOperation(array $operation)
    {
        list(, $operator, $left, $right) = $operation;

        $isSum = function ($operator) {
            return $operator === '+' || $operator === '-';
        };

        $compiledLeft = $this->compileCalculationValue($left);
        $compiledRight = $this->compileCalculationValue($right);

        if (
            ! $left instanceof Number && $left[0] === Type::T_CALCULATION_OPERATION
            && $isSum($left[1]) && ! $isSum($operator)
        ) {
            $compiledLeft = "($compiledLeft)";
        }

        if ($right instanceof Number) {
            // a number written as a product is one operand of the division
            if (
                $operator === '/'
                && (is_finite((float) $right->getDimension())
                    ? \count($right->getNumeratorUnits()) > 1 || $right->getDenominatorUnits()
                    : $right->hasUnits())
            ) {
                $compiledRight = "($compiledRight)";
            }
        } elseif (
            $right[0] === Type::T_CALCULATION_OPERATION
            && ($operator === '/' || ($operator !== '+' && $isSum($right[1])))
        ) {
            $compiledRight = "($compiledRight)";
        }

        return "$compiledLeft $operator $compiledRight";
    }
}
