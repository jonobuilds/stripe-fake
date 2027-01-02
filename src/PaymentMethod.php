<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/** @internal */
final class PaymentMethod
{
    public readonly string $id;

    public readonly int $created;

    public ?string $customer = null;

    public bool $isDetached = false;

    /** A payment or a setup has named it, whether or not anything came of that. */
    public bool $isUsed = false;

    /** It has paid or was declined, so it cannot be used again unless a customer has it. */
    public bool $isSpent = false;

    /** Stripe test mode checks the security code when the card is attached, pays or is set up. Checked on 2026-12-28. */
    public bool $isChecked = false;

    /** The microdeposits to a bank account were confirmed. */
    public bool $isVerified = false;

    /** The customer approved a payment with it on the page of the provider. */
    public bool $isApproved = false;

    /** The customer approved the next payment with it already, in a window over your page. */
    public bool $isApprovedAhead = false;

    /** The wallet that held the card: apple_pay, google_pay or null. */
    public ?string $wallet = null;

    /** The bank that the customer named, such as for fpx, or how they pay with naver_pay. */
    public ?string $bank = null;

    /** The network that the customer wants for a card with several. */
    public ?string $preferredNetwork = null;

    /** What the customer agreed to when it was saved. */
    public ?string $mandate = null;

    /** Whether the customer has agreed to the debits of later invoices too, so that Stripe takes them by itself. For Canada. */
    public bool $paysBills = false;

    /** The most that a payment without the customer may take, when the mandate has a limit that Stripe keeps to. */
    public ?int $mandateLimit = null;

    /** Whether each payment has to take exactly that. */
    public bool $isMandateFixed = false;

    /** When that mandate came into force, if the customer agreed with a PayID or an account for tests. */
    public ?int $mandateSince = null;

    /** @var list<string> The mandates that the customer ended at their bank. */
    public array $revokedMandates = [];

    /** The bank account that Stripe saved instead of it, as for iDEAL. */
    public ?string $generatedAccount = null;

    /** @var array<string, string> The charge or the attempt of a setup that this bank account was made from. */
    public array $generatedFrom = [];

    /** The bank account of the Stripe account itself, for its own money. */
    public bool $isOwn = false;

    /** The bank account that the customer connected, which it was made from. */
    public ?Record $connected = null;

    /** The bank took back the number of that account. */
    public bool $isBlocked = false;

    /** Its customer was deleted. It still names that customer, but it can only be detached. */
    public bool $isOrphaned = false;

    /** The shared payment token of an AI agent that it was made from. */
    public ?string $sharedToken = null;

    /** The card on a reader that this one was made from. */
    public ?PresentedCard $generatedBy = null;

    /** Whether the page of Checkout may show it to its customer again. */
    public string $allowRedisplay = 'unspecified';

    /** The usage it was set up for: off_session, on_session, or null when it was not set up. */
    public ?string $setUpFor = null;

    /** The usage that it was set up for on your platform, which shared it with a connected account. */
    public ?string $setUpBefore = null;

    /** It was shared before a customer had it, so none can get it. */
    public bool $isNeverSaved = false;

    /** The end of the number that the bank gave to the renewed card. */
    public ?string $renewedAs = null;

    /** @var array<string, string|null> What the application said about a bank account that it named by number. Null when it was made from a token. */
    public ?array $holder = null;

    /** What the PayID or the account of a customer in Australia does in Stripe test mode, such as decline. */
    public ?string $testsPayTo = null;

    /** @var array{display_name: string|null, logo: null, type: string}|null What you made in the Dashboard, for one of your own. */
    public ?array $custom = null;

    public int $expiryMonth = 12;

    public int $expiryYear;

    public BillingDetails $billingDetails;

    /** How the older endpoints show it, when it was saved there. */
    public ?Source $source = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public function __construct(
        public readonly string $testCard,
        public readonly ?string $account,
        ?BillingDetails $billingDetails = null,
        public readonly ?PresentedCard $presented = null,
        string $prefix = 'pm',
    ) {
        $this->billingDetails = $billingDetails ?? (PaymentTypes::isDebit($this->type()) ? TestBankAccounts::billingDetails($testCard) : new BillingDetails);
        $this->id = Id::make($prefix);
        $this->created = Clock::now();
        $this->expiryYear = (int) date('Y', $this->created) + 1;
    }

    /**
     * A card is good until the end of its last month. Stripe looks at the real time, also for a customer with a test clock. Checked in Stripe
     * test mode on 2027-01-02.
     */
    public function hasExpired(): bool
    {
        return $this->type() === PaymentTypes::CARD && $this->expiryYear * 100 + $this->expiryMonth < (int) gmdate('Ym', Clock::now());
    }

    /** One of the types in PaymentTypes. */
    public function type(): string
    {
        return match (true) {
            $this->presented !== null => $this->testCard === TestCards::INTERAC || $this->presented->isInterac ? PaymentTypes::INTERAC : PaymentTypes::PRESENT,
            TestBankAccounts::isKnown($this->testCard) => TestBankAccounts::type($this->testCard),
            $this->testCard === PaymentTypes::CASH, $this->testCard === PaymentTypes::CUSTOM, RedirectMethods::isKnown($this->testCard) => $this->testCard,
            default => PaymentTypes::CARD,
        };
    }

    /**
     * The month and year that the card has from now on. The codes come from Stripe test mode, checked on 2026-12-28.
     *
     * @return array{int, int}
     */
    public function expiry(Parameters $params): array
    {
        $month = $params->string('exp_month') ?? (string) $this->expiryMonth;
        $year = $params->string('exp_year') ?? (string) $this->expiryYear;
        foreach (['exp_month' => $month, 'exp_year' => $year] as $name => $value) {
            if (preg_match('/^[0-9]{1,4}$/', $value) !== 1) {
                throw $params->unsupported("the {$name} '{$value}'");
            }
        }
        $year = (int) $year < 100 ? 2000 + (int) $year : (int) $year;
        [$thisYear, $thisMonth] = [(int) date('Y', Clock::now()), (int) date('n', Clock::now())];
        if ($year > $thisYear + 20) {
            throw $params->unsupported("the exp_year {$year}, which is so far away that Stripe may refuse it");
        }
        if ($year < $thisYear) {
            throw StripeError::invalidExpiry('year');
        }
        if ((int) $month < 1 || (int) $month > 12 || ($year === $thisYear && (int) $month < $thisMonth)) {
            throw StripeError::invalidExpiry('month');
        }

        return [(int) $month, $year];
    }

    /** Whether nobody has shown yet that this bank account is theirs. */
    /** Whether the customer let the application take this much without them. */
    public function allows(int $amount): bool
    {
        $isRevoked = $this->mandate !== null && in_array($this->mandate, $this->revokedMandates, true);

        return ! $isRevoked && ($this->mandateLimit === null || ($this->isMandateFixed ? $amount === $this->mandateLimit : $amount <= $this->mandateLimit));
    }

    public function isUnverified(): bool
    {
        if ($this->source !== null) {
            return $this->source->isBankAccount() && $this->source->status !== 'verified';
        }

        // One that is named by its number has to be verified in the United States and in Canada.
        // @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment?payment-ui=direct-api
        // @link https://docs.stripe.com/payments/acss-debit/accept-a-payment?payment-ui=direct-api
        return ! $this->isVerified && (TestBankAccounts::isUnverified($this->testCard) || ($this->holder !== null && in_array($this->type(), [PaymentTypes::BANK_ACCOUNT, PaymentTypes::ACSS], true)));
    }

    /** Whether the customer has authenticated it for payments without them. */
    public function isSetUp(): bool
    {
        return ($this->setUpFor ?? $this->setUpBefore) === 'off_session';
    }

    /**
     * The one that a connected account gets. It is not linked to this one.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/direct-charges-multiple-accounts
     */
    public function sharedWith(string $account): self
    {
        $shared = new self($this->testCard, $account, $this->billingDetails);
        foreach (['bank', 'connected', 'expiryMonth', 'expiryYear', 'holder', 'isChecked', 'isVerified', 'preferredNetwork', 'renewedAs', 'wallet'] as $name) {
            $shared->{$name} = $this->{$name};
        }
        $shared->setUpBefore = $this->setUpFor ?? $this->setUpBefore; // "The cloned PaymentMethod inherits the setup performed on your platform account."
        $shared->isNeverSaved = $this->customer === null;

        return $shared;
    }

    /** @link https://docs.stripe.com/api/payment_methods/detach It is permanent. */
    public function detach(): void
    {
        $this->customer = null;
        $this->isDetached = true;
    }

    /**
     * Where the customer is, as far as it tells: by its billing address, or else by the country of the card.
     *
     * @return array<string, string>
     */
    public function place(): array
    {
        $address = $this->billingDetails->address();

        return isset($address['country']) || $this->type() !== PaymentTypes::CARD ? $address : ['country' => TestCards::details($this->testCard)[3]]; // Checked in Stripe test mode on 2026-12-29.
    }

    /** The same card always has the same one. */
    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->testCard.$this->connected?->id.$this->renewedAs), 0, 16);
    }

    /**
     * @link https://docs.stripe.com/api/setup_attempts/object#setup_attempt_object-payment_method_details-card
     *
     * @return array<string, mixed>
     */
    public function inSetupAttempt(string $check): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->testCard);

        return [
            'brand' => $brand,
            'checks' => $this->checks('pass', $check),
            'country' => $country,
            'exp_month' => $this->expiryMonth,
            'exp_year' => $this->expiryYear,
            'fingerprint' => $this->fingerprint(),
            'funding' => $funding,
            'last4' => $this->renewedAs ?? $last4,
            'network' => $brand,
            'wallet' => $this->inWallet(),
        ];
    }

    /**
     * The number that the wallet has in its place is not known here.
     *
     * @link https://docs.stripe.com/api/payment_methods/object#payment_method_object-card-wallet
     *
     * @return array<string, mixed>|null
     */
    public function inWallet(): ?array
    {
        return $this->wallet === null ? null : [$this->wallet => new stdClass, 'dynamic_last4' => null, 'type' => $this->wallet];
    }

    /**
     * Who pays with it. The tax ID for a boleto is in the details of the boleto only. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, mixed>
     */
    public function billing(ApiVersion $version): array
    {
        $details = $this->billingDetails->toArray($version);

        return array_key_exists('tax_id', $details) && $this->type() === 'boleto' ? [...$details, 'tax_id' => null] : $details;
    }

    /**
     * As a confirmation token shows it, before there is a payment method.
     *
     * @return array<string, mixed>
     */
    public function preview(ApiVersion $version): array
    {
        return array_diff_key($this->toArray($version), array_flip(['id', 'object', 'created', 'customer_account', 'livemode', 'metadata']));
    }

    /**
     * @link https://docs.stripe.com/api/payment_methods/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('payment_method', [
            'id' => $this->id,
            'object' => 'payment_method',
            'billing_details' => $this->billing($version),
            $this->type() => match (true) {
                $this->presented !== null => $this->presented->method($this),
                PaymentTypes::isDebit($this->type()) => TestBankAccounts::method($this),
                $this->testCard === PaymentTypes::CUSTOM => $this->custom ?? new stdClass,
                $this->type() === PaymentTypes::CASH => new stdClass,
                RedirectMethods::isKnown($this->type()) => RedirectMethods::method($this),
                default => $this->card(),
            },
            'created' => $this->created,
            'customer' => $this->customer,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'type' => $this->type(),
            'allow_redisplay' => $this->allowRedisplay,
            'customer_account' => null,
        ], $version) + ['shared_payment_granted_token' => $this->sharedToken]; // Every API version shows it, and the specification of none.
    }

    /**
     * What a shared payment token shows of the card.
     *
     * @return array<string, mixed>
     */
    public function shared(): array
    {
        return array_intersect_key($this->card(), array_flip(['brand', 'country', 'display_brand', 'exp_month', 'exp_year', 'fingerprint', 'funding', 'last4', 'networks', 'wallet']));
    }

    /**
     * What the bank says about the address and the security code. Some test cards fail a check.
     *
     * @return array<string, string|null>
     */
    public function checks(string $address, string $code): array
    {
        $checks = [...$this->billingDetails->checks($address), 'cvc_check' => $code];
        foreach (TestCards::failedChecks($this->testCard) as $name => $result) {
            $checks[$name] = ($checks[$name] ?? null) === 'pass' ? $result : $checks[$name] ?? null;
        }

        return $checks;
    }

    /** @return array<string, mixed> */
    private function card(): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->testCard);
        $networks = TestCards::networks($this->testCard);
        $shown = in_array($this->preferredNetwork, $networks, true) ? (string) $this->preferredNetwork : $networks[0]; // Checked in Stripe test mode on 2026-12-30.
        $check = $this->isChecked ? 'pass' : 'unchecked';

        return [
            'brand' => $brand,
            'checks' => $this->generatedBy === null
                ? $this->checks($check, $check)
                : ['address_line1_check' => null, 'address_postal_code_check' => null, 'cvc_check' => null], // A reader asks for neither.
            'country' => $country,
            'exp_month' => $this->expiryMonth,
            'exp_year' => $this->expiryYear,
            'fingerprint' => $this->fingerprint(),
            'funding' => $funding,
            'generated_from' => $this->generatedBy === null ? null : [
                'charge' => null, // Also after a payment. Checked in Stripe test mode on 2026-12-29.
                'payment_method_details' => ['card_present' => $this->generatedBy->charge($this, null, isSetup: true), 'type' => PaymentTypes::PRESENT],
                'setup_attempt' => $this->generatedBy->setupAttempt,
            ],
            'last4' => $this->renewedAs ?? $last4,
            'networks' => ['available' => $networks, 'preferred' => $this->preferredNetwork === null || in_array($this->preferredNetwork, $networks, true) ? $this->preferredNetwork : 'invalid_preference'],
            'three_d_secure_usage' => ['supported' => TestCards::is3ds($this->testCard)],
            'wallet' => $this->inWallet(),
            // The specification names three brands differently here.
            'display_brand' => ['amex' => 'american_express', 'diners' => 'diners_club', 'unionpay' => 'union_pay'][$shown] ?? $shown,
            'regulated_status' => 'unregulated',
        ];
    }
}
