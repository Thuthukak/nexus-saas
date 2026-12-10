<?php

declare(strict_types=1);

namespace Modules\Financial\Permissions;

final class FinancialPermissions
{
    public const SETTINGS_MANAGE = 'financial.settings.manage';
    public const QUOTATIONS_CREATE = 'financial.quotations.create';
    public const QUOTATIONS_CONVERT = 'financial.quotations.convert';
    public const INVOICES_CREATE = 'financial.invoices.create';
    public const PAYMENTS_VERIFY = 'financial.payments.verify';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::SETTINGS_MANAGE, self::QUOTATIONS_CREATE, self::QUOTATIONS_CONVERT, self::INVOICES_CREATE, self::PAYMENTS_VERIFY];
    }
}
