<?php

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\CompilerException;
use Shyim\ScssPhp\Filesystem\FilesystemInterface;
use Shyim\ScssPhp\Filesystem\InMemoryFilesystem;
use Shyim\ScssPhp\Filesystem\LayeredFilesystem;
use Shyim\ScssPhp\Filesystem\LocalFilesystem;
use Shyim\ScssPhp\Filesystem\SourceFile;
use Shyim\ScssPhp\Logger\QuietLogger;

final class FilesystemTest extends TestCase
{
    private function compiler(FilesystemInterface $filesystem): Compiler
    {
        $compiler = new Compiler();
        $compiler->setLogger(new QuietLogger());
        $compiler->setFilesystem($filesystem);

        return $compiler;
    }

    public function testNestedImportsSearchTheWholeStack(): void
    {
        $compiler = $this->compiler(new LayeredFilesystem([
            new InMemoryFilesystem(['/styles/_colors.scss' => '$accent: red;']),
            new InMemoryFilesystem([
                '/styles/main.scss' => '@use "components";',
                '/styles/components/_index.scss' => '@forward "button";',
                '/styles/components/_button.scss' => '@use "../colors"; .btn { color: colors.$accent; }',
                '/styles/_colors.scss' => '$accent: blue;',
            ]),
        ]));

        $result = $compiler->compileFile('styles/./main.scss');
        $this->assertStringContainsString('color: red;', $result->getCss());
        $this->assertSame([
            '/styles/components/_index.scss',
            '/styles/components/_button.scss',
            '/styles/_colors.scss',
        ], $result->getIncludedFiles());
    }

    public function testLogicalLoadPathsAndAbsoluteUrls(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/shared/_base.scss' => '$base: 2px;',
            '/vendor/_scale.scss' => '@use "/shared/base"; $size: base.$base * 3;',
        ]));
        $compiler->setImportPaths(['/empty', '/vendor']);
        $result = $compiler->compileString('@use "scale"; .card { margin: scale.$size; }');
        $this->assertStringContainsString('margin: 6px;', $result->getCss());
        $this->assertSame(['/vendor/_scale.scss', '/shared/_base.scss'], $result->getIncludedFiles());
    }

    public function testPlainCssAllowsBlockCommentAfterFinalValue(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/vendor.css' => '.calendar{left:0/*rtl:end:ignore*/}',
        ]));

        $result = $compiler->compileString('@use "vendor";', '/app.scss');

        $this->assertSame(".calendar {\n  left: 0;\n}\n", $result->getCss());
    }

    public function testImportOnlyFilesAndPlainCss(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/_theme.import.scss' => '.legacy { a: b; }',
            '/_theme.scss' => '.module { a: b; }',
        ]));
        $result = $compiler->compileString('@use "theme"; @import "theme"; @import "print.css";', '/app.scss');
        $this->assertSame(['/_theme.scss', '/_theme.import.scss'], $result->getIncludedFiles());
        $this->assertStringContainsString('@import "print.css";', $result->getCss());
    }

    public function testLoadCssUsesCallingStylesheetDirectory(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/lib/_theme.scss' => '@use "sass:meta"; @mixin load { @include meta.load-css("local"); }',
            '/lib/_local.scss' => '.local { color: blue; }',
        ]));
        $result = $compiler->compileString('@use "lib/theme"; @include theme.load;', '/app.scss');
        $this->assertStringContainsString('color: blue;', $result->getCss());
        $this->assertSame(['/lib/_theme.scss', '/lib/_local.scss'], $result->getIncludedFiles());
    }

    public function testOriginalContentsInSourceMaps(): void
    {
        $sass = ".card\n  color: blue\n";
        $entry = '@use "card"; .parent { margin: 1px; }';
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/app.scss' => 'not the supplied string',
            '/_card.sass' => $sass,
        ]));
        $compiler->setSourceMap(Compiler::SOURCE_MAP_FILE);
        $compiler->setSourceMapOptions(['outputSourceFiles' => true]);
        $result = $compiler->compileString($entry, '/app.scss');
        $map = json_decode($result->getSourceMap(), true, flags: JSON_THROW_ON_ERROR);
        $sources = array_combine($map['sources'], $map['sourcesContent']);
        $this->assertSame($entry, $sources['app.scss']);
        $this->assertSame($sass, $sources['_card.sass']);
    }

    public function testAliasesReadOnceAndLookupsExpireBetweenBuilds(): void
    {
        $filesystem = new class () implements FilesystemInterface {
            public array $lookups = [];
            public int $reads = 0;
            public string $color = 'blue';

            public function resolve(string $path): ?SourceFile
            {
                $this->lookups[$path] = ($this->lookups[$path] ?? 0) + 1;
                if ($path !== '/_theme.scss' && $path !== '/alias.scss') {
                    return null;
                }

                return new SourceFile($path, 'object:theme', function () {
                    ++$this->reads;

                    return '.theme { color: ' . $this->color . '; }';
                });
            }
        };
        $compiler = $this->compiler($filesystem);
        $compiler->setSourceMap(Compiler::SOURCE_MAP_FILE);
        $compiler->setSourceMapOptions(['outputSourceFiles' => true]);
        $compiler->addImportPath(static fn ($url) => $url === 'other' ? '/alias.scss' : null);
        $input = '@use "theme"; @use "./theme" as second; @use "other";';
        $result = $compiler->compileString($input, '/main.scss');
        $this->assertSame(1, substr_count($result->getCss(), '.theme'));
        $this->assertSame(['/_theme.scss'], $result->getIncludedFiles());
        $this->assertSame(1, $filesystem->reads);
        $this->assertSame(1, max($filesystem->lookups));
        $this->assertSame(1, $filesystem->lookups['/_theme.sass']);

        $filesystem->color = 'red';
        $this->assertStringContainsString('color: red;', $compiler->compileString($input, '/main.scss')->getCss());
        $this->assertSame(2, $filesystem->reads);
        $this->assertSame(2, $filesystem->lookups['/_theme.sass']);
    }

    public function testAmbiguityAcrossLayersDoesNotReadEitherCandidate(): void
    {
        $compiler = $this->compiler(new LayeredFilesystem([
            new class () implements FilesystemInterface {
                public function resolve(string $path): ?SourceFile
                {
                    return $path === '/_a.scss'
                        ? new SourceFile($path, 'a', static fn () => throw new \LogicException('Unexpected read'))
                        : null;
                }
            },
            new InMemoryFilesystem(['/a.sass' => '']),
        ]));
        $this->expectException(CompilerException::class);
        $this->expectExceptionMessage("It's not clear which file to import");
        $compiler->compileString('@use "a";', '/app.scss');
    }

    public function testEntryPointParticipatesInLoopDetection(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([
            '/main.scss' => '@use "lib";',
            '/lib/_index.scss' => '@import "../main";',
        ]));
        $this->expectException(CompilerException::class);
        $this->expectExceptionMessage('already being loaded');
        $compiler->compileFile('/main.scss');
    }

    public function testStorageErrorsDoNotFallBack(): void
    {
        $compiler = $this->compiler(new LayeredFilesystem([
            new class () implements FilesystemInterface {
                public function resolve(string $path): ?SourceFile
                {
                    throw new \RuntimeException('Storage unavailable');
                }
            },
            new InMemoryFilesystem(['/main.scss' => '']),
        ]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Storage unavailable');
        $compiler->compileFile('/main.scss');
    }

    public function testVirtualImporterCannotImplicitlyReadLocalFiles(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([]));
        $compiler->addImportPath(static fn () => __DIR__ . '/inputs/variables.scss');
        $this->expectException(CompilerException::class);
        $this->expectExceptionMessage('Could not read the stylesheet');
        $compiler->compileString('@use "local";');
    }

    public function testMissingVirtualEntryDoesNotReadAnExistingHostFile(): void
    {
        $compiler = $this->compiler(new InMemoryFilesystem([]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not read stylesheet');
        $compiler->compileFile(__DIR__ . '/inputs/variables.scss');
    }

    public function testRootedLocalPathsCannotTraverseAboveRoot(): void
    {
        $filesystem = new LocalFilesystem(__DIR__ . '/inputs');
        $this->expectException(\InvalidArgumentException::class);
        $filesystem->resolve('/../FilesystemTest.php');
    }

    public function testLocalFilesCanBeOverlaidWithoutExposingPhysicalPaths(): void
    {
        $compiler = $this->compiler(new LayeredFilesystem([
            new InMemoryFilesystem(['/main.scss' => '@import "variables";']),
            new LocalFilesystem(__DIR__ . '/inputs'),
        ]));
        $result = $compiler->compileFile('/main.scss');
        $this->assertSame(['/variables.scss'], $result->getIncludedFiles());
        $this->assertNotEmpty($result->getCss());
    }

    public function testBootstrapFromMemoryMatchesLocalCss(): void
    {
        $root = dirname(__DIR__) . '/vendor/twbs/bootstrap/scss';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'scss') {
                $files[substr($file->getPathname(), strlen($root))] = file_get_contents($file->getPathname());
            }
        }

        $local = $this->compiler(new LocalFilesystem())->compileFile($root . '/bootstrap.scss');
        $memory = $this->compiler(new InMemoryFilesystem($files))->compileFile('/bootstrap.scss');
        $this->assertSame($local->getCss(), $memory->getCss());
        $this->assertCount(count($local->getIncludedFiles()), $memory->getIncludedFiles());
    }
}
