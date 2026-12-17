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
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassException;
use Shyim\ScssPhp\Logger\LoggerInterface;
use Shyim\ScssPhp\Logger\StreamLogger;
use Shyim\ScssPhp\Node\Number;
use Shyim\ScssPhp\ValueConverter;

/**
 * API test
 *
 * @author Leaf Corcoran <leafot@gmail.com>
 */
class ApiTest extends TestCase
{
    /**
     * @var Compiler
     */
    private $scss;

    public function testUserFunction()
    {
        $this->scss = new Compiler();

        $this->scss->registerFunction('add-two', function ($args) {
            list($a, $b) = $args;
            return new Number($a[1] + $b[1], '');
        }, ['number1', 'number2']);

        $this->assertEquals(
            "a {\n  result: 30;\n}",
            $this->compile('a { result: add-two(10, 20); }')
        );
    }

    public function testUserFunctionRejectsRawReturnValue(): void
    {
        $compiler = new Compiler();
        $compiler->registerFunction('raw-value', static fn () => 30, []);

        $this->expectException(SassException::class);
        $this->expectExceptionMessage('Custom function "raw-value" must return a Sass value or null.');
        $compiler->compileString('a { result: raw-value(); }');
    }

    public function testUserFunctionCanLeaveACssCall(): void
    {
        $this->scss = new Compiler();
        $this->scss->registerFunction('custom', static fn () => null, []);

        $this->assertSame("a {\n  result: custom();\n}", $this->compile('a { result: custom(); }'));
    }

    public function testUserFunctionNull()
    {
        $this->scss = new Compiler();

        $this->scss->registerFunction('get-null', function ($args) {
            return Compiler::$null;
        }, []);

        $this->assertEquals(
            '',
            $this->compile('a { result: get-null(); }')
        );
    }

    public function testUserFunctionRequiresArgumentDeclaration(): void
    {
        $this->expectException(\ArgumentCountError::class);
        (new Compiler())->registerFunction('custom', static fn () => Compiler::$null);
    }

    public function testUserFunctionCannotOverrideBuiltIn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot override the built-in Sass function "blue".');
        (new Compiler())->registerFunction('blue', static fn () => Compiler::$null, []);
    }

    public function testUserFunctionCannotRequireSecondParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Custom functions receive a single array of Sass arguments.');
        (new Compiler())->registerFunction('custom', static fn ($args, $kwargs) => Compiler::$null, []);
    }

    public function testUserFunctionReceivesOneArrayInDeclarationOrder(): void
    {
        $this->scss = new Compiler();
        $this->scss->registerFunction('divide', function (array $args) {
            $this->assertSame(1, func_num_args());
            return ValueConverter::fromPhp($args[0]->getDimension() / $args[1]->getDimension());
        }, ['dividend', 'divisor:2']);

        $this->assertSame(
            "a {\n  result: 15 10;\n}",
            $this->compile('a { result: divide($divisor: 2, $dividend: 30) divide(20); }')
        );
    }

    public function testUserFunctionRestArgumentIncludesKeywords(): void
    {
        $this->scss = new Compiler();
        $this->scss->registerFunction('read-gap', function (array $args) {
            return $this->scss->getArgumentListKeywords($args[0])['gap'];
        }, ['args...']);

        $this->assertSame("a {\n  result: 3px;\n}", $this->compile('a { result: read-gap($gap: 3px); }'));
    }

    public function testUserFunctionRejectsTrailingContentInDefault(): void
    {
        $compiler = new Compiler();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid default value for argument "gap".');
        $compiler->registerFunction('read-gap', static fn (array $args) => $args[0], ['gap:3px; trailing']);
        $compiler->compileString('a { result: read-gap(); }');
    }

    public static function nonStandardFunctionNames(): iterable
    {
        yield ['faDe-out'];
        yield ['Fade-out'];
        yield ['fadeout'];
        yield ['trans-parentize'];
    }

    #[DataProvider('nonStandardFunctionNames')]
    public function testNonStandardFunctionNameRemainsCss(string $name): void
    {
        $this->scss = new Compiler();
        $this->assertFalse(Compiler::isNativeFunction($name));
        $this->assertSame(
            "a {\n  exists: false;\n  result: $name(#e7e8ea, 0.75);\n}",
            $this->compile("@use \"sass:meta\"; a { exists: meta.function-exists(\"$name\"); result: $name(#e7e8ea, 0.75); }")
        );
    }

    public function testBuiltInNamesAcceptSassSeparatorsAndCssCasing(): void
    {
        $this->scss = new Compiler();
        $this->scss->setSilenceDeprecations(['global-builtin', 'color-functions']);
        $this->assertSame(
            "a {\n  result: rgba(231, 232, 234, 0.25) rgba(231, 232, 234, 0.25) rgb(255, 0, 0);\n}",
            $this->compile('a { result: fade-out(#e7e8ea, 0.75) fade_out(#e7e8ea, 0.75) RGB(255, 0, 0); }')
        );
    }

    public function testImportCustomCallback()
    {
        $this->scss = new Compiler();

        $this->scss->addImportPath(function ($path) {
            return __DIR__ . '/inputs/' . str_replace('.foo', '.scss', $path);
        });

        $this->assertVariablesImport('@import "variables.foo";', ['import', 'new-global', 'new-global']);
    }

    public function testCssImportsBypassCustomImporters(): void
    {
        $this->scss = new Compiler();
        $this->scss->addImportPath(static function (string $path): never {
            self::fail("Unexpected importer call for $path");
        });

        $css = <<<'CSS'
@import "variables.css";
@import "https://example.com/font";
@import "//example.com/font";
@import url("theme");
CSS;
        $this->assertSame($css, $this->compile($css));
    }

    public function testImportAbsolutePath()
    {
        $this->scss = new Compiler();

        $basePath = __DIR__ . \DIRECTORY_SEPARATOR . 'inputs';

        $this->scss->addVariables(['base-path' => ValueConverter::fromPhp($basePath)]);
        $this->scss->addImportPath(__DIR__ . \DIRECTORY_SEPARATOR . 'inputs');

        $this->assertVariablesImport('@import $base-path + "/variables.scss";', ['new-global', 'new-global']);
    }

    /** @param list<string> $expectedDeprecations */
    private function assertVariablesImport(string $source, array $expectedDeprecations): void
    {
        $deprecations = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warn')->willReturnCallback(static function ($message, $deprecation) use (&$deprecations): void {
            $deprecations[] = $deprecation;
        });
        $this->scss->setLogger($logger);

        $this->assertSame(trim(file_get_contents(__DIR__ . '/outputs/variables.css')), $this->compile($source));
        $this->assertSame($expectedDeprecations, $deprecations);
    }

    #[DataProvider('provideSetVariables')]
    public function testSetVariables($expected, $scss, $variables)
    {
        $this->scss = new Compiler();

        $this->scss->replaceVariables(array_map('Shyim\ScssPhp\ValueConverter::parseValue', $variables));

        $this->assertEquals($expected, $this->compile($scss));
    }

    public static function provideSetVariables()
    {
        return [
            [
                ".magic {\n  color: red;\n  width: 760px;\n}",
                '.magic { color: $color; width: $base - 200; }',
                [
                    'color' => 'red',
                    'base'  => '960px',
                ],
            ],
            [
                ".logo {\n  color: rgb(50%, 50%, 50%);\n}",
                '@use "sass:color"; .logo { color: color.adjust($primary, $saturation: -100%); }',
                [
                    'primary' => '#ff0000',
                ],
            ],
            // !default
            [
                ".default {\n  color: red;\n}",
                '$color: red !default;' . "\n" . '.default { color: $color; }',
                [
                ],
            ],
            // no !default
            [
                ".default {\n  color: red;\n}",
                '$color: red;' . "\n" . '.default { color: $color; }',
                [
                    'color' => 'blue',
                ],
            ],
            // override !default
            [
                ".default {\n  color: blue;\n}",
                '$color: red !default;' . "\n" . '.default { color: $color; }',
                [
                    'color' => 'blue',
                ],
            ],
            // Comment in value
            [
                "a {\n  b: d, e;\n}",
                'a { b: $c; }',
                [
                    'c' => 'd, /* comment */ e'
                ]
            ],
        ];
    }

    public function testConvertVariableWithTrailingComment()
    {
        $value = 'd, /* comment */ e /* trailing comment */';

        $convertedValue = ValueConverter::parseValue($value);

        $this->scss = new Compiler();

        $this->scss->replaceVariables(['c' => $convertedValue]);

        $this->assertEquals("a {\n  b: d, e;\n}", $this->compile('a { b: $c; }'));
    }

    public function testConvertVariableRejectsTrailingContent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ValueConverter::parseValue('d, /* comment */ e; trailing');
    }

    public static function invalidVariableRegistrations(): iterable
    {
        foreach (['addVariables', 'replaceVariables'] as $method) {
            foreach (['red', 42, true, null, []] as $value) {
                yield [$method, $value];
            }
        }
    }

    #[DataProvider('invalidVariableRegistrations')]
    public function testInvalidVariablesLeaveExistingValuesIntact(string $method, mixed $value): void
    {
        $compiler = new Compiler();
        $original = ['size' => ValueConverter::parseValue('10px')];
        $compiler->replaceVariables($original);

        try {
            $compiler->$method(['size' => ValueConverter::parseValue('20px'), 'bad' => $value]);
            $this->fail('Expected invalid variable to be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Variable "bad" must be a Sass value.', $e->getMessage());
            $this->assertSame($original, $compiler->getVariables());
        }
    }

    public function testCompileWithoutCharset()
    {
        $this->scss = new Compiler();
        $this->scss->setCharset(false);

        self::assertEquals(
            "a {\n  b: \"à\";\n}",
            $this->compile('a { b: "à" }')
        );
    }

    public function testCompileWithCharset()
    {
        $this->scss = new Compiler();
        $this->scss->setCharset(true);

        self::assertEquals(
            "@charset \"UTF-8\";\na {\n  b: \"à\";\n}",
            $this->compile('a { b: "à" }')
        );
    }

    public function testCompileByteOrderMarker()
    {
        $this->scss = new Compiler();

        // test that BOM is stripped/ignored
        $this->assertEquals(
            '@import "main.css";',
            $this->compile("\xEF\xBB\xBF@import \"main.css\";")
        );
    }

    public function testSourceMapWithoutSourcePath()
    {
        $source = <<<'SCSS'
@import "test.css";

body {
  background-color: orange;

  h1 {
    border: 2rem dashed black;
  }
}

SCSS;

        $compiler = new Compiler();
        $compiler->setSourceMap(Compiler::SOURCE_MAP_FILE);
        $compiler->setSourceMapOptions(['sourceMapURL' => 'test.css.map']);

        $result = $compiler->compileString($source);

        $this->assertStringEndsWith('/*# sourceMappingURL=test.css.map */', $result->getCss());
        $this->assertNotEmpty($result->getSourceMap());
    }

    public function testGetStringText()
    {
        $compiler = new Compiler();
        $string = ValueConverter::parseValue('"foobar"');

        $this->assertEquals('foobar', $compiler->getStringText($compiler->assertString($string)));
    }

    /**
     * What a compile builds while it runs is freed as soon as it is not used:
     * garbage only the cycle collector can free keeps the collector running.
     */
    #[DataProvider('provideGeneratedCode')]
    public function testACompileLeavesNoCycleBehindWhileItRuns(bool $generatedCode)
    {
        $compiler = new Compiler();
        $compiler->setFunctionCodeGeneration($generatedCode);
        $scss = '
            @mixin m($a) { @media (min-width: #{$a}px) { b: $a; .x { c: $a; } } }
            @for $i from 1 through 20 { .r-#{$i} { @include m($i); @media print { d: $i; } } }
        ';

        gc_collect_cycles();
        $enabled = gc_enabled();
        gc_disable();

        try {
            $compiler->compileString($scss);
            $this->assertSame(0, gc_collect_cycles());
        } finally {
            if ($enabled) {
                gc_enable();
            }
        }
    }

    public static function provideGeneratedCode()
    {
        return ['evaluated' => [false], 'generated code' => [true]];
    }

    public function testAMapWithNumbersAsNamesGivenAsArguments()
    {
        $this->scss = new Compiler();

        $this->assertSame(
            "a {\n  b: x, y comma 2;\n  c: (x,) comma (k: y);\n}",
            $this->compile('
                @use "sass:meta"; @use "sass:list";
                @function f($args...) { @return meta.inspect($args) list.separator($args) list.length($args); }
                @function g($args...) { @return meta.inspect($args) list.separator($args) meta.inspect(meta.keywords($args)); }
                a { b: f(("1": x, "2": y)...); c: g(("1": x, k: y)...); }
            ')
        );
    }

    public function testReferencesAreComparedByWhatTheyReferTo()
    {
        $this->scss = new Compiler();

        $this->assertSame(
            "a {\n  b: true false;\n  c: true false;\n  d: 2;\n  e: true false false true;\n}",
            $this->compile('
                @use "sass:meta"; @use "sass:map";
                @mixin m { c: d } @mixin n { c: d } @function f() { @return 1; }
                a {
                    b: (meta.get-function("f") == meta.get-function("f")) (meta.get-function("f") == meta.get-function("lighten"));
                    c: (meta.get-mixin("m") == meta.get-mixin("m")) (meta.get-mixin("m") == meta.get-mixin("n"));
                    d: map.get((meta.get-mixin("m"): 1, meta.get-mixin("n"): 2), meta.get-mixin("n"));
                    e: (meta.get-mixin("apply", "meta") == meta.get-mixin("apply", "meta"))
                        (meta.get-mixin("apply", "meta") == meta.get-mixin("load-css", "meta"))
                        (meta.get-mixin("m") == meta.get-mixin("apply", "meta"))
                        meta.accepts-content(meta.get-mixin("apply", "meta"));
                }
            ')
        );
    }

    public function testTheSourceOfAnExpressionInAWarning()
    {
        $compiler = new Compiler();
        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        $compiler->setLogger(new StreamLogger($stream));

        $compiler->compileString('
            @function f($args...) { @return 10; }
            a { b: f((a: 1, "k": 2), "x#{1 + 1}y", (1, 2), [3 4], \'q\') / 2; c: f(-1) / f(not true); d: - foo; }
        ');

        rewind($stream);
        $warnings = (string) stream_get_contents($stream);
        fclose($stream);

        $this->assertStringContainsString(
            'Recommendation: math.div(f((a: 1, "k": 2), "x#{1 + 1}y", (1, 2), [3 4], "q"), 2)',
            $warnings
        );
        $this->assertStringContainsString('Recommendation: math.div(f(-1), f(not true))', $warnings);
    }

    public function testACalculationTheBrowserHasToDo()
    {
        $this->scss = new Compiler();

        $this->assertSame(
            "a {\n  b: calc(1px + 2% + 2px);\n  c: 3px;\n  d: true false;\n}",
            $this->compile('a { b: calc(1px + 2% + 2px); c: calc(1px + 2px); d: (calc(1px + var(--x)) == calc(1px + var(--x))) (calc(1px + var(--x)) == calc(1px + var(--y))); }')
        );
    }

    private function compile($str)
    {
        return trim($this->scss->compileString($str)->getCss());
    }
}
