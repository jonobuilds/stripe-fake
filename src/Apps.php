<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Stripe Apps on accounts: installing, authorising again and uninstalling.
 *
 * Only the errors were checked in Stripe test mode, on 2026-12-30. Everything else follows the documentation, because an app is uploaded with
 * Stripe's command line tool by a person who is signed in.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/apps/installs
 */
final class Apps implements Endpoints
{
    public const INSTALL = 'apps.install';

    private const PATH = '/v1/apps/installs';

    /** What an app can ask for, and the installer has to allow. */
    private const WANTED = ['content_security_policy', 'endpoints', 'permissions'];

    private const NO_POLICY = ['connect_src' => [], 'image_src' => []];

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Accounts $accounts, private readonly OAuth $oauth) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => $this->list(...),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->find($id, $request, isDeveloper: true)->toArray($version));
            },
            'POST '.self::PATH.'/{id}' => $this->authorize(...),
            'POST '.self::PATH.'/{id}/uninstall' => $this->uninstall(...),
        ];
    }

    /** @param  array{permissions: list<string>, content_security_policy: array<string, list<string>>, endpoints: list<string>}  $wants */
    public function add(?string $id, array $wants, bool $isPrivate, bool $usesOAuth, bool $isYours): Record
    {
        if ($id !== null && preg_match('/^app_\w+$/', $id) !== 1) {
            throw new StripeFakeException("'{$id}' is not the ID of an app. It has to begin with app_.");
        }
        if ($id !== null && $this->library->onAnyAccount('app', $id) !== null) {
            throw new StripeFakeException("The app {$id} exists already. Use app() for it.");
        }
        if ($isPrivate && ! $isYours) {
            throw new StripeFakeException('Nobody but its developer can install a private app.');
        }

        return $this->library->add(new Record('app', $id ?? Id::make('app'), null, [
            'client_id' => Id::make('ca'),
            'signing_secret' => Id::make('absec'),
            'is_private' => $isPrivate,
            'uses_oauth' => $usesOAuth,
            'is_yours' => $isYours,
        ] + self::checked($wants)));
    }

    public function named(string $id): Record
    {
        return $this->library->onAnyAccount('app', $id) ?? throw new StripeFakeException("There is no app {$id} in this test. Make it with hasApp().");
    }

    /**
     * Whoever installed the public version of an app before has to allow what is new. Stripe asks them for it.
     *
     * @param  array{permissions: list<string>, content_security_policy: array<string, list<string>>, endpoints: list<string>}  $wants
     */
    public function publish(Record $app, array $wants): void
    {
        $app->values = self::checked($wants) + $app->values;
        foreach ($this->installs() as $install) {
            if ($install->text('app') === $app->id) {
                $before = clone $install;
                $this->compare($install, $app);
                $this->announce('updated', $install, $before);
            }
        }
    }

    /** The owner of an account installs the app in the Dashboard, or behind a link. */
    public function installedBy(Record $app, ?string $account): Record
    {
        if ($account === $this->accounts->ownId()) {
            $account = null;
        }
        if ($app->is('is_private') !== ($account === null)) {
            throw new StripeFakeException($account === null ? "Only a private app is installed on your own account. Name the account that installs {$app->id}." : "The app {$app->id} is private, so only your own account can install it.");
        }

        return $this->install($app, $account, $app->is('is_private') ? 'private_test' : 'public');
    }

    /** The owner allows everything that the newest version asks for. */
    public function approvedBy(Record $app, ?string $account): Record
    {
        $install = $this->ofApp($app, $account);
        $before = clone $install;
        $this->grant($install, $app);
        $this->announce('updated', $install, $before);

        return $install;
    }

    public function uninstalledBy(Record $app, ?string $account): void
    {
        $this->remove($this->ofApp($app, $account));
    }

    /**
     * What somebody did on the page behind a link to install an app.
     *
     * @link https://docs.stripe.com/stripe-apps/install-links
     * @link https://docs.stripe.com/stripe-apps/api-authentication/oauth
     *
     * @return string|null Where Stripe sends the browser. Null when the link is not for an app.
     */
    public function answer(string $url, bool $agrees, ?string $account, string $country, ?string $returnUrl): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);
        $text = fn (string $name): ?string => is_string($asked[$name] ?? null) && $asked[$name] !== '' ? $asked[$name] : null;
        if (preg_match('#/apps/install/link/(app_\w+)$#', parse_url($url, PHP_URL_PATH) ?: '', $found) === 1) {
            $app = $this->named($found[1]);
        } else {
            $app = $text('client_id') === null ? null : array_values(array_filter($this->library->everywhere('app'), fn (Record $one): bool => $one->text('client_id') === $text('client_id')))[0] ?? null;
        }
        if ($app === null) {
            return null;
        }
        $back = $text('redirect_uri') ?? $returnUrl ?? throw new StripeFakeException('The link has no redirect_uri, so Stripe goes to the first one in the manifest of the app. Name it with returnUrl.');
        $state = $text('state') === null ? [] : ['state' => $text('state')];
        if (! $agrees) {
            return OAuth::with($back, ['error' => 'access_denied', 'error_description' => 'The user denied your request'] + ($app->is('uses_oauth') ? $state : []));
        }

        $account ??= Id::make('acct');
        if ($this->library->onAnyAccount('account', $account) === null) {
            $this->accounts->connect($account, $country, 'standard')->values['client'] = $app->text('client_id');
        }
        $this->installedBy($app, $account);
        if ($app->is('uses_oauth')) {
            return OAuth::with($back, ['code' => $this->code($app, $account)] + $state);
        }
        $signed = $state + ['user_id' => Id::make('usr'), 'account_id' => $account];
        $signature = (new WebhookEvent('', json_encode($signed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), null))->signedWith((string) $app->text('signing_secret'), Clock::now())->signature;

        return OAuth::with($back, ['user_id' => $signed['user_id'], 'account_id' => $account] + $state + ['install_signature' => $signature, 'livemode' => 'false']);
    }

    /** @link https://docs.stripe.com/api/apps/installs/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $app = $this->library->onAnyAccount('app', is_string($given['app'] ?? null) ? $given['app'] : '') ?? throw StripeError::noSuchApp();
        $account = $request->account();
        if ($account !== null && $this->library->onAnyAccount('account', $account) === null) {
            throw StripeError::noAccessTo($account);
        }
        $channel = is_string($given['channel'] ?? null) ? $given['channel'] : 'public';
        if ($channel === 'private_live') {
            throw StripeError::rule('A key of test mode installs a private app from the channel private_test.', 'channel');
        }
        if (($channel === 'private_test') !== $app->is('is_private')) {
            throw StripeError::rule($app->is('is_private') ? 'This app is private. Install it from the channel private_test.' : 'This app is not private. Install it from the channel public or testing.', 'channel');
        }
        if ($app->is('is_private') !== ($account === null)) {
            throw StripeError::rule($account === null ? 'An account installs an app that is public or in testing in the Dashboard. For a connected account, send the header Stripe-Account.' : 'Only the account of its developer can install a private app, without the header Stripe-Account.');
        }
        $challenge = $given['code_challenge'] ?? null;
        if ($account !== null && $challenge !== null) {
            if (! is_string($challenge) || preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $challenge) !== 1) {
                throw StripeError::rule('A code_challenge has 43 to 128 letters, digits, and the signs - . _ and ~.', 'code_challenge');
            }
            if (($given['code_challenge_method'] ?? null) !== 'S256') {
                throw StripeError::rule('A code_challenge needs the code_challenge_method S256.', 'code_challenge_method');
            }
        }

        $install = $this->of($app, $account);
        if ($install !== null && $app->is('is_private') && self::pending($install) === []) {
            return new Response(200, $install->toArray($version)); // "when that version is already installed with nothing pending, the existing install is returned"
        }
        $install = $this->install($app, $account, $channel);

        return new Response(200, ['status' => 'installing'] + ($account !== null && $app->is('uses_oauth') && $install->text('status') === 'installed'
            ? ['auth_code' => $this->code($app, $account, is_string($challenge) ? $challenge : null)] : []) + $install->toArray($version));
    }

    /** @link https://docs.stripe.com/api/apps/installs/update */
    private function authorize(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $install = $this->find($id, $request);
        $app = $this->named((string) $install->text('app'));
        if ($request->account() !== null && $app->is('is_yours') && self::pending($install) !== []) {
            throw StripeError::rule('The developer of an app cannot allow it more than the owner of the account did. The owner has to allow it in the Dashboard.');
        }
        $before = clone $install;
        $this->grant($install, $app);
        $this->announce('updated', $install, $before);

        return new Response(200, ['status' => 'installing'] + $install->toArray($version));
    }

    /** @link https://docs.stripe.com/api/apps/installs/uninstall */
    private function uninstall(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/uninstall');
        $install = $this->find($id, $request);
        $shown = ['status' => 'uninstalling'] + $install->toArray($version);
        $this->remove($install);

        return new Response(200, $shown);
    }

    /** @link https://docs.stripe.com/api/apps/installs/list */
    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'GET '.self::PATH);
        $app = null;
        if (is_string($given['app'] ?? null)) {
            $app = $this->library->onAnyAccount('app', $given['app']) ?? throw StripeError::noSuch(404, 'app', $given['app'], null);
        }
        $isDeveloper = $request->account() === null && $app?->is('is_yours') === true;
        $own = $request->account() ?? $this->accounts->ownId();
        if (! $isDeveloper && ($given['account'] ?? $own) !== $own) {
            throw StripeError::rule('The account filter must be the authenticated account, unless the developer of an app lists its installs.', 'account');
        }
        $all = array_filter($this->installs(), fn (Record $one): bool => $isDeveloper || $one->account === $request->account());

        return Page::inOrder(
            array_reverse($all),
            function (Record $one) use ($given): bool {
                foreach (array_intersect_key($given, ['account' => 1, 'app' => 1, 'approval_required' => 1, 'channel' => 1, 'created_by' => 1, 'status' => 1]) as $name => $value) {
                    if ($one->values[$name] !== $value) {
                        return false;
                    }
                }

                return ! isset($given['created']) || Lists::matches($given['created'], $one->created);
            },
            fn (Record $one): array => $one->toArray($version),
            Parameters::ofPage($request),
            self::PATH,
            fn (string $id, string $param): StripeError => StripeError::noSuch(400, 'install', $id, $param),
        );
    }

    private function install(Record $app, ?string $account, string $channel): Record
    {
        $install = $this->of($app, $account);
        $before = $install === null ? null : clone $install;
        $install ??= $this->library->add(new Record(self::INSTALL, 'appinst_test_'.substr(Id::make('x'), 2), $account, [
            'account' => $account ?? $this->accounts->ownId(),
            'app' => $app->id,
            'approval_required' => false,
            'auth_code' => null,
            'content_security_policy_granted' => self::NO_POLICY,
            'content_security_policy_pending' => self::NO_POLICY,
            'created_by' => $app->is('is_yours') ? null : $this->accounts->ownId(),
            'endpoints_granted' => [],
            'endpoints_pending' => [],
            'permissions_granted' => [],
            'permissions_pending' => [],
        ]));
        $install->values['channel'] = $channel;
        $install->values['status'] = 'installed';
        if ($app->is('next_fails')) {
            $app->values['next_fails'] = false;
            $install->values['status'] = 'install_failed';
            $this->announce($before === null ? 'created' : 'updated', $install, $before);

            return $install;
        }
        if ($before === null || $before->text('status') !== 'installed' || $app->is('is_private')) {
            $this->grant($install, $app);
        }
        $this->announce($before === null ? 'created' : 'updated', $install, $before);
        if ($before === null || $before->text('status') !== 'installed') {
            $this->events->record('account.application.authorized', self::application($app, $account));
        }

        return $install;
    }

    private function remove(Record $install): void
    {
        $app = $this->named((string) $install->text('app'));
        $gone = clone $install;
        $gone->isDeleted = true;
        $this->library->forget($install);
        $this->announce('deleted', $gone, null);
        $account = $install->account === null ? null : $this->library->onAnyAccount('account', $install->account);
        if ($install->account !== null) {
            $this->oauth->revoke($install->account, $app->text('client_id'));
        }
        if ($account !== null && $account->text('client') === $app->text('client_id')) {
            $this->accounts->disconnect($account); // Nothing but the app connected it.
        } else {
            $this->events->record('account.application.deauthorized', self::application($app, $install->account));
        }
    }

    /**
     * "Stripe sends each install event to the app developer, to the account that installed the app, and to the embedding platform that created the
     * install".
     *
     * @link https://docs.stripe.com/stripe-apps/events
     */
    private function announce(string $what, Record $install, ?Record $before): void
    {
        $this->events->begin(); // An owner can do all of this before your application asks for anything.
        foreach ($install->account === null || $install->text('created_by') !== null ? [null] : [$install->account, null] as $receiver) {
            $as = function (Record $one) use ($receiver): Record {
                $copy = new Record($one->kind, $one->id, $receiver, $one->values, $one->created);
                $copy->isDeleted = $one->isDeleted;

                return $copy;
            };
            if ($before === null) {
                $this->events->record("apps.install.{$what}", $as($install));
            } else {
                $this->events->changed("apps.install.{$what}", $as($before), $as($install));
            }
        }
    }

    /** The installer allows all that the newest version asks for. */
    private function grant(Record $install, Record $app): void
    {
        foreach (self::WANTED as $name) {
            $install->values["{$name}_granted"] = $app->map($name);
        }
        $this->compare($install, $app);
    }

    /** What the newest version asks for and nobody allowed yet. */
    private function compare(Record $install, Record $app): void
    {
        foreach (['endpoints', 'permissions'] as $name) {
            $install->values["{$name}_pending"] = array_values(array_diff(self::texts($app->map($name)), self::texts($install->map("{$name}_granted"))));
        }
        foreach (array_keys(self::NO_POLICY) as $name) {
            $granted = $install->map('content_security_policy_granted')[$name] ?? [];
            $wanted = $app->map('content_security_policy')[$name] ?? [];
            $pending[$name] = array_values(array_diff(self::texts($wanted), self::texts($granted)));
        }
        $install->values['content_security_policy_pending'] = $pending;
        $install->values['approval_required'] = ! $app->is('is_private') && self::pending($install) !== [];
    }

    /** @return list<string> */
    private static function pending(Record $install): array
    {
        $policy = $install->map('content_security_policy_pending');

        return [...self::texts($install->map('endpoints_pending')), ...self::texts($install->map('permissions_pending')), ...self::texts($policy['connect_src'] ?? []), ...self::texts($policy['image_src'] ?? [])];
    }

    /** @return list<string> */
    private static function texts(mixed $list): array
    {
        return array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
    }

    /**
     * @param  array{permissions: list<string>, content_security_policy: array<string, list<string>>, endpoints: list<string>}  $wants
     * @return array<string, mixed>
     */
    private static function checked(array $wants): array
    {
        $unknown = array_key_first(array_diff_key($wants['content_security_policy'], self::NO_POLICY));
        if ($unknown !== null) {
            throw new StripeFakeException("'{$unknown}' is no part of the content security policy of an app. It has connect_src and image_src.");
        }

        return ['content_security_policy' => array_replace(self::NO_POLICY, $wants['content_security_policy'])] + $wants;
    }

    private function code(Record $app, string $account, ?string $challenge = null): string
    {
        return $this->oauth->code(['client_id' => $app->text('client_id'), 'account' => $account, 'scope' => 'stripe_apps', 'is_app' => true, 'code_challenge' => $challenge]);
    }

    private static function application(Record $app, ?string $account): Record
    {
        return new Record('application', (string) $app->text('client_id'), $account, ['name' => null]);
    }

    /** @return array<string, Record> Of every account, oldest first. */
    private function installs(): array
    {
        return array_filter($this->library->everywhere(self::INSTALL), fn (Record $one): bool => $one->account === null || $this->library->onAnyAccount('account', $one->account) !== null);
    }

    private function of(Record $app, ?string $account): ?Record
    {
        return array_values(array_filter($this->installs(), fn (Record $one): bool => $one->text('app') === $app->id && $one->account === $account))[0] ?? null;
    }

    private function ofApp(Record $app, ?string $account): Record
    {
        return $this->of($app, $account === $this->accounts->ownId() ? null : $account) ?? throw new StripeFakeException("The app {$app->id} is not installed on ".($account ?? 'your own account').'.');
    }

    /** @param  bool  $isDeveloper  Whether the developer may see it without the header Stripe-Account. */
    private function find(string $id, RecordedRequest $request, bool $isDeveloper = false): Record
    {
        $install = $this->installs()[$id] ?? null;
        $isSeen = $install !== null && ($install->account === $request->account() || ($isDeveloper && $request->account() === null));

        return $isSeen ? $install : throw StripeError::noSuchInstall($id);
    }
}
