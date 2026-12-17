<?php

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassException;
use Shyim\ScssPhp\Logger\QuietLogger;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\ValueConverter;

final class SassVersionTest extends TestCase
{
    public function testSlashListPrecedenceAndArithmetic(): void
    {
        $compiler = new Compiler();
        $compiler->setSassVersion(SassVersion::V2);
        $result = $compiler->compileString(<<<'SCSS'
            @use "sass:list";
            @use "sass:math";
            $pairs: 1 + 2 4 / 5 6 / 7, 8 / 9;
            $first: list.nth($pairs, 1);
            a {
              pairs: list.length($pairs);
              separator: list.separator($first);
              first: list.nth($first, 1);
              last: list.nth($first, -1);
              bracketed: [a / b / c];
              ratio: (12px / 2);
              width: calc(12px / 2);
              half: math.div(12px, 2);
            }
            SCSS);

        $this->assertSame(<<<'CSS'
            a {
              pairs: 2;
              separator: slash;
              first: 3 4;
              last: 7;
              bracketed: [a / b / c];
              ratio: 12px / 2;
              width: 6px;
              half: 6px;
            }
            CSS, trim($result->getCss()));
    }

    public function testConvertedValueInInterpolationAndMediaQuery(): void
    {
        $compiler = new Compiler();
        $compiler->setSassVersion(SassVersion::V2);
        $compiler->replaceVariables(['ratio' => ValueConverter::parseValue('3/2', $compiler->getSassVersion())]);
        $result = $compiler->compileString('@media (aspect-ratio: 3/2) { a { ratio: #{$ratio}; } }');

        $this->assertStringContainsString('(aspect-ratio: 3 / 2)', $result->getCss());
        $this->assertStringContainsString('ratio: 3 / 2;', $result->getCss());
    }

    public function testGlobalFunctionsFollowTheSelectedVersion(): void
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $source = 'a { channel: red(#fff); }';
        $legacy = $compiler->compileString($source)->getCss();
        $this->assertStringContainsString('channel: 255;', $legacy);

        $compiler->setSassVersion(SassVersion::V2);
        $this->assertStringContainsString('channel: red(#fff);', $compiler->compileString($source)->getCss());
        $compiler->setSassVersion(SassVersion::V1);
        $this->assertSame($legacy, $compiler->compileString($source)->getCss());
    }

    public function testSelectorExtensionUsesTheSelectedVersion(): void
    {
        $compiler = new Compiler();
        $source = '@use "sass:selector"; a { b: selector.extend(":is(.c .d)", ".d", ".e .f"); }';
        $this->assertStringContainsString(':is(.c .d, .c .e .f, .e .c .f)', $compiler->compileString($source)->getCss());

        $compiler->setSassVersion(SassVersion::V2);
        $this->assertStringContainsString(':is(.c :is(.d, .e .f))', $compiler->compileString($source)->getCss());
    }

    public function testStrictUnarySyntaxIsOptIn(): void
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $source = 'a { width: 1px +2px; }';
        $this->assertStringContainsString('width: 3px;', $compiler->compileString($source)->getCss());

        $compiler->setSassVersion(SassVersion::V2);
        $this->expectException(SassException::class);
        $this->expectExceptionMessage('This operation could either be parsed as');
        $compiler->compileString($source);
    }
}
