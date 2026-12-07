<?php

declare(strict_types=1);

namespace App\Platform\SupportDesk\Http;

use App\Platform\SupportDesk\SupportDeskException;
use App\Platform\SupportDesk\SupportDeskService;
use App\Platform\SupportDesk\TicketDirectory;
use App\Platform\SupportDesk\TicketStatusFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tenant administrators raise and follow requests to the platform operator. The tenant comes from TenantMiddleware, never
 * from the request, and only users with the Tenant Admin role may use it. Internal notes and operator names never leave.
 */
final class TenantTicketController
{
    public function __construct(private readonly SupportDeskService $desk, private readonly TicketDirectory $directory)
    {
    }

    public function index(Request $request): Response|JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $tickets = $this->directory->forTenant($request->attributes->get('tenant')->id);

        return $request->expectsJson() ? response()->json(['tickets' => $tickets]) : Inertia::render('PlatformSupport/Tickets', ['tickets' => $tickets, 'priorities' => TicketStatusFlow::PRIORITIES]);
    }

    public function show(Request $request, string $ticket): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $detail = $this->directory->tenantDetail($request->attributes->get('tenant')->id, $ticket);

        return $detail === null ? response()->json(['message' => 'Ticket not found'], 404) : response()->json($detail);   // another tenant's id is just "not found"
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200', 'regex:/\S/'],
            'description' => ['required', 'string', 'max:5000', 'regex:/\S/'],
            'priority' => ['sometimes', Rule::in(TicketStatusFlow::PRIORITIES)],
        ]);

        try {
            $id = $this->desk->create($request->attributes->get('tenant')->id, $data['subject'], $data['description'], $data['priority'] ?? 'medium',
                ['source' => 'tenant', 'user_id' => $request->user('workspace')->id]);
        } catch (SupportDeskException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return $request->expectsJson() ? response()->json(['ticket_id' => $id], 201) : back()->with('status', 'Request sent.');
    }

    public function reply(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:5000', 'regex:/\S/']]);
        if ($this->directory->tenantDetail($request->attributes->get('tenant')->id, $ticket) === null) {
            return response()->json(['message' => 'Ticket not found'], 404);
        }

        try {
            $this->desk->comment($ticket, $data['body'], false, 'tenant', null, $request->user('workspace')->id);
        } catch (SupportDeskException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return $request->expectsJson() ? response()->json(['ok' => true], 201) : back();
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user('workspace');

        return $user !== null && $user->hasRole('Tenant Admin');
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'Forbidden'], 403);
    }
}
