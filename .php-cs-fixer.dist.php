<?php

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = (new Finder())
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__DIR__ . '/bin/scss', __FILE__]);

return (new Config())
    ->setFinder($finder)
    ->setRules([
        '@PSR12' => true,
        // Keep implicit public visibility on existing class constants.
        'modifier_keywords' => ['elements' => ['method', 'property']],
    ]);
