<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SensitiveParameter;

/**
 * An event as Stripe would send it to a webhook endpoint. It never changes, whatever happens to its object later.
 *
 * @link https://docs.stripe.com/api/events/object
 */
final readonly class WebhookEvent
{
    /** @internal */
    public function __construct(
        public string $type,
        /** The JSON body. */
        public string $payload,
        /** The connected account that it belongs to, or null for your own. */
        public ?string $account,
    ) {}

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
