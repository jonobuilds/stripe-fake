<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use stdClass;

/**
 * What an application sets up to take payments in person: locations, readers and their configurations.
 *
 * Checked in Stripe test mode on 2026-12-29.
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

    /** Tips are chosen from this many percentages or more. */
    private const FEWEST_PERCENTAGES = 3;

    private Resource $locations;

    private Resource $readers;

    private Resource $configurations;

    public function __construct(private Library $library, Events $events)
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
            ...$this->configurations->routes(),
            'GET '.self::PATH.'/configurations/{id}' => $this->retrieveConfiguration(...),
            'DELETE '.self::PATH.'/configurations/{id}' => $this->deleteConfiguration(...),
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
        if (! isset($given['address'], $given['display_name'])) {
            // An address in kana or kanji is for Japan.
            foreach (['address_kana', 'address_kanji', 'display_name_kana', 'display_name_kanji'] as $name) {
                if (isset($given[$name])) {
                    throw UnsupportedRequest::detail($request->method, $request->path, "{$name} without address and display_name");
                }
            }
            throw StripeError::rule('A location needs an address and a display_name.', null, 'parameter_missing');
        }
        $address = is_array($given['address']) ? $given['address'] : [];
        self::ensureComplete($address);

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
        if (isset($given['device_deploy_groups'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the device_deploy_groups parameter');
        }
        $address = is_array($given['address'] ?? null) ? $given['address'] : [];
        if (isset($address['country']) && $address['country'] !== $location->map('address')['country']) {
            throw StripeError::refusedValue('The country of a location cannot change.', 'address[country]');
        }
        $address = array_map(fn (mixed $value): mixed => $value ?? '', array_replace($location->map('address'), $address));
        self::ensureComplete($address);
        $values = [...Input::merge($location->values, $given), 'address' => $address];

        return $this->withOverrides($values, $given, $request);
    }

    /** @param  array<array-key, mixed>  $address */
    private static function ensureComplete(array $address): void
    {
        $country = is_string($address['country'] ?? null) ? $address['country'] : '';
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || $country === 'ZZ') {
            throw StripeError::refusedValue("The country '{$country}' is not one of the two-letter codes.", 'address[country]');
        }
        $needed = ['line1', 'city', 'postal_code', ...(in_array($country, ['AU', 'CA', 'US'], true) ? ['state'] : [])];
        foreach ($needed as $name) {
            if (($address[$name] ?? '') === '') {
                throw StripeError::rule("A location in {$country} needs address[{$name}].", null, 'parameter_missing');
            }
        }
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
        $type = self::SIMULATED[$code] ?? throw StripeError::refusedValue("The registration code '{$code}' is not the one of a simulated reader: ".implode(', ', array_keys(self::SIMULATED)).'.', 'registration_code');
        $location = $given['location'] ?? throw StripeError::rule('A reader needs a location.', null, 'parameter_missing');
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
     * @link https://docs.stripe.com/api/terminal/configuration/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function configuration(array $given): array
    {
        self::ensureTips($given);

        return [...array_filter($given, fn (mixed $value): bool => $value !== null), 'is_account_default' => false, 'name' => $given['name'] ?? ''];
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
        self::ensureTips($given);
        $name = array_key_exists('name', $given) ? ['name' => $given['name'] ?? ''] : [];

        return array_filter([...Input::merge($configuration->values, $given), ...$name], fn (mixed $value): bool => $value !== null);
    }

    /** @param  array<string, mixed>  $given */
    private static function ensureTips(array $given): void
    {
        foreach (is_array($given['tipping'] ?? null) ? $given['tipping'] : [] as $currency => $tips) {
            $percentages = is_array($tips) ? $tips['percentages'] ?? null : null;
            if (is_array($percentages) && count($percentages) < self::FEWEST_PERCENTAGES) {
                throw StripeError::refusedValue('A tip needs at least '.self::FEWEST_PERCENTAGES.' percentages to choose from.', "tipping[{$currency}][percentages]");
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
        $options = is_array($given['link_options'] ?? null) ? $given['link_options'] : [];
        if (is_array($options['apple_terms_and_conditions'] ?? null)) {
            $options['apple_terms_and_conditions'] += ['allow_relinking' => false];
        }

        return new Response(200, Specification::complete('terminal.onboarding_link', [
            ...$given, 'link_options' => $options, 'object' => 'terminal.onboarding_link', 'redirect_url' => 'https://connect.stripe.com/terminal/'.bin2hex(random_bytes(12)),
        ], $version));
    }
}
