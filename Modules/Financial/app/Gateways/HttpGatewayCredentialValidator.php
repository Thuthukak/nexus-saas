<?php

declare(strict_types=1);

namespace Modules\Financial\Gateways;

use Illuminate\Support\Facades\Http;
use Throwable;

final class HttpGatewayCredentialValidator implements GatewayCredentialValidator
{
    public function validate(Gateway $gateway, string $apiKey, string $apiSecret): bool
    {
        $url = config("financial.gateways.{$gateway->value}.test_url");
        if (! is_string($url) || $url === '' || ! str_starts_with($url, 'https://')) {
            return false; // unknown or insecure endpoint: fail closed
        }

        try {
            $request = Http::withToken($apiSecret)
                ->withHeaders(['X-Api-Key' => $apiKey])
                ->acceptJson()
                ->timeout((int) config('financial.gateway_timeout_seconds', 10))
                ->withoutRedirecting();

            return $request->get($url)->successful();
        } catch (Throwable) {
            return false; // the message could carry request details: report only "not validated"
        }
    }
}
