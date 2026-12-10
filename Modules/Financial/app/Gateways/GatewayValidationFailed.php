<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

final class GatewayValidationFailed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The supplied credentials could not be validated with the gateway');
    }
}
