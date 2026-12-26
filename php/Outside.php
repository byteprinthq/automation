<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    /** Plain ASCII only: curl rewrites other names before it looks for the pin, and then asks DNS itself. */
    private const string HOST = '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** The address written in the one way it is checked, bound and asked. */
    public static function url(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $six = str_starts_with($host, '[') && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $host = $six ? $host : rtrim($host, '.');
        if (($parts['scheme'] ?? '') !== 'https' || (! $six && preg_match(self::HOST, $host) !== 1) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Only complete https addresses can be used.');
        }

        return 'https://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * A request to this address only: checked, bound to the address that was checked, without being sent on. Ask `url($url)`, and never
     * with the option `stream`: PHP's own reader would be used, which does not know the binding and looks the name up again.
     */
    public static function to(string $url, int $seconds = 15, ?string &$address = null): PendingRequest
    {
        $parts = parse_url(self::url($url));
        $host = trim($parts['host'], '[]');
        $port = $parts['port'] ?? 443;
        $address = self::address($host);

        return Http::withHeaders(['User-Agent' => 'Byteprint-Automation/1.0'])
            ->timeout($seconds)
            ->connectTimeout(5)
            ->withOptions([
                'allow_redirects' => false,
                // The name is not looked up a second time, so it cannot change its mind in between.
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)]],
                'proxy' => '',
            ]);
    }

    private static function address(string $host): string
    {
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        foreach ($all as $address) {
            if (! self::isPublic($address)) {
                throw new RuntimeException('This address leads into a private network.');
            }
        }

        return $all[0] ?? throw new RuntimeException('This address was not found.');
    }

    public static function isPublic(string $address): bool
    {
        $raw = inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
            // Only 2000::/3 is given out on the internet. Outside it lie ::a.b.c.d, 64:ff9b:1:: (a network's own way to its IPv4), fec0:: and groups.
            if ((ord($raw[0]) & 0xE0) !== 0x20) {
                return false;
            }
        }
        // 224.0.0.0/4 are groups, not computers.
        if ($raw !== false && strlen($raw) === 4 && ord($raw[0]) >= 224) {
            return false;
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
