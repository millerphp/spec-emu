<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Web;

use PhpArch\Spectrum\Web\WebSocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WebSocketConnection::class)]
final class WebSocketConnectionTest extends TestCase
{
    /** @return array{resource, WebSocketConnection} [peer, connection] */
    private function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$peer, $server] = $pair;
        stream_set_blocking($server, false);
        stream_set_blocking($peer, false);

        return [$peer, new WebSocketConnection($server)];
    }

    /** Build a client->server frame (masked, as clients must). */
    private function clientFrame(int $opcode, string $payload): string
    {
        $mask = "\x37\x1a\xd3\x9f";
        $masked = $payload ^ str_repeat($mask, intdiv(strlen($payload), 4) + 1);

        return chr(0x80 | $opcode) . chr(0x80 | strlen($payload)) . $mask . $masked;
    }

    public function testPullDecodesMaskedTextFrames(): void
    {
        [$peer, $conn] = $this->pair();

        fwrite($peer, $this->clientFrame(0x1, 'D KeyW') . $this->clientFrame(0x1, 'U KeyW'));

        self::assertSame(['D KeyW', 'U KeyW'], $conn->pull());
        self::assertTrue($conn->isOpen());
    }

    public function testPartialFrameIsBufferedUntilComplete(): void
    {
        [$peer, $conn] = $this->pair();

        $frame = $this->clientFrame(0x1, 'hello world');
        fwrite($peer, substr($frame, 0, 5));
        self::assertSame([], $conn->pull(), 'incomplete frame yields nothing yet');

        fwrite($peer, substr($frame, 5));
        self::assertSame(['hello world'], $conn->pull());
    }

    public function testSendBinaryProducesAnUnmaskedFrame(): void
    {
        [$peer, $conn] = $this->pair();

        self::assertTrue($conn->sendBinary('hi'));

        $raw = (string) fread($peer, 1024);
        self::assertSame(0x82, ord($raw[0]), 'FIN + binary opcode');
        self::assertSame(2, ord($raw[1]), 'length 2, mask bit clear');
        self::assertSame('hi', substr($raw, 2));
    }

    public function testCloseFrameShutsTheConnection(): void
    {
        [$peer, $conn] = $this->pair();

        fwrite($peer, $this->clientFrame(0x8, ''));
        $conn->pull();

        self::assertFalse($conn->isOpen());
    }
}
