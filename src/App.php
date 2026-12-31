<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A Stripe App, and what the people who install it do in the Dashboard.
 *
 * @link https://docs.stripe.com/stripe-apps
 */
final readonly class App
{
    public string $id;

    /** The client_id in the link that installs an app with OAuth. */
    public string $clientId;

    /** The secret that signs install_signature, which begins with absec_. */
    public string $signingSecret;

    /** @internal */
    public function __construct(private Apps $apps, private Record $app)
    {
        $this->id = $app->id;
        $this->clientId = (string) $app->text('client_id');
        $this->signingSecret = (string) $app->text('signing_secret');
    }

    /**
     * The owner of a connected account installs the app in the Dashboard, and allows what it asks for. Your own account installs a private app.
     *
     * @param  string|null  $account  The connected account, or null for your own.
     * @return string The ID of the install.
     */
    public function isInstalledBy(?string $account = null): string
    {
        return $this->apps->installedBy($this->app, $account)->id;
    }

    /** The next install fails, and has the status install_failed. */
    public function failsToInstall(): void
    {
        $this->app->values['next_fails'] = true;
    }

    /**
     * You publish a new version that asks for all of this. What an account has not allowed yet is pending there, until isApprovedBy().
     *
     * @param  list<string>  $permissions  Such as ['customer_read'].
     * @param  array<string, list<string>>  $contentSecurityPolicy  With connect_src and image_src.
     * @param  list<string>  $endpoints  URLs.
     */
    public function hasNewVersion(array $permissions = [], array $contentSecurityPolicy = [], array $endpoints = []): void
    {
        $this->apps->publish($this->app, ['permissions' => $permissions, 'content_security_policy' => $contentSecurityPolicy, 'endpoints' => $endpoints]);
    }

    /** The owner of an account allows everything that the newest version asks for. */
    public function isApprovedBy(?string $account = null): void
    {
        $this->apps->approvedBy($this->app, $account);
    }

    /** The owner of an account removes the app in the Dashboard. */
    public function isUninstalledBy(?string $account = null): void
    {
        $this->apps->uninstalledBy($this->app, $account);
    }
}
