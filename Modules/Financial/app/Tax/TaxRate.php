<?php

declare(strict_types=1);

namespace Modules\Financial\Tax;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class TaxRate extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'financial_tax_rates';

    protected $fillable = ['name', 'rate', 'is_compound', 'is_default', 'sort_order'];

    protected $casts = ['is_compound' => 'boolean', 'is_default' => 'boolean', 'sort_order' => 'integer'];
}
