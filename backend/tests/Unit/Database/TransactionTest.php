<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Database\Transaction;

/**
 * Several statements as one change, with a second connection to the same file
 * looking on.
 */
#[CoversClass(Transaction::class)]
final class TransactionTest extends TestCase
{
    use ScratchDatabases;

    private PDO $here;

    private PDO $elsewhere;

    protected function setUp(): void
    {
        $path = $this->databaseFrom('PRAGMA journal_mode = WAL; CREATE TABLE notes (body TEXT NOT NULL)');
        $this->here = new PDO("sqlite:{$path}");
        $this->elsewhere = new PDO("sqlite:{$path}");
        $this->elsewhere->exec('PRAGMA busy_timeout = 0');
    }

    protected function tearDown(): void
    {
        // Windows can't delete a database file that is still open.
        unset($this->here, $this->elsewhere);
    }

    public function testTheWorksResultComesBackAndItsWritesLandTogether(): void
    {
        $written = new Transaction($this->here)->run(function (): int {
            $this->here->exec("INSERT INTO notes VALUES ('one')");
            $this->assertSame([], $this->notes($this->elsewhere), 'nothing shows until all of it is done');
            $this->here->exec("INSERT INTO notes VALUES ('two')");

            return count($this->notes($this->here));
        });

        $this->assertSame(2, $written);
        $this->assertSame(['one', 'two'], $this->notes($this->elsewhere));
    }

    public function testNobodyElseCanWriteBetweenWhatItReadsAndWhatItWrites(): void
    {
        $refusal = new Transaction($this->here)->run(function (): string {
            $this->notes($this->here);

            try {
                $this->elsewhere->exec("INSERT INTO notes VALUES ('in between')");
            } catch (PDOException $e) {
                return $e->getMessage();
            }

            return 'It went in.';
        });

        $this->assertStringContainsString('database is locked', $refusal);
    }

    public function testAFailureUndoesWhatCameBeforeItAndIsThrownOn(): void
    {
        try {
            new Transaction($this->here)->run(function (): void {
                $this->here->exec("INSERT INTO notes VALUES ('one')");
                $this->here->exec('INSERT INTO notes VALUES (NULL)');
            });
            $this->fail('The failure was swallowed.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('NOT NULL constraint failed', $e->getMessage());
        }

        $this->assertFalse($this->here->inTransaction());
        $this->assertSame([], $this->notes($this->here));
    }

    public function testWorkInsideAnotherTransactionIsUndoneWithIt(): void
    {
        $transaction = new Transaction($this->here);

        try {
            $transaction->run(function () use ($transaction): void {
                $transaction->run(fn() => $this->here->exec("INSERT INTO notes VALUES ('inner')"));
                $this->assertTrue($this->here->inTransaction(), 'the inner one leaves the commit to the outer');
                $this->here->exec('INSERT INTO notes VALUES (NULL)');
            });
        } catch (PDOException) {
            // The outer work failed, after the inner was done.
        }

        $this->assertFalse($this->here->inTransaction());
        $this->assertSame([], $this->notes($this->elsewhere));
    }

    /** SQLite ends the transaction itself on some errors; the rollback then has nothing to do. */
    public function testAnErrorThatAlreadyEndedTheTransactionIsTheOneReported(): void
    {
        $this->here->exec("CREATE TRIGGER ends_it BEFORE INSERT ON notes BEGIN SELECT RAISE(ROLLBACK, 'disk error'); END");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageIsOrContains('disk error');
        new Transaction($this->here)->run(fn() => $this->here->exec("INSERT INTO notes VALUES ('one')"));
    }

    /** @return list<mixed> */
    private function notes(PDO $db): array
    {
        return array_column($this->rows($db, 'SELECT body FROM notes ORDER BY rowid'), 'body');
    }
}
