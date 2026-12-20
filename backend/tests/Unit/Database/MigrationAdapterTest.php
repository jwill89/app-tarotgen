<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use Phinx\Config\Config;
use Phinx\Db\Adapter\AdapterWrapper;
use Phinx\Db\Adapter\SQLiteAdapter;
use Phinx\Migration\Manager\Environment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Database\MigrationAdapter;

/** The connection `phinx migrate` opens, from phinx.php as Phinx reads it. */
#[CoversClass(MigrationAdapter::class)]
final class MigrationAdapterTest extends TestCase
{
    use ScratchDatabases;

    public function testMigrationsRunWithAnUntrustedSchemaAndForeignKeysOff(): void
    {
        $options = Config::fromPhp(dirname(__DIR__, 3) . '/phinx.php')->getEnvironment('app');
        $this->assertNotNull($options);
        $adapter = new Environment('app', ['name' => $this->emptyDatabase()] + $options)->getAdapter();
        while ($adapter instanceof AdapterWrapper) {
            $adapter = $adapter->getAdapter();
        }
        $this->assertInstanceOf(SQLiteAdapter::class, $adapter);
        $adapter->connect();

        $db = $adapter->getConnection();
        $this->assertSame([['trusted_schema' => 0]], $this->rows($db, 'PRAGMA trusted_schema'));
        // A table rebuild drops a table others reference, which would delete their rows.
        $this->assertSame([['foreign_keys' => 0]], $this->rows($db, 'PRAGMA foreign_keys'));

        unset($db);
        $adapter->disconnect();
    }
}
