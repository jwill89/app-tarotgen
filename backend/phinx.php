<?php

declare(strict_types=1);

use Phinx\Db\Adapter\AdapterFactory;
use Tarot\Config\Paths;
use Tarot\Database\MigrationAdapter;
use Tarot\Database\Schema;

// Phinx opens a connection of its own, which this gives the app's trusted_schema=OFF.
AdapterFactory::instance()->registerAdapter('sqlite', MigrationAdapter::class);

/*
 * Phinx, which owns the schema: `composer migrate` / `composer migrate:status`
 * here, `php vendor/bin/phinx migrate` as the site's account on the host.
 *
 * It opens the database the app opens, Paths::database(), so TAROT_DATA_DIR
 * picks the same file for the site, the CLI scripts and the migrations.
 * `mode=rw` opens it read-write but never creates it, as Connection does: a
 * mis-set TAROT_DATA_DIR fails here rather than migrating a new empty file while
 * the live database stays behind. A new database starts as an empty file.
 */
return [
    'paths' => [
        'migrations' => __DIR__ . '/db/migrations',
    ],
    'environments' => [
        'default_migration_table' => Schema::LOG_TABLE,
        'default_environment' => 'app',
        'app' => [
            'adapter' => 'sqlite',
            'name' => Paths::database(),
            // The name is the whole file name; Phinx would otherwise add .sqlite3.
            'suffix' => '',
            'mode' => 'rw',
        ],
    ],
    'version_order' => 'creation',
];
