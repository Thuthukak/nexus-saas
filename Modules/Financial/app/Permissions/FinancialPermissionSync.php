<?php

declare(strict_types=1);

namespace Modules\Financial\Permissions;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the financial.* permissions and grants them to the tenant's Tenant Admin role.
 * Idempotent and additive only: it never removes a grant an admin has since changed on other roles.
 * Runs once per tenant, on first use (self-healing), from `financial:sync-permissions`, and on signup.
 */
final class FinancialPermissionSync
{
    public const ADMIN_ROLE = 'Tenant Admin';

    public function __construct(private readonly TenantContext $context)
    {
    }

    /** Cheap guard used by controllers: syncs once per tenant (cached a day), then does nothing. */
    public function ensure(): void
    {
        $tenantId = $this->context->requireId();
        Cache::remember('financial.permissions.v1.'.$tenantId, now()->addDay(), function () {
            $this->sync();

            return true;
        });
    }

    /** Runs for the CURRENT tenant context. Returns the number of grants added. */
    public function sync(): int
    {
        $tenantId = $this->context->requireId();
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($tenantId);

        $teamKey = config('permission.column_names.team_foreign_key', 'team_id');
        $role = Role::query()->where('name', self::ADMIN_ROLE)->where($teamKey, $tenantId)->first();
        $guard = $role?->guard_name ?? config('auth.defaults.guard');

        $added = 0;
        foreach (FinancialPermissions::all() as $name) {
            $permission = Permission::findOrCreate($name, $guard);
            if ($role && ! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
                $added++;
            }
        }
        $registrar->forgetCachedPermissions();

        return $added;
    }
}
