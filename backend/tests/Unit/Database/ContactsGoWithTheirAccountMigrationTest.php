<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Database\Schema;

/** db/migrations/20261224000000_contacts_go_with_their_account.php. */
#[CoversClass(Schema::class)]
final class ContactsGoWithTheirAccountMigrationTest extends TestCase
{
    use ScratchDatabases;

    /** The last migration before it. */
    private const int BEFORE = 20261218000000;

    public function testMessagesAreKeptAsTheyWereAndNowGoWithTheirAccount(): void
    {
        $path = $this->emptyDatabase();
        Schema::migrate($path, self::BEFORE);
        $this->execute($path, <<<'SQL'
            INSERT INTO users (user_id, email, password_hash, display_name, is_active) VALUES
                (1, 'leaving@example.test', 'x', 'Leaving', 1), (2, 'staying@example.test', 'x', 'Staying', 1);
            INSERT INTO contacts (contact_id, user_id, name, email, message, is_read, submitted_at) VALUES
                (3, 1, 'Leaving', 'leaving@example.test', 'From an account', 1, '2026-11-07T09:18:09Z'),
                (5, NULL, 'Visitor', 'visitor@example.test', 'From a visitor', 0, '2026-11-08T09:18:09Z'),
                (6, 2, 'Staying', 'staying@example.test', 'From another', 0, '2026-11-09T09:18:09Z'),
                (9, NULL, 'Visitor', 'visitor@example.test', 'Deleted since', 0, '2026-11-09T09:18:09Z');
            DELETE FROM contacts WHERE contact_id = 9;
            SQL);
        $before = $this->snapshot($path);

        Schema::migrate($path);

        // The rows and the id sequence are as they were; only the definition differs.
        $after = $this->snapshot($path);
        $this->assertSame($before['contacts'], $after['contacts']);
        $sequence = static fn(array $snapshot): array => array_column($snapshot['sqlite_sequence'], 'seq', 'name');
        $this->assertSame(9, $sequence($after)['contacts']);
        $this->assertEquals($sequence($before), $sequence($after));

        $db = new PDO('sqlite:' . $path);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('DELETE FROM users WHERE user_id = 1');
        $this->assertSame([['contact_id' => 5], ['contact_id' => 6]], $this->rows($db, 'SELECT contact_id FROM contacts ORDER BY contact_id'));
    }
}
