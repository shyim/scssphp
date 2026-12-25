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
use Shyim\ScssPhp\Compiler\ColorSpaces;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\Type;

/**
 * The built-in functions about colors: the global ones and the ones of `sass:color`.
 *
 * Each function is a method named after it (`map-get()` is `libMapGet()`),
 * next to the list of its parameters. What it takes from the compiler is
 * what it calls on it.
 *
 * The functions follow the ones of Dart Sass (`lib/src/functions/color.dart`),
 * which is copyright Google Inc. and under the MIT license.
 *
 * @internal
 */
final class ColorFunctions
{
    /**
     * @var Compiler
     */
    private $compiler;

    public function __construct(Compiler $compiler)
    {
        $this->compiler = $compiler;
    }

    // ### RGB

    /** @var list<list<string>> */
    public static $libRgb = [
        ['red', 'green', 'blue', 'alpha'],
        ['red', 'green', 'blue'],
        ['color', 'alpha'],
        ['channels'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libRgb($args)
    {
        return $this->rgbFunction('rgb', $args);
    }

    /** @var list<list<string>> */
    public static $libRgba = [
        ['red', 'green', 'blue', 'alpha'],
        ['red', 'green', 'blue'],
        ['color', 'alpha'],
        ['channels'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libRgba($args)
    {
        return $this->rgbFunction('rgba', $args);
    }

    /**
     * @param string       $name
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function rgbFunction($name, array $args)
    {
        switch (\count($args)) {
            case 1:
                return $this->parseChannels($name, $args[0], 'rgb', 'channels');

            case 2:
                return $this->rgbTwoArg($name, $args);

            default:
                return $this->rgb($name, $args);
        }
    }

    /**
     * @param string                     $name
     * @param array<array<mixed>|Number> $arguments
     *
     * @return array<mixed>
     */
    private function rgb($name, array $arguments)
    {
        $alpha = $arguments[3] ?? null;

        if (
            $this->isSpecialNumber($arguments[0]) || $this->isSpecialNumber($arguments[1])
            || $this->isSpecialNumber($arguments[2]) || ($alpha !== null && $this->isSpecialNumber($alpha))
        ) {
            return $this->functionString($name, $arguments);
        }

        return $this->colorFromChannels(
            'rgb',
            $this->compiler->assertNumber($arguments[0], 'red'),
            $this->compiler->assertNumber($arguments[1], 'green'),
            $this->compiler->assertNumber($arguments[2], 'blue'),
            $alpha !== null
                ? ColorSpaces::clampLikeCss(
                    $this->percentageOrUnitless($this->compiler->assertNumber($alpha, 'alpha'), 1, 'alpha'),
                    0,
                    1
                )
                : 1,
            true,
            true
        );
    }

    /**
     * @param string                     $name
     * @param array<array<mixed>|Number> $arguments
     *
     * @return array<mixed>
     */
    private function rgbTwoArg($name, array $arguments)
    {
        // rgba(var(--foo), 0.5) is valid CSS because --foo might be `123, 456, 789`
        // and functions are parsed after variable substitution.
        list($first, $second) = $arguments;
        $firstColor = $first instanceof Number ? null : $this->compiler->coerceColor($first);

        if ($this->isSpecialVariable($first) || ($firstColor === null && $this->isSpecialVariable($second))) {
            return $this->functionString($name, $arguments);
        }

        $color = $this->compiler->assertColor($first, 'color');

        if (! ColorSpaces::isLegacy($color)) {
            throw SassScriptException::forArgument(
                'Expected ' . $this->inspect($color) . " to be in the legacy RGB, HSL, or HWB color space.\n\n"
                . 'Recommendation: color.change(' . $this->inspect($color) . ', $alpha: '
                . $this->compiler->compileValue($second) . ')',
                $name
            );
        }

        $color = ColorSpaces::toSpace($color, 'rgb');

        if ($this->isSpecialNumber($second)) {
            return $this->functionString($name, [
                new Number($color[1] ?? 0, ''),
                new Number($color[2] ?? 0, ''),
                new Number($color[3] ?? 0, ''),
                $second,
            ]);
        }

        $alpha = $this->compiler->assertNumber($second, 'alpha');

        return $this->changeAlpha(
            $color,
            ColorSpaces::clampLikeCss($this->percentageOrUnitless($alpha, 1, 'alpha'), 0, 1)
        );
    }

    /** @var list<string> */
    public static $libRed = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libRed($args)
    {
        return $this->channelFunction('red', 'rgb', $args, null, true);
    }

    /** @var list<string> */
    public static $libGreen = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libGreen($args)
    {
        return $this->channelFunction('green', 'rgb', $args, null, true);
    }

    /** @var list<string> */
    public static $libBlue = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libBlue($args)
    {
        return $this->channelFunction('blue', 'rgb', $args, null, true);
    }

    /**
     * The functions giving one channel of a legacy color
     *
     * @param string       $name
     * @param string       $space
     * @param array<mixed> $args
     * @param string|null  $unit
     * @param bool         $round
     *
     * @return Number
     */
    private function channelFunction($name, $space, array $args, $unit = null, $round = false)
    {
        $global = $this->compiler->isGlobalBuiltInCall();
        $suggestion = 'color.channel($color, "' . $name . '", $space: ' . $space . ")\n\n"
            . 'More info: https://sass-lang.com/d/color-functions';
        if ($this->compiler->getSassVersion() === SassVersion::V2) {
            throw new SassScriptException("color.$name() is no longer supported. Suggestion:\n\n" . $suggestion);
        }

        $value = $this->legacyChannel($this->compiler->assertColor($args[0], 'color'), $space, $name);

        if ($round) {
            // as Dart rounds: half away from zero
            $value = (int) round($value);
        }

        $this->deprecation(
            ($global ? '' : 'color.') . $name . "() is deprecated. Suggestion:\n\n"
            . $suggestion,
            'color-functions'
        );

        return new Number($value, $unit ?? '');
    }

    /**
     * A channel of a legacy color in a legacy space
     *
     * @param array<mixed> $color
     * @param string       $space
     * @param string       $channel
     *
     * @return float|int
     */
    private function legacyChannel(array $color, $space, $channel)
    {
        if (! ColorSpaces::isLegacy($color)) {
            throw new SassScriptException(
                'color.' . $channel . '() is only supported for legacy colors. Please use '
                . 'color.channel() instead with an explicit $space argument.'
            );
        }

        $converted = ColorSpaces::toSpace($color, $space);

        foreach (ColorSpaces::CHANNELS[$space] as $i => $info) {
            if ($info[0] === $channel) {
                return $converted[$i + 1] ?? 0;
            }
        }

        throw new \LogicException("No channel $channel in the color space $space.");
    }

    /** @var list<string> */
    public static $libMix = ['color1', 'color2', 'weight:50%', 'method:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libMix($args)
    {
        $color1 = $this->compiler->assertColor($args[0], 'color1');
        $color2 = $this->compiler->assertColor($args[1], 'color2');
        $weight = $this->compiler->assertNumber($args[2], 'weight');

        if (! $this->isNull($args[3] ?? null)) {
            list($space, $hueMethod) = $this->interpolationMethod($args[3], 'method');

            return ColorSpaces::interpolate(
                $color1,
                $color2,
                $space,
                $hueMethod,
                $weight->valueInRangeWithUnit(0, 100, 'weight', '%') / 100,
                false
            );
        }

        $this->checkPercent($weight, 'weight');

        if (! ColorSpaces::isLegacy($color1)) {
            throw SassScriptException::forArgument(
                'To use color.mix() with non-legacy color ' . $this->inspect($color1) . ', you must provide a $method.',
                'color1'
            );
        }

        if (! ColorSpaces::isLegacy($color2)) {
            throw SassScriptException::forArgument(
                'To use color.mix() with non-legacy color ' . $this->inspect($color2) . ', you must provide a $method.',
                'color2'
            );
        }

        return $this->mixLegacy($color1, $color2, $weight);
    }

    /**
     * The space and the hue interpolation method of a `$method` argument
     *
     * @param array<mixed>|Number $value
     * @param string              $name
     *
     * @return array{string, string|null}
     */
    private function interpolationMethod($value, $name)
    {
        $list = $this->commonListStyle($value, $name, false);

        if (! $list) {
            throw SassScriptException::forArgument('Expected a color interpolation method, got an empty list.', $name);
        }

        $space = $this->spaceFromName($this->unquotedText($list[0], $name), $name);

        if (\count($list) === 1) {
            return [$space, ColorSpaces::isPolarSpace($space) ? 'shorter' : null];
        }

        $hueMethod = strtolower($this->unquotedText($list[1], $name));

        if (! \in_array($hueMethod, ['shorter', 'longer', 'increasing', 'decreasing'], true)) {
            throw SassScriptException::forArgument(
                'Unknown hue interpolation method ' . $this->compiler->compileValue($list[1]) . '.',
                $name
            );
        }

        if (\count($list) === 2) {
            throw SassScriptException::forArgument(
                'Expected unquoted string "hue" after ' . $this->compiler->valueToText($value) . '.',
                $name
            );
        }

        if (strtolower($this->unquotedText($list[2], $name)) !== 'hue') {
            throw SassScriptException::forArgument(
                'Expected unquoted string "hue" at the end of ' . $this->compiler->valueToText($value) . ', was '
                . $this->compiler->compileValue($list[2]) . '.',
                $name
            );
        }

        if (\count($list) > 3) {
            throw SassScriptException::forArgument(
                'Expected nothing after "hue" in ' . $this->compiler->valueToText($value) . '.',
                $name
            );
        }

        if (! ColorSpaces::isPolarSpace($space)) {
            throw SassScriptException::forArgument(
                'Hue interpolation method "HueInterpolationMethod.' . $hueMethod . ' hue" may not be set for rectangular color space '
                . $space . '.',
                $name
            );
        }

        return [$space, $hueMethod];
    }

    /** @var list<string> */
    public static $libInvert = ['color', 'weight:100%', 'space:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libInvert($args)
    {
        $global = $this->compiler->isGlobalBuiltInCall();

        if ($global) {
            if (! $args[0] instanceof Number && ! $this->isSpecialNumber($args[0])) {
                $this->compiler->warnForGlobalBuiltIn('color', 'invert');
            }

            return $this->invert($args, true);
        }

        $result = $this->invert($args, false);

        if ($result[0] === Type::T_STRING) {
            $this->deprecation(
                'Passing a number (' . $this->compiler->compileValue($args[0]) . ") to color.invert() is deprecated.\n\n"
                . 'Recommendation: ' . $this->compiler->compileValue($result),
                'color-module-compat'
            );
        }

        return $result;
    }

    /**
     * @param array<mixed> $arguments
     * @param bool         $global
     *
     * @return array<mixed>
     */
    private function invert(array $arguments, $global)
    {
        $weightNumber = $this->compiler->assertNumber($arguments[1], 'weight');

        if ($arguments[0] instanceof Number || ($global && $this->isSpecialNumber($arguments[0]))) {
            if ($weightNumber->getDimension() != 100 || ! $weightNumber->hasUnit('%')) {
                throw new SassScriptException('Only one argument may be passed to the plain-CSS invert() function.');
            }

            // Use the native CSS `invert` filter function.
            return $this->functionString('invert', [$arguments[0]]);
        }

        $color = $this->compiler->assertColor($arguments[0], 'color');

        if ($this->isNull($arguments[2] ?? null)) {
            if (! ColorSpaces::isLegacy($color)) {
                throw SassScriptException::forArgument(
                    'To use color.invert() with non-legacy color ' . $this->inspect($color) . ', you must provide a $space.',
                    'color'
                );
            }

            $this->checkPercent($weightNumber, 'weight');
            $rgb = ColorSpaces::toSpace($color, 'rgb');
            $channels = ColorSpaces::CHANNELS['rgb'];

            return ColorSpaces::toSpace(
                $this->mixLegacy(
                    ColorSpaces::raw(
                        'rgb',
                        $this->invertChannel($rgb, $channels[0], $rgb[1]),
                        $this->invertChannel($rgb, $channels[1], $rgb[2]),
                        $this->invertChannel($rgb, $channels[2], $rgb[3]),
                        ColorSpaces::alphaOrNull($color)
                    ),
                    $color,
                    $weightNumber
                ),
                ColorSpaces::space($color)
            );
        }

        $space = $this->spaceFromName($this->unquotedText($arguments[2], 'space'), 'space');
        $weight = $weightNumber->valueInRangeWithUnit(0, 100, 'weight', '%') / 100;

        if (ColorSpaces::fuzzyEquals($weight, 0)) {
            return $color;
        }

        $inSpace = ColorSpaces::toSpace($color, $space);
        $channels = ColorSpaces::CHANNELS[$space];
        $alpha = ColorSpaces::alpha($inSpace);

        switch ($space) {
            case 'hwb':
                $inverted = ColorSpaces::make(
                    'hwb',
                    $this->invertChannel($inSpace, $channels[0], $inSpace[1]),
                    $inSpace[3],
                    $inSpace[2],
                    $alpha
                );
                break;

            case 'hsl':
            case 'lch':
            case 'oklch':
                $inverted = ColorSpaces::make(
                    $space,
                    $this->invertChannel($inSpace, $channels[0], $inSpace[1]),
                    $inSpace[2],
                    $this->invertChannel($inSpace, $channels[2], $inSpace[3]),
                    $alpha
                );
                break;

            default:
                $inverted = ColorSpaces::make(
                    $space,
                    $this->invertChannel($inSpace, $channels[0], $inSpace[1]),
                    $this->invertChannel($inSpace, $channels[1], $inSpace[2]),
                    $this->invertChannel($inSpace, $channels[2], $inSpace[3]),
                    $alpha
                );
        }

        return ColorSpaces::fuzzyEquals($weight, 1)
            ? ColorSpaces::toSpace($inverted, ColorSpaces::space($color), false)
            : ColorSpaces::interpolate(
                $color,
                $inverted,
                $space,
                ColorSpaces::isPolarSpace($space) ? 'shorter' : null,
                1 - $weight,
                false
            );
    }

    /**
     * @param array<mixed>   $color
     * @param array<mixed>   $channel the description of the channel
     * @param float|int|null $value
     *
     * @return float|int
     */
    private function invertChannel(array $color, array $channel, $value)
    {
        if ($value === null) {
            throw $this->missingChannelError($color, $channel[0]);
        }

        if ($channel[1] === null) {
            return ColorSpaces::mod($value + 180, 360);
        }

        return $channel[1] < 0 ? -$value : $channel[2] - $value;
    }

    // ### HSL

    /** @var list<string> */
    public static $libHue = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libHue($args)
    {
        return $this->channelFunction('hue', 'hsl', $args, 'deg');
    }

    /** @var list<string> */
    public static $libSaturation = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libSaturation($args)
    {
        return $this->channelFunction('saturation', 'hsl', $args, '%');
    }

    /** @var list<string> */
    public static $libLightness = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function libLightness($args)
    {
        return $this->channelFunction('lightness', 'hsl', $args, '%');
    }

    /** @var list<list<string>> */
    public static $libHsl = [
        ['hue', 'saturation', 'lightness', 'alpha'],
        ['hue', 'saturation', 'lightness'],
        ['hue', 'saturation'],
        ['channels'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libHsl($args)
    {
        return $this->hslFunction('hsl', $args);
    }

    /** @var list<list<string>> */
    public static $libHsla = [
        ['hue', 'saturation', 'lightness', 'alpha'],
        ['hue', 'saturation', 'lightness'],
        ['hue', 'saturation'],
        ['channels'],
    ];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libHsla($args)
    {
        return $this->hslFunction('hsla', $args);
    }

    /**
     * @param string       $name
     * @param array<mixed> $arguments
     *
     * @return array<mixed>
     */
    private function hslFunction($name, array $arguments)
    {
        switch (\count($arguments)) {
            case 1:
                return $this->parseChannels($name, $arguments[0], 'hsl', 'channels');

            case 2:
                // hsl(123, var(--foo)) is valid CSS because --foo might be `10%, 20%` and
                // functions are parsed after variable substitution.
                if ($this->isSpecialVariable($arguments[0]) || $this->isSpecialVariable($arguments[1])) {
                    return $this->functionString($name, $arguments);
                }

                throw new SassScriptException('Missing argument $lightness.');
        }

        $alpha = $arguments[3] ?? null;

        if (
            $this->isSpecialNumber($arguments[0]) || $this->isSpecialNumber($arguments[1])
            || $this->isSpecialNumber($arguments[2]) || ($alpha !== null && $this->isSpecialNumber($alpha))
        ) {
            return $this->functionString($name, $arguments);
        }

        return $this->colorFromChannels(
            'hsl',
            $this->compiler->assertNumber($arguments[0], 'hue'),
            $this->compiler->assertNumber($arguments[1], 'saturation'),
            $this->compiler->assertNumber($arguments[2], 'lightness'),
            $alpha !== null
                ? ColorSpaces::clampLikeCss(
                    $this->percentageOrUnitless($this->compiler->assertNumber($alpha, 'alpha'), 1, 'alpha'),
                    0,
                    1
                )
                : 1,
            true,
            false,
            true
        );
    }

    /** @var list<string> */
    public static $libGrayscale = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libGrayscale($args)
    {
        if ($this->compiler->isGlobalBuiltInCall()) {
            if ($args[0] instanceof Number || $this->isSpecialNumber($args[0])) {
                // Use the native CSS `grayscale` filter function.
                return $this->functionString('grayscale', $args);
            }

            $this->compiler->warnForGlobalBuiltIn('color', 'grayscale');

            return $this->grayscale($args[0]);
        }

        if ($args[0] instanceof Number) {
            $result = $this->functionString('grayscale', [$args[0]]);
            $this->deprecation(
                'Passing a number (' . $this->compiler->compileValue($args[0]) . ") to color.grayscale() is deprecated.\n\n"
                . 'Recommendation: ' . $this->compiler->compileValue($result),
                'color-module-compat'
            );

            return $result;
        }

        return $this->grayscale($args[0]);
    }

    /**
     * @param array<mixed>|Number $colorArg
     *
     * @return array<mixed>
     */
    private function grayscale($colorArg)
    {
        $color = $this->compiler->assertColor($colorArg, 'color');

        if (ColorSpaces::isLegacy($color)) {
            $hsl = ColorSpaces::toSpace($color, 'hsl');

            return ColorSpaces::toSpace(
                ColorSpaces::make('hsl', $hsl[1], 0, $hsl[3], ColorSpaces::alpha($hsl)),
                ColorSpaces::space($color),
                false
            );
        }

        $oklch = ColorSpaces::toSpace($color, 'oklch');

        return ColorSpaces::toSpace(
            ColorSpaces::make('oklch', $oklch[1], 0, $oklch[3], ColorSpaces::alpha($oklch)),
            ColorSpaces::space($color)
        );
    }

    /** @var list<string> */
    public static $libAdjustHue = ['color', 'degrees'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libAdjustHue($args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $degrees = $this->angleValue($this->compiler->assertNumber($args[1], 'degrees'), 'degrees');

        if (! ColorSpaces::isLegacy($color)) {
            throw new SassScriptException(
                'adjust-hue() is only supported for legacy colors. Please use '
                . 'color.adjust() instead with an explicit $space argument.'
            );
        }

        $this->deprecation(
            "adjust-hue() is deprecated. Suggestion:\n\n"
            . 'color.adjust($color, $hue: ' . (new Number($degrees, 'deg'))->output($this->compiler) . ")\n\n"
            . 'More info: https://sass-lang.com/d/color-functions',
            'color-functions'
        );

        return $this->changeHsl($color, $this->legacyChannel($color, 'hsl', 'hue') + $degrees, null, null);
    }

    /** @var list<string> */
    public static $libLighten = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libLighten($args)
    {
        return $this->adjustHslChannel('lighten', 'lightness', 1, $args);
    }

    /** @var list<string> */
    public static $libDarken = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libDarken($args)
    {
        return $this->adjustHslChannel('darken', 'lightness', -1, $args);
    }

    /** @var list<list<string>> */
    public static $libSaturate = [['amount'], ['color', 'amount']];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libSaturate($args)
    {
        if (\count($args) === 1) {
            if ($args[0] instanceof Number || $this->isSpecialNumber($args[0])) {
                // Use the native CSS `saturate` filter function.
                return $this->functionString('saturate', $args);
            }

            $number = $this->compiler->assertNumber($args[0], 'amount');

            return [Type::T_STRING, '', ['saturate(' . $number->output($this->compiler) . ')']];
        }

        $this->compiler->warnForGlobalBuiltIn('color', 'adjust');

        return $this->adjustHslChannel('saturate', 'saturation', 1, $args);
    }

    /** @var list<string> */
    public static $libDesaturate = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libDesaturate($args)
    {
        return $this->adjustHslChannel('desaturate', 'saturation', -1, $args);
    }

    /**
     * `lighten()`, `darken()`, `saturate()` and `desaturate()`
     *
     * @param string       $name
     * @param string       $channel
     * @param int          $sign
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function adjustHslChannel($name, $channel, $sign, array $args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $amount = $this->compiler->assertNumber($args[1], 'amount');

        if (! ColorSpaces::isLegacy($color)) {
            throw new SassScriptException(
                $name . '() is only supported for legacy colors. Please use '
                . 'color.adjust() instead with an explicit $space argument.'
            );
        }

        $value = ColorSpaces::clampLikeCss(
            $this->legacyChannel($color, 'hsl', $channel) + $sign * $amount->valueInRange(0, 100, 'amount'),
            0,
            100
        );

        $result = $channel === 'lightness'
            ? $this->changeHsl($color, null, null, $value)
            : $this->changeHsl($color, null, $value, null);

        $this->deprecation(
            $name . '() is deprecated. '
            . $this->suggestScaleAndAdjust($color, $sign * (float) $amount->getDimension(), $channel) . "\n\n"
            . 'More info: https://sass-lang.com/d/color-functions',
            'color-functions'
        );

        return $result;
    }

    /**
     * A legacy color with some of its HSL channels changed
     *
     * @param array<mixed>   $color
     * @param float|int|null $hue
     * @param float|int|null $saturation
     * @param float|int|null $lightness
     *
     * @return array<mixed>
     */
    private function changeHsl(array $color, $hue, $saturation, $lightness)
    {
        return ColorSpaces::toSpace(
            ColorSpaces::make(
                'hsl',
                $hue ?? $this->legacyChannel($color, 'hsl', 'hue'),
                $saturation ?? $this->legacyChannel($color, 'hsl', 'saturation'),
                $lightness ?? $this->legacyChannel($color, 'hsl', 'lightness'),
                ColorSpaces::alpha($color)
            ),
            ColorSpaces::space($color)
        );
    }

    /**
     * @param array<mixed> $color
     * @param float|int    $alpha
     *
     * @return array<mixed>
     */
    private function changeAlpha(array $color, $alpha)
    {
        return ColorSpaces::make(ColorSpaces::space($color), $color[1] ?? 0, $color[2] ?? 0, $color[3] ?? 0, $alpha);
    }

    // ### Opacity

    /** @var list<string> */
    public static $libOpacify = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libOpacify($args)
    {
        return $this->adjustAlpha('opacify', 1, $args);
    }

    /** @var list<string> */
    public static $libFadeIn = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libFadeIn($args)
    {
        return $this->adjustAlpha('fade-in', 1, $args);
    }

    /** @var list<string> */
    public static $libTransparentize = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libTransparentize($args)
    {
        return $this->adjustAlpha('transparentize', -1, $args);
    }

    /** @var list<string> */
    public static $libFadeOut = ['color', 'amount'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libFadeOut($args)
    {
        return $this->adjustAlpha('fade-out', -1, $args);
    }

    /**
     * `opacify()`, `fade-in()`, `transparentize()` and `fade-out()`
     *
     * @param string       $name
     * @param int          $sign
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function adjustAlpha($name, $sign, array $args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $amount = $this->compiler->assertNumber($args[1], 'amount');

        if (! ColorSpaces::isLegacy($color)) {
            throw new SassScriptException(
                $name . '() is only supported for legacy colors. Please use '
                . 'color.adjust() instead with an explicit $space argument.'
            );
        }

        $result = $this->changeAlpha(
            $color,
            ColorSpaces::clampLikeCss(
                ColorSpaces::alpha($color) + $sign * $amount->valueInRangeWithUnit(0, 1, 'amount', ''),
                0,
                1
            )
        );

        $this->deprecation(
            $name . '() is deprecated. '
            . $this->suggestScaleAndAdjust($color, $sign * (float) $amount->getDimension(), 'alpha') . "\n\n"
            . 'More info: https://sass-lang.com/d/color-functions',
            'color-functions'
        );

        return $result;
    }

    /** @var list<list<string>> */
    public static $libAlpha = [['color'], ['args...']];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libAlpha($args)
    {
        $global = $this->compiler->isGlobalBuiltInCall();
        $argument = $args[0];
        $isArgumentList = ! $argument instanceof Number && $argument[0] === Type::T_LIST
            && isset($argument[3]) && \is_array($argument[3]);

        if ($isArgumentList) {
            $list = $argument[2];
            $allFilters = (bool) $list || ! $global;

            foreach ($list as $item) {
                if (! $this->isMicrosoftFilter($item)) {
                    $allFilters = false;
                    break;
                }
            }

            if ($allFilters) {
                if (! $list) {
                    throw new SassScriptException("() isn't a valid CSS value.");
                }

                // Support the proprietary Microsoft alpha() function.
                $result = $this->functionString('alpha', $list);

                if (! $global) {
                    $this->deprecation(
                        "Using color.alpha() for a Microsoft filter is deprecated.\n\n"
                        . 'Recommendation: ' . $this->compiler->compileValue($result),
                        'color-module-compat'
                    );
                }

                return $result;
            }

            if (! $list) {
                throw new SassScriptException('Missing argument $color.');
            }

            throw new SassScriptException('Only 1 argument allowed, but ' . \count($list) . ' were passed.');
        }

        if (($global || $this->compiler->getSassVersion() === SassVersion::V1) && $this->isMicrosoftFilter($argument)) {
            // Support the proprietary Microsoft alpha() function.
            $result = $this->functionString('alpha', [$argument]);

            if (! $global) {
                $this->deprecation(
                    "Using color.alpha() for a Microsoft filter is deprecated.\n\n"
                    . 'Recommendation: ' . $this->compiler->compileValue($result),
                    'color-module-compat'
                );
            }

            return $result;
        }

        if ($global && $this->compiler->getSassVersion() === SassVersion::V2) {
            $this->compiler->warnForGlobalBuiltIn('color', 'alpha');
        }

        $color = $argument instanceof Number ? null : $this->compiler->coerceColor($argument);

        if ($color !== null && ! ColorSpaces::isLegacy($color)) {
            throw new SassScriptException(
                ($global ? '' : 'color.') . 'alpha() is only supported for legacy colors. Please use '
                . 'color.channel() instead.'
            );
        }

        $this->deprecation(
            ($global ? '' : 'color.') . "alpha() is deprecated. Suggestion:\n\n"
            . 'color.channel($color, "alpha")' . "\n\n"
            . 'More info: https://sass-lang.com/d/color-opacity',
            'color-opacity'
        );

        return new Number(ColorSpaces::alpha($this->compiler->assertColor($argument, 'color')), '');
    }

    /**
     * Whether a value is an argument of the proprietary `alpha()` function of
     * Microsoft: `opacity=50`
     *
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    private function isMicrosoftFilter($value)
    {
        $text = $this->unquotedTextOrNull($value);

        return $text !== null && preg_match('/^[a-zA-Z]+\s*=/', $text) === 1;
    }

    /** @var list<string> */
    public static $libOpacity = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>|Number
     */
    public function libOpacity($args)
    {
        if ($this->compiler->isGlobalBuiltInCall()) {
            if ($args[0] instanceof Number || $this->isSpecialNumber($args[0])) {
                // Use the native CSS `opacity` filter function.
                return $this->functionString('opacity', $args);
            }

            $this->compiler->warnForGlobalBuiltIn('color', 'opacity');

            return new Number(ColorSpaces::alpha($this->compiler->assertColor($args[0], 'color')), '');
        }

        if ($args[0] instanceof Number && $this->compiler->getSassVersion() === SassVersion::V1) {
            $result = $this->functionString('opacity', $args);
            $this->deprecation(
                'Passing a number (' . $this->compiler->compileValue($args[0]) . ") to color.opacity() is deprecated.\n\n"
                . 'Recommendation: ' . $this->compiler->compileValue($result),
                'color-module-compat'
            );

            return $result;
        }

        $this->deprecation(
            "color.opacity() is deprecated. Suggestion:\n\n"
            . 'color.channel($color, "alpha")' . "\n\n"
            . 'More info: https://sass-lang.com/d/color-opacity',
            'color-opacity'
        );

        return new Number(ColorSpaces::alpha($this->compiler->assertColor($args[0], 'color')), '');
    }

    // ### Color Spaces

    /** @var list<string> */
    public static $libColor = ['description'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libColor($args)
    {
        return $this->parseChannels('color', $args[0], null, 'description');
    }

    /** @var list<string> */
    public static $libHwb = ['channels'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libHwb($args)
    {
        return $this->parseChannels('hwb', $args[0], 'hwb', 'channels');
    }

    /** @var list<string> */
    public static $libLab = ['channels'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libLab($args)
    {
        return $this->parseChannels('lab', $args[0], 'lab', 'channels');
    }

    /** @var list<string> */
    public static $libLch = ['channels'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libLch($args)
    {
        return $this->parseChannels('lch', $args[0], 'lch', 'channels');
    }

    /** @var list<string> */
    public static $libOklab = ['channels'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libOklab($args)
    {
        return $this->parseChannels('oklab', $args[0], 'oklab', 'channels');
    }

    /** @var list<string> */
    public static $libOklch = ['channels'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libOklch($args)
    {
        return $this->parseChannels('oklch', $args[0], 'oklch', 'channels');
    }

    /**
     * `color.hwb($hue, $whiteness, $blackness, $alpha: 1)` and `color.hwb($channels)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleHwb($args)
    {
        if (\count($args) === 1) {
            return $this->parseChannels('hwb', $args[0], 'hwb', 'channels');
        }

        return $this->parseChannels(
            'hwb',
            [Type::T_LIST, '/', [[Type::T_LIST, ' ', [$args[0], $args[1], $args[2]]], $args[3]]],
            'hwb'
        );
    }

    /**
     * `color.whiteness($color)`
     *
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function colorModuleWhiteness($args)
    {
        return $this->channelFunction('whiteness', 'hwb', $args, '%');
    }

    /**
     * `color.blackness($color)`
     *
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function colorModuleBlackness($args)
    {
        return $this->channelFunction('blackness', 'hwb', $args, '%');
    }

    /**
     * `color.space($color)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleSpace($args)
    {
        return [Type::T_STRING, '', [ColorSpaces::space($this->compiler->assertColor($args[0], 'color'))]];
    }

    /**
     * `color.to-space($color, $space)`
     *
     * It never returns missing channels for legacy color spaces because they
     * are less compatible, and a legacy space is probably asked for to get a
     * highly compatible color.
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleToSpace($args)
    {
        return $this->colorInSpace($args[0], $args[1], false);
    }

    /**
     * `color.is-legacy($color)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleIsLegacy($args)
    {
        return ColorSpaces::isLegacy($this->compiler->assertColor($args[0], 'color'))
            ? Compiler::$true
            : Compiler::$false;
    }

    /**
     * `color.is-missing($color, $channel)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleIsMissing($args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $channel = $this->channelName($args[1]);

        if ($channel === 'alpha') {
            return ColorSpaces::alphaOrNull($color) === null ? Compiler::$true : Compiler::$false;
        }

        return $color[$this->channelIndex($color, $channel, 'channel') + 1] === null
            ? Compiler::$true
            : Compiler::$false;
    }

    /**
     * `color.is-in-gamut($color, $space: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleIsInGamut($args)
    {
        return ColorSpaces::isInGamut($this->colorInSpace($args[0], $args[1] ?? null))
            ? Compiler::$true
            : Compiler::$false;
    }

    /**
     * `color.to-gamut($color, $space: null, $method: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleToGamut($args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $space = $this->isNull($args[1] ?? null)
            ? ColorSpaces::space($color)
            : $this->spaceFromName($this->unquotedText($args[1], 'space'), 'space');

        if ($this->isNull($args[2] ?? null)) {
            throw SassScriptException::forArgument(
                'color.to-gamut() requires a $method argument for forwards-compatibility with changes in the CSS '
                . "spec. Suggestion:\n\n\$method: local-minde",
                'method'
            );
        }

        // The method is checked before the space, so that an invalid name is
        // always an error.
        $method = $this->unquotedText($args[2], 'method');

        if ($method !== 'clip' && $method !== 'local-minde') {
            throw new SassScriptException('Unknown gamut map method "' . $method . '".');
        }

        if (! ColorSpaces::isBoundedSpace($space)) {
            return $color;
        }

        return ColorSpaces::toSpace(
            ColorSpaces::toGamut(ColorSpaces::toSpace($color, $space), $method),
            ColorSpaces::space($color),
            false
        );
    }

    /**
     * `color.channel($color, $channel, $space: null)`
     *
     * @param array<mixed> $args
     *
     * @return Number
     */
    public function colorModuleChannel($args)
    {
        $color = $this->colorInSpace($args[0], $args[2] ?? null);
        $channelName = $this->channelName($args[1]);

        if ($channelName === 'alpha') {
            return new Number(ColorSpaces::alpha($color), '');
        }

        $space = ColorSpaces::space($color);
        $index = null;

        foreach (ColorSpaces::CHANNELS[$space] as $i => $info) {
            if ($info[0] === $channelName) {
                $index = $i;
                break;
            }
        }

        if ($index === null) {
            throw SassScriptException::forArgument(
                'Color ' . $this->inspect($color) . ' has no channel named ' . $channelName . '.',
                'channel'
            );
        }

        $info = ColorSpaces::CHANNELS[$space][$index];
        $value = $color[$index + 1] ?? 0;
        $unit = $info[6];

        if ($unit === '%' && $info[2] !== null) {
            $value = $value * 100 / $info[2];
        }

        return new Number($value, $unit ?? '');
    }

    /**
     * `color.same($color1, $color2)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleSame($args)
    {
        $color1 = $this->compiler->assertColor($args[0], 'color1');
        $color2 = $this->compiler->assertColor($args[1], 'color2');

        if (ColorSpaces::space($color1) === ColorSpaces::space($color2)) {
            $same = ColorSpaces::fuzzyEquals($color1[1] ?? 0, $color2[1] ?? 0)
                && ColorSpaces::fuzzyEquals($color1[2] ?? 0, $color2[2] ?? 0)
                && ColorSpaces::fuzzyEquals($color1[3] ?? 0, $color2[3] ?? 0)
                && ColorSpaces::fuzzyEquals(ColorSpaces::alpha($color1), ColorSpaces::alpha($color2));
        } else {
            $same = ColorSpaces::equals($this->toXyzNoMissing($color1), $this->toXyzNoMissing($color2));
        }

        return $same ? Compiler::$true : Compiler::$false;
    }

    /**
     * The color in XYZ, its missing channels being zero
     *
     * @param array<mixed> $color
     *
     * @return array<mixed>
     */
    private function toXyzNoMissing(array $color)
    {
        $space = ColorSpaces::space($color);
        $alpha = ColorSpaces::alpha($color);

        if ($space === 'xyz') {
            return ColorSpaces::hasMissingChannel($color)
                ? ColorSpaces::raw('xyz', $color[1] ?? 0, $color[2] ?? 0, $color[3] ?? 0, $alpha)
                : $color;
        }

        return ColorSpaces::convert($space, 'xyz', $color[1] ?? 0, $color[2] ?? 0, $color[3] ?? 0, $alpha);
    }

    /**
     * `color.is-powerless($color, $channel, $space: null)`
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function colorModuleIsPowerless($args)
    {
        $color = $this->colorInSpace($args[0], $args[2] ?? null);
        $channel = $this->channelName($args[1]);

        if ($channel === 'alpha') {
            return Compiler::$false;
        }

        return ColorSpaces::isChannelPowerless($color, $this->channelIndex($color, $channel, 'channel'))
            ? Compiler::$true
            : Compiler::$false;
    }

    /** @var list<string> */
    public static $libComplement = ['color', 'space:null'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libComplement($args)
    {
        $color = $this->compiler->assertColor($args[0], 'color');
        $hasSpace = ! $this->isNull($args[1] ?? null);
        $space = ColorSpaces::isLegacy($color) && ! $hasSpace
            ? 'hsl'
            : $this->spaceFromName($this->unquotedText($args[1] ?? Compiler::$null, 'space'), 'space');

        if (! ColorSpaces::isPolarSpace($space)) {
            throw SassScriptException::forArgument("Color space $space doesn't have a hue channel.", 'space');
        }

        $inSpace = ColorSpaces::toSpace($color, $space, $hasSpace);
        $channels = ColorSpaces::CHANNELS[$space];
        $half = new Number(180, '');

        $complement = ColorSpaces::isLegacySpace($space)
            ? ColorSpaces::make(
                $space,
                $this->adjustChannel($inSpace, $channels[0], $inSpace[1], $half),
                $inSpace[2],
                $inSpace[3],
                ColorSpaces::alphaOrNull($inSpace)
            )
            : ColorSpaces::make(
                $space,
                $inSpace[1],
                $inSpace[2],
                $this->adjustChannel($inSpace, $channels[2], $inSpace[3], $half),
                ColorSpaces::alphaOrNull($inSpace)
            );

        return ColorSpaces::toSpace($complement, ColorSpaces::space($color), false);
    }

    /**
     * The functions which are no longer in the module: `color.lighten()`...
     *
     * @param string       $name
     * @param string       $argument
     * @param bool         $negative
     * @param array<mixed> $args
     *
     * @return never
     */
    private function removedColorFunction($name, $argument, $negative, array $args)
    {
        throw new SassScriptException(
            "The function $name() isn't in the sass:color module.\n\n"
            . 'Recommendation: color.adjust(' . $this->compiler->compileValue($args[0]) . ', $' . $argument . ': '
            . ($negative ? '-' : '') . $this->compiler->compileValue($args[1]) . ")\n\n"
            . 'More info: https://sass-lang.com/documentation/functions/color#' . $name
        );
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleAdjustHue($args)
    {
        $this->removedColorFunction('adjust-hue', 'hue', false, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleLighten($args)
    {
        $this->removedColorFunction('lighten', 'lightness', false, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleDarken($args)
    {
        $this->removedColorFunction('darken', 'lightness', true, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleSaturate($args)
    {
        $this->removedColorFunction('saturate', 'saturation', false, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleDesaturate($args)
    {
        $this->removedColorFunction('desaturate', 'saturation', true, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleOpacify($args)
    {
        $this->removedColorFunction('opacify', 'alpha', false, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleFadeIn($args)
    {
        $this->removedColorFunction('fade-in', 'alpha', false, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleTransparentize($args)
    {
        $this->removedColorFunction('transparentize', 'alpha', true, $args);
    }

    /**
     * @param array<mixed> $args
     *
     * @return never
     */
    public function colorModuleFadeOut($args)
    {
        $this->removedColorFunction('fade-out', 'alpha', true, $args);
    }

    // ### Miscellaneous

    /** @var list<string> */
    public static $libAdjustColor = ['color', 'kwargs...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libAdjustColor($args)
    {
        return $this->updateComponents($args, 'adjust');
    }

    /** @var list<string> */
    public static $libScaleColor = ['color', 'kwargs...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libScaleColor($args)
    {
        return $this->updateComponents($args, 'scale');
    }

    /** @var list<string> */
    public static $libChangeColor = ['color', 'kwargs...'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libChangeColor($args)
    {
        return $this->updateComponents($args, 'change');
    }

    /** @var list<string> */
    public static $libIeHexStr = ['color'];

    /**
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    public function libIeHexStr($args)
    {
        $color = ColorSpaces::toGamut(
            ColorSpaces::toSpace($this->compiler->assertColor($args[0], 'color'), 'rgb'),
            'local-minde'
        );

        $hex = function ($component) {
            return sprintf('%02X', Compiler::fuzzyRound((float) $component));
        };

        return [Type::T_STRING, '', [
            '#' . $hex(ColorSpaces::alpha($color) * 255) . $hex($color[1] ?? 0) . $hex($color[2] ?? 0)
            . $hex($color[3] ?? 0),
        ]];
    }

    /**
     * `adjust()`, `scale()` and `change()`
     *
     * @param array<mixed> $arguments
     * @param string       $operation
     *
     * @return array<mixed>
     */
    private function updateComponents(array $arguments, $operation)
    {
        if ($arguments[1][2]) {
            throw new SassScriptException(
                'Only one positional argument is allowed. All other arguments must be passed by name.'
            );
        }

        $keywords = $this->compiler->getArgumentListKeywords($arguments[1]);
        $originalColor = $this->compiler->assertColor($arguments[0], 'color');

        $spaceKeyword = null;

        if (isset($keywords['space'])) {
            $spaceKeyword = $keywords['space'];
            // an unquoted string
            $this->unquotedText($spaceKeyword, 'space');
            unset($keywords['space']);
        }

        $alphaArg = $keywords['alpha'] ?? null;
        unset($keywords['alpha']);

        // For backwards-compatibility, the legacy colors can modify the channels of
        // any legacy color space, and their powerless channels are 0.
        if ($spaceKeyword === null && ColorSpaces::isLegacy($originalColor) && $keywords) {
            $sniffed = $this->sniffLegacyColorSpace($keywords);
            $color = $sniffed !== null ? ColorSpaces::toSpace($originalColor, $sniffed, false) : $originalColor;
        } else {
            $color = $this->colorInSpace($originalColor, $spaceKeyword);
        }

        $space = ColorSpaces::space($color);
        $channelInfo = ColorSpaces::CHANNELS[$space];
        $channelArgs = [null, null, null];

        foreach ($keywords as $name => $value) {
            $index = null;

            foreach ($channelInfo as $i => $info) {
                if ($info[0] === $name) {
                    $index = $i;
                    break;
                }
            }

            if ($index === null) {
                throw SassScriptException::forArgument(
                    "Color space $space doesn't have a channel with this name.",
                    (string) $name
                );
            }

            $channelArgs[$index] = $value;
        }

        if ($operation === 'change') {
            $result = $this->changeColor($color, $channelArgs, $alphaArg);
        } else {
            $channelNumbers = [];

            foreach ($channelArgs as $i => $channelArg) {
                $channelNumbers[] = $channelArg === null
                    ? null
                    : $this->compiler->assertNumber($channelArg, $channelInfo[$i][0]);
            }

            $alphaNumber = $alphaArg === null ? null : $this->compiler->assertNumber($alphaArg, 'alpha');

            $result = $operation === 'scale'
                ? $this->scaleColor($color, $channelNumbers, $alphaNumber)
                : $this->adjustColor($color, $channelNumbers, $alphaNumber);
        }

        return ColorSpaces::toSpace($result, ColorSpaces::space($originalColor), false);
    }

    /**
     * @param array<mixed>                         $color
     * @param array<int, array<mixed>|Number|null> $channelArgs
     * @param array<mixed>|Number|null             $alphaArg
     *
     * @return array<mixed>
     */
    private function changeColor(array $color, array $channelArgs, $alphaArg)
    {
        if ($alphaArg === null) {
            $alpha = ColorSpaces::alpha($color);
        } elseif ($this->isNone($alphaArg)) {
            $alpha = null;
        } elseif (! $alphaArg instanceof Number) {
            throw SassScriptException::forArgument(
                $this->compiler->valueToText($alphaArg) . ' is not a number or unquoted "none".',
                'alpha'
            );
        } elseif (! $alphaArg->hasUnits()) {
            $alpha = $alphaArg->valueInRange(0, 1, 'alpha');
        } elseif ($alphaArg->hasUnit('%')) {
            $alpha = $alphaArg->valueInRangeWithUnit(0, 100, 'alpha', '%') / 100;
        } elseif ($this->compiler->getSassVersion() === SassVersion::V2) {
            throw SassScriptException::forArgument($alphaArg->output($this->compiler) . ' must have no units or unit %', 'alpha');
        } else {
            $this->deprecation(
                '$alpha: Passing a unit other than % (' . $alphaArg->output($this->compiler) . ") is deprecated.\n\n"
                . 'To preserve current behavior: ' . $this->unitSuggestion($alphaArg, 'alpha') . "\n\n"
                . 'See https://sass-lang.com/d/function-units',
                'function-units'
            );
            $alpha = $alphaArg->valueInRange(0, 1, 'alpha');
        }

        return $this->colorFromChannels(
            ColorSpaces::space($color),
            $this->channelForChange($channelArgs[0], $color, 0),
            $this->channelForChange($channelArgs[1], $color, 1),
            $this->channelForChange($channelArgs[2], $color, 2),
            $alpha,
            false
        );
    }

    /**
     * @param array<mixed>|Number|null $channelArg
     * @param array<mixed>             $color
     * @param int                      $channel
     *
     * @return Number|null
     */
    private function channelForChange($channelArg, array $color, $channel)
    {
        $space = ColorSpaces::space($color);

        if ($channelArg === null) {
            $value = $color[$channel + 1];

            if ($value === null) {
                return null;
            }

            return new Number($value, ($space === 'hsl' || $space === 'hwb') && $channel > 0 ? '%' : '');
        }

        if ($this->isNone($channelArg)) {
            return null;
        }

        if ($channelArg instanceof Number) {
            return $channelArg;
        }

        throw SassScriptException::forArgument(
            $this->compiler->valueToText($channelArg) . ' is not a number or unquoted "none".',
            ColorSpaces::CHANNELS[$space][$channel][0]
        );
    }

    /**
     * @param array<mixed>            $color
     * @param array<int, Number|null> $channelArgs
     * @param Number|null             $alphaArg
     *
     * @return array<mixed>
     */
    private function scaleColor(array $color, array $channelArgs, $alphaArg)
    {
        $space = ColorSpaces::space($color);
        $channels = ColorSpaces::CHANNELS[$space];

        return ColorSpaces::make(
            $space,
            $this->scaleChannel($color, $channels[0], $color[1], $channelArgs[0]),
            $this->scaleChannel($color, $channels[1], $color[2], $channelArgs[1]),
            $this->scaleChannel($color, $channels[2], $color[3], $channelArgs[2]),
            $this->scaleChannel($color, ColorSpaces::ALPHA_CHANNEL, ColorSpaces::alphaOrNull($color), $alphaArg)
        );
    }

    /**
     * @param array<mixed>   $color
     * @param array<mixed>   $channel
     * @param float|int|null $oldValue
     * @param Number|null    $factorArg
     *
     * @return float|int|null
     */
    private function scaleChannel(array $color, array $channel, $oldValue, $factorArg)
    {
        if ($factorArg === null) {
            return $oldValue;
        }

        if ($channel[1] === null) {
            throw SassScriptException::forArgument("Channel isn't scalable.", $channel[0]);
        }

        if ($oldValue === null) {
            throw $this->missingChannelError($color, $channel[0]);
        }

        $factorArg->assertUnit('%', $channel[0]);
        $factor = $factorArg->valueInRangeWithUnit(-100, 100, $channel[0], '%') / 100;

        if ($factor == 0) {
            return $oldValue;
        }

        if ($factor > 0) {
            return $oldValue >= $channel[2] ? $oldValue : $oldValue + ($channel[2] - $oldValue) * $factor;
        }

        return $oldValue <= $channel[1] ? $oldValue : $oldValue + ($oldValue - $channel[1]) * $factor;
    }

    /**
     * @param array<mixed>            $color
     * @param array<int, Number|null> $channelArgs
     * @param Number|null             $alphaArg
     *
     * @return array<mixed>
     */
    private function adjustColor(array $color, array $channelArgs, $alphaArg)
    {
        $space = ColorSpaces::space($color);
        $channels = ColorSpaces::CHANNELS[$space];
        $alpha = $this->adjustChannel($color, ColorSpaces::ALPHA_CHANNEL, ColorSpaces::alphaOrNull($color), $alphaArg);

        return ColorSpaces::make(
            $space,
            $this->adjustChannel($color, $channels[0], $color[1], $channelArgs[0]),
            $this->adjustChannel($color, $channels[1], $color[2], $channelArgs[1]),
            $this->adjustChannel($color, $channels[2], $color[3], $channelArgs[2]),
            // The color space doesn't matter for alpha, as long as it's not strictly bounded.
            $alpha === null ? null : ColorSpaces::clampLikeCss($alpha, 0, 1)
        );
    }

    /**
     * @param array<mixed>   $color
     * @param array<mixed>   $channel
     * @param float|int|null $oldValue
     * @param Number|null    $adjustmentArg
     *
     * @return float|int|null
     */
    private function adjustChannel(array $color, array $channel, $oldValue, $adjustmentArg)
    {
        if ($adjustmentArg === null) {
            return $oldValue;
        }

        if ($oldValue === null) {
            throw $this->missingChannelError($color, $channel[0]);
        }

        if ($this->compiler->getSassVersion() === SassVersion::V1) {
            $space = ColorSpaces::space($color);

            if (($space === 'hsl' || $space === 'hwb') && $channel[1] === null) {
                // channelFromValue() expects all hue values to be compatible with `deg`, but
                // other units are still allowed for HSL and HWB while they are deprecated.
                $adjustmentArg = new Number($this->angleValue($adjustmentArg, 'hue'), '');
            } elseif ($space === 'hsl' && ($channel[0] === 'saturation' || $channel[0] === 'lightness')) {
                // channelFromValue() expects a percentage, but other numbers are still
                // allowed while they are deprecated.
                $this->checkPercent($adjustmentArg, $channel[0]);
                $adjustmentArg = new Number($adjustmentArg->getDimension(), '%');
            } elseif ($channel[0] === 'alpha' && $adjustmentArg->hasUnits()) {
                // channelFromValue() expects alpha to be unitless or a percentage, but other
                // units are still allowed (and a percentage read as unitless) while they
                // are deprecated.
                $this->deprecation(
                    '$alpha: Passing a number with unit ' . $adjustmentArg->unitStr() . " is deprecated.\n\n"
                    . 'To preserve current behavior: ' . $this->unitSuggestion($adjustmentArg, 'alpha') . "\n\n"
                    . 'More info: https://sass-lang.com/d/function-units',
                    'function-units'
                );
                $adjustmentArg = new Number($adjustmentArg->getDimension(), '');
            }
        }

        $result = $oldValue + $this->channelFromValue($channel, $adjustmentArg, false);

        if ($channel[1] !== null) {
            if ($channel[4] && $result < $channel[1]) {
                return $oldValue < $channel[1] ? max($oldValue, $result) : $channel[1];
            }

            if ($channel[5] && $result > $channel[2]) {
                return $oldValue > $channel[2] ? min($oldValue, $result) : $channel[2];
            }
        }

        return $result;
    }

    /**
     * The legacy color space the arguments of `adjust()`, `scale()` and
     * `change()` are about
     *
     * @param array<string, mixed> $keywords
     *
     * @return string|null
     */
    private function sniffLegacyColorSpace(array $keywords)
    {
        foreach ($keywords as $key => $value) {
            switch ($key) {
                case 'red':
                case 'green':
                case 'blue':
                    return 'rgb';

                case 'saturation':
                case 'lightness':
                    return 'hsl';

                case 'whiteness':
                case 'blackness':
                    return 'hwb';
            }
        }

        return isset($keywords['hue']) ? 'hsl' : null;
    }

    /**
     * @param array<mixed> $color1
     * @param array<mixed> $color2
     * @param Number       $weight
     *
     * @return array<mixed>
     */
    private function mixLegacy(array $color1, array $color2, Number $weight)
    {
        $rgb1 = ColorSpaces::toSpace($color1, 'rgb');
        $rgb2 = ColorSpaces::toSpace($color2, 'rgb');

        // This algorithm factors in both the user-provided weight (w) and the
        // difference between the alpha values of the two colors (a) to decide how
        // to perform the weighted average of the two RGB values.
        //
        // It works by first normalizing both parameters to be within [-1, 1], where
        // 1 indicates "only use color1", -1 indicates "only use color2", and all
        // values in between indicated a proportionately weighted average.
        //
        // Once we have the normalized variables w and a, we apply the formula
        // (w + a)/(1 + w*a) to get the combined weight (in [-1, 1]) of color1. This
        // formula has two especially nice properties:
        //
        //   * When either w or a are -1 or 1, the combined weight is also that
        //     number (cases where w * a == -1 are undefined, and handled as a
        //     special case).
        //
        //   * When a is 0, the combined weight is w, and vice versa.
        //
        // Finally, the weight of color1 is renormalized to be within [0, 1] and the
        // weight of color2 is given by 1 minus the weight of color1.
        $weightScale = $weight->valueInRange(0, 100, 'weight') / 100;
        $normalizedWeight = $weightScale * 2 - 1;
        $alpha1 = ColorSpaces::alpha($color1);
        $alpha2 = ColorSpaces::alpha($color2);
        $alphaDistance = $alpha1 - $alpha2;

        $combinedWeight1 = $normalizedWeight * $alphaDistance == -1
            ? $normalizedWeight
            : ($normalizedWeight + $alphaDistance) / (1 + $normalizedWeight * $alphaDistance);
        $weight1 = ($combinedWeight1 + 1) / 2;
        $weight2 = 1 - $weight1;

        return ColorSpaces::raw(
            'rgb',
            ($rgb1[1] ?? 0) * $weight1 + ($rgb2[1] ?? 0) * $weight2,
            ($rgb1[2] ?? 0) * $weight1 + ($rgb2[2] ?? 0) * $weight2,
            ($rgb1[3] ?? 0) * $weight1 + ($rgb2[3] ?? 0) * $weight2,
            ColorSpaces::alpha($rgb1) * $weightScale + ColorSpaces::alpha($rgb2) * (1 - $weightScale)
        );
    }

    /**
     * @param array<mixed>|Number      $colorUntyped
     * @param array<mixed>|Number|null $spaceUntyped
     * @param bool                     $legacyMissing
     *
     * @return array<mixed>
     */
    private function colorInSpace($colorUntyped, $spaceUntyped, $legacyMissing = true)
    {
        $color = $this->compiler->assertColor($colorUntyped, 'color');

        if ($this->isNull($spaceUntyped)) {
            return $color;
        }

        \assert($spaceUntyped !== null);

        return ColorSpaces::toSpace(
            $color,
            $this->spaceFromName($this->unquotedText($spaceUntyped, 'space'), 'space'),
            $legacyMissing
        );
    }

    /**
     * Parses the channels of a color function called with a single argument
     *
     * @param string              $functionName
     * @param array<mixed>|Number $input
     * @param string|null         $space        the space of the function, null for `color()`
     * @param string|null         $name         the name of the argument
     *
     * @return array<mixed> a color, or the plain CSS function when a channel is not known yet
     */
    private function parseChannels($functionName, $input, $space = null, $name = null)
    {
        if ($this->isSpecialVariable($input)) {
            return $this->functionString($functionName, [$input]);
        }

        $parsedSlash = $this->parseSlashChannels($input, $name);

        if ($parsedSlash === null) {
            return $this->functionString($functionName, [$input]);
        }

        list($components, $alphaValue) = $parsedSlash;
        $list = $this->commonListStyle($components, $name, false);

        if (! $list) {
            throw SassScriptException::forArgument('Color component list may not be empty.', $name);
        }

        $firstText = $this->unquotedTextOrNull($list[0]);

        if ($firstText !== null && strtolower($firstText) === 'from') {
            // the relative color syntax
            return $this->functionString($functionName, [$input]);
        }

        if ($this->isSpecialVariable($components)) {
            $channels = [$components];
        } else {
            if ($space === null) {
                $spaceName = $this->unquotedText($list[0], $name);
                $space = $this->isSpecialVariable($list[0]) ? null : $this->spaceFromName($spaceName, $name);
                $channels = \array_slice($list, 1);

                if (\in_array($space, ['rgb', 'hsl', 'hwb', 'lab', 'lch', 'oklab', 'oklch'], true)) {
                    throw SassScriptException::forArgument(
                        "The color() function doesn't support the color space $space. Use the $space() function "
                        . 'instead.',
                        $name
                    );
                }
            } else {
                $channels = $list;
            }

            foreach ($channels as $i => $channel) {
                if (! $channel instanceof Number && ! $this->isSpecialNumber($channel) && ! $this->isNone($channel)) {
                    $channelName = $space !== null && isset(ColorSpaces::CHANNELS[$space][$i])
                        ? ColorSpaces::CHANNELS[$space][$i][0] . ' channel'
                        : 'channel ' . ($i + 1);

                    throw SassScriptException::forArgument(
                        "Expected $channelName to be a number, was " . $this->compiler->valueToText($channel) . '.',
                        $name
                    );
                }
            }
        }

        if ($alphaValue !== null && $this->isSpecialNumber($alphaValue)) {
            return \count($channels) === 3 && ($space === 'rgb' || $space === 'hsl')
                ? $this->functionString($functionName, array_merge($channels, [$alphaValue]))
                : $this->functionString($functionName, [$input]);
        }

        if ($alphaValue === null) {
            $alpha = 1;
        } elseif ($this->isNone($alphaValue)) {
            $alpha = null;
        } else {
            $alpha = ColorSpaces::clampLikeCss(
                $this->percentageOrUnitless($this->compiler->assertNumber($alphaValue, $name), 1, 'alpha'),
                0,
                1
            );
        }

        // The space is null if either the components or the name of the space is a
        // `var()`. This is checked here rather than earlier so that the alpha value
        // is verified even for the colors which can't be fully parsed.
        if ($space === null) {
            return $this->functionString($functionName, [$input]);
        }

        foreach ($channels as $channel) {
            if ($this->isSpecialNumber($channel)) {
                return \count($channels) === 3 && ($space === 'rgb' || $space === 'hsl')
                    ? $this->functionString(
                        $functionName,
                        $alphaValue !== null ? array_merge($channels, [$alphaValue]) : $channels
                    )
                    : $this->functionString($functionName, [$input]);
            }
        }

        if (\count($channels) !== 3) {
            throw SassScriptException::forArgument(
                "The $space color space has 3 channels but " . $this->compiler->valueToText($input) . ' has '
                . \count($channels) . '.',
                $name
            );
        }

        return $this->colorFromChannels(
            $space,
            // a channel which isn't a number is `none`
            $channels[0] instanceof Number ? $channels[0] : null,
            $channels[1] instanceof Number ? $channels[1] : null,
            $channels[2] instanceof Number ? $channels[2] : null,
            $alpha,
            true,
            $space === 'rgb'
        );
    }

    /**
     * The components and the alpha channel of the argument of a color
     * function, when the alpha channel is given after a slash
     *
     * @param array<mixed>|Number $input
     * @param string|null         $name
     *
     * @return array{array<mixed>|Number, array<mixed>|Number|null}|null
     */
    private function parseSlashChannels($input, $name)
    {
        $list = $this->commonListStyle($input, $name, true);
        $isSlash = ! $input instanceof Number && $input[0] === Type::T_LIST && $input[1] === '/';

        if ($isSlash) {
            if (\count($list) === 2) {
                return [$list[0], $list[1]];
            }

            throw SassScriptException::forArgument(
                'Only 2 slash-separated elements allowed, but ' . \count($list) . ' '
                . (\count($list) === 1 ? 'was' : 'were') . ' passed.',
                $name
            );
        }

        if (! $list) {
            return [$input, null];
        }

        $last = $list[\count($list) - 1];
        $initial = \array_slice($list, 0, -1);

        if ($last instanceof Number) {
            $slash = $last->getSlash();

            if ($slash !== null) {
                return [[Type::T_LIST, ' ', array_merge($initial, [$slash[0]])], $slash[1]];
            }

            return [$input, null];
        }

        if ($last[0] === Type::T_LIST && $last[1] === '/' && \count($last[2]) === 2 && empty($last['enclosing'])) {
            // the last channel divided by the alpha channel, when it is written in the call
            $parts = array_values($last[2]);

            return [[Type::T_LIST, ' ', array_merge($initial, [$parts[0]])], $parts[1]];
        }

        $text = $this->unquotedTextOrNull($last);

        if ($text !== null && ! $this->isCssFunction($last)) {
            $parts = explode('/', $text);

            if (\count($parts) === 1) {
                return [$input, null];
            }

            if (\count($parts) === 2) {
                return [
                    [Type::T_LIST, ' ', array_merge($initial, [$this->parseNumberOrString($parts[0])])],
                    $this->parseNumberOrString($parts[1]),
                ];
            }

            return null;
        }

        return [$input, null];
    }

    /**
     * @param string $text
     *
     * @return array<mixed>|Number
     */
    private function parseNumberOrString($text)
    {
        if (preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(%|[a-z][a-z0-9]*)?$/i', $text, $m)) {
            return new Number((float) $m[1] == (int) $m[1] && ! preg_match('/[.e]/i', $m[1]) ? (int) $m[1] : (float) $m[1], $m[2] ?? '');
        }

        return [Type::T_STRING, '', [$text]];
    }

    /**
     * @param string         $space
     * @param Number|null    $channel0
     * @param Number|null    $channel1
     * @param Number|null    $channel2
     * @param float|int|null $alpha
     * @param bool           $clamp
     * @param bool           $fromRgbFunction
     * @param bool           $requirePercent
     *
     * @return array<mixed>
     */
    private function colorFromChannels($space, $channel0, $channel1, $channel2, $alpha, $clamp = true, $fromRgbFunction = false, $requirePercent = false)
    {
        $channels = ColorSpaces::CHANNELS[$space];

        switch ($space) {
            case 'hsl':
                $legacy = $this->compiler->getSassVersion() === SassVersion::V1 || $requirePercent;

                if ($legacy && $channel1 !== null) {
                    $this->checkPercent($channel1, 'saturation');
                }

                if ($legacy && $channel2 !== null) {
                    $this->checkPercent($channel2, 'lightness');
                }

                if ($this->compiler->getSassVersion() === SassVersion::V1) {
                    $channel1 = $this->forcePercent($channel1);
                    $channel2 = $this->forcePercent($channel2);
                }

                return ColorSpaces::make(
                    'hsl',
                    $channel0 === null ? null : $this->angleValue($channel0, 'hue'),
                    $this->channelFromValue($channels[1], $channel1, $clamp),
                    $this->channelFromValue($channels[2], $channel2, $clamp),
                    $alpha
                );

            case 'hwb':
                if ($this->compiler->getSassVersion() === SassVersion::V1) {
                    if ($channel1 !== null) {
                        $channel1->assertUnit('%', 'whiteness');
                    }

                    if ($channel2 !== null) {
                        $channel2->assertUnit('%', 'blackness');
                    }

                    $whiteness = $channel1 === null ? null : $channel1->getNumericDimension();
                    $blackness = $channel2 === null ? null : $channel2->getNumericDimension();
                } else {
                    $whiteness = $this->channelFromValue($channels[1], $channel1, $clamp);
                    $blackness = $this->channelFromValue($channels[2], $channel2, $clamp);
                }

                if ($whiteness !== null && $blackness !== null && $whiteness + $blackness > 100) {
                    $oldWhiteness = $whiteness;
                    $whiteness = $whiteness / ($whiteness + $blackness) * 100;
                    $blackness = $blackness / ($oldWhiteness + $blackness) * 100;
                }

                return ColorSpaces::make(
                    'hwb',
                    $channel0 === null ? null : $this->angleValue($channel0, 'hue'),
                    $whiteness,
                    $blackness,
                    $alpha
                );

            case 'rgb':
                $color = ColorSpaces::raw(
                    'rgb',
                    $this->channelFromValue($channels[0], $channel0, $clamp),
                    $this->channelFromValue($channels[1], $channel1, $clamp),
                    $this->channelFromValue($channels[2], $channel2, $clamp),
                    $alpha
                );

                if ($fromRgbFunction) {
                    $color['format'] = 'rgb';
                }

                return $color;

            default:
                return ColorSpaces::make(
                    $space,
                    $this->channelFromValue($channels[0], $channel0, $clamp),
                    $this->channelFromValue($channels[1], $channel1, $clamp),
                    $this->channelFromValue($channels[2], $channel2, $clamp),
                    $alpha
                );
        }
    }

    /**
     * @param Number|null $number
     *
     * @return Number|null
     */
    private function forcePercent($number)
    {
        if ($number === null || $number->hasUnit('%')) {
            return $number;
        }

        return new Number($number->getDimension(), '%');
    }

    /**
     * The value of a channel given as a number
     *
     * @param array<mixed> $channel
     * @param Number|null  $value
     * @param bool         $clamp
     *
     * @return float|int|null
     */
    private function channelFromValue(array $channel, $value, $clamp = true)
    {
        if ($value === null) {
            return null;
        }

        if ($channel[1] === null) {
            // a hue
            if (! $value->unitless() && ! $value->isComparableTo(new Number(1, 'deg'))) {
                throw SassScriptException::forArgument(
                    'Expected ' . $value->output($this->compiler) . ' to have an angle unit (deg, grad, rad, turn).',
                    $channel[0]
                );
            }

            $degrees = $value->unitless() ? $value->getNumericDimension() : $value->coerce(['deg'], [])->getNumericDimension();

            return is_finite($degrees) ? ColorSpaces::mod($degrees, 360) : NAN;
        }

        if (
            $this->compiler->getSassVersion() === SassVersion::V1
            && $channel[3] && ! $value->hasUnit('%')
        ) {
            throw SassScriptException::forArgument(
                'Expected ' . $value->output($this->compiler) . ' to have unit "%".',
                $channel[0]
            );
        }

        $number = $this->percentageOrUnitless($value, $channel[2], $channel[0]);

        if (! $clamp || (! $channel[4] && ! $channel[5])) {
            return $number;
        }

        return ColorSpaces::clampLikeCss($number, $channel[4] ? $channel[1] : -INF, $channel[5] ? $channel[2] : INF);
    }

    /**
     * @param Number      $angle
     * @param string      $name
     *
     * @return float|int
     */
    private function angleValue(Number $angle, $name)
    {
        if ($angle->unitless()) {
            return $angle->getNumericDimension();
        }

        if ($angle->isComparableTo(new Number(1, 'deg'))) {
            return $angle->coerce(['deg'], [])->getNumericDimension();
        }

        if ($this->compiler->getSassVersion() === SassVersion::V2) {
            throw new SassScriptException('Expected ' . $angle->output($this->compiler) . ' to have an angle unit (deg, grad, rad, turn).');
        }

        $this->deprecation(
            '$' . $name . ': Passing a unit other than deg (' . $angle->output($this->compiler) . ") is deprecated.\n\n"
            . 'To preserve current behavior: ' . $this->unitSuggestion($angle, $name) . "\n\n"
            . 'See https://sass-lang.com/d/function-units',
            'function-units'
        );

        return $angle->getNumericDimension();
    }

    /**
     * @param Number $number
     * @param string $name
     *
     * @return void
     */
    private function checkPercent(Number $number, $name)
    {
        if ($number->hasUnit('%')) {
            return;
        }

        if ($this->compiler->getSassVersion() === SassVersion::V2) {
            throw SassScriptException::forArgument('Expected ' . $number->output($this->compiler) . ' to have unit %.', $name);
        }

        $this->deprecation(
            '$' . $name . ': Passing a number without unit % (' . $number->output($this->compiler) . ") is deprecated.\n\n"
            . 'To preserve current behavior: ' . $this->unitSuggestion($number, $name, '%') . "\n\n"
            . 'More info: https://sass-lang.com/d/function-units',
            'function-units'
        );
    }

    /**
     * The expression which gives a number the unit a function expects
     *
     * @param Number      $number
     * @param string      $name
     * @param string|null $unit
     *
     * @return string
     */
    private function unitSuggestion(Number $number, $name, $unit = null)
    {
        $result = '$' . $name;

        foreach ($number->getDenominatorUnits() as $denominatorUnit) {
            $result .= ' * 1' . $denominatorUnit;
        }

        foreach ($number->getNumeratorUnits() as $numeratorUnit) {
            $result .= ' / 1' . $numeratorUnit;
        }

        if ($unit !== null) {
            $result .= ' * 1' . $unit;
        }

        return $number->getNumeratorUnits() ? 'calc(' . $result . ')' : $result;
    }

    /**
     * A number which is a percentage of a maximum, or has no unit
     *
     * @param Number      $number
     * @param float|int   $max
     * @param string|null $name
     *
     * @return float|int
     */
    private function percentageOrUnitless(Number $number, $max, $name = null)
    {
        if (! $number->hasUnits()) {
            return $number->getNumericDimension();
        }

        if ($number->hasUnit('%')) {
            return $max * $number->getDimension() / 100;
        }

        throw SassScriptException::forArgument(
            'Expected ' . $number->output($this->compiler) . ' to have unit "%" or no units.',
            $name
        );
    }

    /**
     * What to use instead of a deprecated function changing one channel
     *
     * @param array<mixed> $original
     * @param float|int    $adjustment
     * @param string       $channelName
     *
     * @return string
     */
    private function suggestScaleAndAdjust(array $original, $adjustment, $channelName)
    {
        if ($channelName === 'alpha') {
            $channel = ColorSpaces::ALPHA_CHANNEL;
            $oldValue = ColorSpaces::alpha($original);
        } else {
            $channel = $channelName === 'saturation' ? ColorSpaces::CHANNELS['hsl'][1] : ColorSpaces::CHANNELS['hsl'][2];
            $oldValue = $this->legacyChannel($original, 'hsl', $channelName);
        }

        $newValue = $oldValue + $adjustment;
        $suggestion = 'Suggestion';

        if ($adjustment != 0) {
            if ($newValue > $channel[2]) {
                $factor = 1;
            } elseif ($newValue < $channel[1]) {
                $factor = -1;
            } elseif ($adjustment > 0) {
                $factor = fdiv($adjustment, $channel[2] - $oldValue);
            } else {
                $factor = fdiv($newValue - $oldValue, $oldValue - $channel[1]);
            }

            $suggestion .= "s:\n\n"
                . 'color.scale($color, $' . $channelName . ': ' . (new Number($factor * 100, '%'))->output($this->compiler) . ")\n";
        } else {
            $suggestion .= ":\n\n";
        }

        $difference = new Number($adjustment, $channelName === 'alpha' ? '' : '%');

        return $suggestion . 'color.adjust($color, $' . $channelName . ': ' . $difference->output($this->compiler) . ')';
    }

    /**
     * @param array<mixed> $color
     * @param string       $channel
     *
     * @return SassScriptException
     */
    private function missingChannelError(array $color, $channel)
    {
        return SassScriptException::forArgument(
            'Because the CSS working group is still deciding on the best behavior, Sass doesn\'t currently support '
            . 'modifying missing channels (color: ' . $this->compiler->compileValue($color) . ').',
            $channel
        );
    }

    /**
     * The name of a channel given as a quoted string
     *
     * @param array<mixed>|Number $value
     *
     * @return string
     */
    private function channelName($value)
    {
        $string = $this->compiler->assertString($value, 'channel');

        if ($string[1] === '' || $value[0] !== Type::T_STRING) {
            throw SassScriptException::forArgument(
                'Expected ' . $this->compiler->compileValue($value) . ' to be a quoted string.',
                'channel'
            );
        }

        return $this->compiler->compileStringContent($string);
    }

    /**
     * The index of the channel of a color with a name
     *
     * @param array<mixed> $color
     * @param string       $channel
     * @param string       $argumentName
     *
     * @return int
     */
    private function channelIndex(array $color, $channel, $argumentName)
    {
        foreach (ColorSpaces::CHANNELS[ColorSpaces::space($color)] as $i => $info) {
            if ($info[0] === $channel) {
                return $i;
            }
        }

        throw SassScriptException::forArgument(
            'Color ' . $this->inspect($color) . ' doesn\'t have a channel named "' . $channel . '".',
            $argumentName
        );
    }

    /**
     * @param string      $name
     * @param string|null $argumentName
     *
     * @return string
     */
    private function spaceFromName($name, $argumentName)
    {
        $space = ColorSpaces::fromName($name);

        if ($space === null) {
            throw SassScriptException::forArgument('Unknown color space "' . $name . '".', $argumentName);
        }

        return $space;
    }

    /**
     * The elements of a value used as a list which may not be bracketed nor
     * separated by commas
     *
     * @param array<mixed>|Number $value
     * @param string|null         $name
     * @param bool                $allowSlash
     *
     * @return list<array<mixed>|Number>
     */
    private function commonListStyle($value, $name, $allowSlash)
    {
        if ($value instanceof Number || $value[0] !== Type::T_LIST) {
            if (! $value instanceof Number && $value[0] === Type::T_MAP) {
                $value = $this->compiler->coerceList($value);
            } else {
                return [$value];
            }
        }

        $hasBrackets = isset($value['enclosing']) && $value['enclosing'] === 'bracket';
        $invalidSeparator = $value[1] === ',' || (! $allowSlash && $value[1] === '/');

        if (! $invalidSeparator && ! $hasBrackets) {
            return array_values($value[2]);
        }

        $message = 'Expected';

        if ($hasBrackets) {
            $message .= ' an unbracketed';
        }

        if ($invalidSeparator) {
            $message .= ($hasBrackets ? ',' : ' a') . ' space-';

            if ($allowSlash) {
                $message .= ' or slash-';
            }

            $message .= 'separated';
        }

        throw SassScriptException::forArgument(
            $message . ' list, was ' . $this->compiler->valueToText($value),
            $name
        );
    }

    /**
     * The text of an unquoted string
     *
     * @param array<mixed>|Number $value
     * @param string|null         $name
     *
     * @return string
     */
    private function unquotedText($value, $name)
    {
        $string = $this->compiler->assertString($value, $name);

        if ($string[1] !== '') {
            throw SassScriptException::forArgument(
                'Expected ' . $this->compiler->compileValue($value) . ' to be an unquoted string.',
                $name
            );
        }

        return $this->compiler->compileStringContent($string);
    }

    /**
     * The text of a value if it is an unquoted string, a plain CSS function
     * included
     *
     * @param array<mixed>|Number|null $value
     *
     * @return string|null
     */
    private function unquotedTextOrNull($value)
    {
        if ($value === null || $value instanceof Number) {
            return null;
        }

        switch ($value[0]) {
            case Type::T_STRING:
                if ($value[1] !== '') {
                    return null;
                }

                return $this->compiler->compileStringContent($value);

            case Type::T_KEYWORD:
            case Type::T_FUNCTION:
                return $this->compiler->compileValue($value);

            default:
                return null;
        }
    }

    /**
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    private function isCssFunction($value)
    {
        return ! $value instanceof Number && $value[0] === Type::T_FUNCTION;
    }

    /**
     * Whether a value is the unquoted string `none`
     *
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    private function isNone($value)
    {
        $text = $this->unquotedTextOrNull($value);

        return $text !== null && strtolower($text) === 'none';
    }

    /**
     * @param array<mixed>|Number|null $value
     *
     * @return bool
     */
    private function isNull($value)
    {
        return $value === null || $value === Compiler::$null || (\is_array($value) && $value[0] === Type::T_NULL);
    }

    /**
     * Whether a value may stand for a number in plain CSS: a calculation or
     * `var()`, `attr()`, `env()`, `if()`...
     *
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    private function isSpecialNumber($value)
    {
        if ($value instanceof Number) {
            return false;
        }

        if ($value[0] === Type::T_CALCULATION) {
            return true;
        }

        $text = $this->unquotedTextOrNull($value);

        return $text !== null && \strlen($text) >= 6
            && preg_match('/^(?:attr|calc|clamp|var|env|max|min|if)\(/i', $text) === 1;
    }

    /**
     * Whether a value may stand for several values in plain CSS: `var()`,
     * `attr()` or `if()`
     *
     * @param array<mixed>|Number $value
     *
     * @return bool
     */
    private function isSpecialVariable($value)
    {
        $text = $this->unquotedTextOrNull($value);

        return $text !== null && \strlen($text) >= 6 && preg_match('/^(?:attr|var|if)\(/i', $text) === 1;
    }

    /**
     * The plain CSS function a color function stands for when some of its
     * arguments are not known yet
     *
     * @param string                     $name
     * @param array<array<mixed>|Number> $arguments
     *
     * @return array<mixed>
     */
    private function functionString($name, array $arguments)
    {
        $compiled = [];

        foreach ($arguments as $argument) {
            if (
                ! $argument instanceof Number && $argument[0] === Type::T_LIST && $argument[1] !== ','
                && $argument[1] !== '/' && $argument[2]
            ) {
                $last = end($argument[2]);

                if (
                    ! $last instanceof Number && $last[0] === Type::T_LIST && $last[1] === '/'
                    && \count($last[2]) === 2 && empty($last['enclosing'])
                ) {
                    // the last channel divided by the alpha channel is written as the division is
                    $parts = array_values($last[2]);
                    $argument[2][\count($argument[2]) - 1] = [Type::T_STRING, '', [$parts[0], '/', $parts[1]]];
                }
            }

            $compiled[] = $this->compiler->compileValue($argument);
        }

        return [Type::T_STRING, '', [$name . '(' . implode(', ', $compiled) . ')']];
    }

    /**
     * A color as `meta.inspect()` writes it, for the messages
     *
     * @param array<mixed> $color
     *
     * @return string
     */
    private function inspect(array $color)
    {
        return $this->compiler->compileColorValue($color, true);
    }

    /**
     * @param string $message
     * @param string $deprecation
     *
     * @return void
     */
    private function deprecation($message, $deprecation)
    {
        $this->compiler->warnWithTrace($message, $deprecation, $this->compiler->getCallSpan());
    }
}
