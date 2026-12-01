<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$rules = include __DIR__ . '/.php-cs-fixer.rules.php';

$finder = Finder::create()
    ->in(
        [
            __DIR__ . '/bin',
            __DIR__ . '/etc',
            __DIR__ . '/resources',
            __DIR__ . '/src',
            __DIR__ . '/tests',
            __DIR__ . '/windwalker/console',
        ]
    )
    ->exclude(
        [
            'tmp',
            'cache',
        ]
    )
    ->name('*.php')
    ->notName(
        [
            '*.blade.php',
            '*.edge.php',
        ]
    );

return (new Config())
    ->setRiskyAllowed(true)
    ->setRules($rules)
    ->setIndent('    ')
    ->setLineEnding("\n")
    ->setFinder($finder);
