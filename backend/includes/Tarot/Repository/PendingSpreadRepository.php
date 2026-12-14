<?php

namespace Tarot\Repository;

use Tarot\Data\PendingSpreadData;
use Tarot\Database\Transaction;
use Tarot\Exception\UnknownReferenceException;
use Tarot\Structure\PendingSpread;
use Tarot\Structure\Spread;

readonly class PendingSpreadRepository
{
    public function __construct(
        private PendingSpreadData $data,
        private SpreadRepository $spreads,
        private Transaction $transaction,
    ) {}

    /**
     * @return list<PendingSpread>|PendingSpread
     */
    public function get(?int $pending_id = null): array|PendingSpread
    {
        $results = $this->data->retrieve($pending_id);

        if ($pending_id !== null && count($results) > 0) {
            return $results[0];
        }

        return $results;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function create(array $data, ?int $userId = null): ?PendingSpread
    {
        return $this->data->store($data, $userId);
    }

    /** Reject a submission: delete it from the queue. False when it is no longer waiting. */
    public function reject(int $pending_id): bool
    {
        return $this->data->delete($pending_id);
    }

    /**
     * Approve a submission: copy it into the official `spreads` table (which
     * assigns a real spread_id) and remove it from the queue, both in one
     * transaction, so it is published once however many admins approve it. Null
     * when it is no longer waiting.
     *
     * @param ?int $categoryId The library category to list it under; null for the first.
     * @throws UnknownReferenceException When there is no such category.
     */
    public function approve(int $pending_id, ?int $categoryId = null): ?Spread
    {
        return $this->transaction->run(function () use ($pending_id, $categoryId): ?Spread {
            $pending = $this->data->retrieve($pending_id)[0] ?? null;
            if ($pending === null) {
                return null;
            }

            $spread = $this->spreads->create([
                'name'        => $pending->name,
                'description' => $pending->description,
                'positions'   => $pending->positions,
                'category_id' => $categoryId,
            ]);
            $this->data->delete($pending_id);

            return $spread;
        });
    }
}
