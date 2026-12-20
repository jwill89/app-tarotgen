<?php

namespace Tarot\Database;

use PDO;
use Phinx\Db\Adapter\SQLiteAdapter;

/**
 * Phinx's SQLite adapter, which opens its own connection, with the setting
 * Connection gives the app's: a database file someone else has changed can't make
 * its views, triggers and CHECKs run a function that reaches outside it while it is
 * being migrated. Foreign keys stay off, as a table rebuild needs. phinx.php
 * registers it.
 */
final class MigrationAdapter extends SQLiteAdapter
{
    #[\Override]
    protected function createPdoConnection(
        string $dsn,
        ?string $username = null,
        #[\SensitiveParameter]
        ?string $password = null,
        array $options = [],
    ): PDO {
        $db = parent::createPdoConnection($dsn, $username, $password, $options);
        $db->exec('PRAGMA trusted_schema = OFF');

        return $db;
    }
}
