<?php

declare(strict_types=1);

namespace Tests\Helpers;

use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\TestCase;
use Selfoss\helpers\SsrfException;
use Selfoss\helpers\SsrfGuard;

final class SsrfGuardTest extends TestCase {
    /**
     * @return iterable<string, array{string, bool}>
     */
    public function addressProvider(): iterable {
        // Public addresses.
        yield 'public IPv4' => ['93.184.216.34', true];
        yield 'public IPv4 resolver' => ['1.1.1.1', true];
        yield 'public IPv6' => ['2606:4700:4700::1111', true];

        // Private / loopback / reserved IPv4.
        yield 'loopback IPv4' => ['127.0.0.1', false];
        yield 'private 10/8' => ['10.0.0.1', false];
        yield 'private 172.16/12' => ['172.16.0.1', false];
        yield 'private 172.31/12 edge' => ['172.31.255.255', false];
        yield 'private 192.168/16' => ['192.168.1.1', false];
        yield 'link-local / metadata' => ['169.254.169.254', false];
        yield 'carrier-grade NAT' => ['100.64.0.1', false];
        yield 'this-network' => ['0.0.0.0', false];
        yield 'benchmarking 198.18/15' => ['198.18.0.1', false];
        yield 'broadcast' => ['255.255.255.255', false];

        // IPv6 special ranges.
        yield 'loopback IPv6' => ['::1', false];
        yield 'unspecified IPv6' => ['::', false];
        yield 'unique local fc00::/7' => ['fc00::1', false];
        yield 'unique local fd00' => ['fd00::1', false];
        yield 'link-local IPv6' => ['fe80::1', false];
        yield 'NAT64 well-known' => ['64:ff9b::1', false];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1', false];

        // Not an address at all.
        yield 'not an IP' => ['not-an-ip', false];
    }

    /**
     * @dataProvider addressProvider
     */
    public function testIsPublicAddress(string $ip, bool $expected): void {
        $this->assertSame($expected, SsrfGuard::isPublicAddress($ip));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function disallowedUriProvider(): iterable {
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'gopher scheme' => ['gopher://127.0.0.1:6379/'];
        yield 'ftp scheme' => ['ftp://example.com/'];
        yield 'loopback host' => ['http://127.0.0.1/'];
        yield 'loopback IPv6 host' => ['http://[::1]/'];
        yield 'metadata host' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'private host' => ['https://10.1.2.3/internal'];
    }

    /**
     * @dataProvider disallowedUriProvider
     */
    public function testDisallowedUrisAreRefused(string $url): void {
        $guard = new SsrfGuard(allowPrivateHosts: false);

        $this->expectException(SsrfException::class);
        $guard->assertUriAllowed(new Uri($url));
    }

    public function testPublicUriIsAllowed(): void {
        $guard = new SsrfGuard(allowPrivateHosts: false);

        // Must not throw. Uses an IP literal so no DNS lookup happens.
        $guard->assertUriAllowed(new Uri('http://93.184.216.34/'));
        $this->addToAssertionCount(1);
    }

    public function testPrivateHostAllowedWhenOptedIn(): void {
        $guard = new SsrfGuard(allowPrivateHosts: true);

        // Private addresses are permitted, but the scheme check still applies.
        $guard->assertUriAllowed(new Uri('http://127.0.0.1/'));
        $this->addToAssertionCount(1);
    }

    public function testSchemeCheckAppliesEvenWhenPrivateHostsAllowed(): void {
        $guard = new SsrfGuard(allowPrivateHosts: true);

        $this->expectException(SsrfException::class);
        $guard->assertUriAllowed(new Uri('file:///etc/passwd'));
    }
}
