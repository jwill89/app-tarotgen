<?php

declare(strict_types=1);

namespace Tarot\Tests\Unit\Data;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tarot\Data\PasskeyData;

/**
 * WebAuthn passkey storage: create/find/list/count, sign-count updates, and
 * ownership-scoped rename/delete. In-memory SQLite.
 */
#[CoversClass(PasskeyData::class)]
final class PasskeyDataTest extends TestCase
{
    private PDO $pdo;
    private PasskeyData $data;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/db/schema.sql'));
        // Whose the passkeys are is only a number here.
        $this->pdo->exec('PRAGMA foreign_keys = OFF');
        $this->data = new PasskeyData($this->pdo);
    }

    public function testCreateAndFindByCredentialId(): void
    {
        $this->assertNotNull($this->data->create(1, 'cred-abc', '-----PEM-----', 'Laptop', 0));

        $found = $this->data->findByCredentialId('cred-abc');
        $this->assertNotNull($found);
        $this->assertSame(1, $found->user_id);
        $this->assertSame('-----PEM-----', $found->public_key_pem);

        $this->assertNull($this->data->findByCredentialId('does-not-exist'));
    }

    public function testACredentialIsRegisteredOnceWhoeverTriesAgain(): void
    {
        $this->assertNotNull($this->data->create(1, 'cred-abc', 'pem', 'Laptop', 0));

        $this->assertNull($this->data->create(1, 'cred-abc', 'pem', 'Laptop again', 0));
        $this->assertNull($this->data->create(2, 'cred-abc', 'other pem', 'Theirs', 0));

        $this->assertSame(1, $this->data->countByUser(1));
        $this->assertSame(0, $this->data->countByUser(2));
    }

    public function testListAndCountAreScopedToUser(): void
    {
        $this->data->create(1, 'c1', 'pem', 'Phone', 0);
        $this->data->create(1, 'c2', 'pem', 'Laptop', 0);
        $this->data->create(2, 'c3', 'pem', 'Tablet', 0);

        $this->assertCount(2, $this->data->getByUser(1));
        $this->assertSame(2, $this->data->countByUser(1));
        $this->assertSame(1, $this->data->countByUser(2));
        $this->assertSame(0, $this->data->countByUser(99));
    }

    public function testGetCredentialIdsReturnsRawIds(): void
    {
        $this->data->create(1, 'c1', 'pem', 'Phone', 0);
        $this->data->create(1, 'c2', 'pem', 'Laptop', 0);

        $ids = $this->data->getCredentialIds(1);
        sort($ids);
        $this->assertSame(['c1', 'c2'], $ids);
    }

    public function testUpdateSignCountAndStampsLastUsed(): void
    {
        $id = $this->stored(1, 'c1', 'pem', 'Phone', 5);
        $this->data->updateSignCount($id, 12);

        $row = $this->data->findByCredentialId('c1');
        $this->assertNotNull($row);
        $this->assertSame(12, $row->sign_count);

        $stamp = $this->pdo->prepare('SELECT last_used_at FROM user_passkeys WHERE passkey_id = :id');
        $stamp->execute([':id' => $id]);
        $this->assertNotNull($stamp->fetchColumn(), 'last_used_at should be stamped on use');
    }

    public function testRenameIsOwnershipScoped(): void
    {
        $id = $this->stored(1, 'c1', 'pem', 'Old', 0);

        $this->assertFalse($this->data->rename($id, 2, 'Hijacked'), 'wrong owner cannot rename');
        $this->assertTrue($this->data->rename($id, 1, 'New Name'));

        $this->assertSame('New Name', $this->data->getByUser(1)[0]->name);
    }

    public function testDeleteIsOwnershipScoped(): void
    {
        $id = $this->stored(1, 'c1', 'pem', 'Phone', 0);

        $this->assertFalse($this->data->delete($id, 2), 'wrong owner cannot delete');
        $this->assertSame(1, $this->data->countByUser(1));

        $this->assertTrue($this->data->delete($id, 1));
        $this->assertSame(0, $this->data->countByUser(1));
    }

    private function stored(int $userId, string $credentialId, string $publicKeyPem, string $name, int $signCount): int
    {
        $passkeyId = $this->data->create($userId, $credentialId, $publicKeyPem, $name, $signCount);
        $this->assertNotNull($passkeyId);

        return $passkeyId;
    }
}
