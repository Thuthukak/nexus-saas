<?php

declare(strict_types=1);

namespace App\Platform\Domains\Certificates;

use App\Platform\Domains\TlsPolicy;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Caddy on-demand TLS issues a certificate on the first handshake for a hostname, after asking /_internal/tls-allowed.
 * This issuer triggers that handshake and treats a completed, certificate-verified HTTPS exchange as "installed".
 * It re-checks TlsPolicy itself so no code path can warm up an ineligible hostname. The response body is discarded.
 */
final class CaddyOnDemandIssuer implements CertificateIssuer
{
    public function __construct(private readonly TlsPolicy $policy)
    {
    }

    public function ensureCertificate(string $hostname): bool
    {
        if (! $this->policy->allows($hostname)) {
            return false;
        }
        try {
            Http::timeout((int) config('domains.warmup_timeout', 25))->connectTimeout(10)->withoutRedirecting()->get("https://{$hostname}/");

            return true;   // any HTTP status means the TLS handshake verified
        } catch (Throwable) {
            return false;
        }
    }
}
