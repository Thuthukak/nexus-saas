<?php

declare(strict_types=1);

namespace App\Platform\Domains;

use RuntimeException;

final class CustomDomainException extends RuntimeException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notEntitled(): self
    {
        return new self('Custom domains are included in the Enterprise plan. Upgrade to map your own domain.', 403);
    }

    public static function inactiveTenant(): self
    {
        return new self('This workspace is not active.', 403);
    }

    public static function invalid(string $message): self
    {
        return new self($message, 422);
    }

    public static function taken(): self
    {
        return new self('That domain is already in use.', 409);
    }

    public static function alreadyHasOne(): self
    {
        return new self('Remove your current custom domain before adding another.', 409);
    }

    public static function notFound(): self
    {
        return new self('No custom domain has been requested.', 404);
    }
}
