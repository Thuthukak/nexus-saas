<?php

declare(strict_types=1);

namespace Modules\Financial\Reporting;

use App\Kernel\Contracts\ReportMetricSource;
use App\Kernel\Dtos\ReportMetricDefinition;
use App\Kernel\Dtos\SeriesPointDTO;
use Illuminate\Support\Facades\DB;

/** Core's refresher calls compute() inside the tenant's RLS context; Financial reads its own tables only. */
final class InvoiceMetricSource implements ReportMetricSource
{
    public function moduleKey(): string
    {
        return 'Financial';
    }

    public function metrics(): array
    {
        return [
            new ReportMetricDefinition('invoices_issued', 'Invoices issued', ReportMetricDefinition::COUNT, 60, 'financial.invoices.create'),
            new ReportMetricDefinition('invoiced_amount', 'Amount invoiced', ReportMetricDefinition::MONEY, 60, 'financial.invoices.create'),
        ];
    }

    public function compute(string $tenantId, string $metricKey, string $from, string $to): array
    {
        $base = DB::table('financial_invoices')->where('tenant_id', $tenantId)->whereNotNull('approved_at')
            ->whereRaw("(approved_at AT TIME ZONE 'UTC')::date BETWEEN ? AND ?", [$from, $to])
            ->where('status', '<>', 'cancelled');

        if ($metricKey === 'invoices_issued') {
            return $base->selectRaw("(approved_at AT TIME ZONE 'UTC')::date AS day, COUNT(*) AS n")->groupByRaw('1')->orderByRaw('1')->get()
                ->map(fn ($r) => new SeriesPointDTO((string) $r->day, '', (int) $r->n))->all();
        }
        if ($metricKey === 'invoiced_amount') {
            return $base->selectRaw("(approved_at AT TIME ZONE 'UTC')::date AS day, currency, SUM(total_minor) AS v")->groupByRaw('1, 2')->orderByRaw('1')->get()
                ->map(fn ($r) => new SeriesPointDTO((string) $r->day, (string) $r->currency, (int) $r->v, (string) $r->currency))->all();
        }

        return [];
    }
}
