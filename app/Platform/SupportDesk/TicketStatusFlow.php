<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk;

/** Pure: ticket vocabulary and which status moves are allowed. Resolved tickets can be reopened to In Progress. */
final class TicketStatusFlow
{
    public const STATUSES = ['new', 'in_progress', 'pending', 'resolved'];
    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];
    public const LABELS = ['new' => 'New', 'in_progress' => 'In Progress', 'pending' => 'Pending', 'resolved' => 'Resolved'];

    private const ALLOWED = [
        'new' => ['in_progress', 'pending', 'resolved'],
        'in_progress' => ['pending', 'resolved'],
        'pending' => ['in_progress', 'resolved'],
        'resolved' => ['in_progress'],
    ];

    public static function allowed(string $from, string $to): bool
    {
        return in_array($to, self::ALLOWED[$from] ?? [], true);
    }

    /** @return list<string> */
    public static function next(string $from): array
    {
        return self::ALLOWED[$from] ?? [];
    }
}
