<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk;

use RuntimeException;

final class SupportDeskException extends RuntimeException
{
    private function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('Ticket not found', 404);
    }

    public static function badTransition(string $from, string $to): self
    {
        return new self("A {$from} ticket cannot become {$to}.", 409);
    }

    public static function tooManyOpen(): self
    {
        return new self('This workspace has too many open requests. Please wait for some to be resolved.', 429);
    }

    public static function invalid(string $m): self
    {
        return new self($m, 422);
    }
}
