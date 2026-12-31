<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Where the pages of Checkout, the customer portal, invoices and the like open. The fake names them as Stripe does. The local server
 * has pages of its own, so there the same objects and events name those.
 *
 * @internal
 */
final readonly class PageAddresses
{
    /** The path on the server for each start of an address. */
    private const PATHS = [
        'https://checkout.stripe.com/c/pay/' => '/c/pay/',
        'https://buy.stripe.com/test_' => '/b/test_',
        'https://billing.stripe.com/p/' => '/p/',
        'https://invoice.stripe.com/i/' => '/i/',
        'https://pay.stripe.com/invoice/' => '/invoice/',
        'https://pay.stripe.com/receipts/' => '/receipts/',
        'https://pay.stripe.com/credit_notes/' => '/credit_notes/',
        'https://connect.stripe.com/setup/c/' => '/setup/c/',
        'https://connect.stripe.com/express/' => '/express/',
        'https://stripe-fake.invalid/connect/' => '/connect/',
        'https://files.stripe.com/links/' => '/links/',
        'https://stripe-fake.invalid/authenticate/' => '/authenticate/',
        'https://stripe-fake.invalid/fingerprint/' => '/fingerprint/',
        'https://stripe-fake.invalid/microdeposits/' => '/microdeposits/',
        'https://stripe-fake.invalid/mandates/' => '/mandates/',
        'https://stripe-fake.invalid/bank_transfers/' => '/bank_transfers/',
    ];

    /** What is no page: files for a program, of which the second opens with the secret key only. */
    private const OTHERS = ['https://stripeusercontent.com/files/' => '/files/', 'https://files.stripe.com/v1/files/' => '/v1/files/'];

    /** @var array<string, string> */
    private array $changes;

    /** @param  string|null  $server  Such as http://127.0.0.1:12111, or null when there are no pages. */
    public function __construct(?string $server = null)
    {
        $changes = [];
        foreach ($server === null ? [] : self::PATHS + self::OTHERS as $stripe => $path) {
            $changes[self::inJson($stripe)] = self::inJson($server.$path);
        }
        $this->changes = $changes;
    }

    /** Whether the server has a page there, as long as it knows the object. */
    public static function isPage(string $path): bool
    {
        foreach (self::PATHS as $start) {
            if (str_starts_with($path, $start)) {
                return true;
            }
        }

        return false;
    }

    /** @param  string  $json  From json_encode(), which writes \/ for every slash. */
    public function in(string $json): string
    {
        return $this->changes === [] ? $json : strtr($json, $this->changes);
    }

    /**
     * The same answer with the addresses of files at the name that a program has used for the server. In a container, that is another name
     * than the one for a browser, which the pages keep.
     *
     * @param  string  $json  What in() has returned.
     */
    public static function filesAt(string $json, string $server, string $name): string
    {
        $changes = [];
        foreach (self::OTHERS as $path) {
            $changes[self::inJson($server.$path)] = self::inJson($name.$path);
        }

        return strtr($json, $changes);
    }

    private static function inJson(string $address): string
    {
        return str_replace('/', '\/', $address);
    }
}
