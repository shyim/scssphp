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
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Compiler\Builtin\ListFunctions;
use Shyim\ScssPhp\Compiler\Builtin\MapFunctions;
use Shyim\ScssPhp\Compiler\Builtin\MathFunctions;
use Shyim\ScssPhp\Compiler\Builtin\StringFunctions;
use Shyim\ScssPhp\Exception\SassScriptException;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\Type;

/**
 * The classes holding the built-in functions of an area, called as what they
 * are: objects given the values of the arguments.
 */
class BuiltinFunctionsTest extends TestCase
{
    public function testMathFunctions()
    {
        $math = new MathFunctions(new Compiler());

        $this->assertSame('2px', $math->libRound([new Number(1.6, 'px')])->output());
        $this->assertSame('50%', $math->libPercentage([new Number(0.5, '')])->output());
        $this->assertSame(Compiler::$true, $math->libUnitless([new Number(3, '')]));
    }

    public function testStringFunctions()
    {
        $strings = new StringFunctions(new Compiler());
        $text = [Type::T_STRING, '"', ['Sass']];

        $this->assertSame('4', $strings->libStrLength([$text])->output());
        $this->assertSame([Type::T_STRING, '"', ['SASS']], $strings->libToUpperCase([$text]));
    }

    public function testListAndMapFunctions()
    {
        $compiler = new Compiler();
        $lists = new ListFunctions($compiler);
        $maps = new MapFunctions($compiler);
        $list = [Type::T_LIST, ',', [new Number(1, ''), new Number(2, ''), new Number(3, '')]];
        $map = [Type::T_MAP, [[Type::T_KEYWORD, 'a'], [Type::T_KEYWORD, 'b']], [new Number(1, ''), new Number(2, '')]];

        $this->assertSame('3', $lists->libLength([$list])->output());
        $this->assertSame('2', $lists->libNth([$list, new Number(2, '')])->output());
        $this->assertSame('2', $maps->libMapGet([$map, [Type::T_KEYWORD, 'b'], [Type::T_LIST, ',', [], []]])->output());
        $this->assertSame(Compiler::$false, $maps->libMapHasKey([$map, [Type::T_KEYWORD, 'c'], [Type::T_LIST, ',', [], []]]));
    }

    public function testErrorsAreTheOnesOfTheCompiler()
    {
        $math = new MathFunctions(new Compiler());

        $this->expectException(SassScriptException::class);
        $this->expectExceptionMessage('$number: a is not a number.');

        $math->libRound([[Type::T_KEYWORD, 'a']]);
    }
}
