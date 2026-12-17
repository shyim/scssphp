<?php

namespace Shyim\ScssPhp\Compiler;

use Shyim\ScssPhp\Filesystem\FilesystemInterface;
use Shyim\ScssPhp\Filesystem\LocalFilesystem;
use Shyim\ScssPhp\Filesystem\SourceFile;
use Shyim\ScssPhp\Util\Path;

/**
 * Resolves Sass filenames against one filesystem for a single compilation.
 *
 * @internal
 */
final class StylesheetResolver
{
    /** @var array<string, SourceFile|null> */
    private array $files = [];

    public readonly bool $nativePaths;

    public function __construct(private readonly FilesystemInterface $filesystem)
    {
        $this->nativePaths = $filesystem instanceof LocalFilesystem && $filesystem->usesNativePaths();
    }

    public function reset(): void
    {
        $this->files = [];
    }

    public function resolve(string $path): ?SourceFile
    {
        if (!$this->nativePaths) {
            $path = Path::logical($path);
        }

        if (!array_key_exists($path, $this->files)) {
            $this->files[$path] = $this->filesystem->resolve($path);
        }

        return $this->files[$path];
    }

    /**
     * Return all matches at the winning priority so the caller can report ambiguities.
     *
     * @return list<SourceFile>
     */
    public function candidates(string $url, string $directory, bool $import): array
    {
        $path = Path::join($directory, $url);
        if (!$this->nativePaths) {
            $path = Path::logical($path);
        }

        if (str_ends_with($url, '.sass') || str_ends_with($url, '.scss')) {
            if ($import) {
                $files = $this->pair(substr($path, 0, -5) . '.import' . substr($path, -5));
                if ($files) {
                    return $files;
                }
            }

            return $this->pair($path);
        }

        $files = $this->withExtensions($path, $import);
        if ($files) {
            return $files;
        }

        // Object stores do not require directory entries.
        return $this->withExtensions($path . '/index', $import);
    }

    /** @return list<SourceFile> */
    private function withExtensions(string $path, bool $import): array
    {
        if ($import) {
            $files = array_merge($this->pair($path . '.import.sass'), $this->pair($path . '.import.scss'));
            if ($files) {
                return $files;
            }
        }

        $files = array_merge($this->pair($path . '.sass'), $this->pair($path . '.scss'));

        return $files ?: $this->pair($path . '.css');
    }

    /** @return list<SourceFile> */
    private function pair(string $path): array
    {
        $files = [];
        $partial = $this->resolve(Path::join(dirname($path), '_' . basename($path)));
        if ($partial !== null) {
            $files[] = $partial;
        }

        $file = $this->resolve($path);
        if ($file !== null) {
            $files[] = $file;
        }

        return $files;
    }
}
