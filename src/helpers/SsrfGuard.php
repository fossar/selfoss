<?php

declare(strict_types=1);

namespace Selfoss\helpers;

use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Guzzle middleware that mitigates Server-Side Request Forgery (SSRF).
 *
 * selfoss fetches user-supplied URLs server-side when it updates sources
 * (feeds, spouts, full-text extraction) and when it downloads item
 * thumbnails and favicons. Without a guard, those URLs can point at the
 * loopback interface, the host’s link-local metadata endpoint, or other
 * private/reserved address space.
 *
 * This guard validates the scheme and the resolved IP address(es) of every
 * outgoing request — the initial one (as a handler-stack middleware) and each
 * redirect hop (via {@see self::onRedirect()}, wired into Guzzle’s
 * `allow_redirects.on_redirect`). Requests to non-public addresses are
 * refused unless the operator opts in with the `allow_private_hosts` setting
 * (needed when subscribing to feeds hosted on a local network).
 *
 * @license    GPLv3 (https://www.gnu.org/licenses/gpl-3.0.html)
 */
final class SsrfGuard {
    private const ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * Address ranges that are not public but that PHP’s
     * FILTER_FLAG_NO_PRIV_RANGE / FILTER_FLAG_NO_RES_RANGE do not reject.
     * Stored as [network, prefix-length] IPv4 pairs.
     *
     * @var list<array{string, int}>
     */
    private const EXTRA_BLOCKED_V4 = [
        ['0.0.0.0', 8],          // "this" network (RFC 1122)
        ['100.64.0.0', 10],      // Carrier-grade NAT (RFC 6598)
        ['127.0.0.0', 8],        // loopback
        ['169.254.0.0', 16],     // link-local
        ['192.0.0.0', 24],       // IETF protocol assignments
        ['192.0.2.0', 24],       // TEST-NET-1
        ['198.18.0.0', 15],      // benchmarking
        ['198.51.100.0', 24],    // TEST-NET-2
        ['203.0.113.0', 24],     // TEST-NET-3
        ['255.255.255.255', 32], // limited broadcast
    ];

    public function __construct(
        private readonly bool $allowPrivateHosts = false
    ) {
    }

    /**
     * Guzzle middleware: validate the initial request URI before it is sent.
     */
    public function __invoke(callable $handler): callable {
        return function (RequestInterface $request, array $options) use ($handler) {
            $this->assertUriAllowed($request->getUri());

            return $handler($request, $options);
        };
    }

    /**
     * Callback for Guzzle’s `allow_redirects.on_redirect`: validate each hop.
     */
    public function onRedirect(): Closure {
        return function (RequestInterface $request, ResponseInterface $response, UriInterface $uri): void {
            $this->assertUriAllowed($uri);
        };
    }

    /**
     * @throws SsrfException when the URI must not be requested
     */
    public function assertUriAllowed(UriInterface $uri): void {
        $scheme = strtolower($uri->getScheme());
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new SsrfException("Refusing to request URL with non-HTTP(S) scheme “{$scheme}”.");
        }

        if ($this->allowPrivateHosts) {
            return;
        }

        $host = $uri->getHost();
        if ($host === '') {
            throw new SsrfException('Refusing to request URL with an empty host.');
        }

        foreach ($this->resolveHost($host) as $ip) {
            if (!self::isPublicAddress($ip)) {
                throw new SsrfException("Refusing to request non-public address {$ip} (host “{$host}”).");
            }
        }
    }

    /**
     * Resolve a host to the IP addresses a request to it could reach.
     * An IP literal is returned as-is. Fails closed when a hostname cannot
     * be resolved, since an unresolvable host cannot be fetched anyway.
     *
     * @return list<string>
     *
     * @throws SsrfException when a hostname cannot be resolved
     */
    private function resolveHost(string $host): array {
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }

        $ips = [];

        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            throw new SsrfException("Could not resolve host “{$host}”.");
        }

        return array_values(array_unique($ips));
    }

    /**
     * Whether an IP address is a routable public address (i.e. not private,
     * loopback, link-local, or otherwise reserved).
     */
    public static function isPublicAddress(string $ip): bool {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Treat an IPv4-mapped IPv6 address (::ffff:a.b.c.d) as its IPv4 form.
        $normalized = self::unmapIpv4($ip);

        if (filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        return !self::isInExtraBlockedRange($normalized);
    }

    /**
     * Collapse an IPv4-mapped IPv6 address to its IPv4 representation.
     */
    private static function unmapIpv4(string $ip): string {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        $v4MappedPrefix = str_repeat("\x00", 10) . "\xff\xff";
        if (str_starts_with($packed, $v4MappedPrefix)) {
            $v4 = @inet_ntop(substr($packed, 12));
            if ($v4 !== false) {
                return $v4;
            }
        }

        return $ip;
    }

    /**
     * Check ranges that are non-public but slip past PHP’s built-in
     * private/reserved filters (most importantly carrier-grade NAT and a few
     * IPv6 ranges).
     */
    private static function isInExtraBlockedRange(string $ip): bool {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        // IPv4
        if (strlen($packed) === 4) {
            $value = unpack('N', $packed)[1];
            foreach (self::EXTRA_BLOCKED_V4 as [$network, $prefix]) {
                $mask = $prefix === 0 ? 0 : (~((1 << (32 - $prefix)) - 1)) & 0xFFFFFFFF;
                $net = unpack('N', inet_pton($network))[1];
                if (($value & $mask) === ($net & $mask)) {
                    return true;
                }
            }

            return false;
        }

        // IPv6
        if (strlen($packed) === 16) {
            // ::  (unspecified) and ::1 (loopback)
            if ($packed === str_repeat("\x00", 16)) {
                return true;
            }
            if ($packed === str_repeat("\x00", 15) . "\x01") {
                return true;
            }

            $byte0 = ord($packed[0]);
            // fc00::/7 — unique local addresses
            if (($byte0 & 0xFE) === 0xFC) {
                return true;
            }
            // fe80::/10 — link-local
            if ($byte0 === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) {
                return true;
            }
            // 64:ff9b::/96 — NAT64 well-known prefix
            if (str_starts_with($packed, "\x00\x64\xff\x9b" . str_repeat("\x00", 8))) {
                return true;
            }

            return false;
        }

        return true;
    }
}
