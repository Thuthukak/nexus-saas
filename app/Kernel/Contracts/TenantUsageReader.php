<?php

declare(strict_types=1);

namespace App\Kernel\Contracts;

/** Current-month metered usage for the subscription screen. Core owns the counters; the platform only reads them through this. */
interface TenantUsageReader
{
    /**
     * @param array<string,string> $metricNames logical name => usage_counters.metric value, e.g. ['tickets' => '...', 'volume' => '...']
     * @return array<string,int|null> logical name => this month's quantity, 0 when nothing was recorded, null when usage cannot be read
     */
    public function currentMonth(string $tenantId, array $metricNames): array;
}
