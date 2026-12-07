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

/** Admin host only (routes are wrapped in ControlPlaneOnly + OperatorOnly). Permissions: control_plane.support.view / .manage */
final class OperatorTicketController
{
    public const VIEW = 'control_plane.support.view';
    public const MANAGE = 'control_plane.support.manage';

    public function __construct(private readonly SupportDeskService $desk, private readonly TicketDirectory $directory)
    {
    }

    public function index(Request $request): Response|JsonResponse
    {
        if (! $this->can($request, self::VIEW)) {
            return $this->forbidden();
        }
        $page = $this->directory->search($this->s($request, 'status'), $this->s($request, 'priority'), $this->s($request, 'tenant_id'), $this->s($request, 'q'));

        return $request->expectsJson() ? response()->json($page)
            : Inertia::render('ControlPlane/Tickets', ['tickets' => $page, 'filters' => $request->only('status', 'priority', 'tenant_id', 'q'), 'can' => ['manage' => $this->can($request, self::MANAGE)]]);
    }

    public function show(Request $request, string $ticket): Response|JsonResponse
    {
        if (! $this->can($request, self::VIEW)) {
            return $this->forbidden();
        }
        $detail = $this->directory->operatorDetail($ticket);
        if ($detail === null) {
            return response()->json(['message' => 'Ticket not found'], 404);
        }
        $detail['can'] = ['manage' => $this->can($request, self::MANAGE)];

        return $request->expectsJson() ? response()->json($detail) : Inertia::render('ControlPlane/TicketDetail', $detail);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->can($request, self::MANAGE)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'tenant_id' => ['required', 'uuid'],
            'subject' => ['required', 'string', 'max:200', 'regex:/\S/'],
            'description' => ['required', 'string', 'max:5000', 'regex:/\S/'],
            'priority' => ['required', Rule::in(TicketStatusFlow::PRIORITIES)],
        ]);

        return $this->run(function () use ($request, $data) {
            $id = $this->desk->create($data['tenant_id'], $data['subject'], $data['description'], $data['priority'], ['source' => 'operator', 'operator_id' => $request->attributes->get('operator')->id]);

            return $request->expectsJson() ? response()->json(['ticket_id' => $id], 201) : redirect("/tickets/{$id}");
        });
    }

    public function status(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        if (! $this->can($request, self::MANAGE)) {
            return $this->forbidden();
        }
        $data = $request->validate(['status' => ['required', Rule::in(TicketStatusFlow::STATUSES)], 'note' => ['nullable', 'string', 'max:2000']]);

        return $this->run(function () use ($request, $ticket, $data) {
            $changed = $this->desk->changeStatus($ticket, $data['status'], $request->attributes->get('operator')->id, $data['note'] ?? null);

            return $request->expectsJson() ? response()->json(['status' => $data['status'], 'changed' => $changed]) : back();
        });
    }

    public function comment(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        if (! $this->can($request, self::MANAGE)) {
            return $this->forbidden();
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:5000', 'regex:/\S/'], 'internal' => ['sometimes', 'boolean']]);

        return $this->run(function () use ($request, $ticket, $data) {
            // Default is an internal note: replying to the tenant is a deliberate choice.
            $this->desk->comment($ticket, $data['body'], (bool) ($data['internal'] ?? true), 'operator', $request->attributes->get('operator')->id);

            return $request->expectsJson() ? response()->json(['ok' => true], 201) : back();
        });
    }

    public function assignToMe(Request $request, string $ticket): JsonResponse|RedirectResponse
    {
        if (! $this->can($request, self::MANAGE)) {
            return $this->forbidden();
        }

        return $this->run(function () use ($request, $ticket) {
            $this->desk->assign($ticket, $request->attributes->get('operator')->id);

            return $request->expectsJson() ? response()->json(['ok' => true]) : back();
        });
    }

    private function run(\Closure $f): JsonResponse|RedirectResponse
    {
        try {
            return $f();
        } catch (SupportDeskException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
    }

    private function can(Request $request, string $permission): bool
    {
        return $request->attributes->get('operator')->hasPermission($permission);
    }

    private function s(Request $request, string $key): ?string
    {
        $v = $request->query($key);

        return is_string($v) && $v !== '' ? $v : null;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'Forbidden'], 403);
    }
}
