<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer does on the page of their bank, for 3D Secure without a payment. It makes no request from your
 * application, which learns the result from a webhook or when it looks the authentication up.
 *
 * @link https://docs.stripe.com/payments/3d-secure/standalone-three-d-secure
 */
final readonly class BrowserAuthentication
{
    /** @internal */
    public function __construct(private ThreeDSecureAuthentications $authentications, private string $id) {}

    /** The bank vouches for the customer. */
    public function completes(): void
    {
        $this->authentications->answer($this->id, isApproved: true);
    }

    /** The customer does not pass, or gives up. */
    public function fails(): void
    {
        $this->authentications->answer($this->id, isApproved: false);
    }
}
