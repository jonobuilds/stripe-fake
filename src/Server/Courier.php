<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Carries webhooks to applications without ever waiting for one, because an application may ask the server something before it answers.
 *
 * @internal
 */
final class Courier
{
    /** Stripe does not say how long it waits. */
    private const SECONDS = 10;

    /** But not for an answer that it needs. @link https://docs.stripe.com/issuing/controls/real-time-authorizations */
    private const SECONDS_TO_DECIDE = 2;

    /**
     * By socket. The secure name is null once the connection is secure, and when it does not have to be.
     *
     * @var array<int, array{delivery: Delivery, socket: resource, toSend: string, answer: string, others: list<string>, until: float, secureName: ?string, isGreeting: bool}>
     */
    private array $trips = [];

    /** @param  resource|null  $log  Gets a line about every delivery. */
    public function __construct(private $log = null) {}

    public function send(Delivery $delivery): void
    {
        $delivery->start();
        try {
            $address = Address::of($delivery->url);
        } catch (StripeFakeException $problem) {
            $this->end($delivery, null, $problem->getMessage());

            return;
        }
        // Stripe signs each attempt anew: https://docs.stripe.com/webhooks#verify-events
        $webhook = $delivery->event->signedWith($delivery->secret);
        $request = "POST {$address->target} HTTP/1.1\r\n"
            ."Host: {$address->host}\r\n"
            ."User-Agent: Stripe/1.0 (+https://stripe.com/docs/webhooks)\r\n"
            ."Accept: */*\r\n"
            ."Content-Type: application/json; charset=utf-8\r\n"
            ."Stripe-Signature: {$webhook->signature}\r\n"
            .'Content-Length: '.strlen($webhook->payload)."\r\n"
            ."Connection: close\r\n\r\n{$webhook->payload}";
        $this->connect($delivery, $request, $address->sockets, microtime(true) + self::secondsFor($delivery), $address->secureName);
    }

    /** @return list<resource> */
    public function reading(): array
    {
        return array_values(array_map(fn (array $trip) => $trip['socket'], array_filter($this->trips, fn (array $trip): bool => $trip['toSend'] === '' || $trip['isGreeting'])));
    }

    /** @return list<resource> */
    public function writing(): array
    {
        return array_values(array_map(fn (array $trip) => $trip['socket'], array_filter($this->trips, fn (array $trip): bool => $trip['toSend'] !== '' && ! $trip['isGreeting'])));
    }

    /** How many seconds until an application has taken too long, or null when nothing is on its way. */
    public function patience(): ?float
    {
        return $this->trips === [] ? null : max(0.0, min(array_column($this->trips, 'until')) - microtime(true));
    }

    /** @param  resource  $socket */
    public function carries($socket): bool
    {
        return isset($this->trips[(int) $socket]);
    }

    /** @param  resource  $socket  One that can be written to. It also can when the connection was refused. */
    public function write($socket): void
    {
        $id = (int) $socket;
        ['delivery' => $delivery, 'toSend' => $toSend, 'others' => $others, 'until' => $until, 'secureName' => $secureName] = $this->trips[$id];
        if (@stream_socket_get_name($socket, true) === false) {
            $this->close($id);
            $this->connect($delivery, $toSend, $others, $until, $secureName);

            return;
        }
        if ($secureName !== null) {
            $this->greet($id);

            return;
        }
        $sent = @fwrite($socket, $toSend);
        // An application may answer before it has read everything, and hang up.
        $this->trips[$id]['toSend'] = $sent === false ? '' : substr($toSend, $sent);
    }

    /** @param  resource  $socket  One that has something to read. */
    public function read($socket): void
    {
        $id = (int) $socket;
        if ($this->trips[$id]['isGreeting']) {
            $this->greet($id);

            return;
        }
        $read = @fread($socket, 1 << 16);
        $trip = $this->trips[$id];
        $answer = $trip['answer'].$read;
        $isClosed = $read === false || ($read === '' && feof($socket));
        if ($isClosed || self::isWhole($answer)) {
            $this->close($id);
            $status = self::status($answer);
            $this->end($trip['delivery'], $status, $status === null ? 'the application closed the connection without an answer' : null, $answer);

            return;
        }
        $this->trips[$id] = ['answer' => $answer] + $trip;
    }

    /** Gives up on applications that take too long, and on tests that are over. */
    public function tidy(): void
    {
        $now = microtime(true);
        foreach ($this->trips as $id => ['delivery' => $delivery, 'until' => $until]) {
            if ($delivery->isOver) {
                $this->close($id);
            } elseif ($until <= $now) {
                $this->close($id);
                $this->end($delivery, null, 'the application took longer than '.self::secondsFor($delivery).' seconds');
            }
        }
    }

    /** Goes on with the TLS handshake, which takes several messages. */
    private function greet(int $id): void
    {
        $trip = $this->trips[$id];
        $isSecure = @stream_socket_enable_crypto($trip['socket'], true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($isSecure === false) {
            $this->close($id);
            $this->end($trip['delivery'], null, 'the application did not accept a secure connection. Does it take https:// at this address?');

            return;
        }
        $this->trips[$id] = ['isGreeting' => $isSecure === 0, 'secureName' => $isSecure === true ? null : $trip['secureName']] + $trip;
    }

    /** @param  list<string>  $sockets */
    private function connect(Delivery $delivery, string $request, array $sockets, float $until, ?string $secureName): void
    {
        // Development certificates are signed by nobody that this computer has to know, and nothing secret is sent.
        $context = stream_context_create(['ssl' => ['peer_name' => (string) $secureName, 'SNI_enabled' => filter_var($secureName, FILTER_VALIDATE_IP) === false, 'verify_peer' => false, 'verify_peer_name' => false]]);
        while ($sockets !== []) {
            $socket = @stream_socket_client(array_shift($sockets), $code, $why, self::SECONDS, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context);
            if ($socket !== false) {
                stream_set_blocking($socket, false);
                $this->trips[(int) $socket] = ['delivery' => $delivery, 'socket' => $socket, 'toSend' => $request, 'answer' => '', 'others' => $sockets, 'until' => $until, 'secureName' => $secureName, 'isGreeting' => false];

                return;
            }
        }
        $this->end($delivery, null, 'the server could not connect');
    }

    private function close(int $id): void
    {
        fclose($this->trips[$id]['socket']);
        unset($this->trips[$id]);
    }

    private static function secondsFor(Delivery $delivery): int
    {
        return $delivery->isQuestion() ? self::SECONDS_TO_DECIDE : self::SECONDS;
    }

    private function end(Delivery $delivery, ?int $status, ?string $error, string $response = ''): void
    {
        $delivery->end($status, $error, $response);
        if ($this->log !== null) {
            @fwrite($this->log, $delivery->describe()."\n");
        }
    }

    private static function status(string $answer): ?int
    {
        return preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', $answer, $match) === 1 ? (int) $match[1] : null;
    }

    /** Whether everything has arrived, for an application that does not close the connection. */
    private static function isWhole(string $answer): bool
    {
        $end = strpos($answer, "\r\n\r\n");
        if ($end === false) {
            return false;
        }
        $head = substr($answer, 0, $end);
        $body = substr($answer, $end + 4);

        return match (true) {
            in_array(self::status($answer), [204, 304], true) => true,
            preg_match('/^transfer-encoding:.*chunked/im', $head) === 1 => str_ends_with("\r\n{$body}", "\r\n0\r\n\r\n"),
            preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 => strlen($body) >= (int) $match[1],
            default => false,
        };
    }
}
