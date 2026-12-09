<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use App\Kernel\Contracts\TenantUsageReader;
use App\Tenancy\TenantRunner;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Reads usage_counters (tenant-scoped, RLS) for the current month. Never throws: an unreadable counter shows as "not available". */
final class TenantUsageReaderService implements TenantUsageReader
{
    public function __construct(private readonly TenantRunner $runner)
    {
    }

    public function currentMonth(string $tenantId, array $metricNames): array
    {
        $out = [];
        foreach ($metricNames as $logical => $metric) {
            try {
                $out[$logical] = $this->runner->run($tenantId, fn () => (int) DB::table('usage_counters')
                    ->where('metric', $metric)->whereRaw('period::text like ?', [now()->format('Y-m').'%'])->sum('quantity'));
            } catch (Throwable $e) {
                report($e);
                $out[$logical] = null;
            }
        }

        return $out;
    }
}
