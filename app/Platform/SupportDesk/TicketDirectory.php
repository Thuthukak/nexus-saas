<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Read models for operator and tenant screens. */
final class TicketDirectory
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function search(?string $status, ?string $priority, ?string $tenantId, ?string $q, int $perPage = 25): LengthAwarePaginator
    {
        $query = DB::table('platform_tickets as k')->join('tenants as t', 't.id', '=', 'k.tenant_id')
            ->leftJoin('operators as o', 'o.id', '=', 'k.assigned_operator_id')
            ->select('k.id', 'k.number', 'k.subject', 'k.priority', 'k.status', 'k.created_at', 'k.updated_at', 't.name as tenant_name', 'o.name as assignee')
            ->orderByRaw("case k.priority when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")
            ->orderByDesc('k.updated_at')->orderBy('k.id');

        if (in_array($status, TicketStatusFlow::STATUSES, true)) {
            $query->where('k.status', $status);
        } else {
            $query->where('k.status', '<>', 'resolved');   // default view: what still needs work
        }
        if (in_array($priority, TicketStatusFlow::PRIORITIES, true)) {
            $query->where('k.priority', $priority);
        }
        if ($tenantId !== null && preg_match(self::UUID, $tenantId) === 1) {
            $query->where('k.tenant_id', $tenantId);
        }
        $q = trim((string) $q);
        if ($q !== '') {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $query->where(fn ($w) => $w->where('k.subject', 'ilike', $like)->orWhere('k.number', 'ilike', $like)->orWhere('t.name', 'ilike', $like));
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /** Everything an operator needs on one screen, including the tenant's registry status and billing context. @return array<string,mixed>|null */
    public function operatorDetail(string $ticketId): ?array
    {
        if (preg_match(self::UUID, $ticketId) !== 1) {
            return null;
        }
        $ticket = DB::table('platform_tickets as k')->leftJoin('operators as o', 'o.id', '=', 'k.assigned_operator_id')->where('k.id', $ticketId)
            ->first(['k.*', 'o.name as assignee']);
        if ($ticket === null) {
            return null;
        }

        return [
            'ticket' => $ticket,
            'entries' => DB::table('platform_ticket_entries as e')->leftJoin('operators as o', 'o.id', '=', 'e.operator_id')
                ->where('e.ticket_id', $ticketId)->orderBy('e.id')->get(['e.id', 'e.kind', 'e.author', 'e.body', 'e.is_internal', 'e.from_status', 'e.to_status', 'e.created_at', 'o.name as operator_name']),
            'tenant' => DB::table('tenants')->where('id', $ticket->tenant_id)->first(['id', 'name', 'subdomain', 'status', 'country_code', 'billing_currency']),
            'subscription' => DB::table('tenant_subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.tenant_id', $ticket->tenant_id)
                ->orderByDesc('s.created_at')->first(['p.name as plan_name', 's.billing_cycle', 's.currency', 's.status', 's.current_period_end', 's.past_due_since']),
            'next_statuses' => TicketStatusFlow::next($ticket->status),
        ];
    }

    /** @return list<object> a tenant's own tickets, newest first */
    public function forTenant(string $tenantId): array
    {
        return DB::table('platform_tickets')->where('tenant_id', $tenantId)->where('source', 'tenant')->orderByDesc('created_at')->limit(100)
            ->get(['id', 'number', 'subject', 'priority', 'status', 'created_at', 'updated_at'])->all();
    }

    /** @return array<string,mixed>|null the tenant-visible view: no internal notes, no operator identities */
    public function tenantDetail(string $tenantId, string $ticketId): ?array
    {
        if (preg_match(self::UUID, $ticketId) !== 1) {
            return null;
        }
        $ticket = DB::table('platform_tickets')->where('id', $ticketId)->where('tenant_id', $tenantId)->first(['id', 'number', 'subject', 'description', 'priority', 'status', 'created_at']);
        if ($ticket === null) {
            return null;
        }

        return [
            'ticket' => $ticket,
            'entries' => DB::table('platform_ticket_entries')->where('ticket_id', $ticketId)->where('is_internal', false)->orderBy('id')
                ->get(['id', 'kind', 'author', 'body', 'from_status', 'to_status', 'created_at'])
                ->map(fn ($e) => (object) ['id' => $e->id, 'kind' => $e->kind, 'author' => $e->author === 'tenant' ? 'You' : 'Support', 'body' => $e->body,
                    'from_status' => $e->from_status, 'to_status' => $e->to_status, 'created_at' => $e->created_at])->all(),
        ];
    }
}
