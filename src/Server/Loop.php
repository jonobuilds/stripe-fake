<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

/**
 * Listens for requests, and delivers webhooks in between.
 *
 * @internal
 */
final class Loop
{
    /** @var array<int, resource> */
    private array $connections = [];

    /** @var array<int, string> What each connection has sent and was not answered yet. */
    private array $buffers = [];

    /** @var array<int, true> The connections that were told to send the rest of their request. */
    private array $told = [];

    /** @var array<int, array{Later, Request}> */
    private array $waiting = [];

    /**
     * @param  resource  $listener
     * @param  resource|null  $parent  The server ends when this closes.
     */
    public function __construct(private readonly Server $server, private readonly Courier $courier, private $listener, private $parent = null) {}

    public function run(): void
    {
        while (true) {
            $this->server->keepTime();
            // Only now, so that an application has its answer before the webhooks about it.
            foreach ($this->server->due() as $delivery) {
                $this->courier->send($delivery);
            }
            if ($this->answerWaiting() || $this->server->due() !== []) {
                continue;
            }

            $readable = [$this->listener, ...($this->parent === null ? [] : [$this->parent]), ...array_values($this->connections), ...$this->courier->reading()];
            $writable = $this->courier->writing();
            $failed = $writable; // Windows says so here when a connection was refused.
            $answering = $this->courier->patience();
            $sleeping = $this->server->patience();
            $patience = $answering === null && $sleeping === null ? null : min($answering ?? INF, $sleeping ?? INF, 3600.0);
            $seconds = $patience === null ? null : (int) $patience;
            if (@stream_select($readable, $writable, $failed, $seconds, $patience === null ? null : (int) (($patience - (int) $patience) * 1_000_000) + 1000) === false) {
                continue;
            }
            foreach (array_unique([...$writable, ...$failed], SORT_REGULAR) as $socket) {
                $this->courier->write($socket);
            }
            foreach ($readable as $socket) {
                if ($socket === $this->parent) {
                    if (in_array(fread($socket, 1024), ['', false], true) && feof($socket)) {
                        return;
                    }
                } elseif ($socket === $this->listener) {
                    $this->accept();
                } elseif ($this->courier->carries($socket)) {
                    $this->courier->read($socket);
                } else {
                    $this->read($socket);
                }
            }
            $this->courier->tidy();
        }
    }

    private function accept(): void
    {
        $new = @stream_socket_accept($this->listener, 0);
        if ($new !== false) {
            stream_set_blocking($new, false);
            $this->connections[(int) $new] = $new;
            $this->buffers[(int) $new] = '';
        }
    }

    /** @param  resource  $socket */
    private function read($socket): void
    {
        $id = (int) $socket;
        $read = @fread($socket, 1 << 16);
        if ($read === false || ($read === '' && feof($socket))) {
            $this->close($id);

            return;
        }
        $this->buffers[$id] .= $read;
        $this->answer($id);
        // https://datatracker.ietf.org/doc/html/rfc9110#name-expect
        if (isset($this->connections[$id]) && ! isset($this->waiting[$id]) && ! isset($this->told[$id]) && Request::waits($this->buffers[$id])) {
            $this->told[$id] = true;
            @fwrite($socket, "HTTP/1.1 100 Continue\r\n\r\n");
        }
    }

    private function answer(int $id): void
    {
        while (isset($this->connections[$id]) && ! isset($this->waiting[$id]) && ($request = Request::take($this->buffers[$id])) !== null) {
            unset($this->told[$id]);
            $answer = $this->server->answer($request);
            if ($answer instanceof Later) {
                $this->waiting[$id] = [$answer, $request];
            } else {
                $this->write($id, $request, $answer);
            }
        }
    }

    private function answerWaiting(): bool
    {
        $isAnswered = false;
        foreach ($this->waiting as $id => [$later, $request]) {
            $answer = ($later->answer)();
            if ($answer !== null) {
                unset($this->waiting[$id]);
                $this->write($id, $request, $answer);
                $this->answer($id); // What the connection has asked in the meantime.
                $isAnswered = true;
            }
        }

        return $isAnswered;
    }

    private function write(int $id, Request $request, ?Answer $answer): void
    {
        $socket = $this->connections[$id];
        stream_set_blocking($socket, true);
        $isOpen = $answer !== null && @fwrite($socket, $answer->toHttp()) !== false && ! $request->closes();
        stream_set_blocking($socket, false);
        if (! $isOpen) {
            $this->close($id);
        }
    }

    private function close(int $id): void
    {
        fclose($this->connections[$id]);
        unset($this->connections[$id], $this->buffers[$id], $this->told[$id], $this->waiting[$id]);
    }
}
