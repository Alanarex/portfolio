<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = (string) $app['config']->get('database.default');
        $driver = (string) $app['config']->get("database.connections.{$connection}.driver");
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if (! self::isTestDatabase($driver, $database)) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests against the "%s" database on the "%s" driver: tests wipe the database. '
                .'Run them on the host (SQLite in memory) or point DB_DATABASE at a database whose name contains "test".',
                $database,
                $driver,
            ));
        }

        return $app;
    }

    /**
     * Tests use RefreshDatabase and flush the cache, so they must never reach a real database.
     */
    public static function isTestDatabase(string $driver, string $database): bool
    {
        if ($driver === 'sqlite' && $database === ':memory:') {
            return true;
        }

        return preg_match('/(^|[_\-.\/])test(ing|s)?([_\-.]|$)/i', $database) === 1;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutVite();
    }
}
