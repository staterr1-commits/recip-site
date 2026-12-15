<?php

namespace Tests\Concerns;

use App\Support\Search\RecipeSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RefreshDatabase that also works for MariaDB full-text search.
 *
 * SQLite (the default, phpunit.xml): exactly RefreshDatabase, one rolled-back
 * transaction per test.
 * MariaDB/MySQL: a FULLTEXT index only sees committed rows, so the tests run
 * without a wrapping transaction and every table is emptied before each test.
 * To protect real data this mode refuses any database whose name does not
 * contain "test".
 */
trait ResetsDatabase
{
    use RefreshDatabase {
        RefreshDatabase::connectionsToTransact as transactedConnections;
    }

    /**
     * Runs before RefreshDatabase migrates (and so empties) the database.
     */
    protected function beforeRefreshingDatabase()
    {
        $this->onServerDatabase();
    }

    protected function connectionsToTransact()
    {
        return $this->onServerDatabase() ? [] : $this->transactedConnections();
    }

    protected function setUpResetsDatabase(): void
    {
        RecipeSearch::forgetIndexCheck();

        if (! $this->onServerDatabase()) {
            return;
        }

        Schema::disableForeignKeyConstraints();
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
        Schema::enableForeignKeyConstraints();
    }

    private function onServerDatabase(): bool
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }
        if (! str_contains((string) $connection->getDatabaseName(), 'test')) {
            throw new \RuntimeException('Refusing to run tests on database "'.$connection->getDatabaseName().'": its name must contain "test".');
        }

        return true;
    }
}
