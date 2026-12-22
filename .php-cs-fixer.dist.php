<?php

declare(strict_types=1);

// Run from the root of a Thelia project that has the module in local/modules:
//   php vendor/bin/php-cs-fixer check --config=local/modules/CommerceAgents/.php-cs-fixer.dist.php
// Same rules as thelia/thelia, without its license header, which this module does not carry.

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__)
    ->notPath(['#^Model/(Base|Map)/#'])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setUsingCache(false)
    ->setRiskyAllowed(true)
    ->setRules([
        '@PHP80Migration' => true,
        '@PHP80Migration:risky' => true,
        '@PHP81Migration' => true,
        '@PHP82Migration' => true,
        '@PHP83Migration' => true,
        '@Symfony' => true,
        '@Symfony:risky' => true,
        'yoda_style' => false,
        'declare_strict_types' => true,
    ])
    ->setFinder($finder);
