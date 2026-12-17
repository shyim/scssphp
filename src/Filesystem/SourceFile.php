<?php

namespace Shyim\ScssPhp\Filesystem;

final readonly class SourceFile
{
    /**
     * @param string $path Logical filename for relative imports, diagnostics and source maps.
     * @param string $canonicalId Stable identity shared by aliases of the same stylesheet.
     * @param \Closure(): string $reader Reads the original bytes on demand.
     */
    public function __construct(
        public string $path,
        public string $canonicalId,
        private \Closure $reader,
    ) {
    }

    public function read(): string
    {
        return ($this->reader)();
    }
}
