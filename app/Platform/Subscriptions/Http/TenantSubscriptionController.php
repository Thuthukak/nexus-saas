<?php

declare(strict_types=1);

namespace App\Platform\Subscriptions\Http;

use App\Platform\Subscriptions\PlanChangeException;
use App\Platform\Subscriptions\PlanChangeRequester;
use App\Platform\Subscriptions\SubscriptionOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The tenant admin's subscription screen. Tenant comes from the host (TenantMiddleware), never the request. */
final class TenantSubscriptionController
{
    public function __construct(private readonly SubscriptionOverview $overview, private readonly PlanChangeRequester $changes)
    {
    }

    public function show(Request $request): Response|JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $data = $this->overview->for($request->attributes->get('tenant')->id);
        if ($data === null) {
            return response()->json(['message' => 'No subscription found'], 404);
        }

        return $request->expectsJson() ? response()->json($data) : Inertia::render('Subscription/Index', $data);
    }

    public function change(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $data = $request->validate([
            'plan' => ['required', 'string', Rule::in(['starter', 'professional', 'enterprise'])],
            'billing_cycle' => ['required', Rule::in(['monthly', 'annual'])],
        ]);
        $user = $request->user('workspace');

        try {
            $result = $this->changes->request($request->attributes->get('tenant')->id, $data['plan'], $data['billing_cycle'], (string) $user->email, (string) $user->name);
        } catch (PlanChangeException $e) {
            return response()->json(['message' => $e->getMessage()] + $e->details, $e->status);
        }

        return response()->json($result, $result['status'] === 'applied' ? 200 : 202);
    }

    private function isAdmin(Request $request): bool
    {
        $user = $request->user('workspace');

        return $user !== null && $user->hasRole('Tenant Admin');
    }
}
