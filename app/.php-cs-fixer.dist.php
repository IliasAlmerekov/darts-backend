<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$finder = (new Finder())
    ->in([
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/migrations',
    ]);

return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS' => true,
        '@Symfony' => true,
        '@PHP8x4Migration' => true,
        'declare_strict_types' => true,
        'blank_line_after_opening_tag' => false,
        'no_superfluous_phpdoc_tags' => false,
        'global_namespace_import' => false,
    ])
    ->setFinder($finder);
