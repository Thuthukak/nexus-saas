<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Sent = 'sent';
    case PartPaid = 'part_paid';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Cancelled = 'cancelled';

    public function canMoveTo(self $to): bool
    {
        return in_array($to, match ($this) {
            self::Draft => [self::Approved, self::Cancelled],
            self::Approved => [self::Sent, self::Cancelled],
            self::Sent => [self::PartPaid, self::Paid, self::Overdue, self::Cancelled],
            self::PartPaid => [self::Paid, self::Overdue],
            self::Overdue => [self::PartPaid, self::Paid, self::Cancelled],
            self::Paid, self::Cancelled => [],
        }, true);
    }

    /** Statuses in which money is still owed. */
    public function isOutstanding(): bool
    {
        return in_array($this, [self::Sent, self::PartPaid, self::Overdue], true);
    }

    /** Pure rule: Paid needs paid_total >= total; Part-Paid needs 0 < paid_total < total; Cancelled needs nothing paid. */
    public static function violatesPaymentRule(self $to, int $paidTotal, int $total): ?string
    {
        return match (true) {
            $to === self::Paid && $paidTotal < $total => 'An invoice cannot be marked paid until the amount paid meets the total',
            $to === self::PartPaid && ($paidTotal <= 0 || $paidTotal >= $total) => 'Part-paid needs a payment that is more than zero and less than the total',
            $to === self::Cancelled && $paidTotal > 0 => 'An invoice with payments recorded cannot be cancelled',
            default => null,
        };
    }
}
