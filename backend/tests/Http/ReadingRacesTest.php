<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;
use Routes\Internal\ReadingController;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Data\ReadingData;
use Tarot\Repository\ReadingRepository;
use Tarot\Structure\Reading;

/**
 * Two changes to one reading at once, from two tabs or the site and the plugin:
 * the first to be saved stands, and the other is told to reload instead of
 * being written over it.
 */
#[CoversClass(ReadingController::class)]
#[CoversClass(ReadingRepository::class)]
#[CoversClass(ReadingData::class)]
#[CoversClass(Reading::class)]
final class ReadingRacesTest extends HttpTestCase
{
    private const string CHANGED = 'This reading was changed somewhere else in the meantime. Reload it and try again.';

    private int $userId;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();

        $system = $this->service(DeckSystemData::class)->store(['name' => 'Little Arcana', 'short_name' => 'LA', 'total_cards' => 22]);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => 'Test Deck', 'deck_system_id' => $system->deck_system_id]);
        $this->assertNotNull($deck);

        $this->userId = $this->createUser('owner@example.test')->user_id;
        $this->signInAs($this->userId);
        $created = $this->assertJsonResponse(201, $this->post('/readings/generate', ['deck_id' => $deck->deck_id, 'number_of_cards' => 2]));
        $this->assertIsString($created['reading_id']);
        $this->id = $created['reading_id'];
    }

    public function testTwoDrawsAtOnceKeepTheFirstOnesCards(): void
    {
        $this->interleave('readings', function (): void {
            $this->drawElsewhere();
        });

        $this->assertLost('post', 'draw', $this->post("/readings/{$this->id}/draw", ['count' => 3]));
        $this->assertSame($this->drawnElsewhere(), $this->stored()->info()['draw']);

        // Reloaded and tried again, it goes through on top of the first.
        $again = $this->assertJsonResponse(200, $this->post("/readings/{$this->id}/draw", ['count' => 3]));
        $this->assertIsArray($again['reading_info']);
        $this->assertCount(6, $again['reading_info']['draw']);
    }

    public function testAPlacementDoesNotUndoADrawThatLandedFirst(): void
    {
        $this->interleave('readings', function (): void {
            $this->drawElsewhere();
        });

        $this->assertLost('put', 'placement', $this->place());
        $this->assertSame($this->drawnElsewhere(), $this->stored()->info()['draw']);
    }

    public function testADrawDoesNotUndoAPlacementThatLandedFirst(): void
    {
        $this->interleave('readings', function (): void {
            $this->placeElsewhere();
        });

        $this->assertLost('post', 'draw', $this->post("/readings/{$this->id}/draw"));
        $this->assertArrayHasKey('spread', $this->stored()->info());
    }

    public function testNothingIsAddedToAReadingThatWasJustFinalized(): void
    {
        $before = $this->stored()->reading_info;
        $finalize = function (): void {
            $this->db->exec('UPDATE readings SET is_final = 1');
        };

        $this->interleave('readings', $finalize);
        $this->assertLost('post', 'draw', $this->post("/readings/{$this->id}/draw"));
        $this->db->exec('UPDATE readings SET is_final = 0');
        $this->interleave('readings', $finalize);
        $this->assertLost('put', 'placement', $this->place());

        $this->assertSame($before, $this->stored()->reading_info);
    }

    public function testFinalizingDoesNotLockInCardsDrawnMeanwhile(): void
    {
        $this->interleave('readings', function (): void {
            $this->drawElsewhere();
        });

        $this->assertLost('post', 'finalize', $this->post("/readings/{$this->id}/finalize"));
        $this->assertFalse($this->stored()->is_final);

        $this->assertTrue($this->assertJsonResponse(200, $this->post("/readings/{$this->id}/finalize"))['is_final']);
    }

    public function testAReadingDeletedMeanwhileIsNotBroughtBack(): void
    {
        $this->interleave('readings', function (): void {
            $this->db->exec('DELETE FROM readings');
        });

        $this->assertLost('post', 'draw', $this->post("/readings/{$this->id}/draw"));
        $this->assertSame(0, $this->rowCount('readings'));
    }

    private function assertLost(string $method, string $command, ResponseInterface $response): void
    {
        $this->assertInterleaved();
        $this->assertSame(self::CHANGED, $this->assertDocumentedProblem($method, "/readings/{reading_id}/{$command}", 409, $response));
    }

    private function place(): ResponseInterface
    {
        return $this->request('PUT', "/readings/{$this->id}/placement", ['positions' => [['title' => 'Past'], ['title' => 'Future']]]);
    }

    /** The other tab draws a third card. */
    private function drawElsewhere(): void
    {
        $this->changeElsewhere(['draw' => $this->drawnElsewhere()]);
    }

    private function placeElsewhere(): void
    {
        $this->changeElsewhere(['spread' => ['spread_id' => 0, 'name' => 'Elsewhere', 'description' => '', 'positions' => []]]);
    }

    /** @return list<array{card_id:int,reversed:bool}> */
    private function drawnElsewhere(): array
    {
        return [['card_id' => 20, 'reversed' => false], ['card_id' => 21, 'reversed' => true], ['card_id' => 22, 'reversed' => false]];
    }

    /** @param array<string,mixed> $change */
    private function changeElsewhere(array $change): void
    {
        $seen = $this->stored();
        $this->assertNotNull($this->service(ReadingRepository::class)
            ->updateReadingInfo($seen, json_encode([...$seen->info(), ...$change], JSON_THROW_ON_ERROR), $this->userId));
    }

    private function stored(): Reading
    {
        $reading = $this->service(ReadingRepository::class)->get($this->id);
        $this->assertNotNull($reading);
        return $reading;
    }
}
