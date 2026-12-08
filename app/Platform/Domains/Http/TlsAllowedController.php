<?php

declare(strict_types=1);

namespace App\Platform\Domains\Http;

use App\Platform\Domains\TlsPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Caddy on-demand TLS `ask` endpoint: GET /_internal/tls-allowed?domain=<host>&key=<secret> on the admin host.
 * 200 = issue; anything else = refuse. Reveals nothing about why.
 */
final class TlsAllowedController
{
    public function __construct(private readonly TlsPolicy $policy)
    {
    }

    public function __invoke(Request $request): Response
    {
        $secret = (string) config('domains.tls_check_key');
        $given = $request->query('key');
        $domain = $request->query('domain');

        if ($secret === '' || ! is_string($given) || ! hash_equals($secret, $given) || ! is_string($domain) || ! $this->policy->allows($domain)) {
            return response('', 403);
        }

        return response('', 200);
    }
}
