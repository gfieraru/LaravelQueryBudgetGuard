<?php

declare(strict_types=1);

use QueryBudgetGuard\Budget;

/**
 * Load the shipped config file with the given environment variables set,
 * then restore the environment.
 *
 * @param  array<string, string|null>  $env  null unsets the variable
 * @return array<string, mixed>
 */
function configWith(array $env): array
{
    $backup = [];

    foreach ($env as $key => $value) {
        $backup[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];

        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        } else {
            $_ENV[$key] = $_SERVER[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return require __DIR__.'/../../config/query-budget.php';
    } finally {
        foreach ($backup as $key => [$env, $server, $getenv]) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }

            if ($getenv !== false) {
                putenv("{$key}={$getenv}");
            }
        }
    }
}

it('is on, strict and shows values for local development', function (string $environment): void {
    $config = configWith(['APP_ENV' => $environment, 'APP_DEBUG' => 'true']);

    expect($config['enabled'])->toBeTrue()
        ->and($config['action'])->toBe('exception')
        ->and($config['redact_bindings'])->toBeFalse()
        ->and($config['ui']['enabled'])->toBeTrue();
})->with(['local', 'testing']);

it('is off, quiet and hides values everywhere else', function (string $environment): void {
    // Even with APP_DEBUG on, a shared server must never 500 users or show the UI.
    $config = configWith(['APP_ENV' => $environment, 'APP_DEBUG' => 'true']);

    expect($config['enabled'])->toBeFalse()
        ->and($config['action'])->toBe('log')
        ->and($config['redact_bindings'])->toBeTrue()
        ->and($config['ui']['enabled'])->toBeFalse();
})->with(['staging', 'production', 'qa', 'dev']);

it('treats a missing APP_ENV as production', function (): void {
    $config = configWith(['APP_ENV' => null]);

    expect($config['enabled'])->toBeFalse()
        ->and($config['action'])->toBe('log');
});

it('lets every default be opted into explicitly', function (): void {
    $config = configWith([
        'APP_ENV' => 'staging',
        'QUERY_BUDGET_ENABLED' => 'true',
        'QUERY_BUDGET_ACTION' => 'report',
        'QUERY_BUDGET_REDACT_BINDINGS' => 'false',
    ]);

    expect($config['enabled'])->toBeTrue()
        ->and($config['action'])->toBe('report')
        ->and($config['redact_bindings'])->toBeFalse();
});

it('turns a check off with "null" in .env instead of setting it to 0', function (): void {
    $config = configWith(['QUERY_BUDGET_MAX_QUERIES' => 'null', 'QUERY_BUDGET_SLOW_MS' => 'null', 'QUERY_BUDGET_TABLE_SCANS' => 'false']);
    $budget = Budget::fromArray($config['defaults']);

    expect($budget->maxQueries)->toBeNull()
        ->and($budget->slowQueryMs)->toBeNull()
        ->and($budget->tableScans)->toBeFalse()
        ->and($budget->maxDuplicates)->toBe(0);
});

it('reads numbers from .env', function (): void {
    $budget = Budget::fromArray(configWith(['QUERY_BUDGET_MAX_QUERIES' => '25', 'QUERY_BUDGET_SLOW_MS' => '40'])['defaults']);

    expect($budget->maxQueries)->toBe(25)
        ->and($budget->slowQueryMs)->toBe(40.0);
});
