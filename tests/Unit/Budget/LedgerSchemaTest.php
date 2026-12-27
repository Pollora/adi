<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;

require_once __DIR__.'/../../Fixtures/wpdb.php';

beforeEach(function (): void {
    Monkey\setUp();
    defined('ABSPATH') || define('ABSPATH', __DIR__.'/../../Fixtures/wordpress/');
});

afterEach(function (): void {
    Monkey\tearDown();
});

it('creates both tables once, in InnoDB', function (): void {
    $version = false;
    $created = [];
    Functions\when('get_option')->alias(function () use (&$version): mixed {
        return $version;
    });
    Functions\when('update_option')->alias(function (string $name, string $value) use (&$version): void {
        $version = $value;
    });
    Functions\when('dbDelta')->alias(function (string $statement) use (&$created): void {
        $created[] = $statement;
    });

    $schema = new LedgerSchema(new wpdb);
    $schema->install();
    $schema->install();

    expect($created)->toHaveCount(2)
        ->and($created[0])->toContain('CREATE TABLE wp_adi_budgets', 'ENGINE=InnoDB')
        ->and($created[1])->toContain('CREATE TABLE wp_adi_ledger', 'ENGINE=InnoDB');
});

it('records nothing when the tables were not created', function (): void {
    $recorded = false;
    Functions\when('get_option')->justReturn(false);
    Functions\when('dbDelta')->justReturn([]);
    Functions\when('update_option')->alias(function () use (&$recorded): void {
        $recorded = true;
    });
    $database = new wpdb;
    $database->tablesMissing = true;

    expect(fn () => (new LedgerSchema($database))->install())->toThrow(BudgetLedgerException::class, 'wp_adi_budgets')
        ->and($recorded)->toBeFalse();
});
