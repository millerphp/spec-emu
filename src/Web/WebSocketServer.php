<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Web;

/**
 * A tiny single-client WebSocket server. It doubles as an HTTP server: a plain
 * GET / is answered with the page HTML, and a WebSocket upgrade hands back a
 * live {@see WebSocketConnection} for the game loop. One client at a time is
 * all a single emulated machine needs.
 */
final class WebSocketServer
{
    /** RFC 6455 handshake magic. */
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** @var resource */
    private $listen;

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 8080,
    ) {
        $errno = 0;
        $errstr = '';
        $listen = @stream_socket_server("tcp://{$this->host}:{$this->port}", $errno, $errstr);
        if ($listen === false) {
            throw new \RuntimeException("Cannot listen on {$this->host}:{$this->port}: {$errstr} ({$errno})");
        }
        $this->listen = $listen;
    }

    public function url(): string
    {
        return "http://{$this->host}:{$this->port}/";
    }

    /**
     * Accept connections until a browser opens a WebSocket. Plain GETs are
     * served $html (so the page loads from the same address); everything else
     * gets a 404. Blocks until a WebSocket client connects.
     */
    public function waitForClient(string $html): WebSocketConnection
    {
        while (true) {
            $conn = @stream_socket_accept($this->listen, 30);
            if ($conn === false) {
                continue;
            }

            $request = $this->readRequestHead($conn);
            $key = self::websocketKey($request);

            if ($key === null) {
                $this->serveHttp($conn, $request, $html);
                @fclose($conn);
                continue;
            }

            fwrite(
                $conn,
                "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . 'Sec-WebSocket-Accept: ' . self::acceptFor($key) . "\r\n\r\n",
            );
            stream_set_blocking($conn, false);

            return new WebSocketConnection($conn);
        }
    }

    public function close(): void
    {
        if (is_resource($this->listen)) {
            @fclose($this->listen);
        }
    }

    /** The Sec-WebSocket-Accept value for a client's Sec-WebSocket-Key. */
    public static function acceptFor(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, true));
    }

    /** Pull the Sec-WebSocket-Key from request headers, or null if not an upgrade. */
    public static function websocketKey(string $request): ?string
    {
        if (preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $request, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** @param resource $conn */
    private function readRequestHead($conn): string
    {
        stream_set_timeout($conn, 5);
        $data = '';
        while (!str_contains($data, "\r\n\r\n") && strlen($data) < 16384) {
            $chunk = fread($conn, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    /** @param resource $conn */
    private function serveHttp($conn, string $request, string $html): void
    {
        if (str_starts_with($request, 'GET / ') || str_starts_with($request, 'GET /?')) {
            $body = $html;
            $head = "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\n";
        } else {
            $body = "Not found\n";
            $head = "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\n";
        }
        $head .= 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n";
        fwrite($conn, $head . $body);
    }
}
