<?php

use App\Platform\Subscriptions\PlanDirection;

it('classifies a move as upgrade, downgrade or cycle-only', function () {
    expect(PlanDirection::between(1, 2, false))->toBe('upgrade');
    expect(PlanDirection::between(3, 1, false))->toBe('downgrade');
    expect(PlanDirection::between(2, 2, true))->toBe('cycle');
});

it('computes usage percent, with null for unlimited or unknown', function () {
    expect(PlanDirection::percent(1, 2))->toBe(50);
    expect(PlanDirection::percent(5, 2))->toBe(100);
    expect(PlanDirection::percent(0, 0))->toBe(0);
    expect(PlanDirection::percent(1, 0))->toBe(100);
    expect(PlanDirection::percent(7, null))->toBeNull();
    expect(PlanDirection::percent(null, 7))->toBeNull();
});

it('expires a pending request after the TTL', function () {
    $at = new DateTimeImmutable('2026-12-01 10:00:00 UTC');
    expect(PlanDirection::pendingStillValid($at, new DateTimeImmutable('2026-12-04 09:59:59 UTC'), 72))->toBeTrue();
    expect(PlanDirection::pendingStillValid($at, new DateTimeImmutable('2026-12-04 10:00:00 UTC'), 72))->toBeFalse();
    expect(PlanDirection::pendingStillValid(null, new DateTimeImmutable(), 72))->toBeFalse();
});
