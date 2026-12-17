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

namespace Shyim\ScssPhp;

use Composer\InstalledVersions;
use Shyim\ScssPhp\CodeCache\Runtime;
use Shyim\ScssPhp\CodeCache\TreeDumper;

/**
 * Each PHP file constructs a fresh syntax tree with compiled functions and mixins.
 *
 * @author Cedric Morin <cedric@yterium.com>
 *
 * @internal
 */
final readonly class Cache
{
    private const TYPE_MASK = 0170000;
    private const DIRECTORY = 0040000;
    private const REGULAR_FILE = 0100000;

    private string $directory;
    private string $prefix;
    private string $version;

    /** @param array{cacheDir: string, prefix?: string} $options */
    public function __construct(array $options)
    {
        $unsupported = array_diff_key($options, ['cacheDir' => true, 'prefix' => true]);
        if ($unsupported) {
            throw new \InvalidArgumentException('Unknown cache options: ' . implode(', ', array_keys($unsupported)));
        }

        $directory = $options['cacheDir'] ?? '';
        $path = $directory === '' ? false : realpath($directory);
        $prefix = $options['prefix'] ?? 'scssnext_';

        if ($path === false || !is_dir($path) || !is_writable($path)) {
            throw new \InvalidArgumentException('Expected an existing writable cache directory: ' . $directory);
        }
        if (!self::isTrustedPath($path, self::DIRECTORY)) {
            throw new \InvalidArgumentException('Use an application-owned cache directory without group or other write permissions.');
        }
        if ($prefix === '' || strpbrk($prefix, "/\\:\0") !== false) {
            throw new \InvalidArgumentException('Expected a non-empty cache filename prefix without path separators or colons.');
        }

        $this->directory = $path;
        $this->prefix = $prefix;
        $version = TreeDumper::FORMAT . ':' . Runtime::signature();
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('shyim/scssphp')) {
            $version .= ':' . InstalledVersions::getPrettyVersion('shyim/scssphp')
                . '@' . InstalledVersions::getReference('shyim/scssphp');
        }
        $this->version = $version;
    }

    public function key(
        string $name,
        int $index,
        bool $cssOnly,
        string $source,
        SassVersion $sassVersion = SassVersion::V1
    ): string {
        // Source spans in the tree refer to the position of this file in the compilation.
        return hash('sha256', implode("\0", [$this->version, $sassVersion->value, $index, (int) $cssOnly, $name, hash('sha256', $source)]));
    }

    private function filename(string $key): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new \InvalidArgumentException('Invalid cache key.');
        }

        return $this->directory . DIRECTORY_SEPARATOR . $this->prefix . $key . '.tree.scsscache.php';
    }

    private static function isTrustedPath(string $path, int $type): bool
    {
        // lstat checks the entry itself so symbolic links cannot redirect a cache read.
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & self::TYPE_MASK) !== $type) {
            return false;
        }

        if (\PHP_OS_FAMILY === 'Windows') {
            // Access is controlled by the directory's ACL.
            return true;
        }

        return ($stat['mode'] & 0022) === 0
            && (!\function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid());
    }

    public function getTree(string $key): ?Block
    {
        $file = $this->filename($key);
        if (!self::isTrustedPath($file, self::REGULAR_FILE)) {
            return null;
        }

        // A truncated file without a PHP opening tag must not leak into the response.
        ob_start();
        try {
            $tree = @include $file;
        } catch (\Throwable $e) {
            return null;
        } finally {
            ob_end_clean();
        }

        return $tree instanceof Block ? $tree : null;
    }

    public function setTree(string $key, Block $tree): void
    {
        $file = $this->filename($key);
        try {
            $code = (new TreeDumper())->dump($tree);
        } catch (\UnexpectedValueException $e) {
            return;
        }

        // tempnam creates a private file, but may fall back to the system temp directory.
        $temporary = @tempnam($this->directory, 'scss-');
        if ($temporary === false) {
            return;
        }

        // Publish only complete entries by renaming within the same directory.
        if (
            \dirname($temporary) !== $this->directory
            || (\PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600))
            || @file_put_contents($temporary, $code) !== \strlen($code)
            || !@rename($temporary, $file)
        ) {
            @unlink($temporary);

            return;
        }

        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}
