<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use stdClass;

/**
 * What an application sets up to take payments in person: locations, readers and their configurations.
 *
 * Checked in Stripe test mode on 2026-12-29 and 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal
 */
final readonly class Terminal implements Endpoints
{
    private const PATH = '/v1/terminal';

    /** What each code registers. @link https://docs.stripe.com/terminal/references/testing#simulated-reader */
    private const SIMULATED = [
        'simulated-wpe' => 'simulated_wisepos_e',
        'simulated-s700' => 'simulated_stripe_s700',
        'simulated-s710' => 'simulated_stripe_s710',
        'simulated-t600' => 'simulated_stripe_t600',
        'simulated-m425' => 'simulated_verifone_m425',
        'simulated-p630' => 'simulated_verifone_p630',
        'simulated-ux700' => 'simulated_verifone_ux700',
        'simulated-v660p' => 'simulated_verifone_v660p',
    ];

    private const ADDRESS = ['city' => '', 'country' => '', 'line1' => '', 'line2' => '', 'postal_code' => '', 'state' => ''];

    private const JAPANESE_ADDRESS = ['city' => '', 'country' => '', 'line1' => '', 'line2' => '', 'postal_code' => '', 'state' => '', 'town' => ''];

    private Resource $locations;

    private Resource $readers;

    private Resource $configurations;

    public function __construct(private Library $library, Events $events, private TerminalUpdates $updates)
    {
        $path = self::PATH;
        $this->locations = new Resource(
            $library, $events, 'terminal.location', "{$path}/locations", 'tml', null,
            create: $this->location(...), update: $this->move(...), called: 'location', filters: [],
        );
        $this->readers = new Resource(
            $library, $events, 'terminal.reader', "{$path}/readers", 'tmr', null,
            create: $this->reader(...), update: $this->rename(...), handled: ['registration_code'], without: ['retrieve', 'delete'], called: 'terminal.reader',
            filters: ['device_type' => 'device_type', 'location' => 'location', 'serial_number' => 'serial_number', 'status' => 'status'],
        );
        $this->configurations = new Resource(
            $library, $events, 'terminal.configuration', "{$path}/configurations", 'tmc_test', 'configuration',
            create: $this->configuration(...), update: $this->configure(...), filters: ['is_account_default' => 'is_account_default'], without: ['retrieve', 'delete'], called: 'configuration',
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->locations->routes(),
            ...$this->readers->routes(),
            'GET '.self::PATH.'/readers/{id}' => $this->retrieveReader(...),
            'DELETE '.self::PATH.'/readers/{id}' => $this->deleteReader(...),
            ...array_map($this->withDefault(...), $this->configurations->routes()),
            'GET '.self::PATH.'/configurations/{id}' => $this->withDefault($this->retrieveConfiguration(...)),
            'DELETE '.self::PATH.'/configurations/{id}' => $this->withDefault($this->deleteConfiguration(...)),
            // Only a reader or the SDK may use it. Checked in Stripe test mode on 2026-12-30.
            'POST '.self::PATH.'/refunds' => fn (): Response => throw StripeError::rule('This endpoint needs a session key of the Terminal SDK. Refund a payment with the refunds of your account, or on a reader.'),
            'POST '.self::PATH.'/connection_tokens' => $this->connect(...),
            'POST '.self::PATH.'/onboarding_links' => $this->onboard(...),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/terminal/locations/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function location(array $given, RecordedRequest $request): array
    {
        TerminalRules::ensureAnAddress($given);
        $given = ['metadata' => $given['metadata'] ?? []] + self::withPhone($given, is_array($given['address'] ?? null) ? $given['address']['country'] ?? 'JP' : 'JP');
        if (! isset($given['address'])) {
            return $this->withOverrides([...$given, ...self::japanese($given, $request), 'device_deploy_group_details' => new stdClass, 'device_deploy_groups' => []], $given, $request);
        }
        $address = is_array($given['address']) ? $given['address'] : [];
        PlaceRules::ensure($address);

        return $this->withOverrides([
            ...$given,
            'address' => [...self::ADDRESS, ...$address],
            'device_deploy_group_details' => new stdClass,
            'device_deploy_groups' => [],
        ], $given, $request);
    }

    /**
     * @link https://docs.stripe.com/api/terminal/locations/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function move(array $given, Record $location, RecordedRequest $request): array
    {
        $groups = $this->updates->groupsOf($given, $location, $request);
        $isInJapan = $location->map('address_kana') !== [] || $location->map('address_kanji') !== [];
        foreach ($isInJapan ? [] : ['address_kana', 'address_kanji'] as $name) {
            if (isset($given[$name])) {
                TerminalRules::ensureNames(array_intersect_key($given, [$name => 1]), true);
                throw TerminalRules::otherCountry("{$name}[country]");
            }
        }
        TerminalRules::ensureNames($given, $isInJapan);
        TerminalRules::ensureAName(Input::merge($location->values, $given));
        $given = self::withPhone($given, $isInJapan ? 'JP' : $location->map('address')['country'] ?? 'US');
        if ($isInJapan) {
            if (isset($given['address'])) {
                throw StripeError::rule('The address of a location in JP goes in address_kana or address_kanji.');
            }
            $merged = Input::merge($location->values, $given);

            return $this->withOverrides([...$merged, ...self::japanese($merged, $request), ...$groups], $given, $request);
        }
        $address = is_array($given['address'] ?? null) ? $given['address'] : [];
        if (array_key_exists('country', $address) && $address['country'] !== $location->map('address')['country']) {
            throw TerminalRules::otherCountry('address[country]');
        }
        $address = array_map(fn (mixed $value): mixed => $value ?? '', array_replace($location->map('address'), $address));
        PlaceRules::ensure($address);
        $values = [...Input::merge($location->values, $given), 'address' => $address, ...$groups];

        return $this->withOverrides($values, $given, $request);
    }

    /**
     * In Japan an address is in kana, in kanji or in both. Stripe writes the one that is missing itself, which the fake cannot.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function japanese(array $given, RecordedRequest $request): array
    {
        $values = ['address' => array_fill_keys(array_keys(self::ADDRESS), null), 'display_name' => $given['display_name'] ?? '', 'display_name_kana' => $given['display_name_kana'] ?? null, 'display_name_kanji' => $given['display_name_kanji'] ?? null];
        foreach (['kana', 'kanji'] as $script) {
            $address = is_array($given["address_{$script}"] ?? null) ? $given["address_{$script}"] : [];
            foreach (['city', 'postal_code', 'state', 'town'] as $name) {
                if (($address[$name] ?? '') === '') {
                    throw UnsupportedRequest::detail($request->method, $request->path, "an address in Japan without address_{$script}[{$name}], which Stripe then writes itself,");
                }
            }
            // Checked in Stripe test mode on 2026-12-30: no hyphen, and in kanji the wide digits of a Japanese keyboard.
            $code = str_replace('-', '', is_string($address['postal_code']) ? $address['postal_code'] : '');
            $values["address_{$script}"] = [...self::JAPANESE_ADDRESS, ...$address, 'country' => 'JP', 'postal_code' => $script === 'kanji' ? mb_convert_kana($code, 'N') : $code];
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function withOverrides(array $values, array $given, RecordedRequest $request): array
    {
        $id = $given['configuration_overrides'] ?? null;
        if (is_string($id) && ! $this->isConfiguration($id, $request)) {
            throw StripeError::noSuch(404, 'configuration', $id, null);
        }

        return array_filter($values, fn (mixed $value, string $name): bool => $value !== null || ! in_array($name, ['configuration_overrides', 'phone'], true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function withPhone(array $given, mixed $country): array
    {
        return is_string($given['phone'] ?? null) ? ['phone' => PhoneNumbers::read($given['phone'], 'phone', is_string($country) ? $country : '')] + $given : $given;
    }

    private function isConfiguration(string $id, RecordedRequest $request): bool
    {
        $configuration = $this->library->record('terminal.configuration', $id, $request->account());

        return $configuration !== null && ! $configuration->isDeleted;
    }

    /**
     * @link https://docs.stripe.com/api/terminal/readers/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function reader(array $given, RecordedRequest $request): array
    {
        $code = is_string($given['registration_code'] ?? null) ? $given['registration_code'] : '';
        $type = self::SIMULATED[$code] ?? throw StripeError::refusedValue("Invalid registration code tokens [{$code}]. The fake has the simulated readers: ".implode(', ', array_keys(self::SIMULATED)).'.', 'registration_code');
        $location = $given['location'] ?? throw StripeError::rule('Missing required param: location.', null, 'parameter_missing');
        if (! is_string($location) || $this->library->record('terminal.location', $location, $request->account()) === null) {
            throw StripeError::noSuch(404, 'location', is_string($location) ? $location : '', null);
        }
        $serial = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));

        return [
            'action' => null,
            'device_sw_version' => '',
            'device_type' => $type,
            'ip_address' => '0.0.0.0',
            'label' => is_string($given['label'] ?? null) ? $given['label'] : "{$code}-{$serial}",
            'last_reported_at' => Clock::now(),
            'last_seen_at' => Clock::now() * 1000,
            'location' => $location,
            'metadata' => $given['metadata'] ?? [],
            'serial_number' => $serial,
            'software' => ['version' => 'Firmware  - ROM '],
            'status' => 'online',
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function rename(array $given, Record $reader): array
    {
        return array_replace(Input::merge($reader->values, $given), array_key_exists('label', $given) ? ['label' => $given['label'] ?? ''] : []);
    }

    /** One that was deleted is still found. */
    private function retrieveReader(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/readers/{id}');

        return new Response(200, self::show($this->findReader($id, $request), $version));
    }

    /** @link https://docs.stripe.com/api/terminal/readers/delete */
    private function deleteReader(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/readers/{id}');
        $reader = $this->findReader($id, $request);
        $reader->isDeleted = true;

        return new Response(200, self::show($reader, $version));
    }

    private function findReader(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('terminal.reader', $id, $request->account()) ?? throw StripeError::noSuch(404, 'terminal.reader', $id, null);
    }

    /** @return array<string, mixed> */
    private static function show(Record $reader, ApiVersion $version): array
    {
        return $reader->toArray($version) + ($reader->isDeleted ? ['device_type' => $reader->text('device_type'), 'serial_number' => $reader->text('serial_number')] : []);
    }

    /**
     * Every account has a configuration from the start. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  Closure(RecordedRequest, ApiVersion, string, string): Response  $answer
     * @return Closure(RecordedRequest, ApiVersion, string, string): Response
     */
    private function withDefault(Closure $answer): Closure
    {
        return function (RecordedRequest $request, ApiVersion $version, string $id, string $other) use ($answer): Response {
            $account = $request->account();
            if (array_filter($this->library->records('terminal.configuration', $account), fn (Record $one): bool => $one->is('is_account_default')) === []) {
                $this->library->add(new Record('terminal.configuration', Id::make('tmc_test'), $account, ['is_account_default' => true, 'name' => 'Default test configuration']));
            }

            return $answer($request, $version, $id, $other);
        };
    }

    /**
     * @link https://docs.stripe.com/api/terminal/configuration/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function configuration(array $given, RecordedRequest $request): array
    {
        TerminalRules::ensureConfiguration($given);
        $this->ensureFiles($given, $request);

        return [...self::withoutUnset($given), 'is_account_default' => false, 'name' => $given['name'] ?? ''];
    }

    /**
     * @link https://docs.stripe.com/api/terminal/configuration/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function configure(array $given, Record $configuration, RecordedRequest $request): array
    {
        if ($configuration->isDeleted) {
            throw StripeError::noSuch(404, 'configuration', $configuration->id, 'configuration');
        }
        TerminalRules::ensureConfiguration($given);
        $this->ensureFiles($given, $request);
        $name = array_key_exists('name', $given) ? ['name' => $given['name'] ?? ''] : [];

        return self::withoutUnset([...Input::merge($configuration->values, $given), ...$name]);
    }

    /**
     * Stripe leaves a kind of reader out once it has no picture any more. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function withoutUnset(array $values): array
    {
        return array_filter($values, fn (mixed $value): bool => $value !== null && $value !== ['splashscreen' => null] && $value !== ['admin_menu_passcode' => null]);
    }

    /**
     * The picture that a kind of reader shows has to be a file, and so do the certificates of its network. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensureFiles(array $given, RecordedRequest $request): void
    {
        foreach ($given as $reader => $terms) {
            $file = is_array($terms) ? $terms['splashscreen'] ?? null : null;
            if (is_string($file) && $file !== '' && $this->library->record('file', $file, $request->account()) === null) {
                throw StripeError::noSuch(400, 'file_upload', $file, "{$reader}[splashscreen]");
            }
        }
        $network = is_array($given['wifi'] ?? null) ? $given['wifi'] : [];
        foreach (['enterprise_eap_peap', 'enterprise_eap_tls'] as $type) {
            foreach (['client_certificate_file', 'private_key_file', 'ca_certificate_file'] as $name) {
                $file = is_array($network[$type] ?? null) ? $network[$type][$name] ?? null : null;
                if (is_string($file) && $this->library->record('file', $file, $request->account()) === null) {
                    throw StripeError::noSuch(400, 'file_upload', $file, "wifi[{$type}][{$name}]");
                }
            }
        }
    }

    /** One that was deleted is still found. */
    private function retrieveConfiguration(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/configurations/{id}');

        return new Response(200, $this->findConfiguration($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/terminal/configuration/delete */
    private function deleteConfiguration(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/configurations/{id}');
        $configuration = $this->findConfiguration($id, $request);
        if ($configuration->is('is_account_default')) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'deleting the default configuration of an account');
        }
        foreach ($this->library->records('terminal.location', $request->account()) as $location) {
            if ($location->text('configuration_overrides') === $id) {
                throw StripeError::refusedValue("The configuration cannot be deleted while the location {$location->id} uses it.", 'configuration');
            }
        }
        $configuration->isDeleted = true;

        return new Response(200, $configuration->toArray($version));
    }

    private function findConfiguration(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('terminal.configuration', $id, $request->account()) ?? throw StripeError::noSuch(404, 'configuration', $id, 'configuration');
    }

    /** @link https://docs.stripe.com/api/terminal/connection_tokens/create */
    private function connect(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/connection_tokens');

        // Stripe does not check whether the location exists.
        return new Response(200, Specification::complete('terminal.connection_token', [...$given, 'object' => 'terminal.connection_token', 'secret' => 'pst_test_'.bin2hex(random_bytes(16))], $version));
    }

    /** @link https://docs.stripe.com/api/terminal/onboarding_link/create */
    private function onboard(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/onboarding_links');
        if (is_string($given['on_behalf_of'] ?? null) && $this->library->onAnyAccount('account', $given['on_behalf_of']) === null) {
            throw StripeError::rule("You must provide a value for 'connected_account_id'.");
        }
        $options = is_array($given['link_options'] ?? null) ? $given['link_options'] : [];
        if (is_array($options['apple_terms_and_conditions'] ?? null)) {
            $options['apple_terms_and_conditions'] += ['allow_relinking' => false];
        }

        return new Response(200, Specification::complete('terminal.onboarding_link', [
            ...$given, 'link_options' => $options, 'object' => 'terminal.onboarding_link', 'redirect_url' => 'https://connect.stripe.com/terminal/'.bin2hex(random_bytes(12)),
        ], $version));
    }
}
