<?php

namespace Shyim\ScssPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shyim\ScssPhp\Block;
use Shyim\ScssPhp\Cache;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\Exception\SassException;
use Shyim\ScssPhp\Filesystem\InMemoryFilesystem;
use Shyim\ScssPhp\Logger\StreamLogger;
use Shyim\ScssPhp\OutputStyle;
use Shyim\ScssPhp\SassVersion;
use Shyim\ScssPhp\ValueConverter;

final class CacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/scssphp-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testUnknownCacheOptionsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown cache options');
        new Compiler(['cacheDir' => $this->directory, 'unknown' => true]);
    }

    public function testMissingCacheDirectoryIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Compiler(['cacheDir' => $this->directory . '/missing']);
    }

    public static function invalidPrefixes(): iterable
    {
        yield [''];
        yield ['../'];
        yield ['..\\'];
        yield ['stream:'];
        yield ["a\0b"];
    }

    #[DataProvider('invalidPrefixes')]
    public function testInvalidPrefixesAreRejected(string $prefix): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Compiler(['cacheDir' => $this->directory, 'prefix' => $prefix]);
    }

    public function testGeneratedMixinsPreserveLiteralTextAndCaptureNestedVariables(): void
    {
        $source = <<<'SCSS'
            @mixin example($width) {
                --label: "/*shared variables*/";
                /*shared variables*/
                &:hover {
                    $gap: $width + 1px;
                    .inner { padding: $gap; }
                }
            }
            .card { @include example(2px); }
            SCSS;
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $cold = $compiler->compileString($source)->getCss();
        $this->assertSame(2, substr_count($cold, '/*shared variables*/'));
        $this->assertStringContainsString('padding: 3px;', $cold);
        $this->assertSame($cold, $compiler->compileString($source)->getCss());
        $this->assertGreaterThan(0, $compiler->generatedCodeCalls[2]);
    }

    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'path' => ['../other'];
        yield 'short' => [str_repeat('a', 63)];
        yield 'long' => [str_repeat('a', 65)];
        yield 'uppercase' => [str_repeat('A', 64)];
        yield 'non-hex' => [str_repeat('g', 64)];
        yield 'trailing newline' => [str_repeat('a', 64) . "\n"];
    }

    #[DataProvider('invalidKeys')]
    public function testReadsRejectInvalidKeys(string $key): void
    {
        $cache = new Cache(['cacheDir' => $this->directory]);
        $this->expectException(\InvalidArgumentException::class);
        $cache->getTree($key);
    }

    #[DataProvider('invalidKeys')]
    public function testWritesRejectInvalidKeys(string $key): void
    {
        $cache = new Cache(['cacheDir' => $this->directory]);
        $this->expectException(\InvalidArgumentException::class);
        $cache->setTree($key, new Block());
    }

    public function testCacheFilesArePrivateEvenWithAPermissiveUmask(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Requires POSIX permissions.');
        }

        $cache = new Cache(['cacheDir' => $this->directory]);
        $key = $cache->key('entry', 0, false, '');
        $mask = umask(0000);
        try {
            $cache->setTree($key, new Block());
        } finally {
            umask($mask);
        }

        $files = glob($this->directory . '/*');
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        $this->assertInstanceOf(Block::class, $cache->getTree($key));
    }

    public function testSharedWritableDirectoriesAreRejected(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Requires POSIX permissions.');
        }

        chmod($this->directory, 0770);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cache directory');
        new Compiler(['cacheDir' => $this->directory]);
    }

    public function testSharedWritableEntryIsReplacedBeforeReuse(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Requires POSIX permissions.');
        }

        $cache = new Cache(['cacheDir' => $this->directory]);
        $key = $cache->key('entry', 0, false, '');
        $cache->setTree($key, new Block());
        $file = glob($this->directory . '/*.php')[0];
        chmod($file, 0660);
        $this->assertNull($cache->getTree($key));

        $cache->setTree($key, new Block());
        $this->assertInstanceOf(Block::class, $cache->getTree($key));
        $this->assertSame(0600, fileperms($file) & 0777);
    }

    public function testSymbolicLinksAreNotLoadedAsCacheFiles(): void
    {
        if (\PHP_OS_FAMILY === 'Windows' || !\function_exists('symlink')) {
            $this->markTestSkipped('Requires symbolic links.');
        }

        $cache = new Cache(['cacheDir' => $this->directory]);
        $key = $cache->key('entry', 0, false, '');
        $other = $cache->key('other', 0, false, '');
        $cache->setTree($other, new Block());
        $file = $this->directory . '/scssnext_' . $key . '.tree.scsscache.php';
        symlink(glob($this->directory . '/*.php')[0], $file);
        $this->assertNull($cache->getTree($key));

        $cache->setTree($key, new Block());
        $this->assertFalse(is_link($file));
        $this->assertInstanceOf(Block::class, $cache->getTree($key));
    }

    public function testFailedPublicationRemovesTheTemporaryFile(): void
    {
        $cache = new Cache(['cacheDir' => $this->directory]);
        $key = $cache->key('entry', 0, false, '');
        $file = $this->directory . '/scssnext_' . $key . '.tree.scsscache.php';
        mkdir($file, 0700);
        try {
            $cache->setTree($key, new Block());
            $this->assertSame([$file], glob($this->directory . '/*'));
        } finally {
            rmdir($file);
        }
    }

    public function testSameInputReevaluatesCallbacksAndWarnings(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $log = fopen('php://memory', 'w+');
        $compiler->setLogger(new StreamLogger($log));
        $calls = 0;
        $compiler->registerFunction('next-token', static function () use (&$calls) {
            return ValueConverter::fromPhp(++$calls);
        }, []);
        $scss = '@warn "running"; .card { order: next-token(); }';

        $this->assertStringContainsString('order: 1;', $compiler->compileString($scss)->getCss());
        $this->assertStringContainsString('order: 2;', $compiler->compileString($scss)->getCss());
        rewind($log);
        $this->assertSame(2, substr_count(stream_get_contents($log), 'WARNING: running'));

        $files = glob($this->directory . '/*');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.tree.scsscache.php', $files[0]);
    }

    public function testVariablesFormattingAndSourceMapsAreEvaluatedOnEveryBuild(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $compiler->setSourceMap(Compiler::SOURCE_MAP_FILE);
        $compiler->addVariables(['gap' => ValueConverter::parseValue('2px')]);
        $scss = '@function twice($n) { @return $n * 2; } .item { margin: twice($gap); }';
        $first = $compiler->compileString($scss);
        $second = $compiler->compileString($scss);
        $this->assertNotNull($first->getSourceMap());
        $this->assertSame($first->getSourceMap(), $second->getSourceMap());
        $this->assertSame($first->getCss(), $second->getCss());
        $this->assertStringContainsString('margin: 4px;', $second->getCss());
        $this->assertGreaterThan(0, $compiler->generatedCodeCalls[0]);

        $compiler->setSourceMap(Compiler::SOURCE_MAP_NONE);
        $compiler->setOutputStyle(OutputStyle::COMPRESSED);
        $compiler->replaceVariables(['gap' => ValueConverter::parseValue('3px')]);
        $third = $compiler->compileString($scss);
        $this->assertNull($third->getSourceMap());
        $this->assertSame('.item{margin:6px}', $third->getCss());
        $this->assertCount(1, glob($this->directory . '/*'));
    }

    public function testSassVersionsUseSeparateTreesAndGeneratedFunctions(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $compiler->setSilenceDeprecations(['slash-div']);
        $compiler->setFilesystem(new InMemoryFilesystem([
            '/app.scss' => '@use "theme"; .item { width: theme.half(12px); }',
            '/_theme.scss' => '@function half($width) { @return $width / 2; }',
        ]));

        $this->assertSame(SassVersion::V1, $compiler->getSassVersion());
        $legacy = $compiler->compileFile('/app.scss')->getCss();
        $this->assertStringContainsString('width: 6px;', $legacy);

        $compiler->setSassVersion(SassVersion::V2);
        $modern = $compiler->compileFile('/app.scss')->getCss();
        $this->assertStringContainsString('width: 12px / 2;', $modern);
        $this->assertSame($modern, $compiler->compileFile('/app.scss')->getCss());
        $this->assertGreaterThan(0, $compiler->generatedCodeCalls[0]);

        $compiler->setSassVersion(SassVersion::V1);
        $this->assertSame($legacy, $compiler->compileFile('/app.scss')->getCss());
        $this->assertGreaterThan(0, $compiler->generatedCodeCalls[0]);
        $this->assertCount(4, glob($this->directory . '/*.php'));
    }

    public function testVirtualStylesheetsUseCurrentContentsWithAWarmCache(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $entry = '@use "theme"; .item { margin: theme.gap(2); }';
        $compiler->setFilesystem(new InMemoryFilesystem([
            '/app.scss' => $entry,
            '/_theme.scss' => '@function gap($n) { @return 1px * $n; }',
        ]));
        $cold = $compiler->compileFile('/app.scss');
        $this->assertStringContainsString('margin: 2px;', $cold->getCss());
        $this->assertSame($cold->getCss(), $compiler->compileFile('/app.scss')->getCss());
        $this->assertGreaterThan(0, $compiler->generatedCodeCalls[0]);

        $compiler->setFilesystem(new InMemoryFilesystem([
            '/app.scss' => $entry,
            '/_theme.scss' => '@function gap($n) { @return 3px * $n; }',
        ]));
        $this->assertStringContainsString('margin: 6px;', $compiler->compileFile('/app.scss')->getCss());
        $this->assertCount(3, glob($this->directory . '/*.php'));
    }

    public function testChangedPartialWithSameTimestampAndChangedImporter(): void
    {
        $first = $this->directory . '/_first.scss';
        $second = $this->directory . '/_second.scss';
        file_put_contents($first, '$size: 1px;');
        file_put_contents($second, '$size: 3px;');
        $mtime = filemtime($first);
        $input = '@use "theme"; .card { padding: theme.$size; }';
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $path = $first;
        $compiler->addImportPath(static function (string $url) use (&$path) {
            return $url === 'theme' ? $path : null;
        });

        $result = $compiler->compileString($input);
        $this->assertSame([$first], $result->getIncludedFiles());
        $this->assertStringContainsString('padding: 1px;', $result->getCss());

        file_put_contents($first, '$size: 2px;');
        touch($first, $mtime);
        $this->assertStringContainsString('padding: 2px;', $compiler->compileString($input)->getCss());
        $this->assertCount(3, glob($this->directory . '/*.php'));

        $path = $second;
        $result = $compiler->compileString($input);
        $this->assertSame([$second], $result->getIncludedFiles());
        $this->assertStringContainsString('padding: 3px;', $result->getCss());
    }

    public function testDifferentCompilersKeepTheirOwnDirectoriesAndPrefixes(): void
    {
        $other = $this->directory . '/other';
        mkdir($other, 0700);
        try {
            $a = new Compiler(['cacheDir' => $this->directory, 'prefix' => 'first_']);
            $b = new Compiler(['cacheDir' => $other]);
            $b->compileString('a { b: c; }');
            $a->compileString('a { b: c; }');
            $this->assertCount(1, glob($this->directory . '/first_*.php'));
            $this->assertCount(1, glob($other . '/scssnext_*.php'));
        } finally {
            foreach (glob($other . '/*') as $file) {
                unlink($file);
            }
            rmdir($other);
        }
    }

    public function testPhpValuesDoNotShiftTheCacheKeysOfLaterImports(): void
    {
        file_put_contents($this->directory . '/_theme.scss', '.card { padding: $gap; }');
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $compiler->setSilenceDeprecations(['import']);
        $compiler->addImportPath($this->directory);
        $compiler->registerFunction('default-gap', static fn (array $args) => $args[0], ['size:2px']);
        $source = '$gap: default-gap() !default; @import "theme";';

        $this->assertStringContainsString('padding: 2px;', $compiler->compileString($source)->getCss());
        $this->assertStringContainsString('padding: 2px;', $compiler->compileString($source)->getCss());
        $compiler->addVariables(['gap' => ValueConverter::parseValue('4px')]);
        $this->assertStringContainsString('padding: 4px;', $compiler->compileString($source)->getCss());
        $this->assertCount(2, glob($this->directory . '/*.php'));
    }

    public function testCorruptEntriesAreReplacedWithoutEmittingOutput(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $scss = '.item { color: blue; }';
        $expected = $compiler->compileString($scss)->getCss();
        $file = glob($this->directory . '/*.php')[0];
        $original = file_get_contents($file);
        $this->expectOutputString('');
        foreach (['<?php return (', 'truncated', '<?php return false;'] as $invalid) {
            file_put_contents($file, $invalid);
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($file, true);
            }
            $this->assertSame($expected, $compiler->compileString($scss)->getCss());
            $this->assertSame($original, file_get_contents($file));
        }
    }

    public function testErrorsKeepTheirLocationAcrossCompilations(): void
    {
        $compiler = new Compiler(['cacheDir' => $this->directory]);
        $compiler->addImportPath($this->directory);
        file_put_contents($this->directory . '/_broken.scss', 'a { color: $missing; }');
        $messages = [];
        for ($i = 0; $i < 2; ++$i) {
            try {
                $compiler->compileString('@use "broken";');
                $this->fail('Expected an undefined variable error.');
            } catch (SassException $error) {
                $messages[] = $error->getMessage();
            }
        }
        $this->assertStringContainsString('_broken.scss', $messages[0]);
        $this->assertSame($messages[0], $messages[1]);
    }
}
