<?php

declare(strict_types=1);

namespace Modules\Financial\Console;

use App\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Financial\Permissions\FinancialPermissionSync;

final class SyncPermissionsCommand extends Command
{
    protected $signature = 'financial:sync-permissions';
    protected $description = 'Create the financial.* permissions and grant them to every tenant\'s Tenant Admin role';

    public function handle(TenantRunner $runner, FinancialPermissionSync $sync): int
    {
        $total = 0;
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $total += $runner->run($tenantId, fn () => $sync->sync());
        }
        $this->info("Granted {$total} permission(s).");

        return self::SUCCESS;
    }
}
