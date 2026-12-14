<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\ReadingData;
use Tarot\Tests\Support\InterleavedPdo;
use Tarot\Utility\DbSessionHandler;

/**
 * A change that reads before it writes, on a database file another request
 * writes to in between. A read still open when the write starts would hold it
 * to the older snapshot, and SQLite then answers "database is locked" at once,
 * whatever the busy_timeout.
 */
#[CoversClass(ReadingData::class)]
#[CoversClass(DbSessionHandler::class)]
final class BusyDatabaseTest extends TestCase
{
    use ScratchDatabases;

    private InterleavedPdo $here;

    private PDO $elsewhere;

    protected function setUp(): void
    {
        $path = $this->databaseFrom($this->schemaSql());
        $this->execute($path, 'PRAGMA journal_mode = WAL');
        $this->execute($path, "INSERT INTO users (user_id, email, password_hash, display_name) VALUES (1, 'reader@example.test', '', 'Reader')");
        $this->execute($path, "INSERT INTO readings (reading_id, reading_info, user_id) VALUES ('mine000001', '{}', 1)");
        $this->here = new InterleavedPdo("sqlite:{$path}");
        $this->elsewhere = new PDO("sqlite:{$path}");
    }

    protected function tearDown(): void
    {
        unset($this->here, $this->elsewhere);
    }

    public function testAReadingsDetailsAreSavedWhileAnotherRequestWrites(): void
    {
        $this->writeElsewhereBefore('readings');

        $saved = new ReadingData($this->here)->updateMeta('mine000001', 1, ['reading_name' => 'Renamed', 'tags' => ['love']]);

        $this->assertTrue($this->here->interleaved());
        $this->assertSame('Renamed', $saved?->reading_name);
        $this->assertSame([['tag' => 'love']], $this->rows($this->elsewhere, 'SELECT tag FROM reading_tags'));
    }

    public function testEndingAUsersSessionsWorksWhileAnotherRequestWrites(): void
    {
        $sessions = new DbSessionHandler($this->here);
        $this->storeSession('ended-already', time() - 60);
        $this->storeSession('laptop', time() + 3600);
        $this->storeSession('phone', time() + 3600);
        $this->storeSession('this-browser', time() + 3600);
        $this->writeElsewhereBefore('sessions');

        // The expired one goes too, but nobody was signed in with it.
        $this->assertSame(2, $sessions->destroyForUser(1, 'this-browser'));

        $this->assertTrue($this->here->interleaved());
        $this->assertSame([['id' => hash('sha256', 'this-browser')]], $this->rows($this->elsewhere, 'SELECT id FROM sessions'));
    }

    public function testASessionsExpiryMovesOnWhileAnotherRequestWrites(): void
    {
        $soon = time() + 60;
        $this->storeSession('this-browser', $soon);
        $this->writeElsewhereBefore('sessions');

        $this->assertTrue(new DbSessionHandler($this->here)->updateTimestamp('this-browser', ''));

        $this->assertTrue($this->here->interleaved());
        $this->assertGreaterThan($soon, $this->rows($this->elsewhere, 'SELECT expires FROM sessions')[0]['expires']);
    }

    private function writeElsewhereBefore(string $table): void
    {
        $this->here->beforeNextWriteTo($table, function (): void {
            $this->elsewhere->exec("INSERT INTO contacts (name, email, message) VALUES ('Reader', 'reader@example.test', 'Hello')");
        });
    }

    private function storeSession(string $id, int $expires): void
    {
        $this->elsewhere->prepare('INSERT INTO sessions (id, data, expires, user_id) VALUES (?, ?, ?, 1)')->execute([hash('sha256', $id), '', $expires]);
    }
}
