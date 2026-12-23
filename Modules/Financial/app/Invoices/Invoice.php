<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Invoice extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_invoices';

    protected $guarded = [];

    protected $casts = [
        'customer_id' => 'integer', 'subtotal_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer',
        'paid_total_minor' => 'integer', 'due_date' => 'date:Y-m-d', 'approved_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'invoice_id')->orderBy('position');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(InvoiceTax::class, 'invoice_id')->orderBy('position');
    }
}
