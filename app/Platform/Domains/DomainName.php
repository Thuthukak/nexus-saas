<?php

declare(strict_types=1);

namespace App\Platform\Domains;

use InvalidArgumentException;

/** Pure: normalise and vet a customer-supplied hostname before it is ever stored or looked up in DNS. */
final class DomainName
{
    private const RESERVED_TLDS = ['localhost', 'local', 'internal', 'invalid', 'example', 'onion', 'arpa', 'lan', 'home', 'corp', 'test'];

    /** Common public suffixes with more than one label: a customer must own a name BELOW these. Not a full public suffix list. */
    private const MULTI_LABEL_SUFFIXES = ['co.za', 'org.za', 'ac.za', 'gov.za', 'net.za', 'web.za', 'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'com.au', 'net.au', 'org.au', 'co.nz', 'co.in', 'com.br', 'co.jp', 'com.ng', 'co.ke'];

    /**
     * @param list<string> $platformHosts the platform root domain and control-plane host; neither they nor anything under them may be claimed
     * @throws InvalidArgumentException with a message safe to show the tenant admin
     */
    public static function normalise(string $input, array $platformHosts = []): string
    {
        $d = strtolower(trim($input));
        $d = rtrim($d, '.');

        if ($d === '' || strlen($d) > 253) {
            throw new InvalidArgumentException('Enter a domain name such as app.example.com.');
        }
        if (! preg_match('/^[\x21-\x7e]+$/D', $d)) {
            if (function_exists('idn_to_ascii') && preg_match('/^[^\s\/\\\\:@*_]+$/u', $d)) {
                $ascii = idn_to_ascii($d, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                $d = is_string($ascii) ? strtolower($ascii) : '';
            } else {
                $d = '';
            }
            if ($d === '' || ! preg_match('/^[\x21-\x7e]+$/D', $d)) {
                throw new InvalidArgumentException('That is not a valid domain name.');
            }
        }
        if (preg_match('#[/\\\\:@?\#*_\s]#', $d)) {
            throw new InvalidArgumentException('Enter only the domain name, without https://, a path, a port or wildcards.');
        }
        if (filter_var($d, FILTER_VALIDATE_IP) !== false || preg_match('/^[0-9.]+$/D', $d)) {
            throw new InvalidArgumentException('An IP address cannot be used; enter a domain name.');
        }

        $labels = explode('.', $d);
        if (count($labels) < 2) {
            throw new InvalidArgumentException('Enter a full domain such as app.example.com.');
        }
        foreach ($labels as $l) {
            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D', $l) !== 1) {
                throw new InvalidArgumentException('That is not a valid domain name.');
            }
        }
        $tld = end($labels);
        if (preg_match('/^([a-z]{2,24}|xn--[a-z0-9-]{2,59})$/D', $tld) !== 1 || in_array($tld, self::RESERVED_TLDS, true)) {
            throw new InvalidArgumentException('That domain ending is not supported.');
        }
        if (in_array($d, self::MULTI_LABEL_SUFFIXES, true)) {
            throw new InvalidArgumentException('Enter a domain you own, such as app.yourcompany.'.$d.'.');
        }
        foreach ($platformHosts as $h) {
            $h = strtolower(trim((string) $h));
            if ($h !== '' && ($d === $h || str_ends_with($d, '.'.$h))) {
                throw new InvalidArgumentException('That domain belongs to the platform and cannot be used.');
            }
        }

        return $d;
    }
}
