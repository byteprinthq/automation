<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    /** A request to this address only: checked, bound to the address that was checked, without being sent on. */
    public static function to(string $url, int $seconds = 15): PendingRequest
    {
        $parts = parse_url($url);
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Only complete https addresses can be used.');
        }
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
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
