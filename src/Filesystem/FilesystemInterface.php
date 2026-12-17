<?php

namespace Shyim\ScssPhp\Filesystem;

interface FilesystemInterface
{
    /**
     * Look up one exact path. Return null only for a missing file.
     * Storage errors must propagate so they cannot silently select another layer.
     */
    public function resolve(string $path): ?SourceFile;
}
