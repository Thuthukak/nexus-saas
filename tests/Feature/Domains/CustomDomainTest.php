<?php

use App\Kernel\Dtos\TenantRoutingChanged;
use App\Platform\Domains\Certificates\CertificateIssuer;
use App\Platform\Domains\CustomDomainService;
use App\Platform\Domains\Dns\DnsResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

require_once __DIR__.'/../Core/CoreTestHelpers.php';
require_once __DIR__.'/../Core/CoreHttpHelpers.php';

uses(TestCase::class, DatabaseTransactions::class);

/** Controllable DNS: tests set records and the certificate outcome. */
final class CdWorld implements DnsResolver, CertificateIssuer
{
    public array $cname = [];
    public array $txt = [];
    public bool $certOk = true;
    public array $certFor = [];

    public function cname(string $host): array
    {
        return $this->cname[$host] ?? [];
    }

    public function txt(string $host): array
    {
        return $this->txt[$host] ?? [];
    }

    public function ensureCertificate(string $hostname): bool
    {
        $this->certFor[] = $hostname;

        return $this->certOk;
    }
}

function cdWorld(): CdWorld
{
    $w = new CdWorld();
    app()->instance(DnsResolver::class, $w);
    app()->instance(CertificateIssuer::class, $w);
    app()->forgetInstance(CustomDomainService::class);

    return $w;
}

/** Tenant on Enterprise (custom domains allowed) unless $plan says otherwise; signed in as its admin. */
function cdTenant(string $sub, string $plan = 'enterprise'): array
{
    [$id, $admin] = coreHttpTenant($sub);
    DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['plan_id' => DB::table('plans')->where('key', $plan)->value('id')]);
    test()->actingAs($admin, 'workspace');

    return [$id, $admin];
}

function cdUrl(string $sub, string $id, string $suffix = ''): string
{
    return coreHost($sub, "/tenants/{$id}/domain{$suffix}");
}

/** Make DNS carry both required records for the tenant's pending domain. */
function cdPublishDns(CdWorld $w, string $tenantId): void
{
    $row = DB::table('tenant_domains')->where('tenant_id', $tenantId)->first();
    $w->cname[$row->domain] = [$row->cname_target];
    $w->txt['_butter-verify.'.$row->domain] = ['butter-verify='.$row->verification_token];
}

it('refuses Starter and Professional tenants and keeps them on their subdomain', function () {
    cdWorld();
    foreach (['starter', 'professional'] as $plan) {
        [$id] = cdTenant("cd{$plan}", $plan);
        $this->postJson(cdUrl("cd{$plan}", $id), ['custom_domain' => 'app.client.co.za'])->assertForbidden();
        expect(DB::table('tenant_domains')->where('tenant_id', $id)->count())->toBe(0);
    }
});

it('registers a pending domain with a CNAME target and TXT token', function () {
    cdWorld();
    [$id] = cdTenant('cdone');
    $r = $this->postJson(cdUrl('cdone', $id), ['custom_domain' => '  App.Client-One.CO.ZA '])->assertCreated()
        ->assertJsonPath('custom_domain', 'app.client-one.co.za')->assertJsonPath('verification_status', 'pending')
        ->assertJsonPath('cname_target', 'cdone.platform.test');
    expect($r->json('verification_token'))->toMatch('/^[0-9a-f]{32}$/')->and($r->json('records.1.value'))->toBe('butter-verify='.$r->json('verification_token'));
    $row = DB::table('tenant_domains')->where('tenant_id', $id)->first();
    expect($row->verified_at)->toBeNull()->and((bool) $row->is_active)->toBeFalse();
});

it('does not resolve a pending domain to the workspace', function () {
    cdWorld();
    [$id] = cdTenant('cdtwo');
    $this->postJson(cdUrl('cdtwo', $id), ['custom_domain' => 'app.client-two.co.za'])->assertCreated();
    $this->get('http://app.client-two.co.za/login')->assertNotFound();
});

it('validates domains: platform hosts, IPs, paths, wildcards and junk', function () {
    cdWorld();
    [$id] = cdTenant('cdthree');
    foreach (['platform.test', 'x.platform.test', 'admin.platform.test', '10.0.0.1', 'https://a.example.com/x', '*.example.com', 'localhost', ''] as $bad) {
        $this->postJson(cdUrl('cdthree', $id), ['custom_domain' => $bad])->assertStatus(422);
    }
    expect(DB::table('tenant_domains')->count())->toBe(0);
});

it('stays pending until BOTH records exist, then activates and routes to the workspace', function () {
    $w = cdWorld();
    [$id] = cdTenant('cdfour');
    $this->postJson(cdUrl('cdfour', $id), ['custom_domain' => 'app.client-four.co.za'])->assertCreated();
    $row = DB::table('tenant_domains')->where('tenant_id', $id)->first();

    $this->postJson(cdUrl('cdfour', $id, '/verify'))->assertOk()->assertJsonPath('verification_status', 'pending')->assertJsonPath('checks', ['cname' => false, 'txt' => false]);
    $w->cname[$row->domain] = [$row->cname_target];
    $this->postJson(cdUrl('cdfour', $id, '/verify'))->assertOk()->assertJsonPath('verification_status', 'pending')->assertJsonPath('checks', ['cname' => true, 'txt' => false]);
    expect($w->certFor)->toBe([])->and(DB::table('tenant_domains')->where('tenant_id', $id)->value('verified_at'))->toBeNull();   // no certificate for an unverified domain

    Event::fake([TenantRoutingChanged::class]);
    $w->txt['_butter-verify.'.$row->domain] = ['butter-verify='.$row->verification_token];
    $this->postJson(cdUrl('cdfour', $id, '/verify'))->assertOk()->assertJsonPath('verification_status', 'active')->assertJsonPath('verification_token', null);
    expect($w->certFor)->toBe([$row->domain]);
    Event::assertDispatched(TenantRoutingChanged::class, fn ($e) => $e->payload()->action === 'activated' && $e->payload()->customDomain === $row->domain);

    coreAsGuest();
    $this->get("http://{$row->domain}/login")->assertOk();            // custom domain routes to the tenant
    $this->get(coreHost('cdfour', '/login'))->assertOk();             // the platform subdomain still works
});

it('wrong TXT token never verifies', function () {
    $w = cdWorld();
    [$id] = cdTenant('cdfive');
    $this->postJson(cdUrl('cdfive', $id), ['custom_domain' => 'app.client-five.co.za'])->assertCreated();
    $row = DB::table('tenant_domains')->where('tenant_id', $id)->first();
    $w->cname[$row->domain] = [$row->cname_target];
    $w->txt['_butter-verify.'.$row->domain] = ['butter-verify=not-the-token'];
    $this->postJson(cdUrl('cdfive', $id, '/verify'))->assertOk()->assertJsonPath('verification_status', 'pending');
    expect($w->certFor)->toBe([]);
});

it('keeps a verified domain inactive when the certificate is not ready, and activates it on a later sweep', function () {
    $w = cdWorld();
    $w->certOk = false;
    [$id] = cdTenant('cdsix');
    $this->postJson(cdUrl('cdsix', $id), ['custom_domain' => 'app.client-six.co.za'])->assertCreated();
    cdPublishDns($w, $id);

    $this->postJson(cdUrl('cdsix', $id, '/verify'))->assertOk()->assertJsonPath('verification_status', 'verified');
    $this->get('http://app.client-six.co.za/login')->assertNotFound();   // verified but no certificate yet: not routed

    $w->certOk = true;
    $this->artisan('domains:sweep')->assertSuccessful();
    coreAsGuest();
    expect((bool) DB::table('tenant_domains')->where('tenant_id', $id)->value('is_active'))->toBeTrue();
    $this->get('http://app.client-six.co.za/login')->assertOk();
});

it('sweeps pending domains automatically and expires stale unverified requests', function () {
    $w = cdWorld();
    [$id] = cdTenant('cdseven');
    $this->postJson(cdUrl('cdseven', $id), ['custom_domain' => 'app.client-seven.co.za'])->assertCreated();
    cdPublishDns($w, $id);
    $this->artisan('domains:sweep')->assertSuccessful();
    expect((bool) DB::table('tenant_domains')->where('tenant_id', $id)->value('is_active'))->toBeTrue();

    [$id2] = cdTenant('cdeight');
    $this->postJson(cdUrl('cdeight', $id2), ['custom_domain' => 'app.client-eight.co.za'])->assertCreated();
    DB::table('tenant_domains')->where('tenant_id', $id2)->update(['created_at' => now()->subDays(8)]);
    $this->artisan('domains:sweep')->assertSuccessful();
    expect(DB::table('tenant_domains')->where('tenant_id', $id2)->exists())->toBeFalse();
});

it('allows one custom domain per tenant and is idempotent for the same request', function () {
    cdWorld();
    [$id] = cdTenant('cdnine');
    $a = $this->postJson(cdUrl('cdnine', $id), ['custom_domain' => 'app.client-nine.co.za'])->assertCreated()->json('verification_token');
    $b = $this->postJson(cdUrl('cdnine', $id), ['custom_domain' => 'APP.client-nine.co.za'])->assertCreated()->json('verification_token');
    expect($b)->toBe($a);
    $this->postJson(cdUrl('cdnine', $id), ['custom_domain' => 'other.client-nine.co.za'])->assertStatus(409);
});

it('refuses a domain another tenant has verified, but an unverified claim cannot block the real owner', function () {
    $w = cdWorld();
    [$a] = cdTenant('cdten');
    $this->postJson(cdUrl('cdten', $a), ['custom_domain' => 'shared.example-corp.co.za'])->assertCreated();   // squatter, unverified

    [$b] = cdTenant('cdeleven');
    $this->postJson(cdUrl('cdeleven', $b), ['custom_domain' => 'shared.example-corp.co.za'])->assertCreated();  // real owner takes over the pending name
    expect(DB::table('tenant_domains')->where('tenant_id', $a)->exists())->toBeFalse();
    cdPublishDns($w, $b);
    $this->postJson(cdUrl('cdeleven', $b, '/verify'))->assertOk()->assertJsonPath('verification_status', 'active');

    [$c] = cdTenant('cdtwelve');
    $this->postJson(cdUrl('cdtwelve', $c), ['custom_domain' => 'shared.example-corp.co.za'])->assertStatus(409);
});

it('cannot reach another tenant by putting its id in the path', function () {
    cdWorld();
    [$idA] = cdTenant('cdthirteen');
    [$idB] = cdTenant('cdfourteen');
    $this->postJson(cdUrl('cdfourteen', $idA), ['custom_domain' => 'a.client-x.co.za'])->assertNotFound();
    $this->getJson(cdUrl('cdfourteen', $idA))->assertNotFound();
    $this->deleteJson(cdUrl('cdfourteen', $idA))->assertNotFound();
    expect(DB::table('tenant_domains')->count())->toBe(0);
});

it('lets only Tenant Admins manage the domain', function () {
    cdWorld();
    [$id] = cdTenant('cdfifteen');
    $plain = coreHttpPlainUser('cdfifteen');
    $this->actingAs($plain, 'workspace');
    $this->postJson(cdUrl('cdfifteen', $id), ['custom_domain' => 'a.client-y.co.za'])->assertForbidden();
    $this->getJson(coreHost('cdfifteen', '/domain-settings'))->assertForbidden();
});

it('removes the domain and leaves the platform subdomain working', function () {
    $w = cdWorld();
    [$id] = cdTenant('cdsixteen');
    $this->postJson(cdUrl('cdsixteen', $id), ['custom_domain' => 'app.client-sixteen.co.za'])->assertCreated();
    cdPublishDns($w, $id);
    $this->postJson(cdUrl('cdsixteen', $id, '/verify'))->assertOk();
    $this->deleteJson(cdUrl('cdsixteen', $id))->assertOk();
    expect(DB::table('tenant_domains')->where('tenant_id', $id)->exists())->toBeFalse();
    $this->get('http://app.client-sixteen.co.za/login')->assertNotFound();
    coreAsGuest();
    $this->get(coreHost('cdsixteen', '/login'))->assertOk();
});

it('does not serve tenant domain routes on the admin host', function () {
    cdWorld();
    [$id] = cdTenant('cdseventeen');
    $this->getJson("http://admin.platform.test/tenants/{$id}/domain")->assertNotFound();
});

it('sets session cookies for the exact custom host, never a parent domain', function () {
    $w = cdWorld();
    [$id, $admin] = cdTenant('cdeighteen');
    $this->postJson(cdUrl('cdeighteen', $id), ['custom_domain' => 'app.client-eighteen.co.za'])->assertCreated();
    cdPublishDns($w, $id);
    $this->postJson(cdUrl('cdeighteen', $id, '/verify'))->assertOk();

    $res = $this->get('http://app.client-eighteen.co.za/login');
    foreach ($res->headers->getCookies() as $cookie) {
        expect($cookie->getDomain())->toBeNull();
    }
});

describe('TLS eligibility', function () {
    beforeEach(function () {
        config(['domains.tls_check_key' => 'ask-secret']);
    });

    function cdAsk(string $domain, ?string $key = 'ask-secret')
    {
        return test()->get('http://admin.platform.test/_internal/tls-allowed?'.http_build_query(array_filter(['domain' => $domain, 'key' => $key], fn ($v) => $v !== null)));
    }

    it('allows an active tenant subdomain and a verified entitled custom domain only', function () {
        $w = cdWorld();
        [$id] = cdTenant('cdnineteen');
        cdAsk('cdnineteen.platform.test')->assertOk();
        cdAsk('unknown.platform.test')->assertForbidden();
        cdAsk('platform.test')->assertForbidden();
        cdAsk('admin.platform.test')->assertForbidden();
        cdAsk('random.example.org')->assertForbidden();

        $this->postJson(cdUrl('cdnineteen', $id), ['custom_domain' => 'app.client-nineteen.co.za'])->assertCreated();
        cdAsk('app.client-nineteen.co.za')->assertForbidden();                    // pending
        cdPublishDns($w, $id);
        $this->postJson(cdUrl('cdnineteen', $id, '/verify'))->assertOk();
        cdAsk('app.client-nineteen.co.za')->assertOk();                           // verified + active

        DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['plan_id' => DB::table('plans')->where('key', 'starter')->value('id')]);
        cdAsk('app.client-nineteen.co.za')->assertForbidden();                    // plan lost: no more certificates

        DB::table('tenant_subscriptions')->where('tenant_id', $id)->update(['plan_id' => DB::table('plans')->where('key', 'enterprise')->value('id')]);
        DB::table('tenants')->where('id', $id)->update(['status' => 'suspended']);
        cdAsk('app.client-nineteen.co.za')->assertForbidden();                    // suspended tenant
        cdAsk('cdnineteen.platform.test')->assertForbidden();
    });

    it('refuses a wrong, missing or unset key and malformed hosts', function () {
        cdWorld();
        [$id] = cdTenant('cdtwenty');
        cdAsk('cdtwenty.platform.test', 'wrong')->assertForbidden();
        cdAsk('cdtwenty.platform.test', null)->assertForbidden();
        cdAsk('cdtwenty.platform.test/../x')->assertForbidden();
        config(['domains.tls_check_key' => '']);
        cdAsk('cdtwenty.platform.test', '')->assertForbidden();
    });

    it('is not reachable from a tenant host', function () {
        cdWorld();
        cdTenant('cdtwentyone');
        $this->get(coreHost('cdtwentyone', '/_internal/tls-allowed?domain=cdtwentyone.platform.test&key=ask-secret'))->assertNotFound();
    });
});
