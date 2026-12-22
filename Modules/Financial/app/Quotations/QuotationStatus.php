<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

enum QuotationStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';

    /** The only allowed moves: Draft -> Sent -> Accepted | Declined. */
    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Draft => $to === self::Sent,
            self::Sent => $to === self::Accepted || $to === self::Declined,
            default => false,
        };
    }
}
