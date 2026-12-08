<?php

declare(strict_types=1);

namespace App\Platform\Domains;

use Illuminate\Support\Facades\DB;

/**
 * The single answer to "may a certificate be issued for this hostname?". Yes only for
 *   - the platform subdomain of an ACTIVE tenant, or
 *   - a VERIFIED custom domain mapped to an active tenant whose plan still allows custom domains.
 * Never for the root domain, the control plane, unverified/pending domains, suspended or cancelled tenants, or anything unknown.
 */
final class TlsPolicy
{
    public function __construct(private readonly CustomDomainService $domains)
    {
    }

    public function allows(string $host): bool
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9.-]+$/D', $host) !== 1) {
            return false;
        }
        $root = strtolower((string) config('tenancy.root_domain'));
        $control = strtolower((string) config('tenancy.control_plane_host'));
        if ($host === $root || $host === $control) {
            return false;
        }

        if (str_ends_with($host, '.'.$root)) {
            $sub = substr($host, 0, -strlen('.'.$root));

            return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $sub) === 1
                && DB::table('tenants')->where('subdomain', $sub)->where('status', 'active')->exists();
        }

        $row = DB::table('tenant_domains as d')->join('tenants as t', 't.id', '=', 'd.tenant_id')
            ->where('d.domain', $host)->whereNotNull('d.verified_at')->where('t.status', 'active')->first(['d.tenant_id']);

        return $row !== null && $this->domains->entitled($row->tenant_id);
    }
}
