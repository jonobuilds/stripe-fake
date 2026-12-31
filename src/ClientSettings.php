<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Stripe\Stripe;

/**
 * The settings of stripe-php that it keeps for the whole process, and that change what Stripe gets or answers.
 *
 * One that the application sets in a test would otherwise still be there in the next one, and hide a mistake.
 * Laravel Cashier, for example, turns on automatic retries when it handles a webhook.
 *
 * @internal
 */
final readonly class ClientSettings
{
    private function __construct(
        private ?string $key,
        private ?string $clientId,
        private ?string $account,
        private string $version,
        private int $retries,
    ) {}

    public static function current(): self
    {
        return new self(Stripe::$apiKey, Stripe::$clientId, Stripe::$accountId, Stripe::$apiVersion, Stripe::$maxNetworkRetries);
    }

    public function restore(): void
    {
        // Not with the setters, because their types leave out null.
        // @phpstan-ignore assign.propertyType
        Stripe::$apiKey = $this->key;
        // @phpstan-ignore assign.propertyType
        Stripe::$clientId = $this->clientId;
        Stripe::$accountId = $this->account;
        Stripe::$apiVersion = $this->version;
        Stripe::$maxNetworkRetries = $this->retries;
    }
}
