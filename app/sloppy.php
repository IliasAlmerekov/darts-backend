<?php

declare(strict_types=1);

// AI-debt, duplication, swallowed-exception, and suppression checks over app/src.
// Rules already owned by PHPMD, PHPStan/shipmonk, Rector, Deptrac, or PHPArkitect
// are disabled below to avoid overlapping gates and baselines.
return [
    'enabled' => true,
    'framework' => 'none',
    'paths' => ['src'],
    'baseline' => 'sloppy-baseline.json',
    'fail_on' => 'low',
    'rules' => [
        // Owned by PHPMD codesize rules (CyclomaticComplexity, NPathComplexity,
        // ExcessiveMethodLength, ExcessiveClassComplexity, ExcessiveParameterList).
        'SL101' => ['enabled' => false],
        'SL102' => ['enabled' => false],
        'SL113' => ['enabled' => false],

        // Owned by PHPStan + shipmonk/dead-code-detector + Rector.
        'SL105' => ['enabled' => false],
        'SL106' => ['enabled' => false],

        // Contradict docs/architecture.md and app/phparkitect.php, which require
        // every Service and Repository to have an *Interface.
        'SL301' => ['enabled' => false],
        'SL303' => ['enabled' => false],
    ],
];
