<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Routes\Internal\AccountController;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Data\FavoriteDeckData;
use Tarot\Data\FavoriteSpreadData;
use Tarot\Data\SpreadData;
use Tarot\Data\UserSpreadData;
use Tarot\Repository\FavoriteDeckRepository;
use Tarot\Repository\FavoriteSpreadRepository;

/**
 * Favorite spreads and decks: adding (idempotent), listing and removing, each
 * scoped to the signed-in user, and what is refused.
 */
#[CoversClass(AccountController::class)]
#[CoversClass(FavoriteSpreadRepository::class)]
#[CoversClass(FavoriteSpreadData::class)]
#[CoversClass(FavoriteDeckRepository::class)]
#[CoversClass(FavoriteDeckData::class)]
final class AccountFavoritesTest extends HttpTestCase
{
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = $this->createUser('reader@example.test')->user_id;
    }

    public function testFavoriteSpreadsAreListedInTheOrderTheyWereAdded(): void
    {
        $public = $this->publicSpread();
        $personal = $this->personalSpread($this->userId);
        $this->signInAs($this->userId);

        $added = $this->assertJsonResponse(201, $this->post('/account/favorites', ['spread_type' => 'public', 'spread_id' => $public]));
        $this->assertDocumented('post', '/account/favorites', 201, $added);
        $this->assertSame(['success' => true], $added);
        $this->assertJsonResponse(201, $this->post('/account/favorites', ['spread_type' => 'personal', 'spread_id' => (string) $personal]));
        // Adding one again changes nothing.
        $this->assertJsonResponse(201, $this->post('/account/favorites', ['spread_type' => 'public', 'spread_id' => $public]));

        $list = $this->assertJsonResponse(200, $this->get('/account/favorites'));

        $this->assertDocumented('get', '/account/favorites', 200, $list);
        $this->assertSame([['spread_type' => 'public', 'spread_id' => $public], ['spread_type' => 'personal', 'spread_id' => $personal]], $list);
    }

    public function testASpreadThatIsGoneOrSomeoneElsesCannotBeAFavorite(): void
    {
        $theirs = $this->personalSpread($this->createUser('other@example.test')->user_id);
        $this->signInAs($this->userId);

        foreach ([['public', 999], ['personal', 999], ['personal', $theirs]] as [$type, $id]) {
            $response = $this->post('/account/favorites', ['spread_type' => $type, 'spread_id' => $id]);

            $this->assertDocumentedProblem('post', '/account/favorites', 422, $response);
            $this->assertSame(['body.spread_id' => 'Invalid spread type or ID.'], $this->problemErrors($response));
        }

        $this->assertSame(0, $this->rowCount('user_favorite_spreads'));
    }

    public function testASpreadTypeThatIsNotTextIsRefused(): void
    {
        $this->signInAs($this->userId);

        $response = $this->post('/account/favorites', ['spread_type' => ['public'], 'spread_id' => $this->publicSpread()]);

        $this->assertDocumentedProblem('post', '/account/favorites', 422, $response);
        $this->assertSame(['body.spread_type' => 'Invalid spread type or ID.'], $this->problemErrors($response));
    }

    /**
     * @return iterable<string,array{string,mixed}>
     */
    public static function invalidFavorites(): iterable
    {
        yield 'an unknown type' => ['official', 3];
        yield 'id zero' => ['public', 0];
        yield 'a negative id' => ['personal', -2];
        yield 'a non-numeric id' => ['public', 'three'];
    }

    #[DataProvider('invalidFavorites')]
    public function testAnInvalidFavoriteSpreadIsRefused(string $type, mixed $id): void
    {
        $this->signInAs($this->userId);
        $invalid = 'Invalid spread type or ID.';

        $this->assertSame($invalid, $this->assertProblem(422, $this->post('/account/favorites', ['spread_type' => $type, 'spread_id' => $id])));
        $this->assertSame($invalid, $this->assertProblem(422, $this->request('DELETE', "/account/favorites/{$type}/{$this->pathId($id)}")));
        $this->assertSame(0, $this->rowCount('user_favorite_spreads'));
    }

    public function testRemovingAFavoriteSpreadLeavesEveryoneElsesAlone(): void
    {
        $other = $this->createUser('other@example.test');
        $favorites = $this->service(FavoriteSpreadRepository::class);
        $public = $this->publicSpread();
        $personal = $this->personalSpread($this->userId);
        $this->assertSame($public, $personal, 'the two kinds number their spreads apart');
        $favorites->add($this->userId, 'public', $public);
        $favorites->add($this->userId, 'personal', $personal);
        $favorites->add($other->user_id, 'public', $public);
        $this->signInAs($this->userId);

        $response = $this->request('DELETE', "/account/favorites/public/{$public}");

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(
            [['user_id' => $this->userId, 'spread_type' => 'personal'], ['user_id' => $other->user_id, 'spread_type' => 'public']],
            $this->rows('SELECT user_id, spread_type FROM user_favorite_spreads ORDER BY user_id, spread_type')
        );
        // Removing one that isn't there is not an error: the end state is what was asked for.
        $this->assertSame(204, $this->request('DELETE', "/account/favorites/public/{$public}")->getStatusCode());
        $this->assertSame([['spread_type' => 'personal', 'spread_id' => $personal]], $this->assertJsonResponse(200, $this->get('/account/favorites')));
    }

    public function testFavoriteDecksCanBeAddedListedAndRemoved(): void
    {
        $first = $this->deck('First Deck');
        $second = $this->deck('Second Deck');
        $other = $this->createUser('other@example.test');
        $this->service(FavoriteDeckRepository::class)->add($other->user_id, $first);
        $this->signInAs($this->userId);

        $added = $this->assertJsonResponse(201, $this->post('/account/favorite-decks', ['deck_id' => $second]));
        $this->assertDocumented('post', '/account/favorite-decks', 201, $added);
        $this->assertSame(['success' => true], $added);
        $this->assertJsonResponse(201, $this->post('/account/favorite-decks', ['deck_id' => $first]));
        $this->assertJsonResponse(201, $this->post('/account/favorite-decks', ['deck_id' => $second]));
        $list = $this->assertJsonResponse(200, $this->get('/account/favorite-decks'));
        $this->assertDocumented('get', '/account/favorite-decks', 200, $list);
        // Deck ids, in the order they were added.
        $this->assertSame([$second, $first], $list);

        $this->assertSame(204, $this->request('DELETE', "/account/favorite-decks/{$first}")->getStatusCode());

        $this->assertSame([$second], $this->assertJsonResponse(200, $this->get('/account/favorite-decks')));
        $this->assertSame(
            [['user_id' => $this->userId, 'deck_id' => $second], ['user_id' => $other->user_id, 'deck_id' => $first]],
            $this->rows('SELECT user_id, deck_id FROM user_favorite_decks ORDER BY user_id')
        );
    }

    public function testAnInvalidFavoriteDeckIsRefused(): void
    {
        $this->signInAs($this->userId);
        $invalid = 'Invalid deck ID.';

        $this->assertSame($invalid, $this->assertProblem(422, $this->post('/account/favorite-decks', [])));
        $this->assertSame($invalid, $this->assertProblem(422, $this->post('/account/favorite-decks', ['deck_id' => 0])));
        $this->assertSame($invalid, $this->assertProblem(422, $this->request('DELETE', '/account/favorite-decks/0')));
    }

    public function testADeckThatDoesNotExistCannotBeFavorited(): void
    {
        $this->signInAs($this->userId);

        $response = $this->post('/account/favorite-decks', ['deck_id' => 999]);

        $this->assertSame('Invalid deck ID.', $this->assertProblem(422, $response));
        $this->assertSame(0, $this->rowCount('user_favorite_decks'));
    }

    public function testAPendingDeckIsRefusedLikeOneThatDoesNotExist(): void
    {
        $pending = $this->deck('Submitted Deck', approved: false);
        $this->signInAs($this->userId);

        $refused = $this->post('/account/favorite-decks', ['deck_id' => $pending]);
        $unknown = $this->post('/account/favorite-decks', ['deck_id' => $pending + 1]);

        $this->assertSame('Invalid deck ID.', $this->assertProblem(422, $refused));
        $this->assertSame((string) $unknown->getBody(), (string) $refused->getBody());
        $this->assertSame(0, $this->rowCount('user_favorite_decks'));
    }

    private function deck(string $name, bool $approved = true): int
    {
        $system = $this->service(DeckSystemData::class)->store(['name' => "{$name} System", 'short_name' => 'S']);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => $name, 'deck_system_id' => $system->deck_system_id, 'approved' => $approved]);
        $this->assertNotNull($deck);
        return $deck->deck_id;
    }

    private function pathId(mixed $id): string
    {
        return is_int($id) || is_string($id) ? (string) $id : '';
    }

    private function publicSpread(): int
    {
        return $this->service(SpreadData::class)->store(['name' => 'Three Card', 'positions' => [['order' => 1]]])->spread_id;
    }

    private function personalSpread(int $ownerId): int
    {
        $spread = $this->service(UserSpreadData::class)->store($ownerId, ['name' => 'Mine', 'positions' => [['order' => 1]]]);
        $this->assertNotNull($spread);

        return $spread->user_spread_id;
    }
}
