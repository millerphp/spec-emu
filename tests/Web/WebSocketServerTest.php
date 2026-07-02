<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Web;

use PhpArch\Spectrum\Web\WebSocketServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebSocketServer::class)]
final class WebSocketServerTest extends TestCase
{
    public function testAcceptForMatchesTheRfc6455Example(): void
    {
        // The worked example from RFC 6455 §1.3.
        self::assertSame(
            's3pPLMBiTxaQ9kYGzzhZRbK+xOo=',
            WebSocketServer::acceptFor('dGhlIHNhbXBsZSBub25jZQ=='),
        );
    }

    public function testWebsocketKeyExtractedFromHeaders(): void
    {
        $request = "GET / HTTP/1.1\r\nHost: x\r\nUpgrade: websocket\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n";

        self::assertSame('dGhlIHNhbXBsZSBub25jZQ==', WebSocketServer::websocketKey($request));
    }

    public function testWebsocketKeyNullForPlainGet(): void
    {
        self::assertNull(WebSocketServer::websocketKey("GET / HTTP/1.1\r\nHost: x\r\n\r\n"));
    }
}
