<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Quotation extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_quotations';

    protected $guarded = [];

    protected $casts = [
        'customer_id' => 'integer', 'subtotal_minor' => 'integer', 'tax_minor' => 'integer', 'total_minor' => 'integer',
        'valid_until' => 'date:Y-m-d', 'sent_at' => 'datetime', 'accepted_at' => 'datetime', 'declined_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(QuotationLine::class, 'quotation_id')->orderBy('position');
    }

    public function taxes(): HasMany
    {
        return $this->hasMany(QuotationTax::class, 'quotation_id')->orderBy('position');
    }

    public function state(): QuotationStatus
    {
        return QuotationStatus::from($this->status);
    }

    public function isExpired(): bool
    {
        return $this->valid_until->endOfDay()->isPast();
    }
}
