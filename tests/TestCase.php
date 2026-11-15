<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests run on in-memory SQLite; give it the MySQL functions the app's queries use.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $pdo = DB::connection()->getPdo();
            $pdo->sqliteCreateFunction('GREATEST', fn (...$args) => max($args));
            $pdo->sqliteCreateFunction('LEAST', fn (...$args) => min($args));
        }
    }
}
