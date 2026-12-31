<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\ApiKey;
use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use ReflectionClass;
use SensitiveParameter;
use stdClass;
use Stripe\Stripe;

/**
 * Reads the products and prices of a Stripe sandbox, for hasCatalogue(). It is the only part of stripe-fake that talks to Stripe, and it only reads.
 *
 * It uses no curl, because the packed program has none.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/prices/list
 */
final readonly class CatalogueCopy
{
    private const STRIPE = 'https://api.stripe.com';

    /** Where the key can be. The first is that of Stripe's own examples, the second that of its command, and the third that of Laravel Cashier. */
    public const KEYS = ['STRIPE_SECRET_KEY', 'STRIPE_API_KEY', 'STRIPE_SECRET'];

    /** @link https://docs.stripe.com/api/pagination */
    private const MOST = 100;

    private const SECONDS = 30;

    private const TRIES = 4;

    public function __construct(#[SensitiveParameter] private string $key, private string $address = self::STRIPE)
    {
        $kind = ApiKey::from($key);
        if ($kind->isLive) {
            throw LiveKeyRefused::key($kind->redacted);
        }
        if (preg_match('/^[sr]k_test_[\x21-\x7E]+$/', $key) !== 1) {
            throw new StripeFakeException('This is no secret key of a sandbox. It begins with sk_test_ or rk_test_.');
        }
    }

    /**
     * Copies into a file, as the command does.
     *
     * @return string What to tell about it.
     */
    public function into(string $file, bool $hasArchived): string
    {
        // Something else with that name is not ours to replace.
        if (file_exists($file) && ! isset(((array) json_decode((string) @file_get_contents($file), true))['products'])) {
            throw new StripeFakeException("{$file} is there already, and is no catalogue. Choose another name.");
        }
        $catalogue = $this->read($hasArchived);
        $json = json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($file, "{$json}\n") === false) {
            throw new StripeFakeException("Cannot write to {$file}.");
        }
        $count = fn (string $kind, string $one): string => count($catalogue[$kind]).' '.$one.(count($catalogue[$kind]) === 1 ? '' : 's');

        return "Copied {$count('products', 'product')}, {$count('prices', 'price')} and {$count('meters', 'meter')} to {$file}";
    }

    /**
     * What the account sells now, oldest first, and with $hasArchived also what it sold before.
     *
     * @return array{products: list<stdClass>, prices: list<stdClass>, meters: list<stdClass>}
     */
    public function read(bool $hasArchived = false): array
    {
        $which = $hasArchived ? [] : ['active' => 'true'];
        $prices = $this->all('/v1/prices', $which + ['expand' => ['data.tiers', 'data.currency_options']]);
        $products = $this->all('/v1/products', $which);

        // An active price can belong to an archived product.
        $missing = array_values(array_diff(array_unique(array_map(fn (stdClass $price): string => self::text($price, 'product'), $prices)), array_keys($products)));
        foreach (array_chunk($missing, self::MOST) as $ids) {
            $products += $this->all('/v1/products', ['ids' => $ids]);
        }
        foreach ($products as $product) {
            $default = self::text($product, 'default_price');
            if ($default !== '' && ! isset($prices[$default])) {
                $prices[$default] = $this->ask("/v1/prices/{$default}", ['expand' => ['tiers', 'currency_options']]);
            }
        }

        $meters = [];
        foreach ($prices as $id => $price) {
            $prices[$id] = $this->withTiers($price);
            $meter = self::text($price->recurring ?? null, 'meter');
            if ($meter !== '') {
                $meters[$meter] ??= $this->ask("/v1/billing/meters/{$meter}");
            }
        }

        return ['products' => self::oldestFirst($products), 'prices' => self::oldestFirst($prices), 'meters' => self::oldestFirst($meters)];
    }

    /** Stripe shows the tiers in another currency only to a request that names the currency. Checked in Stripe test mode on 2026-12-31. */
    private function withTiers(stdClass $price): stdClass
    {
        $others = array_values(array_diff(array_keys((array) ($price->currency_options ?? [])), [self::text($price, 'currency')]));
        if (($price->billing_scheme ?? null) !== 'tiered' || $others === []) {
            return $price;
        }

        return $this->ask('/v1/prices/'.self::text($price, 'id'), ['expand' => ['tiers', ...array_map(fn (int|string $currency): string => "currency_options.{$currency}.tiers", $others)]]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, stdClass> Every page of a list, by ID.
     */
    private function all(string $path, array $params): array
    {
        $all = [];
        do {
            $page = $this->ask($path, $params + ['limit' => self::MOST] + ($all === [] ? [] : ['starting_after' => array_key_last($all)]));
            $found = is_array($page->data ?? null) ? $page->data : [];
            foreach ($found as $one) {
                if ($one instanceof stdClass) {
                    $all[self::text($one, 'id')] = $one;
                }
            }
        } while ($found !== [] && ($page->has_more ?? false) === true);

        return $all;
    }

    /** @param  array<string, mixed>  $params */
    private function ask(string $path, array $params = []): stdClass
    {
        $url = $this->address.$path.($params === [] ? '' : '?'.http_build_query($params));
        for ($try = 1; ; $try++) {
            [$status, $body] = $this->fetch($url);
            $answer = json_decode($body);
            if ($status === 200 && $answer instanceof stdClass) {
                return $answer;
            }
            if ($try < self::TRIES && ($status === 0 || $status === 429 || $status >= 500)) {
                usleep(250_000 * 2 ** $try);

                continue;
            }
            $said = $answer instanceof stdClass ? self::text($answer->error ?? null, 'message') : '';
            throw new StripeFakeException($status === 0
                ? "Cannot reach {$this->address}: {$body}"
                : "Stripe answered {$status} to GET {$path}".($said === '' ? '.' : ": {$said}"));
        }
    }

    /** @return array{int, string} The status and the body, or 0 and what went wrong. */
    private function fetch(string $url): array
    {
        [$proxy, $forProxy] = self::proxy($url);
        error_clear_last();
        $stream = @fopen($url, 'r', false, stream_context_create([
            'http' => [
                'header' => ["Authorization: Bearer {$this->key}", 'Stripe-Version: '.ApiVersion::newest()->value, 'User-Agent: stripe-fake', 'Connection: close', ...$forProxy],
                'follow_location' => 0,
                'ignore_errors' => true,
                'protocol_version' => 1.1,
                'timeout' => self::SECONDS,
            ] + $proxy,
            'ssl' => str_starts_with($url, 'https://') ? ['cafile' => self::authorities()] : [],
        ]));
        if ($stream === false) {
            return [0, (string) preg_replace('/^fopen\(.*?\): /', '', error_get_last()['message'] ?? 'no answer')];
        }
        $body = (string) stream_get_contents($stream);
        $about = stream_get_meta_data($stream);
        fclose($stream);
        $headers = $about['wrapper_data'] ?? null;
        $first = is_array($headers) && is_string($headers[0] ?? null) ? $headers[0] : '';

        return preg_match('#^HTTP/\S+ (\d{3})#', $first, $match) === 1 && ! $about['timed_out'] ? [(int) $match[1], $body] : [0, 'the connection ended before the answer did.'];
    }

    /** @return array{array<string, string>, list<string>} The proxy of this computer, which PHP does not look for by itself, and what it needs in the header. */
    private static function proxy(string $url): array
    {
        $proxy = getenv('HTTPS_PROXY') ?: getenv('https_proxy') ?: '';
        $parts = parse_url($proxy);
        if (! str_starts_with($url, 'https://') || $parts === false || ! isset($parts['host'])) {
            return [[], []];
        }
        $who = isset($parts['user']) ? ['Proxy-Authorization: Basic '.base64_encode(rawurldecode($parts['user']).':'.rawurldecode($parts['pass'] ?? ''))] : [];

        return [['proxy' => "tcp://{$parts['host']}:".($parts['port'] ?? 80)], $who];
    }

    /** The certificates that stripe-php trusts, unless this computer names others. OpenSSL cannot read a file inside the packed program. */
    private static function authorities(): string
    {
        $own = getenv('SSL_CERT_FILE');
        if (is_string($own) && is_file($own)) {
            return $own;
        }
        $theirs = dirname((string) (new ReflectionClass(Stripe::class))->getFileName(), 2).'/data/ca-certificates.crt';
        if (! str_starts_with($theirs, 'phar://')) {
            return $theirs;
        }
        static $copy = null;
        if (! is_string($copy)) {
            $made = tempnam(sys_get_temp_dir(), 'stripe-fake');
            if ($made === false || file_put_contents($made, (string) file_get_contents($theirs)) === false) {
                throw new StripeFakeException('Cannot write a temporary file.');
            }
            register_shutdown_function(fn (): bool => @unlink($made));
            $copy = $made;
        }

        return $copy;
    }

    /**
     * @param  array<string, stdClass>  $objects  Newest first, as in a list.
     * @return list<stdClass>
     */
    private static function oldestFirst(array $objects): array
    {
        $objects = array_reverse(array_values($objects));
        usort($objects, fn (stdClass $one, stdClass $other): int => ($one->created ?? 0) <=> ($other->created ?? 0));

        return $objects;
    }

    private static function text(mixed $object, string $name): string
    {
        $value = $object instanceof stdClass ? $object->{$name} ?? null : null;

        return is_string($value) ? $value : '';
    }
}
