<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

/**
 * Resets MongoDB between tests.
 *
 * RefreshDatabase wraps each test in a transaction, but MongoDB cannot nest the
 * transactions the application opens itself. Instead, migrate once per run and
 * empty every collection before each test.
 */
trait RefreshMongoDatabase
{
    private static bool $mongoMigrated = false;

    public function setUpRefreshMongoDatabase(): void
    {
        if (! self::$mongoMigrated) {
            $this->artisan('migrate:fresh');
            self::$mongoMigrated = true;
        }

        $database = DB::connection('mongodb')->getDatabase();

        foreach ($database->listCollectionNames() as $collection) {
            if ($collection !== 'migrations') {
                $database->selectCollection($collection)->deleteMany([]);
            }
        }
    }
}
