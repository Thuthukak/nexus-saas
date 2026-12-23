<?php

declare(strict_types=1);

namespace Modules\Financial\Console;

use App\Tenancy\TenantRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Financial\Invoices\InvoiceService;

final class MarkOverdueCommand extends Command
{
    protected $signature = 'financial:mark-overdue';
    protected $description = 'Mark sent and part-paid invoices that are past their due date as overdue, for every tenant';

    public function handle(TenantRunner $runner, InvoiceService $invoices): int
    {
        $total = 0;
        foreach (DB::table('tenants')->where('status', 'active')->pluck('id') as $tenantId) {
            $total += (int) $runner->run($tenantId, fn () => $invoices->markOverdue());
        }
        $this->info("Marked {$total} invoice(s) overdue.");

        return self::SUCCESS;
    }
}
