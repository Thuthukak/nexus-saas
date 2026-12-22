<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class QuotationLine extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_quotation_lines';

    protected $guarded = [];

    public $timestamps = false;
}
