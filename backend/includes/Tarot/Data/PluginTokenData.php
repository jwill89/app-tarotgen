<?php

namespace Tarot\Data;

use Tarot\Structure\PluginToken;
use Tarot\Utility\BearerToken;
use Tarot\Utility\Clock;

/**
 * Storage for plugin personal access tokens: revocable, multi-use, and good for as
 * long as they are used.
 * Only the SHA-256 hash of a token is stored; the raw value is returned to the
 * plugin exactly once at issue time.
 */
class PluginTokenData extends AbstractData
{
    /**
     * When a token stops working: BearerToken::UNUSED_DAYS after its last use, or
     * after it was made if it never was, or at its own expiry where it has an
     * earlier one. findActive() and the account page's list both read this, so
     * the list never shows a token as working that isn't.
     */
    private const string EXPIRES_AT
        = "MIN(strftime('%Y-%m-%dT%H:%M:%SZ', IFNULL(last_used_at, created_at), '+" . BearerToken::UNUSED_DAYS . " days'),
               IFNULL(expires_at, '9999-12-31T23:59:59Z'))";

    /** Exactly the properties PluginToken declares: never token_hash. */
    private const string SELECT_COLS
        = 'id, user_id, label, scope, created_at, last_used_at, ' . self::EXPIRES_AT . ' AS expires_at, revoked_at';

    public function store(int $userId, string $tokenHash, string $label, string $scope, ?string $expiresAt): int
    {
        $sql = 'INSERT INTO plugin_tokens (user_id, token_hash, label, scope, expires_at, created_at)
                VALUES (:uid, :hash, :label, :scope, :expires, :now)';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':uid'     => $userId,
            ':hash'    => $tokenHash,
            ':label'   => $label,
            ':scope'   => $scope,
            ':expires' => $expiresAt,
            ':now'     => Clock::now(),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * The active token matching the hash, or null. "Active" = not revoked and
     * not past its expiry (EXPIRES_AT).
     */
    public function findActive(string $tokenHash): ?PluginToken
    {
        return $this->fetchOne(
            'SELECT ' . self::SELECT_COLS . ' FROM plugin_tokens
             WHERE token_hash = :hash AND revoked_at IS NULL
               AND ' . self::EXPIRES_AT . ' > :now
             LIMIT 1',
            [':hash' => $tokenHash, ':now' => Clock::now()],
            PluginToken::class
        );
    }

    public function touchLastUsed(int $id): void
    {
        $stmt = $this->db->prepare('UPDATE plugin_tokens SET last_used_at = :now WHERE id = :id');
        $stmt->execute([':now' => Clock::now(), ':id' => $id]);
    }

    /**
     * A user's tokens, newest first (for the "Connected Apps" listing).
     *
     * @return list<PluginToken>
     */
    public function listForUser(int $userId): array
    {
        return $this->fetchAllAs(
            'SELECT ' . self::SELECT_COLS . ' FROM plugin_tokens WHERE user_id = :uid ORDER BY created_at DESC, id DESC',
            [':uid' => $userId],
            PluginToken::class
        );
    }

    /** Revoke one of a user's tokens. True only when a live token was actually revoked. */
    public function revoke(int $id, int $userId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE plugin_tokens SET revoked_at = :now
             WHERE id = :id AND user_id = :uid AND revoked_at IS NULL'
        );
        $stmt->execute([':now' => Clock::now(), ':id' => $id, ':uid' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /** Revoke every live token of a user. Returns how many were revoked. */
    public function revokeAllForUser(int $userId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE plugin_tokens SET revoked_at = :now
             WHERE user_id = :uid AND revoked_at IS NULL'
        );
        $stmt->execute([':now' => Clock::now(), ':uid' => $userId]);

        return $stmt->rowCount();
    }
}
