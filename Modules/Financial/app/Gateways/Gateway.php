<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

enum Gateway: string
{
    case Paysharp = 'paysharp';
    case Paystack = 'paystack';
}
