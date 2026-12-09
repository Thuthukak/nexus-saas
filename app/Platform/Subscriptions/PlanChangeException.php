<?php

declare(strict_types=1);

namespace App\Platform\Subscriptions;

use RuntimeException;

final class PlanChangeException extends RuntimeException
{
    /** @param array<string,mixed> $details */
    private function __construct(string $message, public readonly int $status, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function inactive(): self
    {
        return new self('This workspace is not active.', 403);
    }

    public static function ended(): self
    {
        return new self('Your subscription has ended. Please contact platform support to restart it.', 409);
    }

    public static function overdue(): self
    {
        return new self('Please resolve your overdue payment before changing plan.', 409);
    }

    public static function same(): self
    {
        return new self('You are already on that plan and billing cycle.', 409);
    }

    public static function pending(): self
    {
        return new self('A plan change is already waiting for confirmation from the billing provider.', 409);
    }

    public static function unknown(): self
    {
        return new self('Unknown plan or billing cycle.', 422);
    }

    /** @param array<string,mixed> $details */
    public static function blocked(string $reason, array $details): self
    {
        return new self($reason, 422, $details);
    }

    public static function provider(): self
    {
        return new self('We could not reach the billing provider. Nothing was changed; please try again shortly.', 502);
    }
}
