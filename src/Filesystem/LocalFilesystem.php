<?php

namespace Shyim\ScssPhp\Filesystem;

use Shyim\ScssPhp\Exception\InvalidStylesheetPathException;
use Shyim\ScssPhp\Util\Path;

final readonly class LocalFilesystem implements FilesystemInterface
{
    private ?string $root;

    /** Without a root, paths are native filenames, as in the default compiler. */
    public function __construct(?string $root = null)
    {
        if ($root === null) {
            $this->root = null;
            return;
        }

        $directory = realpath($root);
        if ($root === '' || $directory === false || !is_dir($directory)) {
            throw new \InvalidArgumentException('Expected an existing stylesheet directory: ' . $root);
        }

        $this->root = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /** @internal */
    public function usesNativePaths(): bool
    {
        return $this->root === null;
    }

    public function resolve(string $path): ?SourceFile
    {
        $filename = $path;
        if ($this->root !== null) {
            $path = Path::logical($path);
            $filename = $this->root . substr($path, 1);
        }

        if (!is_file($filename)) {
            return null;
        }

        $real = realpath($filename);
        if ($this->root !== null && ($real === false || !str_starts_with($real, $this->root))) {
            throw new InvalidStylesheetPathException('Stylesheet outside the configured root: ' . $path);
        }

        $id = $real !== false ? $real : $filename;

        return new SourceFile($path, $id, static function () use ($id, $path): string {
            $contents = @file_get_contents($id);
            if ($contents === false) {
                throw new \RuntimeException('Could not read stylesheet: ' . $path);
            }

            return $contents;
        });
    }
}
