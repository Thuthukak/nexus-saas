<?php

declare(strict_types=1);

namespace Modules\Financial\Tax;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class TaxRateService
{
    /** @return Collection<int, TaxRate> in application order */
    public function all(): Collection
    {
        return TaxRate::query()->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /** @param array{name:string,rate:numeric-string|int|float,is_compound:bool,is_default:bool} $data */
    public function create(array $data): TaxRate
    {
        return DB::transaction(function () use ($data) {
            $this->lock();
            if ($data['is_default']) {
                TaxRate::query()->where('is_default', true)->update(['is_default' => false]);
            }
            $rate = TaxRate::create($data + ['sort_order' => 0]);
            $this->reorder();

            return $rate->refresh();
        });
    }

    public function update(TaxRate $rate, array $data): TaxRate
    {
        return DB::transaction(function () use ($rate, $data) {
            $this->lock();
            if ($data['is_default']) {
                TaxRate::query()->where('is_default', true)->where('id', '!=', $rate->id)->update(['is_default' => false]);
            }
            $rate->update($data);
            $this->reorder();

            return $rate->refresh();
        });
    }

    public function delete(TaxRate $rate): void
    {
        DB::transaction(function () use ($rate) {
            $this->lock();
            $rate->delete();
            $this->reorder();
        });
    }

    /** Recompute sort_order from the compound rule. Called inside the writing transaction. */
    public function reorder(): void
    {
        $rows = TaxRate::query()->get(['id', 'is_compound', 'created_at'])
            ->map(fn ($r) => ['id' => $r->id, 'is_compound' => $r->is_compound, 'created' => $r->created_at?->getTimestamp() ?? 0])
            ->all();

        foreach (CompoundOrdering::order($rows) as $i => $id) {
            TaxRate::query()->whereKey($id)->update(['sort_order' => $i]);
        }
    }

    /** Serialise tax writes per tenant so the default switch and reorder cannot interleave. */
    private function lock(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['financial-tax:'.app(\App\Tenancy\TenantContext::class)->requireId()]);
    }
}
