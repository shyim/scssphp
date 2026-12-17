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
use Shyim\ScssPhp\Logger\QuietLogger;
use Shyim\ScssPhp\ValueConverter;

/**
 * Tests of the module system (`@use`, `@forward` and the built-in modules).
 *
 * The behavior of the modules themselves is covered by `inputs/modules.scss`
 * and by sass-spec: this covers the errors and the integration with the API.
 */
class ModuleTest extends TestCase
{
    /**
     * @param string $scss
     * @param string $expectedExceptionMessage
     */
    #[DataProvider('provideErrors')]
    public function testThrowError($scss, $expectedExceptionMessage)
    {
        $this->expectException(SassException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);

        $this->createCompiler()->compileString($scss);
    }

    /**
     * @return array
     */
    public static function provideErrors()
    {
        return [
            'unknown namespace' => [
                '@use "sass:math"; .test { a: unknown.div(1, 2); }',
                'There is no module with namespace "unknown".',
            ],
            'unknown function' => [
                '@use "sass:math"; .test { a: math.unknown(1); }',
                'Undefined function.',
            ],
            'unknown variable' => [
                '@use "sass:math"; .test { a: math.$unknown; }',
                'Undefined variable.',
            ],
            'unknown mixin' => [
                '@use "modules/config"; .test { @include config.unknown; }',
                'Undefined mixin.',
            ],
            'built-in variable assignment' => [
                '@use "sass:math"; math.$pi: 3;',
                'Cannot modify built-in variable.',
            ],
            'unknown built-in module' => [
                '@use "sass:unknown";',
                'Unknown built-in module "sass:unknown".',
            ],
            'configured built-in module' => [
                '@use "sass:math" with ($pi: 3);',
                "Built-in modules can't be configured.",
            ],
            'duplicate namespace' => [
                '@use "sass:math"; @use "sass:math";',
                'There\'s already a module with namespace "math".',
            ],
            'use after rules' => [
                '.test { a: b; } @use "sass:math";',
                '@use rules must be written before any other rules.',
            ],
            'forward after rules' => [
                '.test { a: b; } @forward "sass:math";',
                '@forward rules must be written before any other rules.',
            ],
            'nested use' => [
                '.test { @use "sass:math"; }',
                'This at-rule is not allowed here.',
            ],
            'private variable' => [
                '@use "modules/config"; .test { a: config.$-internal; }',
                "Private members can't be accessed from outside their modules.",
            ],
            'private variable without namespace' => [
                '@use "modules/config" as *; .test { a: $-internal; }',
                'Undefined variable',
            ],
            'unknown configured variable' => [
                '@use "modules/config" with ($unknown: 1);',
                'This variable was not declared with !default in the @used module.',
            ],
            'variable configured twice' => [
                '@use "modules/config" with ($primary: 1, $primary: 2);',
                'The same variable may only be configured once.',
            ],
            'module configured after being loaded' => [
                '@use "modules/config"; @use "modules/library" with ($primary: red);',
                'This module was already loaded, so it can\'t be configured using "with".',
            ],
            'missing module' => [
                '@use "modules/missing";',
                "Can't find stylesheet to import.",
            ],
            'module loop' => [
                '@use "modules/loop";',
                'Module loop: this module is already being loaded.',
            ],
            'hidden forwarded member' => [
                '@use "modules/library"; .test { a: library.h-helper(1); }',
                'Undefined function.',
            ],
            'member of a module used by the module' => [
                '@use "modules/library"; .test { a: library.$-internal library.config.$primary; }',
                "Private members can't be accessed from outside their modules.",
            ],
            'conflicting global modules' => [
                '@use "modules/config" as *; @use "modules/loaded" as *; @use "modules/conflict" as *; .test { a: $color; }',
                'This variable is available from multiple global modules.',
            ],
            'load-css with unknown variable' => [
                '@use "sass:meta"; @include meta.load-css("modules/loaded", $with: (unknown: 1));',
                '$unknown was not declared with !default in the @used module.',
            ],
            'apply of a value which is not a mixin' => [
                '@use "sass:meta"; .test { @include meta.apply(1px); }',
                '$mixin: 1px is not a mixin reference.',
            ],
            'unknown mixin value' => [
                '@use "sass:meta"; .test { a: meta.get-mixin("unknown"); }',
                'Mixin not found: "unknown"',
            ],
            'name of a value which is not a calculation' => [
                '@use "sass:meta"; .test { a: meta.calc-name(1px); }',
                '$calc: 1px is not a calculation.',
            ],
            'unknown color space' => [
                '@use "sass:color"; .test { a: color.to-space(red, foo); }',
                'Unknown color space "foo".',
            ],
            'semicolon in the indented syntax' => [
                '@use "modules/invalid-indented";',
                "semicolons aren't allowed in the indented syntax.",
            ],
            'namespace of another stylesheet' => [
                '@use "sass:math"; @import "modules/uses-math-of-importer";',
                'There is no module with namespace "math".',
            ],
        ];
    }

    public function testModuleIsEvaluatedOnce()
    {
        $compiler = $this->createCompiler();
        $calls = 0;

        $compiler->registerFunction('count-call', function () use (&$calls) {
            return ValueConverter::fromPhp(++$calls);
        }, []);

        $css = $compiler->compileString(
            <<<'SCSS'
@use "modules/counted";
@use "modules/counted" as again;
@use "modules/uses-counted";

.test {
  a: counted.$calls again.$calls uses-counted.$calls;
}
SCSS
        )->getCss();

        $this->assertSame(1, $calls);
        $this->assertSame(".test {\n  a: 1 1 1;\n}\n", $css);
    }

    public function testModulesAreLoadedAgainForEachCompilation()
    {
        $compiler = $this->createCompiler();
        $scss = '@use "modules/config" with ($primary: %s); .test { a: config.$primary; }';

        $this->assertStringContainsString('a: red;', $compiler->compileString(sprintf($scss, 'red'))->getCss());
        $this->assertStringContainsString('a: green;', $compiler->compileString(sprintf($scss, 'green'))->getCss());
    }

    public function testIncludedFilesContainTheModules()
    {
        $result = $this->createCompiler()->compileString('@use "modules/library";');

        $files = array_map('basename', $result->getIncludedFiles());

        $this->assertContains('_library.scss', $files);
        $this->assertContains('_config.scss', $files);
        $this->assertContains('_helpers.scss', $files);
    }

    public function testVariablesOfTheCompilerAreNotVisibleInModules()
    {
        $compiler = $this->createCompiler();
        $compiler->addVariables(['primary' => \Shyim\ScssPhp\ValueConverter::parseValue('pink')]);

        $css = $compiler->compileString('@use "modules/config"; .test { a: $primary config.$primary; }')->getCss();

        $this->assertStringContainsString('a: pink blue;', $css);
    }

    public function testCustomImporterIsUsedForModules()
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->addImportPath(function ($url) {
            return $url === 'virtual' ? __DIR__ . '/inputs/modules/_config.scss' : null;
        });

        $css = $compiler->compileString('@use "virtual"; .test { a: virtual.$primary; }')->getCss();

        $this->assertStringContainsString('a: blue;', $css);
    }

    public function testImportOnlyFileIsPreferredForImports()
    {
        $compiler = $this->createCompiler();

        $this->assertStringContainsString(
            'a: import-only;',
            $compiler->compileString('@import "modules/dual"; .test { a: $kind; }')->getCss()
        );
        $this->assertStringContainsString(
            'a: module;',
            $compiler->compileString('@use "modules/dual"; .test { a: dual.$kind; }')->getCss()
        );
    }

    /**
     * @return Compiler
     */
    private function createCompiler()
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->addImportPath(__DIR__ . '/inputs');

        return $compiler;
    }
}
