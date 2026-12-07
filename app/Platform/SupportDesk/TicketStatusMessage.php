<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk;

/** Pure: the email a tenant administrator receives when their ticket changes status. Internal notes are never included. */
final class TicketStatusMessage
{
    /** @return array{subject:string, text:string} */
    public static function build(string $number, string $subject, string $to, ?string $publicNote): array
    {
        $number = preg_replace('/[^A-Z0-9-]/', '', strtoupper($number)) ?? '';
        $subject = trim(mb_substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $subject) ?? '', 0, 120));
        $label = TicketStatusFlow::LABELS[$to] ?? $to;
        $note = $publicNote !== null && trim($publicNote) !== '' ? "\n\nNote from support:\n".trim($publicNote) : '';

        return [
            'subject' => "[{$number}] {$label}: {$subject}",
            'text' => "Your support request {$number} (\"{$subject}\") is now {$label}.{$note}\n\nYou can follow it in your workspace under Platform support.",
        ];
    }
}
