<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Data;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\FavoriteSpreadData;
use Tarot\Structure\FavoriteSpread;

/**
 * Favorite-spread storage: per-user listing, idempotent add, what may be added,
 * and scoped remove. On the tables' real shape, with two public spreads (7 and
 * 8) and a personal one for each of the users 1 (number 3) and 2 (number 9).
 */
#[CoversClass(FavoriteSpreadData::class)]
final class FavoriteSpreadDataTest extends TestCase
{
    private FavoriteSpreadData $data;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/db/schema.sql'));
        $pdo->exec("INSERT INTO users (user_id, email, display_name, password_hash) VALUES (1, 'one@example.test', 'One', ''), (2, 'two@example.test', 'Two', '')");
        $pdo->exec("INSERT INTO spreads (spread_id, name, category_id) VALUES (7, 'Seven', 1), (8, 'Eight', 1)");
        $pdo->exec("INSERT INTO user_spreads (user_spread_id, user_id, name) VALUES (3, 1, 'Mine'), (9, 2, 'Theirs')");
        $this->data = new FavoriteSpreadData($pdo);
    }

    public function testAddThenListReturnsTheFavorite(): void
    {
        $this->assertTrue($this->data->add(1, 'public', 7));

        $this->assertSame([['public', 7]], $this->favorites(1));
    }

    public function testAddingOneAgainChangesNothing(): void
    {
        $this->assertTrue($this->data->add(1, 'personal', 3));
        $this->assertTrue($this->data->add(1, 'personal', 3));

        $this->assertSame([['personal', 3]], $this->favorites(1));
    }

    public function testListIsScopedPerUser(): void
    {
        $this->data->add(1, 'public', 7);
        $this->data->add(2, 'public', 7);
        $this->data->add(2, 'personal', 9);

        $this->assertSame([['public', 7]], $this->favorites(1));
        $this->assertSame([['public', 7], ['personal', 9]], $this->favorites(2));
    }

    public function testOnlyAPublicSpreadOrAPersonalOneOfTheirOwnIsAdded(): void
    {
        $this->assertFalse($this->data->add(1, 'public', 3), 'a personal spread\'s number');
        $this->assertFalse($this->data->add(1, 'personal', 7), 'a public spread\'s number');
        $this->assertFalse($this->data->add(1, 'personal', 9), 'someone else\'s');
        $this->assertFalse($this->data->add(1, 'official', 7), 'no such kind');

        $this->assertSame([], $this->favorites(1));
    }

    public function testRemoveMatchesAllThreeKeys(): void
    {
        $this->data->add(1, 'public', 7);
        $this->data->add(1, 'public', 8);
        $this->data->add(1, 'personal', 3);
        $this->data->add(2, 'public', 7);

        $this->data->remove(1, 'public', 7);
        $this->data->remove(1, 'public', 3);

        $this->assertSame([['public', 8], ['personal', 3]], $this->favorites(1));
        $this->assertSame([['public', 7]], $this->favorites(2));
    }

    /** @return list<array{string,int}> */
    private function favorites(int $userId): array
    {
        return array_map(static fn(FavoriteSpread $f): array => [$f->spread_type, $f->spread_id], $this->data->listByUser($userId));
    }
}
