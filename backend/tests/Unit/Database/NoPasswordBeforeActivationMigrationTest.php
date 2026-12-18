<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Database\Schema;

/** db/migrations/20261218000000_no_password_before_activation.php. */
#[CoversClass(Schema::class)]
final class NoPasswordBeforeActivationMigrationTest extends TestCase
{
    use ScratchDatabases;

    public function testOnlyAccountsNobodyActivatedLoseTheirPassword(): void
    {
        $path = $this->databaseFrom($this->baselineSql());
        $this->execute($path, <<<'SQL'
            INSERT INTO users (email, password_hash, display_name, is_active) VALUES
                ('active@example.test', 'theirs', 'Active', 1),
                ('pending@example.test', 'anybodys', 'Pending', 0);
            SQL);

        Schema::migrate($path);

        $this->assertSame(
            [['email' => 'active@example.test', 'password_hash' => 'theirs'], ['email' => 'pending@example.test', 'password_hash' => '']],
            $this->rows(new PDO('sqlite:' . $path), 'SELECT email, password_hash FROM users ORDER BY email')
        );
    }
}
