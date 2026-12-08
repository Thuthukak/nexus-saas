<?php

declare(strict_types=1);

namespace App\Platform\Domains\Dns;

interface DnsResolver
{
    /** @return list<string> CNAME targets of $host (one hop), lowercase, no trailing dot. Empty on NXDOMAIN or failure. */
    public function cname(string $host): array;

    /** @return list<string> TXT strings at $host. Empty on NXDOMAIN or failure. */
    public function txt(string $host): array;
}
