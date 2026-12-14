<?php

namespace Tarot\Data;

use Tarot\Structure\FavoriteSpread;

/**
 * Data layer for the user_favorite_spreads table.
 * Manages a user's favorited spreads (both public and personal). Deleting a
 * spread deletes the favorites of it (SpreadData, UserSpreadData).
 */
class FavoriteSpreadData extends AbstractData
{
    /**
     * Get all favorite spread entries for a user.
     *
     * @return list<FavoriteSpread>
     */
    public function listByUser(int $userId): array
    {
        return $this->fetchAllAs(
            "SELECT spread_type, spread_id FROM user_favorite_spreads WHERE user_id = :user_id ORDER BY created_at ASC",
            [':user_id' => $userId],
            FavoriteSpread::class
        );
    }

    /**
     * Add a spread to the user's favorites; adding one again changes nothing.
     * False when it isn't theirs to add: no such public spread, or no such
     * personal spread of their own. One column points at two tables, so no
     * foreign key says so.
     */
    public function add(int $userId, string $spreadType, int $spreadId): bool
    {
        return $this->atomically(function () use ($userId, $spreadType, $spreadId): bool {
            $spread = $this->db->prepare(
                "SELECT EXISTS (SELECT 1 FROM spreads WHERE :type = 'public' AND spread_id = :id)
                     OR EXISTS (SELECT 1 FROM user_spreads WHERE :type = 'personal' AND user_spread_id = :id AND user_id = :user_id)"
            );
            $spread->execute([':type' => $spreadType, ':id' => $spreadId, ':user_id' => $userId]);
            if ((int) $spread->fetchColumn() === 0) {
                return false;
            }

            return $this->db->prepare(
                'INSERT OR IGNORE INTO user_favorite_spreads (user_id, spread_type, spread_id)
                 VALUES (:user_id, :spread_type, :spread_id)'
            )->execute([':user_id' => $userId, ':spread_type' => $spreadType, ':spread_id' => $spreadId]);
        });
    }

    /**
     * Remove a spread from the user's favorites.
     */
    public function remove(int $userId, string $spreadType, int $spreadId): bool
    {
        $stmt = $this->db->prepare(
            "DELETE FROM user_favorite_spreads
             WHERE user_id = :user_id AND spread_type = :spread_type AND spread_id = :spread_id"
        );

        return $stmt->execute([
            ':user_id'     => $userId,
            ':spread_type' => $spreadType,
            ':spread_id'   => $spreadId,
        ]);
    }
}
