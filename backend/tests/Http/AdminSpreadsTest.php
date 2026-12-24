<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\CoversTrait;
use Routes\Internal\AdminSpreadController;
use Tarot\Data\FavoriteSpreadData;
use Tarot\Data\NormalizesPositions;
use Tarot\Data\PendingSpreadData;
use Tarot\Data\SpreadData;
use Tarot\Data\UserSpreadData;
use Tarot\Repository\PendingSpreadRepository;
use Tarot\Repository\SpreadRepository;
use Tarot\Service\SpreadInput;
use Tarot\Structure\PendingSpread;
use Tarot\Structure\Spread;

/**
 * The public spreads as an admin manages them, each in one library category,
 * and the queue of visitor submissions: approving one publishes it (in the
 * category chosen, or the first), rejecting one drops it.
 */
#[CoversClass(AdminSpreadController::class)]
#[CoversClass(SpreadRepository::class)]
#[CoversClass(SpreadData::class)]
#[CoversClass(FavoriteSpreadData::class)]
#[CoversClass(SpreadInput::class)]
#[CoversClass(PendingSpreadRepository::class)]
#[CoversClass(PendingSpreadData::class)]
#[CoversTrait(NormalizesPositions::class)]
final class AdminSpreadsTest extends HttpTestCase
{
    private const array POSITION = ['order' => 1, 'title' => 'Past', 'x' => 25, 'y' => 50, 'rotation' => 0];

    protected function setUp(): void
    {
        parent::setUp();

        $this->signInAs($this->createUser('admin@example.test', admin: true)->user_id);
    }

    public function testACreatedSpreadIsPublicWithItsPositionsCleanedUp(): void
    {
        $response = $this->post('/admin/spreads', [
            'name' => 'Three Card',
            'description' => 'Past, present, future',
            'positions' => [
                ['order' => 1, 'title' => ' Past ', 'x' => 0, 'y' => 50, 'rotation' => -90, 'description' => ' What led here '],
                ['order' => 2, 'title' => 'Present', 'x' => 50, 'y' => 100, 'rotation' => 450, 'description' => ''],
            ],
        ]);

        $spread = $this->assertJsonResponse(201, $response);
        $this->assertDocumented('post', '/admin/spreads', 201, $spread);
        $this->assertSame(2, $spread['card_count']);
        $this->assertSame([
            ['order' => 1, 'title' => 'Past', 'x' => 0, 'y' => 50, 'rotation' => 270, 'description' => 'What led here'],
            ['order' => 2, 'title' => 'Present', 'x' => 50, 'y' => 100, 'rotation' => 90],
        ], $spread['positions']);
        // Named into no category, so in the first: General.
        $this->assertSame(1, $spread['category_id']);

        $list = $this->assertJsonResponse(200, $this->get('/admin/spreads'));
        $this->assertDocumented('get', '/admin/spreads', 200, $list);
        $this->assertSame(['Three Card'], array_column($list, 'name'));
        $this->assertSame(['Three Card'], array_column($this->assertJsonResponse(200, $this->get('/spreads')), 'name'));
    }

    public function testAPositionPastALimitOrNotAnObjectIsRefusedNotMovedOrDropped(): void
    {
        $spread = $this->spread('Three Card', 3);
        $cases = [
            'body.positions[0].x' => [['order' => 1, 'title' => 'Past', 'x' => -10]],
            'body.positions[1].y' => [['order' => 1, 'title' => 'Past'], ['order' => 2, 'title' => 'Present', 'y' => 150]],
            'body.positions[1]'   => [['order' => 1, 'title' => 'Past'], 'not a position'],
        ];

        foreach ($cases as $location => $positions) {
            $created = $this->post('/admin/spreads', ['name' => 'Odd', 'positions' => $positions]);
            $this->assertDocumentedProblem('post', '/admin/spreads', 422, $created);
            $this->assertSame([$location], array_keys($this->problemErrors($created)), $location);

            $updated = $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['positions' => $positions]);
            $this->assertDocumentedProblem('put', '/admin/spreads/{spread_id}', 422, $updated);
        }

        $this->assertSame([['name' => 'Three Card', 'card_count' => 3]], $this->rows('SELECT name, card_count FROM spreads'));
    }

    public function testOneSpreadIsReadForTheEditorWithoutACache(): void
    {
        $this->spread('Celtic Cross', 10);
        $spread = $this->spread('Three Card', 3);

        $response = $this->get("/admin/spreads/{$spread->spread_id}");

        $read = $this->assertJsonResponse(200, $response);
        $this->assertDocumented('get', '/admin/spreads/{spread_id}', 200, $read);
        $this->assertSame(['Three Card', 3, 1, 'General'], [$read['name'], $read['card_count'], $read['category_id'], $read['category_name']]);
        // The public GET /spreads/{id} is cached for five minutes; an editor must see the last save.
        $this->assertSame('', $response->getHeaderLine('Cache-Control'));
    }

    public function testReadingASpreadThatIsGoneIsNotFound(): void
    {
        $notFound = 'Spread not found';

        $this->assertSame($notFound, $this->assertProblem(404, $this->get('/admin/spreads/999')));
        $this->assertSame($notFound, $this->assertProblem(404, $this->get('/admin/spreads/three-card')));
    }

    public function testASpreadDrawsOneCardForEachOfItsPositions(): void
    {
        // A client's own count isn't taken: a reading would draw cards with no place in the spread.
        $created = $this->assertJsonResponse(201, $this->post('/admin/spreads', [
            'name' => 'Two Paths', 'card_count' => 10, 'positions' => [self::POSITION, ['order' => 2, 'title' => 'Future']],
        ]));
        $this->assertSame(2, $created['card_count']);

        $spread = $this->spread('Three Card', 3);

        $renamed = $this->assertJsonResponse(200, $this->request('PUT', "/admin/spreads/{$spread->spread_id}", [
            'name' => 'One Card', 'positions' => [self::POSITION],
        ]));
        $this->assertDocumented('put', '/admin/spreads/{spread_id}', 200, $renamed);
        $this->assertSame(['One Card', 1], [$renamed['name'], $renamed['card_count']]);

        $counted = $this->assertJsonResponse(200, $this->request('PUT', "/admin/spreads/{$spread->spread_id}", [
            'positions' => [self::POSITION], 'card_count' => 5,
        ]));
        $this->assertSame(1, $counted['card_count']);

        $onlyACount = $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['card_count' => 5]);
        $this->assertSame('No changes provided.', $this->assertProblem(422, $onlyACount));
        $this->assertSame([['card_count' => 2], ['card_count' => 1]], $this->rows('SELECT card_count FROM spreads ORDER BY spread_id'));
    }

    public function testASpreadNeedsItsPositionsAndAtMostTwoHundredOfThem(): void
    {
        $spread = $this->spread('Three Card', 3);
        $needed = 'A spread needs at least one card position.';
        $cases = [
            [[], $needed],
            ['a lot', $needed],
            [null, $needed],
            [array_fill(0, 201, self::POSITION), 'A spread can have at most 200 card positions.'],
        ];

        foreach ($cases as [$positions, $message]) {
            $created = $this->post('/admin/spreads', ['name' => 'Odd', 'positions' => $positions]);
            $this->assertDocumentedProblem('post', '/admin/spreads', 422, $created);
            $this->assertSame(['body.positions' => $message], $this->problemErrors($created));

            $updated = $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['name' => 'Odd', 'positions' => $positions]);
            $this->assertDocumentedProblem('put', '/admin/spreads/{spread_id}', 422, $updated);
            $this->assertSame(['body.positions' => $message], $this->problemErrors($updated));
        }
        $this->assertSame(['body.positions' => $needed], $this->problemErrors($this->post('/admin/spreads', ['name' => 'Odd'])));

        $this->assertSame([['name' => 'Three Card', 'card_count' => 3]], $this->rows('SELECT name, card_count FROM spreads'));
    }

    /**
     * @return iterable<string,array{array<string,mixed>,string}>
     */
    public static function valuesOfTheWrongKind(): iterable
    {
        yield 'a name' => [['name' => 7], 'body.name'];
        yield 'a description' => [['description' => ['a', 'list']], 'body.description'];
        yield 'a position\'s title' => [['positions' => [['order' => 1, 'title' => ['a', 'list']]]], 'body.positions[0].title'];
        yield 'a position\'s description' => [['positions' => [['order' => 1, 'description' => true]]], 'body.positions[0].description'];
        yield 'a position\'s order' => [['positions' => [['order' => 'first']]], 'body.positions[0].order'];
        yield 'a position\'s turn' => [['positions' => [['order' => 1, 'rotation' => 1.5]]], 'body.positions[0].rotation'];
        yield 'a category' => [['category_id' => 1.5], 'body.category_id'];
    }

    /** @param array<string,mixed> $field */
    #[DataProvider('valuesOfTheWrongKind')]
    public function testAValueOfTheWrongKindIsRefusedNotStoredAsSomethingElse(array $field, string $location): void
    {
        $response = $this->post('/admin/spreads', $field + ['name' => 'Odd', 'positions' => [['order' => 1]]]);

        $this->assertDocumentedProblem('post', '/admin/spreads', 422, $response);
        $this->assertSame([$location], array_keys($this->problemErrors($response)));
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testAnUpdateWithNothingToChangeIsRefusedAndOneForNoSpreadIsNotFound(): void
    {
        $spread = $this->spread('Three Card', 3);

        $nothing = $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['spread_id' => 9]);
        $this->assertSame('No changes provided.', $this->assertDocumentedProblem('put', '/admin/spreads/{spread_id}', 422, $nothing));
        $ghost = $this->request('PUT', '/admin/spreads/999', ['name' => 'Ghost']);
        $this->assertSame('Spread not found', $this->assertDocumentedProblem('put', '/admin/spreads/{spread_id}', 404, $ghost));
        $this->assertSame([['spread_id' => $spread->spread_id, 'name' => 'Three Card']], $this->rows('SELECT spread_id, name FROM spreads'));
    }

    public function testDeletingASpreadDropsTheFavoritesThatPointAtIt(): void
    {
        $doomed = $this->spread('Three Card', 3);
        $kept = $this->spread('Celtic Cross', 10);
        $fan = $this->createUser('fan@example.test');
        $favorites = $this->service(FavoriteSpreadData::class);
        $favorites->add($fan->user_id, 'public', $doomed->spread_id);
        $favorites->add($fan->user_id, 'public', $kept->spread_id);
        // A personal spread that happens to share the id isn't touched.
        $personal = $this->service(UserSpreadData::class)->store($fan->user_id, ['name' => 'Mine', 'positions' => [self::POSITION]]);
        $this->assertSame($doomed->spread_id, $personal?->user_spread_id);
        $favorites->add($fan->user_id, 'personal', $doomed->spread_id);

        $this->assertSame(204, $this->request('DELETE', "/admin/spreads/{$doomed->spread_id}")->getStatusCode());

        $this->assertSame(['Celtic Cross'], array_column($this->rows('SELECT name FROM spreads'), 'name'));
        $this->assertSame(
            [['spread_type' => 'personal', 'spread_id' => $doomed->spread_id], ['spread_type' => 'public', 'spread_id' => $kept->spread_id]],
            $this->rows('SELECT spread_type, spread_id FROM user_favorite_spreads ORDER BY spread_type')
        );
        $gone = $this->request('DELETE', "/admin/spreads/{$doomed->spread_id}");
        $this->assertSame('Spread not found', $this->assertDocumentedProblem('delete', '/admin/spreads/{spread_id}', 404, $gone));
    }

    public function testADeleteThatFailsPartwayLeavesTheSpreadAndItsFavorites(): void
    {
        $spread = $this->spread('Three Card', 3);
        $fan = $this->createUser('fan@example.test');
        $this->service(FavoriteSpreadData::class)->add($fan->user_id, 'public', $spread->spread_id);
        $this->db->exec("CREATE TRIGGER no_delete BEFORE DELETE ON user_favorite_spreads BEGIN SELECT RAISE(ABORT, 'disk error'); END");

        $this->assertProblem(500, $this->request('DELETE', "/admin/spreads/{$spread->spread_id}"));

        $this->assertSame(1, $this->rowCount('spreads'));
        $this->assertSame(1, $this->rowCount('user_favorite_spreads'));
    }

    public function testApprovingASubmissionPublishesItAndEmptiesItsQueueSlot(): void
    {
        $submitter = $this->createUser('maker@example.test');
        $pending = $this->service(PendingSpreadData::class)->store([
            'name' => 'Crossroads', 'description' => 'Two paths', 'positions' => [self::POSITION, ['order' => 2, 'title' => 'Future']],
        ], $submitter->user_id);
        $this->assertNotNull($pending);
        $queue = $this->assertJsonResponse(200, $this->get('/admin/pending-spreads'));
        $this->assertSame([['Crossroads', 'maker', $submitter->user_id]], array_map(
            static fn(mixed $p): array => is_array($p) ? [$p['name'], $p['submitter'], $p['user_id']] : [],
            $queue
        ));

        $spread = $this->assertJsonResponse(201, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve"));

        $this->assertDocumented('post', '/admin/pending-spreads/{pending_id}/approve', 201, $spread);
        $this->assertSame(['Crossroads', 'Two paths', 2], [$spread['name'], $spread['description'], $spread['card_count']]);
        $this->assertSame(['Past', 'Future'], array_column($spread['positions'], 'title'));
        $this->assertSame(0, $this->rowCount('pending_spreads'));
        $this->assertSame(['Crossroads'], array_column($this->assertJsonResponse(200, $this->get('/spreads')), 'name'));
    }

    public function testTwoAdminsApprovingAtOncePublishItOnce(): void
    {
        $pending = $this->submission();
        $approvals = $this->service(PendingSpreadRepository::class);
        $this->interleave('spreads', static function () use ($approvals, $pending): void {
            $approvals->approve($pending->pending_id);
        });

        $second = $this->post("/admin/pending-spreads/{$pending->pending_id}/approve");

        $this->assertInterleaved();
        $this->assertSame('Pending spread not found', $this->assertDocumentedProblem('post', '/admin/pending-spreads/{pending_id}/approve', 404, $second));
        $this->assertSame([['name' => 'Crossroads']], $this->rows('SELECT name FROM spreads'));
    }

    public function testASubmissionRejectedMeanwhileIsNotPublished(): void
    {
        $pending = $this->submission();
        $submissions = $this->service(PendingSpreadRepository::class);
        $this->interleave('spreads', static function () use ($submissions, $pending): void {
            $submissions->reject($pending->pending_id);
        });

        $this->assertProblem(404, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve"));

        $this->assertInterleaved();
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testRejectingASubmissionThatWasJustApprovedSaysItIsGone(): void
    {
        $pending = $this->submission();
        $submissions = $this->service(PendingSpreadRepository::class);
        $this->interleave('pending_spreads', static function () use ($submissions, $pending): void {
            $submissions->approve($pending->pending_id);
        });

        $late = $this->request('DELETE', "/admin/pending-spreads/{$pending->pending_id}");

        $this->assertInterleaved();
        $this->assertSame('Pending spread not found', $this->assertDocumentedProblem('delete', '/admin/pending-spreads/{pending_id}', 404, $late));
        $this->assertSame(1, $this->rowCount('spreads'));
    }

    public function testAnApprovalThatFailsHalfwayPublishesNothingAndIsReported(): void
    {
        $pending = $this->submission();
        $this->db->exec("CREATE TRIGGER no_delete BEFORE DELETE ON pending_spreads BEGIN SELECT RAISE(ABORT, 'disk error'); END");

        $failed = $this->post("/admin/pending-spreads/{$pending->pending_id}/approve");

        $this->assertProblem(500, $failed);
        $this->assertStringContainsString('disk error', (string) $failed->getBody(), 'the real error reaches the error handler, and so the log');
        $this->assertSame(0, $this->rowCount('spreads'));
        $this->assertSame(1, $this->rowCount('pending_spreads'));
    }

    public function testASpreadForACategoryDeletedMeanwhileIsRefused(): void
    {
        $deleteSeasonal = function (): void {
            $this->db->exec('DELETE FROM spread_categories WHERE category_id = 6');
        };
        $unknown = ['body.category_id' => 'Unknown spread category.'];

        $this->interleave('spreads', $deleteSeasonal);
        $created = $this->post('/admin/spreads', ['name' => 'Solstice', 'category_id' => 6, 'positions' => [self::POSITION]]);
        $this->assertProblem(422, $created);
        $this->assertSame($unknown, $this->problemErrors($created));
        $this->assertSame(0, $this->rowCount('spreads'));

        foreach (['PUT' => 'update', 'POST' => 'approve'] as $method => $label) {
            $this->db->exec("INSERT INTO spread_categories (category_id, name, sort_order) VALUES (6, 'Seasonal', 6)");
            $path = $method === 'PUT'
                ? "/admin/spreads/{$this->spread('Three Card', 3)->spread_id}"
                : "/admin/pending-spreads/{$this->submission()->pending_id}/approve";
            $this->interleave('spreads', $deleteSeasonal);

            $response = $this->request($method, $path, ['category_id' => 6]);

            $this->assertInterleaved();
            $this->assertProblem(422, $response);
            $this->assertSame($unknown, $this->problemErrors($response), $label);
        }
        $this->assertSame([['name' => 'Three Card', 'category_id' => 1]], $this->rows('SELECT name, category_id FROM spreads'));
        $this->assertSame(1, $this->rowCount('pending_spreads'));
    }

    public function testApprovingASubmissionThatIsGoneIsNotFound(): void
    {
        $this->assertSame('Pending spread not found', $this->assertProblem(404, $this->post('/admin/pending-spreads/999/approve')));
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testASpreadNeedsAName(): void
    {
        $required = 'Name is required';

        $this->assertSame($required, $this->assertProblem(422, $this->post('/admin/spreads', ['positions' => [self::POSITION]])));
        $this->assertSame($required, $this->assertProblem(422, $this->post('/admin/spreads', ['name' => '  ', 'positions' => [self::POSITION]])));
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testARenameCannotBlankTheName(): void
    {
        $spread = $this->spread('Three Card', 3);
        $required = 'Name is required';

        foreach (['', '  ', null] as $blank) {
            $response = $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['name' => $blank, 'positions' => [self::POSITION]]);
            $this->assertSame($required, $this->assertProblem(422, $response), var_export($blank, true));
        }

        $this->assertSame([['name' => 'Three Card', 'card_count' => 3]], $this->rows('SELECT name, card_count FROM spreads'));
        // Leaving the name out is fine: the rest changes.
        $this->assertSame(1, $this->assertJsonResponse(200, $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['positions' => [self::POSITION]]))['card_count']);
    }

    public function testRejectingASubmissionDropsItWithoutPublishing(): void
    {
        $pending = $this->submission();

        $this->assertSame(204, $this->request('DELETE', "/admin/pending-spreads/{$pending->pending_id}")->getStatusCode());

        $this->assertSame(0, $this->rowCount('pending_spreads'));
        $this->assertSame([], $this->assertJsonResponse(200, $this->get('/spreads')));
    }

    public function testSpreadAdministrationNeedsAnAdmin(): void
    {
        $pending = $this->submission();
        $this->signInAs($this->createUser('reader@example.test')->user_id);

        $this->assertProblem(403, $this->get('/admin/pending-spreads'));
        $this->assertProblem(403, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve"));
        $this->assertProblem(403, $this->post('/admin/spreads', ['name' => 'Mine', 'positions' => [self::POSITION]]));

        $this->assertSame(1, $this->rowCount('pending_spreads'));
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testASpreadIsCreatedInTheCategoryChosenAndMovedBetweenThem(): void
    {
        $created = $this->assertJsonResponse(201, $this->post('/admin/spreads', [
            'name' => 'Heart to Heart', 'category_id' => 2, 'positions' => [self::POSITION],
        ]));
        $this->assertSame([2, 'Love & relationships', 2], [$created['category_id'], $created['category_name'], $created['category_sort_order']]);

        $moved = $this->assertJsonResponse(200, $this->request('PUT', "/admin/spreads/{$created['spread_id']}", ['category_id' => '5']));
        $this->assertSame(['Heart to Heart', 5, 'Self-reflection', 5], [$moved['name'], $moved['category_id'], $moved['category_name'], $moved['category_sort_order']]);
        $this->assertSame([['category_id' => 5]], $this->rows('SELECT category_id FROM spreads'));
        $this->assertSame(['Self-reflection'], array_column($this->assertJsonResponse(200, $this->get('/admin/spreads')), 'category_name'));
    }

    public function testAnUnknownCategoryIsRefused(): void
    {
        $spread = $this->spread('Three Card', 3);
        $unknown = 'Unknown spread category.';

        foreach ([99, 0, 'Career', ''] as $categoryId) {
            $label = var_export($categoryId, true);
            $this->assertSame($unknown, $this->assertProblem(422, $this->post('/admin/spreads', ['name' => 'New', 'positions' => [self::POSITION], 'category_id' => $categoryId])), "create {$label}");
            $this->assertSame($unknown, $this->assertProblem(422, $this->request('PUT', "/admin/spreads/{$spread->spread_id}", ['category_id' => $categoryId])), "update {$label}");
        }

        $this->assertSame([['name' => 'Three Card', 'category_id' => 1]], $this->rows('SELECT name, category_id FROM spreads'));
    }

    public function testApprovingASubmissionPublishesItInTheCategoryChosen(): void
    {
        $pending = $this->submission();

        $spread = $this->assertJsonResponse(201, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve", ['category_id' => 4]));

        $this->assertDocumented('post', '/admin/pending-spreads/{pending_id}/approve', 201, $spread);
        $this->assertSame(['Crossroads', 4], [$spread['name'], $spread['category_id']]);
    }

    public function testApprovingIntoAnUnknownCategoryLeavesTheSubmissionQueued(): void
    {
        $pending = $this->submission();

        $this->assertSame(
            'Unknown spread category.',
            $this->assertProblem(422, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve", ['category_id' => 99]))
        );

        $this->assertSame(1, $this->rowCount('pending_spreads'));
        $this->assertSame(0, $this->rowCount('spreads'));
    }

    public function testASubmissionsPositionDescriptionsArePublishedWithIt(): void
    {
        $pending = $this->service(PendingSpreadData::class)->store(['name' => 'Crossroads', 'positions' => [
            ['order' => 1, 'title' => 'Left', 'description' => 'The road you know'],
            ['order' => 2, 'title' => 'Right'],
        ]]);
        $this->assertNotNull($pending);

        $spread = $this->assertJsonResponse(201, $this->post("/admin/pending-spreads/{$pending->pending_id}/approve"));

        $this->assertSame('The road you know', $spread['positions'][0]['description']);
        $this->assertArrayNotHasKey('description', $spread['positions'][1]);
    }

    private function spread(string $name, int $cards): Spread
    {
        return $this->service(SpreadData::class)->store(['name' => $name, 'positions' => array_fill(0, $cards, self::POSITION)]);
    }

    private function submission(): PendingSpread
    {
        $pending = $this->service(PendingSpreadData::class)->store(['name' => 'Crossroads', 'positions' => [self::POSITION]]);
        $this->assertNotNull($pending);

        return $pending;
    }
}
