<?php

declare(strict_types=1);

/*
 * Composer loads this file on every request. It only registers the Pest
 * expectations when running on the CLI with Pest installed, so it costs
 * nothing in production. See QueryBudgetGuard\Testing\PestExpectations.
 */

if (PHP_SAPI === 'cli' && class_exists(Pest\Expectation::class)) {
    QueryBudgetGuard\Testing\PestExpectations::register();
}
