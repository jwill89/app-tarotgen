<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Data\ReadingData;
use Tarot\Service\StatsService;
use Tarot\Structure\Reading;

/**
 * A reading whose reading_info isn't the JSON object the app writes: the pages
 * that list or count readings show the rest, and the row can still be found and
 * deleted.
 */
#[CoversClass(StatsService::class)]
#[CoversClass(ReadingData::class)]
#[CoversClass(Reading::class)]
final class DamagedReadingTest extends HttpTestCase
{
    private int $userId;

    private string $intactId;

    protected function setUp(): void
    {
        parent::setUp();

        $system = $this->service(DeckSystemData::class)->store(['name' => 'Little Arcana', 'short_name' => 'LA', 'total_cards' => 22, 'approved' => true]);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => 'Test Deck', 'deck_system_id' => $system->deck_system_id, 'approved' => true, 'usable' => true]);
        $this->assertNotNull($deck);

        $this->userId = $this->createUser('admin@example.test', admin: true)->user_id;
        $this->signInAs($this->userId);
        $reading = $this->assertJsonResponse(201, $this->post('/readings/generate', ['deck_id' => $deck->deck_id, 'number_of_cards' => 1]));
        $this->assertIsString($reading['reading_id']);
        $this->intactId = $reading['reading_id'];
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function damaged(): iterable
    {
        yield 'cut short' => ['{"deck_id": 1, "draw": [{"card_'];
        yield 'empty' => [''];
        yield 'not UTF-8' => ["{\"deck_id\": 1, \"note\": \"\xFF\"}"];
        yield 'a word' => ['"gone"'];
        yield 'null' => ['null'];
        yield 'a list' => ['[]'];
    }

    #[DataProvider('damaged')]
    public function testEveryPageThatReadsReadingsStaysUp(string $info): void
    {
        $this->db->prepare("INSERT INTO readings (reading_id, reading_info, user_id) VALUES ('damaged001', ?, ?)")->execute([$info, $this->userId]);

        $summary = $this->assertJsonResponse(200, $this->get('/admin/summary'));
        $this->assertDocumented('get', '/admin/summary', 200, $summary);

        $stats = $this->assertJsonResponse(200, $this->get('/admin/stats'));
        $this->assertDocumented('get', '/admin/stats', 200, $stats);
        $this->assertIsArray($stats['totals']);
        $this->assertSame(2, $stats['totals']['readings']);
        $this->assertContains('Test Deck', array_column((array) $stats['topDecks'], 'name'));

        foreach (['/admin/readings', '/account/readings', '/account/reading-spreads', '/account/card-frequency', '/account/tags', '/account/readings/export', '/account/readings/export?format=csv'] as $path) {
            $this->assertSame(200, $this->get($path)->getStatusCode(), $path);
        }
        $mine = $this->assertJsonResponse(200, $this->get('/account/readings'));
        $this->assertDocumented('get', '/account/readings', 200, $mine);
        $this->assertEqualsCanonicalizing(['damaged001', $this->intactId], array_column($mine, 'reading_id'));

        $opened = $this->get('/readings/damaged001');
        $this->assertDocumented('get', '/readings/{reading_id}', 200, $this->assertJsonResponse(200, $opened));
        $this->assertProblem(409, $this->post('/readings/damaged001/draw'));
        $this->assertProblem(422, $this->request('PUT', '/readings/damaged001/placement', ['positions' => [['order' => 1, 'x' => 1, 'y' => 1]]]));

        $this->assertSame(204, $this->request('DELETE', '/account/readings/damaged001')->getStatusCode());
    }
}
