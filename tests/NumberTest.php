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

use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Node\Number;

class NumberTest extends TestCase
{
    public function testNumericDimensionPreservesLiteralTextAndPrecision(): void
    {
        $decimal = new Number('001.250', 'px');
        $this->assertSame(1.25, $decimal->getNumericDimension());
        $this->assertSame('001.250', $decimal->getDimension());

        $integer = new Number((string) PHP_INT_MAX, '');
        $this->assertSame(PHP_INT_MAX, $integer->getNumericDimension());
        $this->assertSame(-INF, fdiv(1, (new Number(-0.0, ''))->getNumericDimension()));
    }

    /**
     * The compiler finds the result of a function called before with equal
     * arguments by their serialized form.
     */
    public function testEqualNumbersAreSerializedTheSameWay()
    {
        $integer = serialize(new Number(1440, 'px'));

        $this->assertSame($integer, serialize(new Number(1440.0, 'px')));
        $this->assertSame($integer, serialize(new Number('1440', 'px')));

        $this->assertNotSame($integer, serialize(new Number(1440, 'em')));
        $this->assertNotSame($integer, serialize(new Number(1440.5, 'px')));
        $this->assertNotSame(serialize(new Number(0.0, '')), serialize(new Number(-0.0, '')));
        // an integer a float can't hold exactly
        $this->assertNotSame(serialize(new Number(PHP_INT_MAX, '')), serialize(new Number((float) PHP_INT_MAX, '')));
    }

    public function testSerializedNumberIsRestored()
    {
        $number = (new Number(3, ['px'], ['s']))->withSlash(new Number(6, 'px'), new Number(2, 's'));
        $restored = unserialize(serialize($number));

        $this->assertInstanceOf(Number::class, $restored);
        $this->assertTrue($number->equals($restored));
        $this->assertSame(['px'], $restored->getNumeratorUnits());
        $this->assertSame(['s'], $restored->getDenominatorUnits());
        $this->assertNotNull($restored->getSlash());
    }

    public function testNumberSerializedByAnEarlierVersionIsRestored()
    {
        $class = Number::class;
        $property = function ($name) use ($class) {
            $name = "\0$class\0$name";

            return 's:' . \strlen($name) . ':"' . $name . '";';
        };
        $serialized = 'O:' . \strlen($class) . ':"' . $class . '":8:{s:4:"type";N;s:11:"sourceIndex";N;'
            . 's:10:"sourceLine";N;s:12:"sourceColumn";N;' . $property('dimension') . 'i:7;'
            . $property('numeratorUnits') . 'a:1:{i:0;s:2:"px";}' . $property('denominatorUnits') . 'a:0:{}'
            . $property('slash') . 'N;}';

        $restored = unserialize($serialized);

        $this->assertInstanceOf(Number::class, $restored);
        $this->assertSame(7, $restored->getDimension());
        $this->assertSame(['px'], $restored->getNumeratorUnits());
        $this->assertSame([], $restored->getDenominatorUnits());
    }
}
