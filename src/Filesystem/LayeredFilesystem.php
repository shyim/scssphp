<?php

namespace Shyim\ScssPhp\Filesystem;

use Shyim\ScssPhp\Util\Path;

final readonly class LayeredFilesystem implements FilesystemInterface
{
    /** @param list<FilesystemInterface> $layers Highest priority first. */
    public function __construct(private array $layers)
    {
    }

    public function resolve(string $path): ?SourceFile
    {
        $path = Path::logical($path);
        foreach ($this->layers as $index => $layer) {
            $file = $layer->resolve($path);
            if ($file !== null) {
                // Independent layers may use the same identifiers for different files.
                return new SourceFile($file->path, $index . ':' . $file->canonicalId, $file->read(...));
            }
        }

        return null;
    }
}
