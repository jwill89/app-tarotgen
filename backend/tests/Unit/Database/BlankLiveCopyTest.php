<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Database;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Database\Schema;

/**
 * scripts/blank-live-copy.sql, which clears the secrets from a copy of the live
 * database before it leaves the host. Each table gets a row with a value of its own
 * in every text column, the file runs as the host runs it, and what is left is read
 * back.
 */
#[CoversClass(Schema::class)]
final class BlankLiveCopyTest extends TestCase
{
    use ScratchDatabases;

    /** A column whose name says it may hold a secret, or an address something is sent to. */
    private const string LOOKS_SECRET = '/token|secret|hash|password|passkey|credential|challenge|webhook|session|email|google|(^|_)(key|code|pem|url)s?(_|$)/';

    /** The columns with such a name that the copy keeps, and why. */
    private const array KEPT = [
        'decks.purchase_url' => 'where the deck is sold, shown to every visitor',
    ];

    public function testWhatSignsSomeoneInOrReachesThemIsClearedAndNothingElse(): void
    {
        $db = new PDO('sqlite:' . $this->filledDatabase());
        $before = $this->stillThere($db);

        $this->blank($db);

        $this->assertSame([
            'contacts.email',
            'plugin_auth_codes.code_challenge',
            'plugin_auth_codes.code_hash',
            'plugin_auth_codes.scope',
            'plugin_draw_keys.code_challenge',
            'plugin_draw_keys.code_hash',
            'plugin_draw_keys.key_hash',
            'plugin_tokens.label',
            'plugin_tokens.scope',
            'plugin_tokens.token_hash',
            'readings.password_hash',
            'sessions.data',
            'sessions.id',
            'user_passkeys.credential_id',
            'user_passkeys.name',
            'user_passkeys.public_key_pem',
            'user_tokens.token_hash',
            'user_tokens.type',
            'users.email',
            'users.google_id',
            'users.password_hash',
        ], array_values(array_diff($before, $this->stillThere($db))));
        $this->assertSame(
            [['email' => 'user-1@example.invalid', 'password_hash' => '', 'google_id' => null]],
            $this->rows($db, 'SELECT email, password_hash, google_id FROM users'),
        );
        // Still a reading with a password, which no password opens.
        $this->assertFalse(password_verify('', (string) $this->rows($db, 'SELECT password_hash FROM readings')[0]['password_hash']));
        $this->assertSame([], $this->rows($db, 'PRAGMA foreign_key_check'));
    }

    public function testNoColumnThatLooksLikeASecretIsLeft(): void
    {
        $db = new PDO('sqlite:' . $this->filledDatabase());

        $this->blank($db);

        $left = array_filter($this->stillThere($db), static fn(string $column): bool => preg_match(self::LOOKS_SECRET, explode('.', $column)[1]) === 1);
        $this->assertSame(
            array_keys(self::KEPT),
            array_values($left),
            'Clear the column in scripts/blank-live-copy.sql, or add it to KEPT with the reason the copy may hold it.',
        );
    }

    /** The file's statements, in one transaction with foreign keys off, as Copy-LiveDatabase runs them. */
    private function blank(PDO $db): void
    {
        $db->exec('PRAGMA foreign_keys = OFF; BEGIN; ' . file_get_contents(dirname(__DIR__, 4) . '/scripts/blank-live-copy.sql') . "\n; COMMIT;");
    }

    /** A migrated database with one more row in each table, its text columns holding their own marker. */
    private function filledDatabase(): string
    {
        $path = $this->emptyDatabase();
        Schema::migrate($path);
        $db = new PDO('sqlite:' . $path);
        // For the columns that take only certain words.
        $db->exec('PRAGMA ignore_check_constraints = ON');

        foreach ($this->tables($db) as $table) {
            $row = [];
            foreach ($this->rows($db, "PRAGMA table_info(\"{$table}\")") as $column) {
                $row[(string) $column['name']] = $this->value($db, $table, (string) $column['name']);
            }
            $db->prepare(sprintf(
                'INSERT OR REPLACE INTO "%s" ("%s") VALUES (%s)',
                $table,
                implode('", "', array_keys($row)),
                implode(', ', array_fill(0, count($row), '?')),
            ))->execute(array_values($row));
        }

        return $path;
    }

    /** What a column of the new row holds: its marker if it takes text, and for a foreign key what the row it names holds. */
    private function value(PDO $db, string $table, string $column): int|string
    {
        foreach ($this->rows($db, "PRAGMA foreign_key_list(\"{$table}\")") as $key) {
            if ($key['from'] === $column) {
                return $this->value($db, (string) $key['table'], (string) $key['to']);
            }
        }
        $type = array_column($this->rows($db, "PRAGMA table_info(\"{$table}\")"), 'type', 'name')[$column];

        return match ($type) {
            'INTEGER', 'REAL' => 1,
            'DATETIME' => '2026-01-01T00:00:00Z',
            'DATE' => '2026-01-01',
            default => "marker {$table}.{$column}",
        };
    }

    /**
     * The columns that still hold their marker, as table.column.
     *
     * @return list<string>
     */
    private function stillThere(PDO $db): array
    {
        $columns = [];
        foreach ($this->tables($db) as $table) {
            foreach ($this->rows($db, "PRAGMA table_info(\"{$table}\")") as ['name' => $column]) {
                if ($this->rows($db, "SELECT 1 FROM \"{$table}\" WHERE \"{$column}\" = 'marker {$table}.{$column}'") !== []) {
                    $columns[] = "{$table}.{$column}";
                }
            }
        }
        sort($columns);

        return $columns;
    }

    /** @return list<string> */
    private function tables(PDO $db): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['name'],
            $this->rows($db, "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' AND name <> 'phinxlog' ORDER BY name"),
        );
    }
}
