<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Sandboxes that you make for a user, who claims them into their own Stripe account.
 *
 * It follows the documentation, because Stripe only makes them for a platform with an app for it. The error for an unknown ID was checked in Stripe
 * test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/sandboxes/claimable-sandboxes
 * @link https://docs.stripe.com/api/v2/core/claimable-sandboxes
 */
final readonly class ClaimableSandboxes implements Deadlines, Endpoints
{
    private const KIND = 'v2.core.claimable_sandbox';

    private const PATH = '/v2/core/claimable_sandboxes';

    private const DAY = 86400;

    public function __construct(private MoneyObjects $objects) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                $given = JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');
                $sandbox = $this->objects->find(self::KIND, $id, $request->account());

                return new Response(200, $this->shown($sandbox, $version, in_array('sandbox_details.api_keys', Tree::words($given, 'include'), true)));
            },
            'POST '.self::PATH.'/{id}/renew_onboarding_link' => $this->renew(...),
        ];
    }

    /** @link https://docs.stripe.com/api/v2/core/claimable-sandboxes/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $prefill = Tree::map($given, 'prefill');
        if (! isset($prefill['name'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a claimable sandbox without prefill.name, because the documentation does not say which name Stripe gives it');
        }
        $keys = [];
        foreach (['mcp' => 'rk', 'publishable' => 'pk', 'secret' => 'sk'] as $name => $prefix) {
            $type = $name === 'publishable' ? 'publishable_key' : 'secret_key';
            $keys[$name] = $name === 'mcp' && ($given['enable_mcp_access'] ?? null) !== true ? null : [
                'created' => JsonInput::moment(Clock::now()), 'expires_at' => null, 'id' => Id::make('mk'), 'status' => 'active', 'type' => $type, $type => ['token' => Id::make("{$prefix}_test")],
            ];
        }
        $link = Tree::map($given, 'onboarding_link_details');
        $sandbox = $this->objects->add(self::KIND, 'clmsbx', $request->account(), [
            'channel' => $given['channel'] ?? 'public', 'claimed_at' => null, 'expires_at' => JsonInput::moment(Clock::now() + 60 * self::DAY),
            'onboarding_link_details' => self::link(['refresh_url' => $link['refresh_url'] ?? null, 'return_url' => $link['return_url'] ?? null]),
            'owner_details' => null, 'prefill' => $prefill, 'sandbox_details' => ['account' => Id::make('acct'), 'api_keys' => $keys], 'status' => 'unclaimed',
        ]);
        $this->objects->tell($sandbox, 'created', self::PATH);

        return new Response(200, $sandbox->toArray($version));
    }

    /**
     * "The link expires after seven days."
     *
     * @param  array<array-key, mixed>  $details
     * @return array<array-key, mixed>
     */
    private static function link(array $details): array
    {
        return ['expires_at' => JsonInput::moment(Clock::now() + 7 * self::DAY), 'url' => 'https://dashboard.stripe.com/onboard_sandbox/'.Id::make('fake')] + $details;
    }

    /**
     * The keys are there when you ask for them, and what you sign in with only when you make the sandbox.
     *
     * @return array<string, mixed>
     */
    private function shown(Record $sandbox, ApiVersion $version, bool $withKeys): array
    {
        $keys = $withKeys ? array_map(fn (mixed $key): mixed => is_array($key) ? array_diff_key($key, ['secret_key' => 1, 'publishable_key' => 1]) : $key, Tree::map($sandbox->values, 'sandbox_details.api_keys')) : null;
        $shown = new Record(self::KIND, $sandbox->id, null, ['sandbox_details' => ['api_keys' => $keys] + $sandbox->map('sandbox_details')] + $sandbox->values);

        return $shown->toArray($version);
    }

    /** @link https://docs.stripe.com/api/v2/core/claimable-sandboxes/renew-onboarding-link */
    private function renew(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/renew_onboarding_link');
        $sandbox = $this->objects->find(self::KIND, $id, $request->account());
        if (! in_array($sandbox->text('status'), ['unclaimed', 'claimed'], true)) {
            throw StripeError::documentedBelowV2('claimable_sandbox_cannot_renew_link', 'When attempting to renew the claimable sandbox onboarding link, the sandbox is not `unclaimed` or `claimed`.');
        }
        $new = Tree::map($request->params, 'onboarding_link_details');
        $before = $sandbox->map('onboarding_link_details');
        // "If omitted, the existing return URL is retained. Set to null to clear it."
        $sandbox->values = ['onboarding_link_details' => self::link(['refresh_url' => $new['refresh_url'] ?? $before['refresh_url'] ?? null, 'return_url' => array_key_exists('return_url', $new) ? $new['return_url'] : $before['return_url'] ?? null])] + $sandbox->values;

        return new Response(200, $this->shown($sandbox, $version, false));
    }

    /** The one that a test names. */
    public function named(string $id): Record
    {
        return $this->objects->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no claimable sandbox {$id}.");
    }

    /**
     * The user claims it, and gets as far as this with their live account.
     *
     * @param  'pending_onboarding'|'pending_install'|'installed'  $installation
     */
    public function claim(Record $sandbox, string $installation): void
    {
        $this->ensure($sandbox, 'unclaimed', 'be claimed');
        $sandbox->values = ['claimed_at' => JsonInput::moment(Clock::now()), 'expires_at' => null, 'status' => 'claimed'] + $sandbox->values;
        $this->install($sandbox, $installation);
        $this->objects->tell($sandbox, 'claimed', self::PATH, isAsked: false);
    }

    /** @param  'pending_install'|'installed'  $installation */
    public function goOn(Record $sandbox, string $installation): void
    {
        $this->ensure($sandbox, 'claimed', 'go on');
        $this->install($sandbox, $installation);
        $this->objects->tell($sandbox, 'updated', self::PATH, isAsked: false);
    }

    private function install(Record $sandbox, string $installation): void
    {
        $isLive = $installation === 'installed';
        $sandbox->values = ['owner_details' => ['account' => $isLive ? Id::make('acct') : null, 'app_install_status' => $installation]] + ($isLive ? ['status' => 'live', 'onboarding_link_details' => null] : []) + $sandbox->values;
    }

    /** "Seven days before expiration, Stripe emails your user a reminder" */
    public function warn(Record $sandbox): void
    {
        $this->ensure($sandbox, 'unclaimed', 'expire');
        $sandbox->values['isWarned'] = true;
        $this->objects->tell($sandbox, 'expiring', self::PATH, isAsked: false);
    }

    public function expire(Record $sandbox): void
    {
        $this->ensure($sandbox, 'unclaimed', 'expire');
        $sandbox->values = ['status' => 'expired', 'onboarding_link_details' => null] + $sandbox->values;
        $this->objects->tell($sandbox, 'expired', self::PATH, isAsked: false);
    }

    /** "Claimable sandboxes expire 60 days after creation", and the reminder comes seven days before. */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->objects->library->everywhere(self::KIND) as $sandbox) {
            if ($sandbox->text('status') === 'unclaimed') {
                $end = (int) strtotime((string) $sandbox->text('expires_at'));
                $all[] = $sandbox->is('isWarned') ? [$end, fn () => $this->expire($sandbox)] : [$end - 7 * self::DAY, fn () => $this->warn($sandbox)];
            }
        }

        return $all;
    }

    private function ensure(Record $sandbox, string $status, string $what): void
    {
        if ($sandbox->text('status') !== $status) {
            throw new StripeFakeException("The claimable sandbox {$sandbox->id} is {$sandbox->text('status')}, and only a {$status} one can {$what}.");
        }
    }
}
