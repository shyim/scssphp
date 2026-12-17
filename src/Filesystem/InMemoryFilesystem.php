<?php

namespace Shyim\ScssPhp\Filesystem;

use Shyim\ScssPhp\Util\Path;

final class InMemoryFilesystem implements FilesystemInterface
{
    /** @var array<string, string> */
    private array $files = [];

    /** @param array<string, string> $files Logical path to stylesheet contents. */
    public function __construct(array $files)
    {
        foreach ($files as $path => $contents) {
            $this->files[Path::logical($path)] = $contents;
        }
    }

    public function resolve(string $path): ?SourceFile
    {
        $path = Path::logical($path);
        $contents = $this->files[$path] ?? null;

        return $contents === null ? null : new SourceFile($path, 'memory:' . $path, static fn () => $contents);
    }
}
