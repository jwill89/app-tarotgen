<?php

declare(strict_types=1);

namespace Tarot\Tests\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use Routes\Internal\ReadingController;
use Tarot\Data\DeckData;
use Tarot\Data\DeckSystemData;
use Tarot\Repository\ReadingRepository;

/**
 * Who may see a reading through its link: anyone, unless the owner set a view
 * password; then only the owner, and visitors who unlock it, for as long as
 * their session lasts. Also what a locked reading gives away (its name, nothing
 * else) and the limits on reads and password guesses.
 */
#[CoversClass(ReadingController::class)]
#[CoversClass(ReadingRepository::class)]
final class ReadingAccessTest extends HttpTestCase
{
    private const string PASSWORD = 'open sesame';

    private int $deckId;

    protected function setUp(): void
    {
        parent::setUp();

        $system = $this->service(DeckSystemData::class)->store(['name' => 'Rider-Waite-Smith', 'short_name' => 'RWS']);
        $this->assertNotNull($system);
        $deck = $this->service(DeckData::class)->store(['name' => 'Test Deck', 'deck_system_id' => $system->deck_system_id]);
        $this->assertNotNull($deck);
        $this->deckId = $deck->deck_id;
    }

    public function testAnUnknownReadingIs404(): void
    {
        $this->assertSame('InvalidReadingID', $this->assertProblem(404, $this->get('/readings/0000000000')));
        $this->assertSame(
            'InvalidReadingID',
            $this->assertProblem(404, $this->post('/readings/0000000000/unlock', ['password' => self::PASSWORD]))
        );
    }

    public function testAGuestReadingIsOpenToAnyoneAndCreditedToGuest(): void
    {
        $id = $this->generate();

        $this->useSessionCookie(null);
        $response = $this->get("/readings/{$id}");
        $viewed = $this->assertJsonResponse(200, $response);

        $this->assertSame('Guest', $viewed['reader']);
        $this->assertFalse($viewed['is_owner']);
        $this->assertFalse($viewed['can_draw_more']);
        $this->assertIsArray($viewed['reading_info']);
        $this->assertSame($this->deckId, $viewed['reading_info']['deck_id']);
        // What a viewer is shown depends on their session, so no shared cache may keep it.
        $this->assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testTheOwnersDisplayNameIsShownUnlessTheyHideIt(): void
    {
        $owner = $this->createUser('morgan@example.test');
        $this->signInAs($owner->user_id);
        $credited = $this->generate();
        $hidden = $this->generate(['hide_user' => true]);

        $this->useSessionCookie(null);

        $this->assertSame('morgan', $this->assertJsonResponse(200, $this->get("/readings/{$credited}"))['reader']);
        $this->assertSame('Guest', $this->assertJsonResponse(200, $this->get("/readings/{$hidden}"))['reader']);
    }

    public function testALockedReadingGivesAwayOnlyItsName(): void
    {
        $id = $this->protectedReading();

        // Not just signed-out visitors: another account is no more entitled to it.
        $this->signInAs($this->createUser('stranger@example.test')->user_id);
        $response = $this->get("/readings/{$id}");

        $stub = $this->assertJsonResponse(200, $response);
        $this->assertDocumented('get', '/readings/{reading_id}', 200, $stub);
        $this->assertSame(['locked' => true, 'reading_id' => $id, 'reading_name' => 'Private'], $stub);
        $this->assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    public function testTheOwnerNeverNeedsThePassword(): void
    {
        $owner = $this->createUser('owner@example.test');
        $this->signInAs($owner->user_id);
        $id = $this->generate(['reading_name' => 'Private', 'reading_notes' => 'Only mine', 'password' => self::PASSWORD]);

        $viewed = $this->assertJsonResponse(200, $this->get("/readings/{$id}"));
        $this->assertFalse($viewed['locked']);
        $this->assertTrue($viewed['is_owner']);
        $this->assertTrue($viewed['can_draw_more']);
        $this->assertSame('Only mine', $viewed['reading_notes']);

        // The owner "unlocking" (e.g. a stale tab) just gets the reading back.
        $unlocked = $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock"));
        $this->assertTrue($unlocked['is_owner']);
        $this->assertSame('Only mine', $unlocked['reading_notes']);
    }

    public function testAWrongOrMissingPasswordLeavesTheReadingLocked(): void
    {
        $id = $this->protectedReading();
        $this->useSessionCookie(null);

        $wrong = $this->post("/readings/{$id}/unlock", ['password' => 'not ' . self::PASSWORD]);
        $this->assertSame('Incorrect password.', $this->assertDocumentedProblem('post', '/readings/{reading_id}/unlock', 403, $wrong));

        $missing = $this->post("/readings/{$id}/unlock");
        $this->assertSame('Incorrect password.', $this->assertProblem(403, $missing));

        $this->assertTrue($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
    }

    public function testUnlockingLastsForThatBrowsersSessionOnly(): void
    {
        $id = $this->protectedReading();
        $this->useSessionCookie(null);

        $unlocked = $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]));
        $this->assertFalse($unlocked['locked']);
        $this->assertFalse($unlocked['is_owner']);
        $this->assertFalse($unlocked['can_draw_more']);
        $this->assertSame('Only mine', $unlocked['reading_notes']);

        // A refresh in the same browser keeps it open...
        $this->assertFalse($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);

        // ...but the password unlocks the session, not the reading.
        $this->useSessionCookie(null);
        $this->assertTrue($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
    }

    public function testChangingThePasswordLocksOutWhoeverUnlockedItBefore(): void
    {
        $owner = $this->createUser('owner@example.test');
        $this->signInAs($owner->user_id);
        $id = $this->generate(['reading_name' => 'Private', 'password' => self::PASSWORD]);
        $ownersBrowser = $this->sessionCookie();
        $this->useSessionCookie(null);
        $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]));
        $visitor = $this->sessionCookie();

        $this->useSessionCookie($ownersBrowser);
        $this->assertJsonResponse(200, $this->request('PATCH', "/account/readings/{$id}", ['visibility' => 'password', 'password' => 'a new one']));

        $this->useSessionCookie($visitor);
        $this->assertTrue($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
        $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => 'a new one']));
        $this->assertFalse($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
    }

    public function testUnlockingAReadingWithNoPasswordJustReturnsIt(): void
    {
        $id = $this->generate();
        $this->useSessionCookie(null);

        $unlocked = $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => 'anything']));

        $this->assertSame($id, $unlocked['reading_id']);
        $this->assertFalse($unlocked['locked']);
    }

    public function testPasswordGuessesAreLimitedToTenAMinute(): void
    {
        // Over two readings: one takes only five wrong ones from an address.
        [$id, $other] = [$this->protectedReading(), $this->anotherProtectedReading()];
        $this->useSessionCookie(null);

        foreach ([$id, $other] as $reading) {
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $this->assertProblem(403, $this->post("/readings/{$reading}/unlock", ['password' => "guess {$attempt}"]));
            }
        }

        // Every attempt counts, so not even the right password gets through now.
        $limited = $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]);

        $this->assertSame(
            'Too many password attempts. Please wait a minute and try again.',
            $this->assertDocumentedProblem('post', '/readings/{reading_id}/unlock', 429, $limited)
        );
        $this->assertGreaterThanOrEqual(1, (int) $limited->getHeaderLine('Retry-After'));
        $this->assertLessThanOrEqual(61, (int) $limited->getHeaderLine('Retry-After'));
        $this->assertTrue($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
    }

    public function testAReadingTakesFifteenWrongPasswordsInFiveMinutesFromAnyAddress(): void
    {
        $id = $this->protectedReading();
        $other = $this->anotherProtectedReading();
        $this->useSessionCookie(null);
        $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]));
        $openedBefore = $this->sessionCookie();
        $this->useSessionCookie(null);

        // Each from an address of its own, so no address uses up its share.
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            $this->fromAnotherAddress();
            $this->assertProblem(403, $this->post("/readings/{$id}/unlock", ['password' => "guess {$attempt}"]));
        }
        $this->fromAnotherAddress();
        $limited = $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]);

        $this->assertSame(
            'Too many wrong passwords have been tried for this reading. Please try again in a few minutes.',
            $this->assertDocumentedProblem('post', '/readings/{reading_id}/unlock', 429, $limited)
        );
        // The window is short, and refused tries don't stretch it.
        $this->assertGreaterThanOrEqual(1, (int) $limited->getHeaderLine('Retry-After'));
        $this->assertLessThanOrEqual(301, (int) $limited->getHeaderLine('Retry-After'));

        // Other readings, and whoever had this one open, are left alone.
        $this->assertJsonResponse(200, $this->post("/readings/{$other}/unlock", ['password' => self::PASSWORD]));
        $this->useSessionCookie($openedBefore);
        $this->assertFalse($this->assertJsonResponse(200, $this->get("/readings/{$id}"))['locked']);
    }

    public function testOneAddressGuessingAtAReadingShutsOutOnlyItself(): void
    {
        $id = $this->protectedReading();
        $this->useSessionCookie(null);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertProblem(403, $this->post("/readings/{$id}/unlock", ['password' => "guess {$attempt}"]));
        }

        $limited = $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]);
        $this->assertSame(
            'Too many wrong passwords have been tried for this reading. Please try again in a few minutes.',
            $this->assertDocumentedProblem('post', '/readings/{reading_id}/unlock', 429, $limited)
        );
        $this->assertLessThanOrEqual(301, (int) $limited->getHeaderLine('Retry-After'));

        $this->fromAnotherAddress();
        $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]));
    }

    public function testTheRightPasswordNeverCountsAgainstTheReading(): void
    {
        $id = $this->protectedReading();

        for ($visitor = 1; $visitor <= 20; $visitor++) {
            $this->fromAnotherAddress();
            $this->useSessionCookie(null);
            $this->assertJsonResponse(200, $this->post("/readings/{$id}/unlock", ['password' => self::PASSWORD]));
        }

        $this->fromAnotherAddress();
        $this->assertProblem(403, $this->post("/readings/{$id}/unlock", ['password' => 'a slip']));
    }

    public function testReadsAreLimitedTo120AMinute(): void
    {
        $id = $this->generate();

        for ($read = 1; $read <= 120; $read++) {
            $this->assertSame(200, $this->get("/readings/{$id}")->getStatusCode());
        }

        $this->assertSame(
            'Too many requests. Please slow down and try again shortly.',
            $this->assertProblem(429, $this->get("/readings/{$id}"))
        );
    }

    /**
     * Generate a one-card reading in the current browser; returns its id.
     *
     * @param array<string,mixed> $options
     */
    private function generate(array $options = []): string
    {
        $created = $this->assertJsonResponse(201, $this->post('/readings/generate', ['deck_id' => $this->deckId] + $options));
        $this->assertIsString($created['reading_id']);
        return $created['reading_id'];
    }

    /** A reading named "Private" with notes, behind PASSWORD, made by a fresh owner. */
    private function protectedReading(): string
    {
        $this->signInAs($this->createUser('owner@example.test')->user_id);
        $id = $this->generate(['reading_name' => 'Private', 'reading_notes' => 'Only mine', 'password' => self::PASSWORD]);
        $this->useSessionCookie(null);
        return $id;
    }

    /** One with the same password that belongs to nobody. */
    private function anotherProtectedReading(): string
    {
        $id = $this->generate();
        $this->db->prepare('UPDATE readings SET password_hash = ? WHERE reading_id = ?')->execute([password_hash(self::PASSWORD, PASSWORD_DEFAULT), $id]);

        return $id;
    }
}
