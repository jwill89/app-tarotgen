<?php

namespace Tarot\Database;

use Closure;
use PDO;
use Throwable;

/**
 * Runs several statements as one change: all of it lands, or none of it.
 *
 * It opens with BEGIN IMMEDIATE, which takes SQLite's write lock before the
 * work reads anything, so a check made inside still holds when the write that
 * depends on it runs. (PDO's own beginTransaction() takes the lock only at the
 * first write: what was read before that may have changed, and SQLite then
 * refuses the write at once, without waiting out busy_timeout.)
 */
final readonly class Transaction
{
    public function __construct(private PDO $db) {}

    /**
     * Run $work and commit, or roll back and rethrow what it threw. Work that
     * is already inside a transaction joins it, so the outer one decides.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }

        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->commit();
        } catch (Throwable $e) {
            // Some errors (a full disk among them) end the transaction themselves.
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $result;
    }
}
