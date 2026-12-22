<?php

declare(strict_types=1);

namespace Modules\Financial\Quotations;

/** A business-rule refusal: the request was valid but the quotation is in the wrong state (HTTP 409). */
final class QuotationRuleViolation extends \RuntimeException
{
}
