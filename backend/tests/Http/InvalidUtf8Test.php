<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Routes\ApiResponse;
use Routes\ApiResponseFactory;
use Routes\Middleware\Utf8Input;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Data\SpreadData;
use Tarot\Service\JournalExport;

/**
 * Bytes that aren't UTF-8 text: refused wherever a client could send them, and
 * shown as a replacement character where a row already holds some, so one
 * damaged row never takes down the list it is in.
 */
#[CoversClass(Utf8Input::class)]
#[CoversClass(ApiResponse::class)]
#[CoversClass(ApiResponseFactory::class)]
#[CoversClass(JournalExport::class)]
final class InvalidUtf8Test extends HttpTestCase
{
    private const string REFUSED = 'The request is not valid UTF-8 text.';

    /** "bad", and a byte no UTF-8 text holds. */
    private const string BAD = "bad \xFF";

    private const string SHOWN = "bad \u{FFFD}";

    private int $deckId;

    protected function setUp(): void
    {
        parent::setUp();

        $system = $this->service(DeckSystemData::class)->store(['name' => 'Little Arcana', 'short_name' => 'LA', 'total_cards' => 22, 'approved' => true]);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => 'Test Deck', 'deck_system_id' => $system->deck_system_id, 'approved' => true, 'usable' => true]);
        $this->assertNotNull($deck);
        $this->deckId = $deck->deck_id;
    }

    /**
     * @return iterable<string,array{string,array<string,mixed>,string}>
     */
    public static function badForms(): iterable
    {
        yield 'a contact message' => ['/contacts', ['name' => 'Reader', 'email' => 'reader@example.test', 'message' => self::BAD], 'contacts'];
        yield 'a card report' => ['/card-reports', ['deck_id' => 1, 'card_id' => 1, 'reason' => 'other', 'details' => self::BAD], 'card_reports'];
        yield 'a spread' => ['/spreads', ['name' => self::BAD, 'positions' => [['order' => 1]]], 'pending_spreads'];
        yield 'a position inside it' => ['/spreads', ['name' => 'Fine', 'positions' => [['order' => 1, 'title' => self::BAD]]], 'pending_spreads'];
        yield 'a field name' => ['/spreads', ['name' => 'Fine', 'positions' => [['order' => 1]], self::BAD => 'x'], 'pending_spreads'];
        yield 'a reading name' => ['/readings/generate', ['deck_id' => 1, 'number_of_cards' => 1, 'reading_name' => self::BAD], 'readings'];
        yield 'a sign-up' => ['/auth/register', ['email' => 'new@example.test', 'display_name' => self::BAD, 'password' => 'a long enough passphrase'], 'users'];
    }

    /** @param array<string,mixed> $fields */
    #[DataProvider('badForms')]
    public function testAFormThatIsNotUtf8IsRefusedAndNothingIsStored(string $path, array $fields, string $table): void
    {
        $this->assertSame(self::REFUSED, $this->assertProblem(400, $this->postForm($path, $fields)));
        $this->assertSame(self::REFUSED, $this->assertProblem(400, $this->postMultipart($path, $fields)));

        $this->assertSame(0, $this->rowCount($table));
    }

    public function testAFormInAnyScriptGoesThroughAsItWasSent(): void
    {
        $spread = ['name' => "L'Étoile ✨ 塔", 'positions' => [['order' => 1, 'title' => 'Прошлое']]];

        $this->assertJsonResponse(201, $this->postForm('/spreads', $spread));
        $this->assertJsonResponse(201, $this->postMultipart('/spreads', $spread));

        $this->assertSame([["name" => "L'Étoile ✨ 塔"], ["name" => "L'Étoile ✨ 塔"]], $this->rows('SELECT name FROM pending_spreads'));
    }

    public function testAQueryThatIsNotUtf8IsRefused(): void
    {
        $this->assertSame(self::REFUSED, $this->assertProblem(400, $this->get('/decks?name=bad%FF')));
        $this->assertSame(self::REFUSED, $this->assertProblem(400, $this->get('/decks?bad%FF=1')));
        $this->assertJsonResponse(200, $this->get('/decks?name=%C3%89toile'));
    }

    public function testAJsonBodyThatIsNotUtf8IsNotJson(): void
    {
        $response = $this->sendRawJson('POST', '/contacts', "{\"name\": \"bad \xFF\"}");

        $this->assertSame('The request body is not valid JSON.', $this->assertProblem(400, $response));
    }

    public function testAStoredRowThatIsNotUtf8LeavesItsListsReadable(): void
    {
        $this->service(SpreadData::class)->store(['name' => self::BAD, 'description' => self::BAD, 'positions' => [['order' => 1]]]);
        $this->service(SpreadData::class)->store(['name' => 'Fine', 'positions' => [['order' => 1]]]);
        $this->db->prepare("INSERT INTO contacts (name, email, message) VALUES ('Reader', 'reader@example.test', ?)")->execute([self::BAD]);
        $this->db->prepare('UPDATE decks SET artist = ?')->execute([self::BAD]);

        $spreads = $this->assertJsonResponse(200, $this->get('/spreads'));
        $this->assertDocumented('get', '/spreads', 200, $spreads);
        $this->assertEqualsCanonicalizing([self::SHOWN, 'Fine'], array_column($spreads, 'name'));
        $this->assertSame([self::SHOWN], array_column($this->assertJsonResponse(200, $this->get('/decks')), 'artist'));

        $this->signInAs($this->createUser('admin@example.test', admin: true)->user_id);
        $this->assertSame([self::SHOWN], array_column($this->assertJsonResponse(200, $this->get('/admin/contacts')), 'message'));
    }

    public function testAReadingWhoseNotesAreNotUtf8StillOpensAndExports(): void
    {
        $user = $this->createUser('reader@example.test');
        $this->signInAs($user->user_id);
        $reading = $this->assertJsonResponse(201, $this->post('/readings/generate', ['deck_id' => $this->deckId, 'number_of_cards' => 1]));
        $this->assertIsString($reading['reading_id']);
        $this->db->prepare('UPDATE readings SET reading_name = ?, reading_notes = ?')->execute([self::BAD, self::BAD]);

        $opened = $this->assertJsonResponse(200, $this->get("/readings/{$reading['reading_id']}"));
        $this->assertDocumented('get', '/readings/{reading_id}', 200, $opened);
        $this->assertSame([self::SHOWN, self::SHOWN], [$opened['reading_name'], $opened['reading_notes']]);

        $export = $this->assertJsonResponse(200, $this->get('/account/readings/export'));
        $this->assertIsArray($export['readings']);
        $this->assertSame([self::SHOWN], array_column($export['readings'], 'reading_notes'));
    }
}
