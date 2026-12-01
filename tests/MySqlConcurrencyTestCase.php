<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class MySqlConcurrencyTestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = parent::createApplication();

        $environment = $app->environment();
        $connection = (string) $app->make('config')->get('database.default');
        $driver = (string) $app->make('config')->get("database.connections.{$connection}.driver");
        $host = (string) $app->make('config')->get("database.connections.{$connection}.host");
        $database = (string) $app->make('config')->get("database.connections.{$connection}.database");

        if (
            $environment !== 'testing'
            || $driver !== 'mysql'
            || $host !== 'mysql-concurrency'
            || $database !== 'qader_concurrency_test'
        ) {
            throw new RuntimeException(sprintf(
                'Unsafe MySQL concurrency test configuration blocked: environment=%s, connection=%s, driver=%s, host=%s, database=%s.',
                $environment,
                $connection,
                $driver,
                $host,
                $database,
            ));
        }

        return $app;
    }
}
