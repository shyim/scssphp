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

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Compiler\ColorSpaces;

class ColorSpacesTest extends TestCase
{
    #[DataProvider('provideSpaces')]
    public function testConvertsThereAndBack($space)
    {
        $color = ColorSpaces::raw('rgb', 51, 102, 153, 0.5);
        $converted = ColorSpaces::toSpace($color, $space);
        $back = ColorSpaces::toSpace($converted, 'rgb');

        $this->assertSame($space, ColorSpaces::space($converted));
        $this->assertEqualsWithDelta(51, $back[1], 1e-9);
        $this->assertEqualsWithDelta(102, $back[2], 1e-9);
        $this->assertEqualsWithDelta(153, $back[3], 1e-9);
        $this->assertSame(0.5, $back[4]);
    }

    public static function provideSpaces()
    {
        foreach (array_keys(ColorSpaces::CHANNELS) as $space) {
            if ($space !== 'rgb') {
                yield $space => [$space];
            }
        }
    }

    public function testKnownValues()
    {
        $red = ColorSpaces::raw('rgb', 255, 0, 0);

        $lab = ColorSpaces::toSpace($red, 'lab');
        $this->assertEqualsWithDelta(54.2905, $lab[1], 1e-3);
        $this->assertEqualsWithDelta(80.8049, $lab[2], 1e-3);
        $this->assertEqualsWithDelta(69.8910, $lab[3], 1e-3);

        $oklch = ColorSpaces::toSpace($red, 'oklch');
        $this->assertEqualsWithDelta(0.627955, $oklch[1], 1e-5);
        $this->assertEqualsWithDelta(0.257683, $oklch[2], 1e-5);
        $this->assertEqualsWithDelta(29.2339, $oklch[3], 1e-3);

        $hsl = ColorSpaces::toSpace($red, 'hsl');
        $this->assertSame([0.0, 100.0, 50.0], [(float) $hsl[1], (float) $hsl[2], (float) $hsl[3]]);
    }

    public function testAGrayHasNoHue()
    {
        $hsl = ColorSpaces::toSpace(ColorSpaces::raw('rgb', 128, 128, 128), 'hsl');

        $this->assertNull($hsl[1]);
        $this->assertTrue(ColorSpaces::hasMissingChannel($hsl));

        // unless a legacy space is asked for a color without missing channel
        $hsl = ColorSpaces::toSpace(ColorSpaces::raw('rgb', 128, 128, 128), 'hsl', false);
        $this->assertSame(0, $hsl[1]);
    }

    public function testGamutMapping()
    {
        $outside = ColorSpaces::toSpace(ColorSpaces::raw('display-p3', 1, 0, 0), 'rgb');

        $this->assertFalse(ColorSpaces::isInGamut($outside));
        $this->assertTrue(ColorSpaces::isInGamut(ColorSpaces::toGamut($outside, 'clip')));
        $this->assertTrue(ColorSpaces::isInGamut(ColorSpaces::toGamut($outside, 'local-minde')));
        $this->assertTrue(ColorSpaces::isInGamut(ColorSpaces::raw('lab', 200, 500, -500)));
    }

    public function testEquality()
    {
        $rgb = ColorSpaces::raw('rgb', 255, 0, 0);

        // the legacy colors are compared as RGB colors
        $this->assertTrue(ColorSpaces::equals($rgb, ColorSpaces::make('hsl', 0, 100, 50)));
        // the other ones are equal in the same space only
        $this->assertFalse(ColorSpaces::equals($rgb, ColorSpaces::toSpace($rgb, 'srgb')));
        $this->assertTrue(ColorSpaces::equals(ColorSpaces::toSpace($rgb, 'srgb'), ColorSpaces::raw('srgb', 1, 0, 0)));
    }

    public function testInterpolationTakesTheShorterWayAroundTheHues()
    {
        $mixed = ColorSpaces::interpolate(
            ColorSpaces::make('hsl', 350, 100, 50),
            ColorSpaces::make('hsl', 10, 100, 50),
            'hsl',
            'shorter'
        );

        $this->assertEqualsWithDelta(0, $mixed[1], 1e-9);

        $mixed = ColorSpaces::interpolate(
            ColorSpaces::make('hsl', 350, 100, 50),
            ColorSpaces::make('hsl', 10, 100, 50),
            'hsl',
            'longer'
        );

        $this->assertEqualsWithDelta(180, $mixed[1], 1e-9);
    }
}
