<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\TestCase as AppTestCase;

final class TestDatabaseGuardTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function databases(): iterable
    {
        yield 'sqlite in memory' => ['sqlite', ':memory:', true];
        yield 'ci postgres' => ['pgsql', 'portfolio_test', true];
        yield 'testing suffix' => ['pgsql', 'portfolio_testing', true];
        yield 'test prefix' => ['pgsql', 'test_portfolio', true];
        yield 'dev postgres' => ['pgsql', 'portfolio', false];
        yield 'sqlite file' => ['sqlite', '/var/www/html/database/database.sqlite', false];
        yield 'word containing test' => ['pgsql', 'latest', false];
        yield 'empty name' => ['pgsql', '', false];
    }

    #[DataProvider('databases')]
    public function test_only_test_databases_are_allowed(string $driver, string $database, bool $allowed): void
    {
        self::assertSame($allowed, AppTestCase::isTestDatabase($driver, $database));
    }
}
