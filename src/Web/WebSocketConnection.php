<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Web;

/**
 * One live WebSocket connection (RFC 6455), framed by hand.
 *
 * The server never masks; clients always do, so we unmask on the way in. Reads
 * are non-blocking and buffered — {@see pull()} returns whatever complete
 * messages have arrived — while writes flush fully (with a short bounded wait)
 * so a large video frame is never torn across sends.
 */
final class WebSocketConnection
{
    private const int OP_TEXT   = 0x1;
    private const int OP_BINARY = 0x2;
    private const int OP_CLOSE  = 0x8;
    private const int OP_PING   = 0x9;
    private const int OP_PONG   = 0xA;

    private string $inbox = '';
    private bool $open = true;

    /** @param resource $socket a non-blocking TCP stream, post-handshake */
    public function __construct(private $socket)
    {
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * Read pending client data and return complete message payloads (text and
     * binary alike). Ping is answered with pong; close flips us shut. Partial
     * frames stay buffered for the next call.
     *
     * @return list<string>
     */
    public function pull(): array
    {
        if (!$this->open) {
            return [];
        }

        $chunk = @fread($this->socket, 65536);
        if ($chunk === false || ($chunk === '' && feof($this->socket))) {
            $this->open = false;
            return [];
        }
        $this->inbox .= $chunk;

        $messages = [];
        while (($frame = $this->decodeOne()) !== null) {
            [$opcode, $payload] = $frame;
            if ($opcode === self::OP_TEXT || $opcode === self::OP_BINARY) {
                $messages[] = $payload;
            } elseif ($opcode === self::OP_PING) {
                $this->writeFrame(self::OP_PONG, $payload);
            } elseif ($opcode === self::OP_CLOSE) {
                $this->open = false;
                break;
            }
        }

        return $messages;
    }

    /** Send a binary message. Returns false once the socket is gone. */
    public function sendBinary(string $payload): bool
    {
        return $this->writeFrame(self::OP_BINARY, $payload);
    }

    public function close(): void
    {
        if ($this->open) {
            @$this->writeFrame(self::OP_CLOSE, '');
            $this->open = false;
        }
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
    }

    /**
     * Decode one complete frame from the inbox, consuming its bytes; null if a
     * whole frame is not buffered yet.
     *
     * @return array{int, string}|null [opcode, payload]
     */
    private function decodeOne(): ?array
    {
        $len = strlen($this->inbox);
        if ($len < 2) {
            return null;
        }

        $opcode = ord($this->inbox[0]) & 0x0F;
        $second = ord($this->inbox[1]);
        $masked = ($second & 0x80) !== 0;
        $payloadLen = $second & 0x7F;
        $offset = 2;

        if ($payloadLen === 126) {
            if ($len < 4) {
                return null;
            }
            /** @var array{1: int} $u */
            $u = unpack('n', substr($this->inbox, 2, 2));
            $payloadLen = $u[1];
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if ($len < 10) {
                return null;
            }
            /** @var array{1: int} $u */
            $u = unpack('J', substr($this->inbox, 2, 8));
            $payloadLen = $u[1];
            $offset = 10;
        }

        $maskKey = '';
        if ($masked) {
            if ($len < $offset + 4) {
                return null;
            }
            $maskKey = substr($this->inbox, $offset, 4);
            $offset += 4;
        }

        if ($len < $offset + $payloadLen) {
            return null;
        }

        $payload = substr($this->inbox, $offset, $payloadLen);
        if ($masked) {
            $payload = $payload ^ str_repeat($maskKey, intdiv($payloadLen, 4) + 1);
        }

        $this->inbox = substr($this->inbox, $offset + $payloadLen);

        return [$opcode, $payload];
    }

    /** Frame $payload and flush it fully; drops the connection if it can't. */
    private function writeFrame(int $opcode, string $payload): bool
    {
        if (!$this->open) {
            return false;
        }

        $len = strlen($payload);
        $header = chr(0x80 | $opcode);
        if ($len < 126) {
            $header .= chr($len);
        } elseif ($len < 65536) {
            $header .= chr(126) . pack('n', $len);
        } else {
            $header .= chr(127) . pack('J', $len);
        }

        return $this->writeAll($header . $payload);
    }

    private function writeAll(string $data): bool
    {
        $total = strlen($data);
        $sent = 0;
        $stalls = 0;

        while ($sent < $total) {
            $n = @fwrite($this->socket, substr($data, $sent));
            if ($n === false) {
                $this->open = false;
                return false;
            }
            if ($n === 0) {
                // Socket buffer full: wait briefly for it to drain, then retry.
                $write = [$this->socket];
                $read = $except = null;
                @stream_select($read, $write, $except, 0, 200_000);
                if (++$stalls > 5) { // ~1s of a wedged client — give up on it
                    $this->open = false;
                    return false;
                }
                continue;
            }
            $sent += $n;
            $stalls = 0;
        }

        return true;
    }
}
