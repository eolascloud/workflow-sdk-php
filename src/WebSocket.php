<?php

namespace Eolas\Workflow;

/**
 * A small WebSocket client (RFC 6455): TLS or plain TCP, text messages, ping and pong,
 * messages in several frames, and a clean close.
 *
 * @internal Use Client.
 */
class WebSocket
{
    /** Longest message accepted, in bytes. A spoken reply is about 20 MB at most; more would only fill PHP's memory. */
    const MAX_MESSAGE = 25165824;

    /** @var resource|null */
    private $stream = null;

    /** @var string Bytes that arrived and aren't used yet. */
    private $buffer = '';

    /** @var bool */
    private $closed = false;

    /**
     * @param string $url     ws:// or wss:// URL, including the query string.
     * @param array  $options timeout (seconds), verifySsl, origin, userAgent.
     * @throws EolasException When the server can't be reached or refuses the connection.
     */
    public function connect(string $url, array $options = []): void
    {
        $options += ['timeout' => 10, 'verifySsl' => true, 'origin' => '', 'userAgent' => 'eolas-workflow-sdk-php'];
        $parts = parse_url($url);
        if (empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['ws', 'wss'], true)) {
            throw new EolasException('Invalid WebSocket URL.');
        }
        $secure = $parts['scheme'] === 'wss';
        $host = $parts['host'];
        $port = $parts['port'] ?? ($secure ? 443 : 80);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $timeout = (float) $options['timeout'];
        $deadline = microtime(true) + $timeout;

        $verify = (bool) $options['verifySsl'];
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $code = 0;
        $reason = '';
        $stream = @stream_socket_client(($secure ? 'ssl://' : 'tcp://') . "$host:$port", $code, $reason, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$stream) {
            throw new EolasException(sprintf('Could not reach %s:%d (%s).', $host, $port, $reason ?: 'connection failed'));
        }
        $this->stream = $stream;
        $this->buffer = '';
        $this->closed = false;
        stream_set_blocking($stream, true);

        $key = base64_encode(random_bytes(16));
        $headers = [
            'Host' => $host . ($port === ($secure ? 443 : 80) ? '' : ":$port"),
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => $key,
            'Sec-WebSocket-Version' => '13',
            'User-Agent' => $options['userAgent'],
        ];
        if ($options['origin'] !== '') {
            $headers['Origin'] = $options['origin'];
        }
        $request = "GET $path HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . str_replace(["\r", "\n"], '', $value) . "\r\n";
        }
        $this->write("$request\r\n");
        $this->readAnswer($key, $deadline);
    }

    /** Check that the server accepted the connection. */
    private function readAnswer(string $key, float $deadline): void
    {
        while (($end = strpos($this->buffer, "\r\n\r\n")) === false && strlen($this->buffer) <= 65536) {
            if (!$this->fill($deadline)) {
                $this->fail('The server did not answer the WebSocket handshake.');
            }
        }
        $head = $end === false ? $this->buffer : substr($this->buffer, 0, $end);
        $this->buffer = $end === false ? '' : (string) substr($this->buffer, $end + 4);
        if (!preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})[^\S\r\n]*([^\r\n]*)#', $head, $status)) {
            $this->fail('The server did not answer with HTTP.');
        }
        if ($status[1] !== '101') {
            $body = substr(trim($this->buffer), 0, 200);
            $this->abort();
            throw EolasException::http((int) $status[1], "HTTP $status[1] $status[2]" . ($body !== '' ? ": $body" : ''));
        }
        $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $head, $accept) || $accept[1] !== $expected) {
            $this->fail('The server answered the handshake incorrectly.');
        }
    }

    public function send(string $text): void
    {
        $this->sendFrame(0x1, $text);
    }

    /**
     * Wait for the next text message.
     *
     * @param float $deadline microtime(true) after which to give up.
     * @return string|null Null when the deadline passed.
     * @throws EolasException When the connection closes.
     */
    public function receive(float $deadline): ?string
    {
        $message = '';
        $type = null;
        while (true) {
            $frame = $this->readFrame($deadline);
            if ($frame === null) {
                return null;
            }
            list($last, $opcode, $payload) = $frame;
            if ($opcode === 0x9) { // Ping.
                $this->sendFrame(0xA, $payload);
                continue;
            }
            if ($opcode === 0xA) { // Pong.
                continue;
            }
            if ($opcode === 0x8) { // Close.
                try {
                    $this->sendFrame(0x8, substr($payload, 0, 2));
                } catch (EolasException $error) {
                    unset($error); // Already gone.
                }
                $this->fail('The server closed the connection.');
            }
            if ($opcode === 0x0) {
                if (strlen($message) + strlen($payload) > self::MAX_MESSAGE) {
                    $this->fail('The server sent a message that is too long.');
                }
                $message .= $payload;
            } else {
                $type = $opcode;
                $message = $payload;
            }
            if ($last) {
                if ($type === 0x1) {
                    return $message;
                }
                $message = ''; // Eolas Cloud sends everything this SDK uses as text.
            }
        }
    }

    /** Whether something arrived that receive() didn't return yet, the end of the connection included. */
    public function hasData(): bool
    {
        if ($this->buffer !== '' || !$this->stream) {
            return $this->stream !== null;
        }
        $read = [$this->stream];
        $write = $except = null;
        return (bool) @stream_select($read, $write, $except, 0);
    }

    public function close(): void
    {
        if ($this->stream && !$this->closed) {
            try {
                $this->sendFrame(0x8, pack('n', 1000));
            } catch (EolasException $error) {
                unset($error); // Already gone.
            }
        }
        $this->abort();
    }

    /** @throws EolasException Always. */
    private function fail(string $reason): void
    {
        $this->abort();
        throw new EolasException($reason);
    }

    private function abort(): void
    {
        $this->closed = true;
        $this->buffer = '';
        if ($this->stream) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    private function sendFrame(int $opcode, string $payload): void
    {
        $length = strlen($payload);
        $head = chr(0x80 | $opcode);
        if ($length < 126) {
            $head .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $length);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $length);
        }
        $mask = random_bytes(4);
        $this->write($head . $mask . self::mask($payload, $mask));
    }

    private static function mask(string $payload, string $mask): string
    {
        return $payload ^ str_repeat($mask, (int) ceil(strlen($payload) / 4));
    }

    private function write(string $data): void
    {
        if (!$this->stream) {
            throw new EolasException('Not connected.');
        }
        $total = strlen($data);
        for ($sent = 0; $sent < $total; $sent += $written) {
            $written = @fwrite($this->stream, substr($data, $sent, 65536));
            if (!$written) {
                $this->fail('Could not send to the server.');
            }
        }
    }

    /** Read more bytes into the buffer. False when the deadline passed. */
    private function fill(float $deadline): bool
    {
        if (!$this->stream) {
            throw new EolasException('Not connected.');
        }
        $left = $deadline - microtime(true);
        if ($left <= 0) {
            return false;
        }
        // TLS may hold decrypted bytes that select() can't see, so read with a time limit instead.
        stream_set_timeout($this->stream, (int) $left, (int) (($left - (int) $left) * 1000000));
        $chunk = fread($this->stream, 65536);
        if ($chunk === false || $chunk === '') {
            if (!empty(stream_get_meta_data($this->stream)['timed_out'])) {
                return false;
            }
            if (feof($this->stream)) {
                $this->fail('The connection was lost.');
            }
            return true;
        }
        $this->buffer .= $chunk;
        return true;
    }

    /** @return array|null [last frame of the message, opcode, payload], or null when the deadline passed. */
    private function readFrame(float $deadline): ?array
    {
        while (true) {
            $have = strlen($this->buffer);
            if ($have >= 2) {
                $first = ord($this->buffer[0]);
                $second = ord($this->buffer[1]);
                $length = $second & 0x7F;
                $start = 2;
                $known = $length < 126;
                if ($length === 126 && $have >= 4) {
                    $length = unpack('n', substr($this->buffer, 2, 2))[1];
                    $start = 4;
                    $known = true;
                } elseif ($length === 127 && $have >= 10) {
                    $length = unpack('J', substr($this->buffer, 2, 8))[1];
                    $start = 10;
                    $known = true;
                }
                if ($known && ($length < 0 || $length > self::MAX_MESSAGE)) { // Over 2^63 it turns negative.
                    $this->fail('The server sent a message that is too long.');
                }
                $masked = ($second & 0x80) !== 0;
                $end = $start + ($masked ? 4 : 0) + $length;
                if ($known && $have >= $end) {
                    $payload = (string) substr($this->buffer, $end - $length, $length);
                    if ($masked) {
                        $payload = self::mask($payload, substr($this->buffer, $start, 4));
                    }
                    $this->buffer = (string) substr($this->buffer, $end);
                    return [($first & 0x80) !== 0, $first & 0x0F, $payload];
                }
            }
            if (!$this->fill($deadline)) {
                return null;
            }
        }
    }
}
