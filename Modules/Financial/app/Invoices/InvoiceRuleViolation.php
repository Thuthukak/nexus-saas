<?php

declare(strict_types=1);

namespace Modules\Financial\Invoices;

/** A business-rule refusal (HTTP 409). */
final class InvoiceRuleViolation extends \RuntimeException
{
}
