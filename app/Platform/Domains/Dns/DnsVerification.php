<?php

declare(strict_types=1);

namespace App\Platform\Domains\Dns;

/** Pure given a resolver: do BOTH required records exist? The domain is verified only when both are true. */
final class DnsVerification
{
    public const TXT_PREFIX = 'butter-verify=';
    private const MAX_HOPS = 5;

    /** @return array{cname:bool, txt:bool} */
    public static function check(DnsResolver $dns, string $domain, string $cnameTarget, string $token, string $verifyLabel = '_butter-verify'): array
    {
        return [
            'cname' => self::cnameReaches($dns, $domain, $cnameTarget),
            'txt' => self::txtHasToken($dns, $verifyLabel.'.'.$domain, $token),
        ];
    }

    /** Follows up to five CNAME hops (a customer's DNS provider or CDN may add one). */
    public static function cnameReaches(DnsResolver $dns, string $host, string $target): bool
    {
        $target = strtolower(rtrim($target, '.'));
        $current = strtolower(rtrim($host, '.'));
        $seen = [];

        for ($i = 0; $i < self::MAX_HOPS; $i++) {
            $next = $dns->cname($current);
            if ($next === []) {
                return false;
            }
            if (in_array($target, array_map(fn ($t) => strtolower(rtrim($t, '.')), $next), true)) {
                return true;
            }
            $current = strtolower(rtrim($next[0], '.'));
            if (isset($seen[$current])) {
                return false;   // loop
            }
            $seen[$current] = true;
        }

        return false;
    }

    public static function txtHasToken(DnsResolver $dns, string $host, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        $expected = self::TXT_PREFIX.$token;
        foreach ($dns->txt($host) as $value) {
            if (hash_equals($expected, trim($value, " \t\n\r\0\x0B\""))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{type:string, host:string, value:string}> what the tenant admin must create at their DNS provider */
    public static function instructions(string $domain, string $cnameTarget, string $token, string $verifyLabel = '_butter-verify'): array
    {
        return [
            ['type' => 'CNAME', 'host' => $domain, 'value' => $cnameTarget],
            ['type' => 'TXT', 'host' => $verifyLabel.'.'.$domain, 'value' => self::TXT_PREFIX.$token],
        ];
    }
}
