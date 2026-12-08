<?php

use App\Platform\Domains\Dns\DnsResolver;
use App\Platform\Domains\Dns\DnsVerification;
use App\Platform\Domains\DomainName;

const CD_HOSTS = ['pendagraphics.co.za', 'admin.pendagraphics.co.za'];

function cdDns(array $cname = [], array $txt = []): DnsResolver
{
    return new class($cname, $txt) implements DnsResolver {
        public function __construct(private array $c, private array $t)
        {
        }

        public function cname(string $host): array
        {
            return $this->c[$host] ?? [];
        }

        public function txt(string $host): array
        {
            return $this->t[$host] ?? [];
        }
    };
}

it('normalises valid domains', function () {
    expect(DomainName::normalise('  App.Client-Domain.CO.ZA.  ', CD_HOSTS))->toBe('app.client-domain.co.za');
    expect(DomainName::normalise('portal.example.com', CD_HOSTS))->toBe('portal.example.com');
    expect(DomainName::normalise('xn--bcher-kva.example.com', CD_HOSTS))->toBe('xn--bcher-kva.example.com');
});

it('rejects anything that is not a plain public hostname', function () {
    foreach ([
        '', 'localhost', 'example', 'single', 'https://app.example.com', 'app.example.com/path', 'app.example.com:8080', '*.example.com', 'user@example.com',
        'app_x.example.com', '-bad.example.com', 'bad-.example.com', 'a..example.com', '127.0.0.1', '10.0.0.1', '1.2.3.4', '[::1]', 'app.example.123', 'x.internal', 'x.local',
        "app.exa\nmple.com", 'app example.com', str_repeat('a', 64).'.example.com', str_repeat('a.', 130).'com',
    ] as $bad) {
        expect(fn () => DomainName::normalise($bad, CD_HOSTS))->toThrow(InvalidArgumentException::class);
    }
});

it('refuses platform hosts, their subdomains, and bare public suffixes', function () {
    foreach (['pendagraphics.co.za', 'admin.pendagraphics.co.za', 'acme.pendagraphics.co.za', 'x.admin.pendagraphics.co.za', 'PENDAGRAPHICS.CO.ZA', 'co.za', 'org.za', 'co.uk'] as $bad) {
        expect(fn () => DomainName::normalise($bad, CD_HOSTS))->toThrow(InvalidArgumentException::class);
    }
    expect(DomainName::normalise('notpendagraphics.co.za', CD_HOSTS))->toBe('notpendagraphics.co.za');   // suffix match is on a label boundary
});

it('verifies only when BOTH the CNAME and the TXT token are present', function () {
    $d = 'app.client.co.za';
    $t = 'abc123';
    $target = 'acme.pendagraphics.co.za';
    $both = cdDns([$d => [$target]], ["_butter-verify.{$d}" => ["butter-verify={$t}"]]);
    expect(DnsVerification::check($both, $d, $target, $t))->toBe(['cname' => true, 'txt' => true]);

    expect(DnsVerification::check(cdDns([$d => [$target]]), $d, $target, $t))->toBe(['cname' => true, 'txt' => false]);
    expect(DnsVerification::check(cdDns([], ["_butter-verify.{$d}" => ["butter-verify={$t}"]]), $d, $target, $t))->toBe(['cname' => false, 'txt' => true]);
    expect(DnsVerification::check(cdDns(), $d, $target, $t))->toBe(['cname' => false, 'txt' => false]);
});

it('rejects a wrong or partial token and an empty token', function () {
    $d = 'app.client.co.za';
    $txt = fn ($v) => cdDns([], ["_butter-verify.{$d}" => [$v]]);
    expect(DnsVerification::txtHasToken($txt('butter-verify=other'), "_butter-verify.{$d}", 'abc123'))->toBeFalse();
    expect(DnsVerification::txtHasToken($txt('butter-verify=abc1234'), "_butter-verify.{$d}", 'abc123'))->toBeFalse();
    expect(DnsVerification::txtHasToken($txt('abc123'), "_butter-verify.{$d}", 'abc123'))->toBeFalse();
    expect(DnsVerification::txtHasToken($txt('butter-verify='), "_butter-verify.{$d}", ''))->toBeFalse();
    expect(DnsVerification::txtHasToken($txt('"butter-verify=abc123"'), "_butter-verify.{$d}", 'abc123'))->toBeTrue();   // some providers quote
});

it('follows a CNAME chain of up to five hops and stops on loops', function () {
    $target = 'acme.pendagraphics.co.za';
    $chain = cdDns(['a.client.co.za' => ['cdn.proxy.net.'], 'cdn.proxy.net' => ['edge.proxy.net'], 'edge.proxy.net' => ['ACME.pendagraphics.co.za.']]);
    expect(DnsVerification::cnameReaches($chain, 'a.client.co.za', $target))->toBeTrue();
    expect(DnsVerification::cnameReaches(cdDns(['a.x.com' => ['b.x.com'], 'b.x.com' => ['a.x.com']]), 'a.x.com', $target))->toBeFalse();
    expect(DnsVerification::cnameReaches(cdDns(['a.x.com' => ['other.example.net']]), 'a.x.com', $target))->toBeFalse();
    $long = cdDns(['h0.x.com' => ['h1.x.com'], 'h1.x.com' => ['h2.x.com'], 'h2.x.com' => ['h3.x.com'], 'h3.x.com' => ['h4.x.com'], 'h4.x.com' => ['h5.x.com'], 'h5.x.com' => [$target]]);
    expect(DnsVerification::cnameReaches($long, 'h0.x.com', $target))->toBeFalse();   // six hops is too many
});

it('builds the instructions the tenant admin must follow', function () {
    $i = DnsVerification::instructions('app.client.co.za', 'acme.pendagraphics.co.za', 'tok');
    expect($i[0])->toBe(['type' => 'CNAME', 'host' => 'app.client.co.za', 'value' => 'acme.pendagraphics.co.za']);
    expect($i[1])->toBe(['type' => 'TXT', 'host' => '_butter-verify.app.client.co.za', 'value' => 'butter-verify=tok']);
});
