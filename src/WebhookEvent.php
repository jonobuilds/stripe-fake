<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SensitiveParameter;
use stdClass;

/**
 * An event as Stripe would send it to a webhook endpoint. It never changes, whatever happens to its object later.
 *
 * @link https://docs.stripe.com/api/events/object
 */
final readonly class WebhookEvent
{
    /**
     * @internal
     *
     * @param  array<string, string>  $elsewhere  The body for webhook endpoints with another API version, by that.
     */
    public function __construct(
        public string $type,
        /** The JSON body. */
        public string $payload,
        /** The connected account that it belongs to, or null for your own. */
        public ?string $account,
        private array $elsewhere = [],
        /** Whether it is only there for a webhook endpoint with a later API version than the request. */
        private bool $isOnlyElsewhere = false,
    ) {}

    /**
     * As an endpoint with this API version gets it.
     *
     * @internal
     */
    public function in(?string $version): self
    {
        return isset($this->elsewhere[(string) $version]) ? new self(OlderVersions::typeOf($this->type, $version), $this->elsewhere[(string) $version], $this->account) : $this;
    }

    /** @internal */
    public function isOnlyElsewhere(): bool
    {
        return $this->isOnlyElsewhere;
    }

    /** @internal */
    public function decoded(): stdClass
    {
        $decoded = json_decode($this->payload, flags: JSON_THROW_ON_ERROR);

        return $decoded instanceof stdClass ? $decoded : new stdClass;
    }

    /**
     * @link https://docs.stripe.com/webhooks#verify-manually
     *
     * @param  string  $secret  The signing secret that your application checks with. Any text will do, such as 'whsec_test'.
     * @param  int|null  $timestamp  When it was signed. Now when null. stripe-php refuses signatures older than five minutes.
     */
    public function signedWith(#[SensitiveParameter] string $secret, ?int $timestamp = null): SignedWebhook
    {
        if (trim($secret) === '') {
            throw new StripeFakeException('The webhook signing secret is empty. Use the secret that your application checks with.');
        }
        $timestamp ??= time();

        return new SignedWebhook($this->payload, "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$this->payload}", $secret));
    }
}
