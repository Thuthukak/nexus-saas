<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk;

use App\Kernel\Contracts\EmailSender;
use App\Kernel\Contracts\TenantAdminDirectory;
use App\Kernel\Dtos\OutboundEmailDTO;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Operator-side tickets about tenant accounts. Status changes email the tenant's administrators (never internal notes). */
final class SupportDeskService
{
    public const MAX_OPEN_PER_TENANT = 25;
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(private readonly TenantAdminDirectory $admins, private readonly EmailSender $email)
    {
    }

    /** @param array{source:'operator'|'tenant', operator_id?:int|null, user_id?:int|null} $origin */
    public function create(string $tenantId, string $subject, string $description, string $priority, array $origin): string
    {
        $subject = trim($subject);
        $description = trim($description);
        if ($subject === '' || mb_strlen($subject) > 200 || $description === '' || mb_strlen($description) > 5000) {
            throw SupportDeskException::invalid('A subject (max 200) and description (max 5000) are required.');
        }
        if (! in_array($priority, TicketStatusFlow::PRIORITIES, true)) {
            throw SupportDeskException::invalid('Unknown priority.');
        }
        if (preg_match(self::UUID, $tenantId) !== 1 || ! DB::table('tenants')->where('id', $tenantId)->exists()) {
            throw SupportDeskException::invalid('Unknown tenant.');
        }

        return DB::transaction(function () use ($tenantId, $subject, $description, $priority, $origin): string {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();   // serialises the open-ticket cap per tenant
            if (($origin['source'] ?? '') === 'tenant'
                && DB::table('platform_tickets')->where('tenant_id', $tenantId)->where('source', 'tenant')->where('status', '<>', 'resolved')->count() >= self::MAX_OPEN_PER_TENANT) {
                throw SupportDeskException::tooManyOpen();
            }
            $id = (string) Str::uuid();
            $n = (int) DB::selectOne("select nextval('platform_ticket_number_seq') as n")->n;
            DB::table('platform_tickets')->insert([
                'id' => $id, 'number' => sprintf('TKT-%06d', $n), 'tenant_id' => $tenantId, 'subject' => $subject, 'description' => $description,
                'priority' => $priority, 'status' => 'new', 'source' => $origin['source'],
                'raised_by_user_id' => $origin['user_id'] ?? null, 'created_by_operator_id' => $origin['operator_id'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        });
    }

    /** @return bool false when the ticket was already in that status (nothing changed, nobody emailed) */
    public function changeStatus(string $ticketId, string $to, ?int $operatorId, ?string $publicNote = null): bool
    {
        if (! in_array($to, TicketStatusFlow::STATUSES, true)) {
            throw SupportDeskException::invalid('Unknown status.');
        }
        $publicNote = $publicNote === null ? null : trim($publicNote);
        if ($publicNote !== null && mb_strlen($publicNote) > 2000) {
            throw SupportDeskException::invalid('The note is too long.');
        }

        $ticket = null;
        $from = null;
        DB::transaction(function () use ($ticketId, $to, $operatorId, $publicNote, &$ticket, &$from) {
            $ticket = $this->lock($ticketId);
            $from = $ticket->status;
            if ($from === $to) {
                $ticket = null;

                return;
            }
            if (! TicketStatusFlow::allowed($from, $to)) {
                throw SupportDeskException::badTransition($from, $to);
            }
            DB::table('platform_tickets')->where('id', $ticketId)->update([
                'status' => $to, 'updated_at' => now(), 'resolved_at' => $to === 'resolved' ? now() : null,
                'assigned_operator_id' => $ticket->assigned_operator_id ?? $operatorId,
            ]);
            DB::table('platform_ticket_entries')->insert([
                'ticket_id' => $ticketId, 'kind' => 'status', 'author' => $operatorId === null ? 'system' : 'operator', 'operator_id' => $operatorId,
                'body' => $publicNote === '' ? null : $publicNote, 'is_internal' => false, 'from_status' => $from, 'to_status' => $to, 'created_at' => now(),
            ]);
        });

        if ($ticket === null) {
            return false;
        }
        $this->notify($ticket, $to, $publicNote);

        return true;
    }

    public function comment(string $ticketId, string $body, bool $internal, string $author, ?int $operatorId = null, ?int $userId = null): void
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 5000) {
            throw SupportDeskException::invalid('A comment of 1 to 5000 characters is required.');
        }
        if ($author === 'tenant' && $internal) {
            $internal = false;   // a tenant can never write an internal note
        }
        DB::transaction(function () use ($ticketId, $body, $internal, $author, $operatorId, $userId) {
            $this->lock($ticketId);
            DB::table('platform_ticket_entries')->insert([
                'ticket_id' => $ticketId, 'kind' => 'comment', 'author' => $author, 'operator_id' => $operatorId, 'user_id' => $userId,
                'body' => $body, 'is_internal' => $internal, 'created_at' => now(),
            ]);
            DB::table('platform_tickets')->where('id', $ticketId)->update(['updated_at' => now()]);
        });
    }

    public function assign(string $ticketId, ?int $operatorId): void
    {
        DB::transaction(function () use ($ticketId, $operatorId) {
            $this->lock($ticketId);
            DB::table('platform_tickets')->where('id', $ticketId)->update(['assigned_operator_id' => $operatorId, 'updated_at' => now()]);
        });
    }

    private function lock(string $ticketId): object
    {
        if (preg_match(self::UUID, $ticketId) !== 1) {
            throw SupportDeskException::notFound();
        }

        return DB::table('platform_tickets')->where('id', $ticketId)->lockForUpdate()->first() ?? throw SupportDeskException::notFound();
    }

    private function notify(object $ticket, string $to, ?string $publicNote): void
    {
        try {
            $m = TicketStatusMessage::build($ticket->number, $ticket->subject, $to, $publicNote);
            foreach ($this->admins->activeAdmins($ticket->tenant_id) as $admin) {
                try {
                    $this->email->send(new OutboundEmailDTO($ticket->tenant_id, $admin->email, $m['subject'], $m['text'], null, $admin->name));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } catch (Throwable $e) {
            report($e);   // the status change is committed; a mail failure never undoes it
        }
    }
}
