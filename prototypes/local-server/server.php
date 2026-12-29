<?php

declare(strict_types=1);

/*
 * PROTOTYPE. Serves stripe-fake over HTTP, so that programs in any language can use it.
 *
 *   php prototypes/local-server/server.php [port]
 *
 * - Point a Stripe client at http://127.0.0.1:12111 and give it any test key.
 * - Every key has a Stripe of its own, so tests that run side by side use one key each.
 * - POST /_fake calls the methods of the StripeFake class: a list of steps, each a method and its arguments.
 *   [["subscription", "sub_123"], ["renews"]] is $stripe->subscription('sub_123')->renews().
 * - DELETE /_fake forgets everything that the key has made, and answers with the problems that finish() reports.
 */

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\FakeHttpClient;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;

// A small PHP build has no curl. This is all that the fake and stripe-php touch of it.
defined('CURLE_COULDNT_CONNECT') || define('CURLE_COULDNT_CONNECT', 7);
defined('CURLE_OPERATION_TIMEOUTED') || define('CURLE_OPERATION_TIMEOUTED', 28);
if (! function_exists('curl_version')) {
    // stripe-php makes its curl client before the fake replaces it.
    function curl_version(): array
    {
        return ['version' => '0', 'ssl_version' => ''];
    }
}

require is_file(__DIR__.'/vendor/autoload.php') ? __DIR__.'/vendor/autoload.php' : dirname(__DIR__, 2).'/vendor/autoload.php';

ini_set('memory_limit', '-1');

final class Worlds
{
    /** @var array<string, array{StripeFake, FakeHttpClient}> By API key. */
    private array $worlds = [];

    /** @return array{StripeFake, FakeHttpClient} */
    public function of(string $key): array
    {
        return $this->worlds[$key] ??= $this->make();
    }

    /** @return list<string> */
    public function forget(string $key): array
    {
        $fake = ($this->worlds[$key] ?? [null])[0];
        unset($this->worlds[$key]);
        $this->install($fake);

        return StripeFake::finish();
    }

    /** @return array{StripeFake, FakeHttpClient} */
    private function make(): array
    {
        // The library keeps one fake per process. A real version would need a supported way to have several.
        $this->install(null);
        $fake = StripeFake::install();
        $client = (new ReflectionProperty(StripeFake::class, 'client'))->getValue($fake);

        return [$fake, $client];
    }

    private function install(?StripeFake $fake): void
    {
        (new ReflectionProperty(StripeFake::class, 'installed'))->setValue(null, $fake);
    }
}

final class Server
{
    public function __construct(private readonly Worlds $worlds = new Worlds) {}

    /**
     * @param  array<string, string>  $headers  By lowercase name.
     * @return array{int, string, array<string, string>}|null Null when the connection breaks.
     */
    public function answer(string $method, string $target, array $headers, string $body): ?array
    {
        $path = (string) parse_url("http://localhost{$target}", PHP_URL_PATH);
        if ($path === '/_fake/health') {
            return $this->json(200, ['ok' => true]);
        }

        $authorization = $headers['authorization'] ?? '';
        $key = match (true) {
            preg_match('/^Bearer (.+)$/i', $authorization, $match) === 1 => $match[1],
            preg_match('/^Basic (.+)$/i', $authorization, $match) === 1 => explode(':', (string) base64_decode($match[1]))[0],
            default => '',
        };
        if ($key === '') {
            return $this->error(401, 'invalid_request_error', 'You did not provide an API key.');
        }
        if (preg_match('/^(sk|rk)_live_/', $key) === 1) {
            return $this->error(401, 'invalid_request_error', 'stripe-fake refuses live keys. Use a test key.');
        }

        try {
            if ($path === '/_fake') {
                return $method === 'DELETE'
                    ? $this->json(200, ['problems' => $this->worlds->forget($key)])
                    : $this->json(200, ['result' => $this->call($this->worlds->of($key)[0], json_decode($body, true, flags: JSON_THROW_ON_ERROR))]);
            }

            $headers['authorization'] = "Bearer {$key}";
            // Stripe uses the default version of the account when a request names none.
            $headers['stripe-version'] ??= ApiVersion::cases()[count(ApiVersion::cases()) - 1]->value;
            $names = ['authorization' => 'Authorization', 'stripe-version' => 'Stripe-Version', 'idempotency-key' => 'Idempotency-Key', 'stripe-account' => 'Stripe-Account', 'stripe-context' => 'Stripe-Context'];
            $lines = [];
            foreach (array_intersect_key($headers, $names) as $name => $value) {
                $lines[] = "{$names[$name]}: {$value}";
            }

            [$json, $status, $answered] = $this->worlds->of($key)[1]->request(strtolower($method), "http://localhost{$target}", $lines, $this->params($headers, $body), false);

            $sent = [];
            foreach ($answered as $name => $value) {
                $sent[(string) $name] = (string) $value;
            }

            return [$status, $json, $sent];
        } catch (ApiConnectionException) {
            return null;
        } catch (StripeFakeException $problem) {
            return $this->error(501, 'stripe_fake_error', $problem->getMessage());
        } catch (Throwable $bug) {
            fwrite(STDERR, "{$method} {$path}: {$bug}\n");

            return $this->error(500, 'stripe_fake_error', $bug::class.': '.$bug->getMessage());
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<array-key, mixed>
     */
    private function params(array $headers, string $body): array
    {
        if ($body === '') {
            return [];
        }
        $type = $headers['content-type'] ?? '';
        if (str_starts_with($type, 'application/json')) {
            return (array) json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        }
        if (str_starts_with($type, 'multipart/')) {
            throw new StripeFakeException('The prototype does not read file uploads.');
        }
        parse_str($body, $params);

        return $params;
    }

    private function call(StripeFake $fake, mixed $steps): mixed
    {
        if (! is_array($steps) || $steps === [] || ! array_is_list($steps)) {
            throw new StripeFakeException('Send a list of steps, such as [["nextConfirmation"], ["declines", "insufficient_funds"]].');
        }
        $on = $fake;
        foreach ($steps as $step) {
            $name = is_array($step) ? array_shift($step) : null;
            if (! is_string($name) || ! is_object($on) || ! method_exists($on, $name)) {
                throw new StripeFakeException('There is no method '.json_encode($name).' on '.get_debug_type($on).'.');
            }
            $method = new ReflectionMethod($on, $name);
            if (! $method->isPublic() || $method->isStatic() || $method->isConstructor() || str_contains((string) $method->getDocComment(), '@internal')) {
                throw new StripeFakeException("{$name} is not a public method of ".$on::class.'.');
            }
            $on = $method->invokeArgs($on, $step);
        }

        return $on;
    }

    /** @return array{int, string, array<string, string>} */
    private function error(int $status, string $type, string $message): array
    {
        return $this->json($status, ['error' => ['type' => $type, 'message' => $message]]);
    }

    /** @return array{int, string, array<string, string>} */
    private function json(int $status, mixed $body): array
    {
        return [$status, json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']];
    }
}

/** One request from the start of what a connection has sent, or null when it has not all arrived. */
function takeRequest(string &$buffer): ?array
{
    $end = strpos($buffer, "\r\n\r\n");
    if ($end === false) {
        return null;
    }
    $lines = explode("\r\n", substr($buffer, 0, $end));
    [$method, $target] = explode(' ', (string) array_shift($lines)) + [1 => '/'];
    $headers = [];
    foreach ($lines as $line) {
        [$name, $value] = explode(':', $line, 2) + [1 => ''];
        $headers[strtolower($name)] = trim($value);
    }
    $body = substr($buffer, $end + 4);
    if (strcasecmp($headers['transfer-encoding'] ?? '', 'chunked') === 0) {
        $whole = '';
        while (true) {
            $line = strpos($body, "\r\n");
            if ($line === false) {
                return null;
            }
            $size = (int) hexdec(substr($body, 0, $line));
            if (strlen($body) < $line + 2 + $size + 2) {
                return null;
            }
            $whole .= substr($body, $line + 2, $size);
            $body = substr($body, $line + 2 + $size + 2);
            if ($size === 0) {
                break;
            }
        }
        $buffer = $body;

        return [$method, $target, $headers, $whole];
    }
    $length = (int) ($headers['content-length'] ?? 0);
    if (strlen($body) < $length) {
        return null;
    }
    $buffer = (string) substr($body, $length);

    return [$method, $target, $headers, substr($body, 0, $length)];
}

$port = (int) ($argv[1] ?? 12111);
$listener = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 511, 'tcp_nodelay' => true]]));
if ($listener === false) {
    fwrite(STDERR, "Cannot listen on port {$port}: {$why}\n");
    exit(1);
}
echo 'stripe-fake is listening on http://'.stream_socket_get_name($listener, false)."\n";

$server = new Server;
$connections = [];
$buffers = [];
while (true) {
    $ready = [$listener, ...array_values($connections)];
    $none = null;
    if (@stream_select($ready, $none, $none, null) === false) {
        continue;
    }
    foreach ($ready as $socket) {
        if ($socket === $listener) {
            $new = @stream_socket_accept($listener, 0);
            if ($new !== false) {
                stream_set_blocking($new, false);
                $connections[(int) $new] = $new;
                $buffers[(int) $new] = '';
            }

            continue;
        }
        $id = (int) $socket;
        $read = @fread($socket, 1 << 16);
        $isOpen = $read !== false && ($read !== '' || ! feof($socket));
        $buffers[$id] .= (string) $read;
        while ($isOpen && ($request = takeRequest($buffers[$id])) !== null) {
            $answer = $server->answer(...$request);
            if ($answer === null) {
                $isOpen = false;
                break;
            }
            [$status, $body, $headers] = $answer;
            $head = "HTTP/1.1 {$status} Status\r\nContent-Length: ".strlen($body)."\r\n";
            foreach ($headers as $name => $value) {
                $head .= "{$name}: {$value}\r\n";
            }
            stream_set_blocking($socket, true);
            $isOpen = @fwrite($socket, "{$head}\r\n{$body}") !== false;
            stream_set_blocking($socket, false);
            $isOpen = $isOpen && strcasecmp($request[2]['connection'] ?? '', 'close') !== 0;
        }
        if (! $isOpen) {
            fclose($socket);
            unset($connections[$id], $buffers[$id]);
        }
    }
}
