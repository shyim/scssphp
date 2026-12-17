<?php

namespace Shyim\ScssPhp\Tests;

use Shyim\ScssPhp\Compiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompilerTest extends TestCase
{
    #[DataProvider('provideSassFunctionMethods')]
    public function testArgumentDeclaration($class, $method)
    {
        $r = new \ReflectionClass($class);

        $this->assertTrue($r->hasProperty($method));

        $p = $r->getProperty($method);

        $this->assertTrue($p->isStatic());
    }

    /**
     * A selector which is only a combinator has no compound selector to put
     * after the parents of the extended one.
     */
    #[DataProvider('provideCombinatorOnlyExtenders')]
    public function testExtendByCombinatorOnlySelector($scss, $expected)
    {
        $compiler = new Compiler();
        $compiler->setLogger(new \Shyim\ScssPhp\Logger\QuietLogger());

        $this->assertSame($expected, trim($compiler->compileString($scss)->getCss()));
    }

    public static function provideCombinatorOnlyExtenders()
    {
        yield 'descendant' => ['.a .b {c: d} > {@extend .b}', ".a .b {\n  c: d;\n}"];
        yield 'child' => ['.a > .b {c: d} + {@extend .b; e: f}', ".a > .b {\n  c: d;\n}"];
        yield 'with another selector' => ['.a .b {c: d} >, .x {@extend .b}', ".a .b, .a .x {\n  c: d;\n}"];
        yield 'not nested' => ['.b {c: d} > {@extend .b}', ".b {\n  c: d;\n}"];
    }

    /**
     * What is not a selector is an error of the `@extend` rule, for its target
     * and for the selector of its rule.
     */
    #[DataProvider('provideInvalidExtends')]
    public function testExtendWithInvalidSelector($scss, $message)
    {
        $compiler = new Compiler();
        $compiler->setLogger(new \Shyim\ScssPhp\Logger\QuietLogger());

        $this->expectException(\Shyim\ScssPhp\Exception\CompilerException::class);
        $this->expectExceptionMessage($message);

        $compiler->compileString($scss);
    }

    public static function provideInvalidExtends()
    {
        yield 'target: combinator' => ['.a {b: c} d {@extend #{">"} !optional}', 'expected selector.'];
        yield 'target: number' => ['.a {b: c} d {@extend #{"1"}}', 'expected selector.'];
        yield 'extender: not a selector' => ['.a {b: c} #{"!x"} {@extend .a}', 'expected selector.'];
        yield 'extender: unknown combinator' => ['.a {b: c} #{"d || e"} {@extend .a}', 'expected selector.'];
        yield 'rule: not a selector' => ['!x {a: b}', 'expected selector.'];
        yield 'rule: unknown combinator' => ['d || e {a: b}', 'expected selector.'];
        yield 'rule: interpolated' => ['#{"!x"} {a: b}', 'expected selector.'];
        yield 'in keyframes' => ['.a {b: c} @keyframes k {from {@extend .a}}', '@extend may only be used within style rules.'];
        yield 'target: interpolated parent' => ['.a {b: c} d {@extend #{"&"} !optional}', "Parent selectors aren't allowed here."];
    }

    #[DataProvider('provideEscapedSelectors')]
    public function testSelectorWithNumberAfterEscape($scss, $expected)
    {
        $this->assertSame($expected, trim((new Compiler())->compileString($scss)->getCss()));
    }

    public static function provideEscapedSelectors()
    {
        yield 'descendant' => ['.\\31 2u x {c: d}', ".\\31 2u x {\n  c: d;\n}"];
        yield 'child' => ['.\\31 2 > x {c: d}', ".\\31 2 > x {\n  c: d;\n}"];
        yield 'extended' => ['.\\31 2u {a: b} x {@extend .\\31 2u !optional}', ".\\31 2u, x {\n  a: b;\n}"];
        yield 'extended with parents' => [
            '.\\31 2u x {c: d} y {@extend .\\31 2u}',
            ".\\31 2u x, y x {\n  c: d;\n}",
        ];
        yield 'keyframes with exponent' => ['@keyframes k {1e1% {a: b}}', "@keyframes k {\n  1e1% {\n    a: b;\n  }\n}"];
        yield 'in keyframes of a rule' => [
            '.a {b: c} .x {@keyframes k {from {@extend .a}}}',
            ".a, .x {\n  b: c;\n}\n@keyframes k {}",
        ];
    }

    public static function provideSassFunctionMethods()
    {
        // the compiler, and the classes holding the built-in functions of an area
        $classes = [
            Compiler::class,
            Compiler\Builtin\ColorFunctions::class,
            Compiler\Builtin\ListFunctions::class,
            Compiler\Builtin\MapFunctions::class,
            Compiler\Builtin\MathFunctions::class,
            Compiler\Builtin\StringFunctions::class,
        ];

        foreach ($classes as $class) {
            $r = new \ReflectionClass($class);

            foreach ($r->getMethods() as $method) {
                if (0 !== strpos($method->name, 'lib')) {
                    continue;
                }

                yield $method->name => [$class, $method->name];
            }
        }
    }
}
