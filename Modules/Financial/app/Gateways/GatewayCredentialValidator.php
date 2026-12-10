<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

/** Checks a key pair against the gateway's own test endpoint. Never throws, never logs the credentials. */
interface GatewayCredentialValidator
{
    public function validate(Gateway $gateway, string $apiKey, string $apiSecret): bool;
}
