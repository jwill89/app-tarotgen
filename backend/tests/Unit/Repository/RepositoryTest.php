<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Repository;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\ContactData;
use Tarot\Data\DeckData;
use Tarot\Repository\ContactRepository;
use Tarot\Repository\DeckRepository;
use Tarot\Structure\Contact;
use Tarot\Structure\Deck;

#[CoversClass(ContactRepository::class)]
#[CoversClass(DeckRepository::class)]
final class RepositoryTest extends TestCase
{
    // ── get(): the shared single-or-list pattern ────────────────

    public function testGetWithIdReturnsTheSingleMatch(): void
    {
        $deck = new Deck(['deck_id' => 5]);

        $data = $this->createStub(DeckData::class);
        $data->method('retrieve')->willReturn([$deck]);

        $this->assertSame($deck, new DeckRepository($data)->get(5));
    }

    public function testGetWithoutIdReturnsTheFullList(): void
    {
        $list = [new Deck(['deck_id' => 1]), new Deck(['deck_id' => 2])];

        $data = $this->createStub(DeckData::class);
        $data->method('retrieve')->willReturn($list);

        $this->assertSame($list, new DeckRepository($data)->get());
    }

    public function testGetWithUnknownIdReturnsEmptyArrayNotSingle(): void
    {
        $data = $this->createStub(DeckData::class);
        $data->method('retrieve')->willReturn([]);

        $this->assertSame([], new DeckRepository($data)->get(404));
    }

    // ── ContactRepository ────────────────────────────────────────

    public function testContactGetDelegatesToDataRetrieve(): void
    {
        $contacts = [new Contact(['contact_id' => 1]), new Contact(['contact_id' => 2])];

        $data = $this->createMock(ContactData::class);
        $data->expects($this->once())->method('retrieve')->with(null)->willReturn($contacts);

        $this->assertSame($contacts, new ContactRepository($data)->get());
    }

    public function testContactGetUnreadOnlyPassesTrue(): void
    {
        $contacts = [new Contact(['contact_id' => 1])];

        $data = $this->createMock(ContactData::class);
        $data->expects($this->once())->method('retrieve')->with(true)->willReturn($contacts);

        $this->assertSame($contacts, new ContactRepository($data)->get(true));
    }

    public function testContactCreateDelegatesToDataStore(): void
    {
        $contact = new Contact(['contact_id' => 5]);
        $payload = ['name' => 'Bob', 'email' => 'bob@x.com', 'message' => 'Hi'];

        $data = $this->createMock(ContactData::class);
        $data->expects($this->once())->method('store')->with($payload)->willReturn($contact);

        $this->assertSame($contact, new ContactRepository($data)->create($payload));
    }

    public function testContactMarkReadDelegatesToData(): void
    {
        $data = $this->createMock(ContactData::class);
        $data->expects($this->once())->method('markRead')->with(3, true)->willReturn(true);

        $this->assertTrue(new ContactRepository($data)->markRead(3, true));
    }

    public function testContactCountUnreadDelegatesToData(): void
    {
        $data = $this->createMock(ContactData::class);
        $data->expects($this->once())->method('countUnread')->willReturn(7);

        $this->assertSame(7, new ContactRepository($data)->countUnread());
    }
}
