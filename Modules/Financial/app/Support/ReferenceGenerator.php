<?php

declare(strict_types=1);

namespace Modules\Financial\Support;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Gap-free per-tenant references (QUO-000001, INV-000001), allocated atomically in the caller's transaction. */
final class ReferenceGenerator
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    public function next(string $key, string $prefix): string
    {
        $row = DB::selectOne(
            'INSERT INTO financial_sequences (tenant_id, key, next_value) VALUES (?, ?, 1)
             ON CONFLICT (tenant_id, key) DO UPDATE SET next_value = financial_sequences.next_value + 1
             RETURNING next_value',
            [$this->context->requireId(), $key],
        );

        return sprintf('%s-%06d', $prefix, $row->next_value);
    }
}
