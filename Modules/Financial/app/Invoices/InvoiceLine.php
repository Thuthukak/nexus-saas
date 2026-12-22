<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class InvoiceLine extends Model
{
    use BelongsToTenant;

    protected $table = 'financial_invoice_lines';

    protected $guarded = [];

    public $timestamps = false;
}
