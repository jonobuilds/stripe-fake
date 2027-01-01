<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The kinds of payment method that a payment or a setup takes, and what the request wants from each of them.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options
 */
final readonly class PaymentTypes
{
    public const CARD = 'card';

    /** One of your own, such as cheques. @link https://docs.stripe.com/payments/payment-methods/custom-payment-methods */
    public const CUSTOM = 'custom';

    public const CUSTOM_KIND = 'custom_payment_method_type';

    /** What Stripe calls a debit of a bank account that is a source. It no longer makes any. */
    public const LEGACY_DEBIT = 'ach_debit';

    /** A card on a reader. @link https://docs.stripe.com/terminal */
    public const PRESENT = 'card_present';

    /** A debit card of the Canadian network Interac on a reader. @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA */
    public const INTERAC = 'interac_present';

    /** What names the types of the payments of a subscription: payment_settings[payment_method_types]. */
    public const BY_SUBSCRIPTION = 'payment_settings';

    /** @link https://docs.stripe.com/payments/ach-direct-debit */
    public const BANK_ACCOUNT = 'us_bank_account';

    /** @link https://docs.stripe.com/payments/bacs-debit */
    public const BACS = 'bacs_debit';

    /** @link https://docs.stripe.com/payments/sepa-debit */
    public const SEPA = 'sepa_debit';

    /** @link https://docs.stripe.com/payments/acss-debit */
    public const ACSS = 'acss_debit';

    /** @link https://docs.stripe.com/payments/au-becs-debit */
    public const AU_BECS = 'au_becs_debit';

    /** @link https://docs.stripe.com/payments/nz-bank-account */
    public const NZ_BANK_ACCOUNT = 'nz_bank_account';

    /** The kinds of bank account that are debited, which takes days, and the currencies of each. */
    private const DEBITS = [
        self::BANK_ACCOUNT => ['usd'], self::BACS => ['gbp'], self::SEPA => ['eur'], self::ACSS => ['cad', 'usd'], self::AU_BECS => ['aud'], self::NZ_BANK_ACCOUNT => ['nzd'],
    ];

    /** Cash that the customer has with Stripe, which comes by bank transfer. @link https://docs.stripe.com/payments/customer-balance */
    public const CASH = 'customer_balance';

    /**
     * @param  list<string>  $types
     * @param  string|null  $namedBy  The parameter that named them, or null when that was left to Stripe.
     * @param  array<string, array<string, mixed>>  $wanted  By type.
     * @param  list<string>|null  $allowed  What allowed_payment_method_types said, with those that are switched off.
     * @param  list<string>|null  $excluded  What excluded_payment_method_types said.
     * @param  string|null  $configuration  Your settings that offer them, when no request named the types.
     */
    public function __construct(
        public array $types = [self::CARD],
        public ?string $namedBy = null,
        private array $wanted = [],
        public ?array $allowed = null,
        public ?array $excluded = null,
        public ?string $configuration = null,
    ) {}

    /**
     * With what your settings offer.
     *
     * @param  list<string>|null  $types  Null for the default configuration, for which the fake takes it that it offers what the application uses.
     */
    public function offered(string $configuration, ?array $types): self
    {
        $namedBy = $types === null ? null : MethodConfigurations::NAMED;

        return (new self($types ?? [self::CARD], $namedBy, $this->wanted, null, $this->excluded, $configuration))->without($this->excluded);
    }

    /**
     * Without those that a request leaves out. Link goes with cards.
     *
     * @param  list<string>|null  $excluded
     */
    public function without(?array $excluded): self
    {
        $gone = in_array(self::CARD, $excluded ?? [], true) ? [...$excluded, RedirectMethods::LINK] : $excluded ?? [];
        // One that was left out before comes back.
        $types = $this->namedBy === null && ! in_array(self::CARD, $this->types, true) ? [self::CARD, ...$this->types] : $this->types;

        return new self(array_values(array_diff($types, $gone)), $this->namedBy, $this->wanted, $this->allowed, $excluded, $this->configuration);
    }

    /**
     * Without those that do not take the amount, when the request leaves the choice to Stripe. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  bool  $isPage  Whether they are for a page, which leaves them out whatever the request says.
     */
    public function forAmount(int $amount, string $currency, bool $isPage = false): self
    {
        $isChoice = $this->namedBy === 'allowed_payment_method_types';
        $all = $isChoice && $this->allowed !== null ? array_values(array_filter($this->allowed, fn (string $type): bool => ! self::isSwitchedOff($type))) : $this->types;
        $left = array_values(array_filter($all, fn (string $type): bool => RedirectMethods::outsideLimits($type, $amount, $currency) === null));
        if ($this->namedBy !== null && ($left === [] || ($this->namedBy === 'payment_method_types' && ! $isPage))) {
            foreach ($all as $type) {
                $error = RedirectMethods::outsideLimits($type, $amount, $currency);
                if ($error !== null) {
                    throw $isPage && $isChoice ? StripeError::allTypesSwitchedOff($this->namedBy) : $error;
                }
            }
        }

        return new self($left === [] ? $this->types : $left, $this->namedBy, $this->wanted, $this->allowed, $this->excluded, $this->configuration);
    }

    /** With one more thing that a request wants from a type. */
    public function wanting(string $type, string $option, mixed $value): self
    {
        return new self($this->types, $this->namedBy, [...$this->wanted, $type => [...$this->wanted[$type] ?? [], $option => $value]], $this->allowed, $this->excluded, $this->configuration);
    }

    /** @return array{id: string, parent: null}|null */
    public function configurationDetails(): ?array
    {
        return $this->configuration === null ? null : ['id' => $this->configuration, 'parent' => null];
    }

    public static function isSwitchedOff(string $type): bool
    {
        return in_array($type, AccountSettings::current()->switchedOff, true);
    }

    /** @return list<string> Those whose money comes from a bank account days later. */
    public static function debits(): array
    {
        return array_keys(self::DEBITS);
    }

    /** Whether it is a card, typed in or held against a reader. */
    public static function isCard(string $type): bool
    {
        return $type === self::CARD || self::isPresent($type);
    }

    /** Whether it is a card that is held against a reader. */
    public static function isPresent(string $type): bool
    {
        return $type === self::PRESENT || $type === self::INTERAC;
    }

    public static function isDebit(string $type): bool
    {
        return isset(self::DEBITS[$type]);
    }

    /** @return list<string> What a payment can be made with. */
    public static function known(): array
    {
        return [self::CARD, self::PRESENT, self::INTERAC, ...self::debits(), self::CASH, ...array_filter(RedirectMethods::types(), fn (string $type): bool => ! RedirectMethods::isGone($type))];
    }

    /** @return list<string>|null The currencies that a type takes, or null for any. */
    private static function currencies(string $type): ?array
    {
        return match (true) {
            self::isDebit($type) => self::DEBITS[$type],
            $type === self::INTERAC => ['cad'],
            $type === self::LEGACY_DEBIT => ['usd'],
            RedirectMethods::isKnown($type) => RedirectMethods::currencies($type),
            default => null,
        };
    }

    /** Whether the money can be held until it is captured. */
    private static function canWait(string $type): bool
    {
        return ($type !== self::INTERAC && self::isCard($type)) || (RedirectMethods::isKnown($type) && RedirectMethods::canWait($type));
    }

    /** The parameter that names the types, which has another name since 2026-09-30.endive. */
    public static function parameter(Parameters $params): ?string
    {
        return $params->has('payment_method_types') ? 'payment_method_types' : ($params->has('allowed_payment_method_types') ? 'allowed_payment_method_types' : null);
    }

    /**
     * @param  list<string>  $supported
     * @param  'payment'|'setup'  $kind
     */
    public static function read(Parameters $params, array $supported, string $kind = 'payment'): self
    {
        $name = self::parameter($params);
        if ($name === null) {
            return (new self)->with($params, $kind);
        }
        $types = $params->isEmpty($name) ? [] : array_values(array_unique($params->strings($name)));
        if ($types === []) {
            throw StripeError::emptyParameter($name); // Checked in Stripe test mode on 2026-12-30, like the unknown types.
        }
        foreach ($types as $type) {
            if ($type === 'custom') {
                throw $params->unsupported("{$name}[]={$type}");
            }
            if (! in_array($type, $supported, true)) {
                throw StripeError::unknownType($type, $kind, $name);
            }
        }

        // Checked in Stripe test mode on 2026-12-30.
        $off = array_values(array_filter($types, self::isSwitchedOff(...)));
        if ($off !== [] && $name === 'payment_method_types') {
            throw StripeError::typeSwitchedOff($off[0], $kind);
        }
        $allowed = $name === 'allowed_payment_method_types' ? $types : null;
        $types = array_values(array_diff($types, $off));
        if ($types === []) {
            throw StripeError::allTypesSwitchedOff();
        }

        return (new self($types, $name, allowed: $allowed))->with($params, $kind);
    }

    /**
     * With what a later request wants. Stripe ignores the options of a type that the payment does not take.
     *
     * @param  'payment'|'setup'  $kind
     */
    public function with(Parameters $params, string $kind = 'payment'): self
    {
        if (! $params->has('payment_method_options')) {
            return $this;
        }
        $wanted = MethodOptions::read($params, $kind, $this->wanted);
        $given = $params->nested('payment_method_options', null);
        if (($wanted[self::CARD]['request_overcapture'] ?? null) === 'if_available' && ! ChargeLimits::allowsOvercapture()) { // How much more depends on the card, its country and what your business sells.
            throw $params->unsupported('payment_method_options[card][request_overcapture]=if_available before the test names your limit with allowsOvercapture()');
        }
        if ($given->has(self::ACSS) && ! $given->isEmpty(self::ACSS) && ($kind === 'payment' || $this->types === [] || in_array(self::ACSS, $this->types, true))) { // A setup without this type says nothing about them. Checked in Stripe test mode on 2027-01-01.
            $wanted[self::ACSS] = array_filter($this->canadianMandate($given->nested(self::ACSS, null)), fn (mixed $value): bool => $value !== null) + $wanted[self::ACSS];
        }
        if ($given->has(self::CASH) && ! $given->isEmpty(self::CASH)) {
            $wanted[self::CASH] = $this->transfer($given->nested(self::CASH, null)) + $wanted[self::CASH];
        }

        return new self($this->types, $this->namedBy, $wanted, $this->allowed, $this->excluded, $this->configuration);
    }

    /** Without what counted for one attempt only. */
    public function afterAttempt(): self
    {
        return new self($this->types, $this->namedBy, MethodOptions::afterAttempt($this->wanted), $this->allowed, $this->excluded, $this->configuration);
    }

    /** For what a payment with this type is saved, which the type can say on its own: off_session, on_session or null. */
    public function usage(string $type, ?string $ofPayment): ?string
    {
        $own = $this->wanted[$type]['setup_future_usage'] ?? null;

        return is_string($own) ? ($own === 'none' ? null : $own) : $ofPayment;
    }

    /** @return array<string, mixed>|null What another provider found out about the customer. @link https://docs.stripe.com/payments/payment-intents/three-d-secure-import */
    public function authenticatedElsewhere(): ?array
    {
        $given = $this->wanted[self::CARD]['three_d_secure'] ?? null;

        return is_array($given) ? Library::named($given) : null;
    }

    /** With what the Checkout Session that it belongs to says. */
    public function ofSession(self $session): self
    {
        return new self($this->types, $this->namedBy, [...$this->wanted, ...MethodOptions::ofSession($session->wanted)], $this->allowed, null, $session->configuration);
    }

    /** With the options that were sent before the types changed. */
    public function remembering(self $earlier): self
    {
        return new self($this->types, $this->namedBy, $earlier->wanted, $this->allowed);
    }

    /**
     * With the type of a payment method that is used. Without named types, your settings in the Dashboard decide, and the fake takes it that
     * they allow what the application uses. Bank transfers have to be named.
     */
    /** @param  'payment'|'setup'  $kind */
    public function including(string $type, string $kind = 'payment'): self
    {
        if (in_array($type, $this->types, true)) {
            return $this;
        }

        if (in_array($type, $this->excluded ?? [], true) || $this->namedBy === MethodConfigurations::NAMED || ($this->namedBy === null && self::isSwitchedOff($type))) {
            throw StripeError::typeNotAllowed($type, $kind); // Checked in Stripe test mode on 2026-12-30.
        }

        return $this->namedBy === null && $type !== self::CASH
            ? new self([...$this->types, $type], null, $this->wanted, null, $this->excluded, $this->configuration)
            : throw StripeError::refusedValue("The payment method is of type {$type}, but this takes ".implode(', ', $this->types).' only.'); // Checked in Stripe test mode on 2026-12-28.
    }

    /** With a type that somebody who pays an invoice chose, whatever the invoice names. Checked in Stripe test mode on 2026-12-30. */
    public function adding(string $type): self
    {
        return in_array($type, $this->types, true) ? $this : new self([...$this->types, $type], $this->namedBy, $this->wanted, $this->allowed, $this->excluded, $this->configuration);
    }

    /** With what an application cannot ask for by itself. */
    public function withLegacyDebit(): self
    {
        return $this->adding(self::LEGACY_DEBIT);
    }

    public static function isTaken(string $type, string $currency): bool
    {
        $currencies = self::currencies($type);

        return $currencies === null || in_array($currency, $currencies, true);
    }

    /** What Stripe refuses when a payment is made with a payment method of this type. */
    public static function ensureTakes(string $type, string $currency, string $captureMethod): void
    {
        if ($captureMethod === 'manual' && ! self::canWait($type)) {
            throw StripeError::refusedValue("The payment method type {$type} does not take capture_method=manual.");
        }
        $currencies = self::currencies($type);
        if ($currencies !== null && ! in_array($currency, $currencies, true)) {
            throw StripeError::refusedValue("The payment method type {$type} takes ".implode(', ', $currencies)." only, and not {$currency}.", 'currency');
        }
    }

    /** @return array<string, mixed> What was asked for with payment_method_options. */
    public function wantedFor(string $type): array
    {
        return $this->wanted[$type] ?? [];
    }

    /** Whether the application asks for 3D Secure, whatever the card needs. */
    public function asksToAuthenticate(): bool
    {
        return in_array($this->wanted[self::CARD]['request_three_d_secure'] ?? null, ['any', 'challenge'], true);
    }

    /**
     * Whether the application wants the customer to authenticate this card, although their bank may not ask for it.
     *
     * Without the customer that fails for every card. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow#manual-three-ds
     */
    public function wantAuthentication(PaymentMethod $card, bool $isOffSession = false): bool
    {
        return $card->type() === self::CARD && $this->asksToAuthenticate() && ($isOffSession || TestCards::is3ds($card->testCard));
    }

    /** The type of the payment method that is chosen, or that a customer would choose in the browser. */
    public function of(?PaymentMethod $method): string
    {
        return $method?->type() ?? (in_array(self::CARD, $this->types, true) ? self::CARD : $this->types[0] ?? self::CARD);
    }

    /** @link https://docs.stripe.com/payments/incremental-authorization */
    public function mayIncrease(): bool
    {
        return ($this->wanted[self::CARD]['request_incremental_authorization'] ?? null) === 'if_available';
    }

    /** @link https://docs.stripe.com/terminal/features/incremental-authorizations */
    public function mayIncreaseOnReader(): bool
    {
        return ($this->wanted[self::PRESENT]['request_incremental_authorization_support'] ?? null) === true;
    }

    /**
     * How the money of a payment is taken when it is made with this type, which can have a capture method of its own. "Interac card
     * payments are authorized and captured in a single step", also with manual_preferred.
     *
     * @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA
     */
    public function captureMethod(string $type, string $ofPayment): string
    {
        $wanted = $this->wanted[self::PRESENT]['capture_method'] ?? null;

        return match (true) {
            ($this->wanted[$type]['capture_method'] ?? null) === 'manual' && ! self::isPresent($type) => 'manual',
            $wanted === null || ! self::isPresent($type) => $ofPayment,
            $type === self::INTERAC && $wanted === 'manual_preferred' => $ofPayment === 'manual' ? 'automatic' : $ofPayment,
            default => 'manual',
        };
    }

    /** Whether a card on a reader waits for its capture where its network can do that. */
    public function prefersToWait(): bool
    {
        return ($this->wanted[self::PRESENT]['capture_method'] ?? null) === 'manual_preferred';
    }

    /** The network that the application prefers for a card on a reader that belongs to two: domestic or international. */
    public function preferredNetwork(): ?string
    {
        $routing = $this->wanted[self::PRESENT]['routing'] ?? null;
        $asked = is_array($routing) ? $routing['requested_priority'] ?? null : null;

        return is_string($asked) ? $asked : null;
    }

    /** @link https://docs.stripe.com/payments/multicapture */
    public function mayCaptureAgain(): bool
    {
        return ($this->wanted[self::CARD]['request_multicapture'] ?? null) === 'if_available';
    }

    /** @link https://docs.stripe.com/payments/overcapture */
    public function mayOvercapture(): bool
    {
        return ($this->wanted[self::CARD]['request_overcapture'] ?? null) === 'if_available';
    }

    /** The kind of bank transfer that can bring the money, or null when only the cash that is there can pay. */
    public function transferType(): ?string
    {
        $transfer = $this->wanted[self::CASH]['bank_transfer'] ?? null;

        return is_array($transfer) && is_string($transfer['type'] ?? null) ? $transfer['type'] : null;
    }

    /** Where the account is that the customer sends euros to, or null for the usual one. */
    public function transferCountry(): ?string
    {
        $transfer = $this->wanted[self::CASH]['bank_transfer'] ?? null;
        $country = is_array($transfer) && is_array($transfer['eu_bank_transfer'] ?? null) ? $transfer['eu_bank_transfer']['country'] ?? null : null;

        return is_string($country) ? $country : null;
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public function ensureSaves(?string $usage): void
    {
        if ($usage !== null && in_array(self::CASH, $this->types, true)) {
            throw StripeError::refusedValue('setup_future_usage does not go together with the payment method type customer_balance.');
        }
    }

    /**
     * The type of a payment method that a request describes.
     *
     * @param  list<string>  $others  Besides cards, bank accounts and what the customer uses somewhere else.
     */
    public static function ofMethod(Parameters $params, array $others = []): ?string
    {
        $type = $params->string('type');
        if ($type === null || in_array($type, [self::CARD, ...$others, ...self::debits(), ...RedirectMethods::types()], true)) {
            return $type;
        }

        throw in_array($type, ['custom', 'stripe_balance', 'vipps'], true)
            ? $params->unsupported("{$params->name('type')}={$type}")
            : StripeError::refusedValue("There is no payment method type '{$type}' to make.", $params->name('type')); // Checked in Stripe test mode on 2026-12-30.
    }

    /** What Stripe refuses as soon as a payment names a type. */
    public function ensureFor(Parameters $params, string $currency, string $captureMethod, ?string $customer): void
    {
        foreach ($this->namedBy === null ? [] : $this->types as $type) {
            $currencies = self::currencies($type);
            if ($this->namedBy === 'allowed_payment_method_types' && count($this->types) > 1 && $currencies !== null && ! in_array($currency, $currencies, true)) {
                throw $params->unsupported("{$type} with {$currency}, which Stripe then leaves out by itself,");
            }
            self::ensureTakes($type, $currency, count($this->types) === 1 || $type === self::CASH ? $this->captureMethod($type, $captureMethod) : 'automatic');
        }
        RedirectMethods::ensureKonbini($this->wantedFor('konbini'));
        if (! in_array(self::CASH, $this->types, true)) {
            return;
        }
        if ($customer === null) {
            throw StripeError::refusedValue('A payment with customer_balance needs a customer.');
        }
        $type = $this->transferType();
        if ($type !== null && $type !== CashBalances::transferIn($currency)) {
            throw StripeError::refusedValue("The bank transfer {$type} does not take the currency {$currency}.");
        }
    }

    /**
     * As a payment or a setup shows it.
     *
     * @param  list<array<string, mixed>>|null  $plans  With what a card can be paid in parts. Null when the account does not have that by itself.
     * @return array<string, array<string, mixed>|stdClass>
     */
    public function options(bool $isSetup = false, ?array $plans = null): array
    {
        $shown = [];
        foreach ($this->types as $type) {
            if ($isSetup && in_array($type, ['pix', 'sofort', 'upi'], true)) { // Checked in Stripe test mode on 2026-12-30.
                $shown += isset($this->wanted[$type]['mandate_options']) ? [$type => ['mandate_options' => $this->wanted[$type]['mandate_options']]] : [];

                continue;
            }
            $wanted = MethodOptions::shown($type, $this->wanted[$type] ?? [], $isSetup);
            $parts = is_array($wanted['installments'] ?? null) ? $wanted['installments'] : null;
            if ($type === self::CARD && ! $isSetup && ($parts !== null || $plans !== null)) {
                $wanted['installments'] = ['available_plans' => $plans ?? [], 'enabled' => $parts['enabled'] ?? true, 'plan' => $parts['plan'] ?? null];
            }
            $shown[$type] = $wanted + match ($type) {
                self::BANK_ACCOUNT => ['mandate_options' => new stdClass, ...($isSetup ? [] : ['transaction_purpose' => 'unspecified']), 'verification_method' => 'automatic'],
                self::BACS, self::SEPA => $isSetup ? ['mandate_options' => new stdClass] : [],
                self::ACSS => ['verification_method' => 'automatic'],
                self::AU_BECS, self::NZ_BANK_ACCOUNT, self::LEGACY_DEBIT => [],
                self::CASH => ['funding_type' => null],
                self::PRESENT => $isSetup ? [] : ['request_extended_authorization' => false, 'request_incremental_authorization_support' => false, 'surcharge' => ['maximum_amount' => 0, 'status' => 'unavailable']],
                self::INTERAC => [],
                default => RedirectMethods::isKnown($type) ? RedirectMethods::options($type) : [...($isSetup ? [] : ['installments' => null]), 'mandate_options' => null, 'network' => null, 'request_three_d_secure' => 'automatic'],
            };
        }

        return array_map(fn (array $one): array|stdClass => $one === [] ? new stdClass : $one, $shown);
    }

    /**
     * What the customer agrees to, which Stripe needs before every debit in Canada. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/acss-debit#mandates
     *
     * @return array<string, mixed>
     */
    private function canadianMandate(Parameters $given): array
    {
        $wanted = ['currency' => $given->oneOf('currency', self::DEBITS[self::ACSS]), 'verification_method' => $given->oneOf('verification_method', ['automatic', 'instant', 'microdeposits'])];
        if (! $given->has('mandate_options')) {
            return $wanted;
        }
        $mandate = $given->nested('mandate_options', null);
        $url = array_filter(['custom_mandate_url' => $mandate->string('custom_mandate_url')]);
        if ($mandate->isEmpty('default_for')) {
            throw StripeError::emptyParameter($mandate->name('default_for'));
        }
        if ($mandate->has('default_for')) {
            $products = $mandate->strings('default_for');
            foreach ($products as $place => $product) {
                if (! in_array($product, ['invoice', 'subscription'], true)) {
                    throw StripeError::refusedValue('default_for takes invoice and subscription.', $mandate->name('default_for')."[{$place}]");
                }
            }
            if ($mandate->has('interval_description') || $mandate->has('payment_schedule')) {
                throw StripeError::refusedValue('Stripe chooses the interval_description and the payment_schedule of a mandate with default_for.');
            }
            if (count(array_unique($products)) < 2) {
                throw StripeError::refusedValue('default_for takes subscription and invoice only together.');
            }

            return [...$wanted, 'mandate_options' => $url + ['default_for' => $products, 'interval_description' => null, 'payment_schedule' => null, 'transaction_type' => $mandate->oneOf('transaction_type', ['business', 'personal'])]];
        }
        $schedule = $mandate->oneOf('payment_schedule', ['combined', 'interval', 'sporadic']) ?? throw self::lacksMandate($mandate, 'payment_schedule');
        $interval = $mandate->string('interval_description');
        if ($interval === null && $schedule !== 'sporadic') {
            throw StripeError::refusedValue('You must provide an interval description for a mandate with a payment schedule of type `interval` or `combined`.', $mandate->name('interval_description'));
        }
        $of = $mandate->oneOf('transaction_type', ['business', 'personal']) ?? throw self::lacksMandate($mandate, 'transaction_type');

        return [...$wanted, 'mandate_options' => $url + ['interval_description' => $interval, 'payment_schedule' => $schedule, 'transaction_type' => $of]];
    }

    /** Checked in Stripe test mode on 2027-01-01. */
    private static function lacksMandate(Parameters $mandate, string $name): StripeError
    {
        return StripeError::refusedValue("You must provide `{$name}` when using `payment_method_options` to signify you want to create an acss_debit mandate.", $mandate->name($name));
    }

    /**
     * What the mandate of a payment by PayTo can say. One that is paid once has only a purpose. Checked in Stripe test mode on 2027-01-01.
     *
     * @link https://docs.stripe.com/payments/payto#mandate-options
     */
    public function ensurePayTo(int $amount, ?string $usage): void
    {
        $mandate = $this->wanted['payto']['mandate_options'] ?? null;
        $mandate = is_array($mandate) ? array_filter($mandate, fn (mixed $value): bool => $value !== null) : [];
        $name = 'payment_method_options[payto][mandate_options]';
        if ($this->usage('payto', $usage) === null) {
            foreach (array_diff(array_keys($mandate), ['purpose']) as $option) {
                throw StripeError::rule("The `{$name}[{$option}]` is invalid for one time PayTo PaymentIntents. Unset the param to fix the error.", code: 'payment_intent_invalid_parameter');
            }

            return;
        }
        $isFixed = ($mandate['amount_type'] ?? null) === 'fixed';
        $most = $mandate['amount'] ?? null;
        if ($isFixed && $most === null) {
            throw StripeError::missingParameter("{$name}[amount]");
        }
        if ($most !== null && ($isFixed ? $most !== $amount : $most < $amount)) {
            throw StripeError::rule("The `{$name}[amount]` has invalid value. It must be equal to the PaymentIntent's amount when `{$name}[amount_type]` is `fixed` and greater than or equal to the PaymentIntent's amount when `{$name}[amount_type]` is `maximum`.", code: 'payment_intent_invalid_parameter');
        }
    }

    /**
     * The bank transfer with which an invoice can be paid: payment_settings[payment_method_options].
     *
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    public static function transferOfInvoice(Parameters $settings, ?array $before): ?array
    {
        if ($settings->isEmpty('payment_method_options')) {
            return null;
        }
        if (! $settings->has('payment_method_options')) {
            return $before;
        }
        $options = $settings->nested('payment_method_options', [self::CARD, self::CASH, ...BillingOptions::types()]);

        return match (true) {
            $options->isEmpty(self::CASH) => null,
            $options->has(self::CASH) => (new self)->transfer($options->nested(self::CASH, ['bank_transfer', 'funding_type'])),
            default => $before,
        };
    }

    /**
     * What payment_settings[payment_method_options] says about the card. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#requires-action
     *
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    public static function cardOfInvoice(Parameters $settings, ?array $before, bool $isSubscription): ?array
    {
        if ($settings->isEmpty('payment_method_options')) {
            return null;
        }
        $options = $settings->nested('payment_method_options', [self::CARD, self::CASH, ...BillingOptions::types()]);
        if ($options->isEmpty(self::CARD)) {
            return null;
        }
        if (! $options->has(self::CARD)) {
            return $before;
        }
        $ofCard = Specification::options('POST /v1/payment_intents', $options->version())[self::CARD] ?? null;
        $networks = is_array($ofCard) ? $ofCard['network'] ?? 's' : 's';
        $secure = ['request_three_d_secure' => 'e:any|automatic|challenge'];
        $given = $options->typed(self::CARD, $isSubscription
            ? $secure + ['mandate_options' => ['amount' => 'i', 'amount_type' => 'e:fixed|maximum', 'description' => 's'], 'network' => $networks]
            : $secure + ['installments' => ['enabled' => 'b', 'plan' => ['?' => true, '!' => ['type'], 'count' => 'i', 'interval' => 'e:month', 'type' => 'e:bonus|fixed_count|revolving']]]);

        if ($isSubscription) {
            $given = array_filter(['mandate_options' => IndianMandate::ofSubscription($options->nested(self::CARD, null))]) + ($given ?? []);
        }

        return ($given ?? []) + ($before ?? []) + ['request_three_d_secure' => 'automatic'];
    }

    /**
     * For the payment of an invoice, with what the invoice says about its card.
     *
     * @param  array<string, mixed>|null  $card
     */
    public function withCardOfInvoice(?array $card): self
    {
        $types = $this;
        foreach ($card ?? [] as $option => $value) {
            $types = $types->wanting(self::CARD, $option, $value);
        }

        return $types;
    }

    /**
     * How an invoice or a subscription shows that again. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>|null  $transfer
     * @param  array<string, mixed>|null  $card
     * @return array<string, mixed>|null
     */
    public static function optionsOfInvoice(?array $transfer, ?array $card, bool $isSubscription = false): ?array
    {
        if ($card !== null) {
            $shown = array_intersect_key($card, $isSubscription ? ['mandate_options' => 1, 'network' => 1, 'request_three_d_secure' => 1] : ['installments' => 1, 'request_three_d_secure' => 1]);
            if (is_array($shown['installments'] ?? null)) {
                $shown['installments'] = ['enabled' => $shown['installments']['enabled'] ?? null];
            }
            if (is_array($shown['mandate_options'] ?? null)) {
                $shown['mandate_options'] += ['amount' => null, 'amount_type' => null, 'description' => null];
            }
            $card = $shown + ($isSubscription ? ['network' => null] : []);
            ksort($card);
        }

        return $transfer === null && $card === null ? null : [
            self::ACSS => null, 'bancontact' => null, 'billie' => null, 'blik' => null, self::CARD => $card, self::CASH => $transfer, 'konbini' => null, 'payto' => null, 'pix' => null,
            self::SEPA => null, 'upi' => null, self::BANK_ACCOUNT => null,
        ];
    }

    /** @return array<string, mixed> */
    private function transfer(Parameters $given): array
    {
        if ($given->choice('funding_type', ['bank_transfer']) === null) {
            return $given->has('bank_transfer') ? throw StripeError::refusedValue('A bank transfer needs payment_method_options[customer_balance][funding_type]=bank_transfer.') : []; // Checked in Stripe test mode on 2026-12-30.
        }
        $transfer = $given->nested('bank_transfer', ['eu_bank_transfer', 'requested_address_types', 'type']); // Stripe does not show the requested_address_types. Checked in Stripe test mode on 2026-12-30.
        $type = $transfer->choice('type', CashBalances::transferTypes())
            ?? throw StripeError::refusedValue('A payment by bank transfer needs payment_method_options[customer_balance][bank_transfer][type].');
        if ($type !== 'eu_bank_transfer') {
            return ['bank_transfer' => ['type' => $type], 'funding_type' => 'bank_transfer'];
        }
        if (! $transfer->has('eu_bank_transfer')) {
            throw StripeError::missingParameter($transfer->name('eu_bank_transfer'));
        }
        $country = $transfer->nested('eu_bank_transfer', ['country']);
        $code = $country->required('country');
        if (! in_array($code, CashBalances::COUNTRIES, true)) {
            throw StripeError::refusedValue('The account for an eu_bank_transfer can be in '.implode(', ', CashBalances::COUNTRIES).'.', $country->name('country')); // Checked in Stripe test mode on 2026-12-30.
        }

        return ['bank_transfer' => ['eu_bank_transfer' => ['country' => $code], 'type' => $type], 'funding_type' => 'bank_transfer'];
    }
}
