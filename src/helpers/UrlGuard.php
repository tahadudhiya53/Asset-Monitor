<?php

namespace Tahadudhiya\AssetMonitor\helpers;

/**
 * Decides which URLs the website crawl may request, so it can't be turned against the server's
 * own network (SSRF): only http and https, only approved hosts, never user info in the URL, and
 * by default only hosts whose every address is public. Cloud metadata addresses are refused even
 * when private networks are allowed.
 */
final class UrlGuard
{
    /** Cloud metadata endpoints, never fetched. */
    private const METADATA = ['169.254.169.254', '169.254.170.2', 'fd00:ec2::254', '100.100.100.200'];

    private const METADATA_HOSTS = ['metadata.google.internal', 'metadata', 'instance-data', 'metadata.azure.com'];

    /** @var callable(string): list<string> */
    private $resolver;

    /**
     * @param list<string> $domains Approved hosts (optionally with a port).
     * @param callable(string): list<string>|null $resolver Resolves a host to its IP addresses.
     */
    public function __construct(
        private readonly array $domains,
        private readonly bool $allowPrivate = false,
        ?callable $resolver = null,
    ) {
        $this->resolver = $resolver ?? [self::class, 'dnsLookup'];
    }

    /**
     * Why a URL may not be requested, or null when it may. When it may, $ips holds the
     * addresses it was checked against, to pin the connection to them (no DNS rebinding).
     *
     * @param list<string> $ips
     */
    public function problem(string $url, array &$ips = []): ?string
    {
        $parts = parse_url($url);
        $ips = [];

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return 'Not an absolute URL.';
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'Only http and https URLs are crawled.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'URLs with user names or passwords are not crawled.';
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = $parts['port'] ?? null;

        if (in_array($host, self::METADATA_HOSTS, true) || in_array($host, self::METADATA, true)) {
            return 'Cloud metadata addresses are never crawled.';
        }

        if (!self::hostAllowed($host . ($port ? ":$port" : ''), $this->domains)) {
            return 'The host is not one of the approved domains.';
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);

        if ($addresses === []) {
            return 'The host could not be resolved.';
        }

        foreach ($addresses as $ip) {
            if (in_array(strtolower($ip), self::METADATA, true) || self::isLinkLocal($ip)) {
                return 'Cloud metadata and link-local addresses are never crawled.';
            }

            if (!$this->allowPrivate && !self::isPublic($ip)) {
                return 'The host resolves to a private or reserved address.';
            }
        }

        $ips = $addresses;

        return null;
    }

    /**
     * Whether a host (with an optional port) is one of the approved domains. A domain allows
     * itself only, never its subdomains, and a port must match when either names one.
     *
     * @param list<string> $domains
     */
    public static function hostAllowed(string $hostWithPort, array $domains): bool
    {
        $hostWithPort = strtolower(trim($hostWithPort));

        if ($hostWithPort === '') {
            return false;
        }

        foreach ($domains as $domain) {
            $domain = strtolower(trim($domain));

            if ($domain !== '' && ($hostWithPort === $domain || (!str_contains($domain, ':') && preg_replace('/:\d+$/', '', $hostWithPort) === $domain && in_array(substr($hostWithPort, strlen($domain)), ['', ':80', ':443'], true)))) {
                return true;
            }
        }

        return false;
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && !self::isLinkLocal($ip)
            && !preg_match('/^(100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|0\.|::ffff:(10|127|192\.168|172\.(1[6-9]|2\d|3[01]))\.|fc|fd|fe80:|::1$|::$)/i', $ip);
    }

    private static function isLinkLocal(string $ip): bool
    {
        return str_starts_with($ip, '169.254.') || str_starts_with(strtolower($ip), 'fe80:');
    }

    /**
     * @return list<string>
     */
    public static function dnsLookup(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];

        foreach ($records as $record) {
            if (isset($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            $fallback = gethostbynamel($host);
            $ips = $fallback === false ? [] : $fallback;
        }

        return array_values(array_unique($ips));
    }
}
