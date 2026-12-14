<?php

declare(strict_types=1);

namespace Tarot\Tests\Support;

use Closure;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * A connection that can let another request in at the worst moment: after the
 * code under test has read what it decides on, and before it writes. That is
 * the first statement that takes SQLite's write lock: the write itself, or the
 * BEGIN IMMEDIATE around it. From there on no other connection could write.
 */
final class InterleavedPdo extends PDO
{
    private ?Closure $otherRequest = null;

    private string $table = '';

    /**
     * Run $otherRequest once, just before the next write to $table or the next
     * transaction, whichever the code under test reaches first.
     *
     * @param Closure(): void $otherRequest
     */
    public function beforeNextWriteTo(string $table, Closure $otherRequest): void
    {
        $this->table = $table;
        $this->otherRequest = $otherRequest;
    }

    /** Whether the other request has had its turn, so a test can't pass without the race. */
    public function interleaved(): bool
    {
        return $this->otherRequest === null;
    }

    /** @param array<array-key,mixed> $options */
    #[\Override]
    public function prepare(string $query, array $options = []): PDOStatement
    {
        $this->letTheOtherRequestIn($query);

        // Connections throw on an error (PDO::ERRMODE_EXCEPTION), so this is the statement.
        $statement = parent::prepare($query, $options);

        return $statement === false ? throw new RuntimeException("Not prepared: {$query}") : $statement;
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        $this->letTheOtherRequestIn($statement);

        return parent::exec($statement);
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->letTheOtherRequestIn('BEGIN');

        return parent::beginTransaction();
    }

    private function letTheOtherRequestIn(string $sql): void
    {
        $write = '/^\s*(?:BEGIN\b|(?:INSERT(?:\s+OR\s+\w+)?\s+INTO|UPDATE|DELETE\s+FROM)\s+' . preg_quote($this->table, '/') . '\b)/i';
        if ($this->otherRequest === null || $this->inTransaction() || preg_match($write, $sql) !== 1) {
            return;
        }

        $otherRequest = $this->otherRequest;
        $this->otherRequest = null;
        $otherRequest();
    }
}
