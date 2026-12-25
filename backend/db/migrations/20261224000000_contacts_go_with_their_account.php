<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Migration\IrreversibleMigrationException;

/**
 * Deletes a contact message with the account that sent it: contacts.user_id goes
 * from ON DELETE SET NULL to ON DELETE CASCADE, as the account's readings and
 * spreads have it. A guest's message, which names no account, is untouched.
 *
 * SQLite can't change a foreign key in place, so the table is rebuilt by its
 * documented procedure, with its rows, its indexes and its AUTOINCREMENT sequence
 * (a deleted id is still never reused). It refuses, changing nothing, when the
 * connection has foreign keys on; Phinx's has them off. It ends with
 * PRAGMA foreign_key_check.
 */
final class ContactsGoWithTheirAccount extends AbstractMigration
{
    public function up(): void
    {
        if ((int) $this->value('PRAGMA foreign_keys') !== 0) {
            throw new RuntimeException('Foreign keys are on, so dropping a table to rebuild it would delete the rows that reference it. Nothing was changed.');
        }

        $this->execute(<<<'SQL'
            CREATE TABLE "new_contacts" (
                contact_id   INTEGER  PRIMARY KEY AUTOINCREMENT,
                user_id      INTEGER  DEFAULT NULL,
                name         TEXT     NOT NULL,
                email        TEXT     NOT NULL,
                message      TEXT     NOT NULL,
                is_read      INTEGER  NOT NULL DEFAULT 0,
                submitted_at DATETIME NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))
                             CHECK (submitted_at IS strftime('%Y-%m-%dT%H:%M:%SZ', submitted_at)),
                FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
            )
            SQL);
        $this->execute(
            'INSERT INTO new_contacts (contact_id, user_id, name, email, message, is_read, submitted_at)
             SELECT contact_id, user_id, name, email, message, is_read, submitted_at FROM contacts'
        );

        $before = (int) $this->value('SELECT COUNT(*) FROM contacts');
        $after = (int) $this->value('SELECT COUNT(*) FROM new_contacts');
        if ($before !== $after) {
            throw new RuntimeException("Rebuilding contacts copied {$after} of its {$before} rows; nothing was changed.");
        }

        // The copy started its sequence at the highest id copied; the old one may
        // be higher, from rows deleted since.
        $this->execute("DELETE FROM sqlite_sequence WHERE name = 'new_contacts'");
        $this->execute("INSERT INTO sqlite_sequence (name, seq) SELECT 'new_contacts', seq FROM sqlite_sequence WHERE name = 'contacts'");
        $this->execute('DROP TABLE contacts');
        $this->execute('ALTER TABLE new_contacts RENAME TO contacts');
        $this->execute('CREATE INDEX idx_contacts_is_read ON contacts (is_read)');
        $this->execute('CREATE INDEX idx_contacts_user ON contacts (user_id)');

        $broken = $this->fetchAll('PRAGMA foreign_key_check');
        if ($broken !== []) {
            throw new RuntimeException(sprintf('The rebuilt table leaves %d broken foreign key(s); nothing was changed.', count($broken)));
        }
    }

    /** Going back would keep the messages of accounts deleted from then on; those deleted by now are only in a backup. */
    public function down(): never
    {
        throw new IrreversibleMigrationException('Messages deleted with their account are not put back; restore a backup instead.');
    }

    private function value(string $sql): mixed
    {
        $row = $this->fetchRow($sql);

        return is_array($row) ? reset($row) : null;
    }
}
