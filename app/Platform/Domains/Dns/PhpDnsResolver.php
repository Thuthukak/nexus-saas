<?php

declare(strict_types=1);

namespace App\Platform\Domains\Dns;

/** System resolver via dns_get_record. Run from commands/requests that can wait; it has no timeout knob of its own. */
final class PhpDnsResolver implements DnsResolver
{
    public function cname(string $host): array
    {
        $out = [];
        foreach ($this->records($host, DNS_CNAME) as $r) {
            if (isset($r['target']) && is_string($r['target'])) {
                $out[] = strtolower(rtrim($r['target'], '.'));
            }
        }

        return $out;
    }

    public function txt(string $host): array
    {
        $out = [];
        foreach ($this->records($host, DNS_TXT) as $r) {
            $v = $r['txt'] ?? (isset($r['entries']) && is_array($r['entries']) ? implode('', $r['entries']) : null);
            if (is_string($v)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function records(string $host, int $type): array
    {
        $r = @dns_get_record($host.'.', $type);

        return is_array($r) ? $r : [];
    }
}
