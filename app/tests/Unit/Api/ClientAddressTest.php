<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api;

use App\Api\Http\ClientAddress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * FLE-424: behind Caddy's php_fastcgi, REMOTE_ADDR is the real caller; a forwarding header is never trusted.
 */
final class ClientAddressTest extends TestCase
{
    public function testItIsTheConnectionAddressEvenWithForwardingHeaders(): void
    {
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 127.0.0.1', 'HTTP_FORWARDED' => 'for=198.51.100.2']);
        Request::setTrustedProxies(['127.0.0.1', '203.0.113.7'], Request::HEADER_X_FORWARDED_FOR);

        try {
            self::assertSame('203.0.113.7', ClientAddress::of($request));
        } finally {
            Request::setTrustedProxies([], 0);
        }
    }

    public function testAnIpv4PeerOnADualStackSocketIsJudgedAsIpv4(): void
    {
        self::assertSame('203.0.113.7', ClientAddress::of(Request::create('/', server: ['REMOTE_ADDR' => '::ffff:203.0.113.7'])));
    }
}
