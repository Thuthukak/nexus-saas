<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class QuotationTax extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_quotation_taxes';

    protected $guarded = [];

    public $timestamps = false;
}
