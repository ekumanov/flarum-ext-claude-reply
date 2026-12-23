<?php

namespace Ekumanov\ClaudeReply\Context;

/**
 * Fetches an image a member linked from somewhere other than fof/upload
 * (`![](https://…)` or `[img]…[/img]`), without letting a post aim the
 * server at itself or its network.
 *
 * The URL comes from a forum post, so it is attacker-chosen. Each hop is
 * checked the same way: http(s) on the default port, no userinfo, a host whose
 * every resolved address is public, then the connection is pinned to the
 * address that was checked (CURLOPT_RESOLVE) so DNS cannot change its answer
 * between the check and the connect. Redirects are followed by hand, and each
 * new location goes through the whole check again. The body is capped while it
 * streams.
 *
 * The same design as link-preview's SafeHttpClient, cut down to what one image
 * needs; kept separate so this extension does not depend on that one.
 */
final class SafeImageFetcher
{
    private const MAX_REDIRECTS = 3;

    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    /** @var list<array{0: string, 1: int}> */
    private const BLOCKED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
        ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
        ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
        ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
        ['100::', 64], ['2001:db8::', 32], ['64:ff9b::', 96],
    ];

    /**
     * @param string $url      as written in the post
     * @param int    $maxBytes body cap
     * @param float  $deadline absolute microtime(true) the whole fetch must end by
     * @return string|null the body, or null for anything refused or failed
     */
    public function fetch(string $url, int $maxBytes, float $deadline): ?string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            // Before the lookup, not only before the request: dns_get_record has
            // no timeout of its own, so once the budget is gone no new lookup
            // starts, and the overrun is at most the one already in flight.
            if ($deadline - microtime(true) < 1.0) {
                return null;
            }

            $target = self::check($url);

            if ($target === null) {
                return null;
            }

            $left = $deadline - microtime(true);

            if ($left < 1.0) {
                return null;
            }

            [$status, $location, $body] = $this->get($url, $target['host'], $target['port'], $target['ip'], $maxBytes, $left);

            if ($status >= 300 && $status < 400 && $location !== null) {
                $url = self::resolveLocation($url, $location);

                if ($url === null) {
                    return null;
                }
                continue;
            }

            return $status === 200 && $body !== null && $body !== '' ? $body : null;
        }

        return null;
    }

    /**
     * @return array{host: string, port: int, ip: string}|null
     */
    public static function check(string $url): ?array
    {
        if (strlen($url) > 2048) {
            return null;
        }

        $p = parse_url($url);

        if (! is_array($p) || ! isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }

        $scheme = strtolower($p['scheme']);
        $default = ['http' => 80, 'https' => 443][$scheme] ?? null;
        $port = $p['port'] ?? $default;

        if ($default === null || $port !== $default) {
            return null;
        }

        $host = strtolower(trim($p['host'], '[]'));

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return null;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);

        if ($ips === []) {
            return null;
        }

        // Any private answer refuses the host outright: a name that can resolve
        // inward is not one to connect to, whichever address is picked.
        foreach ($ips as $ip) {
            if (self::isPrivate($ip)) {
                return null;
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPrivate(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        // IPv4-mapped and IPv4-compatible IPv6 carry a v4 address the v6 rules
        // would not see.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10))) {
            $tail = substr($packed, 10, 2);
            $v4 = substr($packed, 12);

            if (($tail === "\xff\xff" || $tail === "\0\0") && $v4 !== "\0\0\0\0") {
                return self::isPrivate((string) inet_ntop($v4));
            }
        }

        foreach (self::BLOCKED as [$net, $bits]) {
            $n = inet_pton($net);

            if ($n === false || strlen($n) !== strlen($packed)) {
                continue;
            }

            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;

            if (substr($packed, 0, $bytes) !== substr($n, 0, $bytes)) {
                continue;
            }

            if ($rest === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $rest)) & 0xFF;

            if ((ord($packed[$bytes]) & $mask) === (ord($n[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = [];

        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = @dns_get_record($host, $type);

            foreach (is_array($records) ? $records : [] as $r) {
                if (isset($r[$field])) {
                    $ips[] = $r[$field];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @return array{0: int, 1: ?string, 2: ?string} status, Location, body
     */
    private function get(string $url, string $host, int $port, string $ip, int $maxBytes, float $seconds): array
    {
        $ch = curl_init();

        if ($ch === false) {
            return [0, null, null];
        }

        $body = '';
        $location = null;
        $tooBig = false;
        $ms = (int) max(1000, min(15000, $seconds * 1000));

        // The string form needs PHP 8.3 and libcurl 7.85; the bitmask works before that.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
        } else {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => min(5000, $ms),
            CURLOPT_TIMEOUT_MS => $ms,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/png,image/jpeg,image/*;q=0.8'],
            CURLOPT_COOKIEFILE => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => function ($_ch, string $chunk) use (&$body, &$tooBig, $maxBytes) {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;

                    return -1;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($_ch, string $line) use (&$location) {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }

                return strlen($line);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($ok === false || $tooBig) {
            return [0, null, null];
        }

        return [$status, $location, $body];
    }

    private static function resolveLocation(string $base, string $location): ?string
    {
        if ($location === '') {
            return null;
        }

        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $location)) {
            return $location;
        }

        $b = parse_url($base);

        if (! is_array($b) || ! isset($b['scheme'], $b['host'])) {
            return null;
        }

        $origin = $b['scheme'].'://'.$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');

        if (str_starts_with($location, '//')) {
            return $b['scheme'].':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = $b['path'] ?? '/';

        return $origin.substr($path, 0, strrpos($path, '/') + 1).$location;
    }
}
