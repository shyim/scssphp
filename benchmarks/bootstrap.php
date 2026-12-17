<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use ScssPhp\ScssPhp as Upstream;
use Shyim\ScssPhp as Local;

require __DIR__ . '/vendor/autoload.php';

$opcache = function_exists('opcache_get_status') && opcache_get_status(false);
$directory = __DIR__ . '/vendor/twbs/bootstrap/scss';
$source = file_get_contents($directory . '/bootstrap.scss');
$cache = realpath(sys_get_temp_dir()) . '/scssphp-bench-' . bin2hex(random_bytes(8));
mkdir($cache, 0700);
$entry = $cache . '/bootstrap.scss';

$measure = static function (string $mode) use ($entry, $directory, $cache): array {
    gc_collect_cycles();
    clearstatcache();
    if ($mode === 'upstream') {
        $compiler = new Upstream\Compiler();
        $compiler->setLogger(new Upstream\Logger\QuietLogger());
        $compiler->setOutputStyle(Upstream\OutputStyle::EXPANDED);
    } else {
        $options = $mode === 'uncached' ? [] : ['cacheDir' => $cache];
        $compiler = new Local\Compiler($options);
        $compiler->setLogger(new Local\Logger\QuietLogger());
        $compiler->setOutputStyle(Local\OutputStyle::EXPANDED);
    }
    $compiler->setImportPaths([$directory]);

    $start = hrtime(true);
    $css = $compiler->compileFile($entry)->getCss();
    $ms = (hrtime(true) - $start) / 1e6;

    foreach (['.container', '.btn-primary', '.modal', '.d-none'] as $selector) {
        if (!str_contains($css, $selector)) {
            throw new RuntimeException("$mode did not produce $selector");
        }
    }
    if ($mode === 'cached' && !$compiler->generatedCodeCalls[0]) {
        throw new RuntimeException('Expected a rebuild using generated PHP functions.');
    }

    return [$ms, $css];
};

try {
    // Populate the PHP code cache before warming up each configuration.
    file_put_contents($entry, $source);
    $measure('populate');
    $times = [];
    $order = ['uncached', 'upstream', 'cached'];
    for ($round = 0; $round <= 11; ++$round) {
        // Change the entry cache key without changing the CSS or Bootstrap partials.
        file_put_contents($entry, $source . "\n// Build $round\n");
        foreach ($order as $mode) {
            [$ms, $css[$mode]] = $measure($mode);
            if ($round > 0) {
                $times[$mode][] = $ms;
            }
        }
        if ($css['uncached'] !== $css['cached']) {
            throw new RuntimeException('Caching changed the CSS.');
        }
        $order[] = array_shift($order);
    }

    $trees = glob($cache . '/*.tree.scsscache.php');
    if ($opcache && !array_filter($trees, 'opcache_is_script_cached')) {
        throw new RuntimeException('OPcache did not cache the generated PHP files.');
    }

    printf(
        "PHP %s, OPcache %s, Bootstrap %s, upstream %s\n",
        PHP_VERSION,
        $opcache ? 'on' : 'off',
        InstalledVersions::getPrettyVersion('twbs/bootstrap'),
        InstalledVersions::getPrettyVersion('scssphp/scssphp')
    );
    foreach ($times as $mode => $samples) {
        sort($samples);
        $median = $samples[intdiv(count($samples), 2)];
        printf(
            "%s: %.2f ms median (%.2f–%.2f ms), %d CSS bytes\n",
            $mode,
            $median,
            min($samples),
            max($samples),
            strlen($css[$mode])
        );
    }
} finally {
    foreach (glob($cache . '/*') as $file) {
        unlink($file);
    }
    rmdir($cache);
}
