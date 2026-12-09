<?php

declare(strict_types=1);

namespace App\Platform\Subscriptions;

/** Pure: is moving between two plans (by catalogue sort order) an upgrade, a downgrade or a cycle-only change? */
final class PlanDirection
{
    public static function between(int $currentSort, int $targetSort, bool $samePlan): string
    {
        if ($samePlan) {
            return 'cycle';
        }

        return $targetSort > $currentSort ? 'upgrade' : 'downgrade';
    }

    /** @return int|null whole percent used, null when the allowance is unlimited (null/0 limit means unlimited only for null) */
    public static function percent(?int $used, ?int $limit): ?int
    {
        if ($limit === null || $used === null) {
            return null;
        }
        if ($limit <= 0) {
            return $used > 0 ? 100 : 0;
        }

        return (int) min(100, intdiv($used * 100, $limit));
    }

    /** A pending request older than the TTL no longer blocks a new one. */
    public static function pendingStillValid(?\DateTimeInterface $requestedAt, \DateTimeInterface $now, int $ttlHours): bool
    {
        return $requestedAt !== null && $now->getTimestamp() < $requestedAt->getTimestamp() + max(1, $ttlHours) * 3600;
    }
}
