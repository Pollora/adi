<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

/*
 * ARCH-07: the preset of the harness, plus what only this package needs.
 *
 * The AI Client is part of WordPress 7.0, with its own scoped dependencies: a
 * site must not install a second copy. The package is required for development
 * only, so that the unit tests and static analysis know its classes.
 */
$configuration = require __DIR__.'/vendor/pollora/harness/presets/composer-dependency-analyser.php';

/*
 * The assertions of Adi::fake() are only called from tests, where PHPUnit is.
 */
$configuration->ignoreErrorsOnPackageAndPath('phpunit/phpunit', __DIR__.'/src/Testing', [ErrorType::DEV_DEPENDENCY_IN_PROD]);

/*
 * Action Scheduler is optional and has no autoloader: it is used only when the
 * site has loaded it.
 */
return $configuration
    ->ignoreErrorsOnPackage('wordpress/php-ai-client', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreUnknownClasses(['ActionScheduler']);
