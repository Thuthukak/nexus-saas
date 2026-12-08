<?php

declare(strict_types=1);

namespace App\Platform\Domains\Http;

use App\Platform\Domains\CustomDomainException;
use App\Platform\Domains\CustomDomainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * MapCustomDomain. Served on the tenant's own host for Tenant Admins. The {tenant_id} in the path must be the tenant the
 * request arrived on: anything else is "not found", so one tenant can never touch another's domain.
 */
final class TenantDomainController
{
    public function __construct(private readonly CustomDomainService $domains)
    {
    }

    public function page(Request $request): Response|JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $tenantId = $request->attributes->get('tenant')->id;
        $payload = ['domain' => $this->domains->status($tenantId), 'entitled' => $this->domains->entitled($tenantId)];

        return $request->expectsJson() ? response()->json($payload) : Inertia::render('Domains/Settings', $payload);
    }

    public function show(Request $request, string $tenantId): JsonResponse
    {
        return $this->guarded($request, $tenantId, fn ($id) => response()->json($this->domains->status($id) ?? throw CustomDomainException::notFound()));
    }

    public function store(Request $request, string $tenantId): JsonResponse
    {
        return $this->guarded($request, $tenantId, function ($id) use ($request) {
            $data = $request->validate(['custom_domain' => ['required', 'string', 'max:300']]);

            return response()->json($this->domains->request($id, $data['custom_domain']), 201);
        });
    }

    public function verify(Request $request, string $tenantId): JsonResponse
    {
        return $this->guarded($request, $tenantId, fn ($id) => response()->json($this->domains->verify($id)));
    }

    public function destroy(Request $request, string $tenantId): JsonResponse
    {
        return $this->guarded($request, $tenantId, function ($id) {
            $this->domains->remove($id);

            return response()->json(['removed' => true]);
        });
    }

    private function guarded(Request $request, string $tenantId, \Closure $f): JsonResponse
    {
        if (! $this->isAdmin($request)) {
            return $this->forbidden();
        }
        $current = $request->attributes->get('tenant')->id;
        if (strcasecmp($tenantId, $current) !== 0) {
            return response()->json(['message' => 'Tenant not found'], 404);
        }

        try {
            return $f($current);
        } catch (CustomDomainException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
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
