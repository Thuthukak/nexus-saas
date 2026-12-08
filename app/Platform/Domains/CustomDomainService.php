<?php

declare(strict_types=1);

namespace App\Platform\Domains;

use App\Kernel\Dtos\TenantRoutingChanged;
use App\Kernel\Dtos\TenantRoutingChangedDTO;
use App\Platform\Domains\Certificates\CertificateIssuer;
use App\Platform\Domains\Dns\DnsResolver;
use App\Platform\Domains\Dns\DnsVerification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * CustomDomainMapping. pending (DNS not proven) -> verified (CNAME AND TXT both found) -> active (certificate installed, routing on).
 * The platform subdomain is never touched: it keeps resolving to the same tenant throughout.
 */
final class CustomDomainService
{
    public function __construct(private readonly DnsResolver $dns, private readonly CertificateIssuer $certificates)
    {
    }

    /** Active/past-due subscription whose plan allows a custom domain (data-driven: plan_limits.custom_domain_allowed). */
    public function entitled(string $tenantId): bool
    {
        return (bool) DB::table('tenants as t')
            ->join('tenant_subscriptions as s', 's.tenant_id', '=', 't.id')
            ->join('plan_limits as pl', fn ($j) => $j->on('pl.plan_id', '=', 's.plan_id')->on('pl.currency', '=', 't.billing_currency'))
            ->where('t.id', $tenantId)->whereIn('s.status', ['active', 'past_due'])->value('pl.custom_domain_allowed');
    }

    /** @return array<string,mixed> the status payload, including the DNS records to create */
    public function request(string $tenantId, string $input): array
    {
        try {
            $domain = DomainName::normalise($input, [(string) config('tenancy.root_domain'), (string) config('tenancy.control_plane_host')]);
        } catch (InvalidArgumentException $e) {
            throw CustomDomainException::invalid($e->getMessage());
        }

        DB::transaction(function () use ($tenantId, $domain) {
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first(['id', 'status', 'subdomain']) ?? throw CustomDomainException::notFound();
            if ($tenant->status !== 'active') {
                throw CustomDomainException::inactiveTenant();
            }
            if (! $this->entitled($tenantId)) {
                throw CustomDomainException::notEntitled();
            }
            $mine = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first(['domain']);
            if ($mine !== null) {
                if ($mine->domain === $domain) {
                    return;   // same request again: idempotent
                }
                throw CustomDomainException::alreadyHasOne();
            }
            if (DB::table('tenant_domains')->where('domain', $domain)->whereNotNull('verified_at')->exists()) {
                throw CustomDomainException::taken();
            }
            // An unverified claim proves nothing, so it cannot block the real owner: the DNS proof decides.
            DB::table('tenant_domains')->where('domain', $domain)->whereNull('verified_at')->delete();

            DB::table('tenant_domains')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'domain' => $domain,
                'verification_token' => bin2hex(random_bytes(16)), 'cname_target' => $this->cnameTarget($tenant->subdomain),
                'verified_at' => null, 'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->status($tenantId) ?? throw CustomDomainException::notFound();
    }

    /** @return array<string,mixed>|null */
    public function status(string $tenantId): ?array
    {
        $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first();
        if ($row === null) {
            return null;
        }
        $label = (string) config('domains.verify_label', '_butter-verify');

        return [
            'custom_domain' => $row->domain,
            'verification_status' => $row->is_active ? 'active' : ($row->verified_at !== null ? 'verified' : 'pending'),
            'cname_target' => $row->cname_target,
            // The token is only needed until the domain is verified.
            'verification_token' => $row->verified_at === null ? $row->verification_token : null,
            'records' => $row->verified_at === null ? DnsVerification::instructions($row->domain, $row->cname_target, $row->verification_token, $label) : [],
            'verified_at' => $row->verified_at,
        ];
    }

    /** Check DNS now; on success verify and, if possible, activate. @return array<string,mixed> */
    public function verify(string $tenantId): array
    {
        $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first() ?? throw CustomDomainException::notFound();

        if ($row->is_active) {
            return ($this->status($tenantId) ?? []) + ['checks' => ['cname' => true, 'txt' => true]];
        }
        $checks = DnsVerification::check($this->dns, $row->domain, $row->cname_target, $row->verification_token, (string) config('domains.verify_label', '_butter-verify'));

        if ($checks['cname'] && $checks['txt']) {
            DB::table('tenant_domains')->where('id', $row->id)->whereNull('verified_at')->update(['verified_at' => now(), 'updated_at' => now()]);
            $this->activate($tenantId);
        }

        return ($this->status($tenantId) ?? []) + ['checks' => $checks];
    }

    /** Install the certificate and switch routing on. Only ever for a verified domain of an active, entitled tenant. */
    public function activate(string $tenantId): bool
    {
        $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->whereNotNull('verified_at')->first();
        if ($row === null || $row->is_active) {
            return $row !== null;
        }
        $tenantActive = DB::table('tenants')->where('id', $tenantId)->where('status', 'active')->exists();
        if (! $tenantActive || ! $this->entitled($tenantId) || ! $this->certificates->ensureCertificate($row->domain)) {
            return false;
        }

        $changed = DB::table('tenant_domains')->where('id', $row->id)->whereNotNull('verified_at')->where('is_active', false)
            ->update(['is_active' => true, 'updated_at' => now()]);
        if ($changed > 0) {
            event(new TenantRoutingChanged(new TenantRoutingChangedDTO($tenantId, $row->domain, 'activated')));
        }

        return true;
    }

    public function remove(string $tenantId): void
    {
        $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first() ?? throw CustomDomainException::notFound();
        DB::table('tenant_domains')->where('id', $row->id)->delete();   // the platform subdomain is a tenants column, so it is untouched
        if ($row->is_active) {
            event(new TenantRoutingChanged(new TenantRoutingChangedDTO($tenantId, $row->domain, 'deactivated')));
        }
    }

    /**
     * Scheduled sweep: expire stale unverified requests, verify pending ones, and (re)activate verified-but-inactive domains
     * (certificate not ready earlier, or the plan was restored). @return array{expired:int, verified:int, activated:int}
     */
    public function sweep(int $limit = 200): array
    {
        $expired = DB::table('tenant_domains')->whereNull('verified_at')->where('created_at', '<', now()->subDays((int) config('domains.pending_ttl_days', 7)))->delete();
        $verified = 0;
        $activated = 0;

        $rows = DB::table('tenant_domains')->where('is_active', false)->orderBy('updated_at')->limit($limit)->get(['tenant_id', 'verified_at']);
        foreach ($rows as $r) {
            try {
                if ($r->verified_at === null) {
                    $res = $this->verify($r->tenant_id);
                    $verified += $res['verification_status'] !== 'pending' ? 1 : 0;
                    $activated += $res['verification_status'] === 'active' ? 1 : 0;
                } elseif ($this->recheckDns($r->tenant_id) && $this->activate($r->tenant_id) && DB::table('tenant_domains')->where('tenant_id', $r->tenant_id)->where('is_active', true)->exists()) {
                    $activated++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
            DB::table('tenant_domains')->where('tenant_id', $r->tenant_id)->update(['updated_at' => now()]);   // rotate: a stuck row cannot starve the rest
        }

        return ['expired' => $expired, 'verified' => $verified, 'activated' => $activated];
    }

    /** A verified domain must still point at us before it is switched on again. */
    private function recheckDns(string $tenantId): bool
    {
        $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first();

        return $row !== null && DnsVerification::cnameReaches($this->dns, $row->domain, $row->cname_target);
    }

    private function cnameTarget(string $subdomain): string
    {
        $fixed = config('domains.cname_target');

        return is_string($fixed) && $fixed !== '' ? strtolower($fixed) : strtolower($subdomain.'.'.config('tenancy.root_domain'));
    }
}
