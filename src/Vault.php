<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use LogicException;

/**
 * The customers and cards that exist, and who may use which card.
 *
 * @internal
 */
final class Vault
{
    /** @var array<string, Customer> */
    private array $customers = [];

    /** @var array<string, PaymentMethod> */
    private array $cards = [];

    /** @var array<string, true> The references of mandates that customers with a card from India agreed to. */
    private array $references = [];

    /**
     * Makes a payment method from a bank account of Financial Connections.
     *
     * @var (Closure(string, BillingDetails, string|null): PaymentMethod)|null
     */
    public ?Closure $connected = null;

    public function __construct(private readonly Events $events, private readonly Library $library) {}

    public function addCustomer(Customer $customer): void
    {
        $this->customers[$customer->id] = $customer;
    }

    /** Each account sees only its own customers. A deleted one is still found. */
    public function customer(string $id, ?string $account): ?Customer
    {
        $customer = $this->customers[$id] ?? null;

        return $customer?->account === $account ? $customer : null;
    }

    /** @return array<string, Customer> By ID, oldest first. */
    public function customers(?string $account): array
    {
        return array_filter($this->customers, fn (Customer $customer): bool => $customer->account === $account);
    }

    /** Which time it is for a customer. */
    public function timeOf(?string $customer, ?string $account): int
    {
        return ($customer === null ? null : $this->customer($customer, $account))?->now() ?? Clock::now();
    }

    /** A customer with a card from India agreed to a mandate, when the payment or the setup has one. */
    public function agree(PaymentMethod $card, PaymentTypes $types): bool
    {
        $options = $types->wantedFor(PaymentTypes::CARD)['mandate_options'] ?? null;
        if (! is_array($options) || ! IndianMandate::isNeededFor($card)) {
            return false;
        }
        $reference = $options['reference'] ?? null;
        if (is_string($reference)) {
            $this->references["{$card->account}/{$reference}"] = true;
        }

        return true;
    }

    /** Every mandate has a reference of its own, also when it is for another customer. Checked in Stripe test mode on 2026-12-30. */
    public function ensureNewMandate(Parameters $params, ?string $account): void
    {
        $reference = IndianMandate::referenceIn($params);
        if ($reference !== null && isset($this->references["{$account}/{$reference}"])) {
            throw StripeError::rule("A mandate has the reference {$reference} already.", code: 'resource_already_exists');
        }
    }

    /** The customer named by a parameter. Deleting one "prevents any further operations". */
    public function customerFrom(Parameters $params, ?string $account): ?string
    {
        $id = $params->string('customer');
        if ($id === null) {
            return null;
        }
        if ($id === '') {
            throw StripeError::emptyParameter($params->name('customer')); // Checked in Stripe test mode on 2026-12-30.
        }
        $customer = $this->customer($id, $account);

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 400, 'customer') : $id;
    }

    public function card(?string $id): ?PaymentMethod
    {
        return $id === null ? null : $this->cards[$id] ?? null;
    }

    /**
     * What Stripe charges by itself for a subscription. A debit in Canada needs a mandate that was made for that.
     *
     * @link https://docs.stripe.com/billing/subscriptions/acss-debit
     */
    public function payer(?string $id): ?PaymentMethod
    {
        $method = $this->card($id);

        return $method?->type() === PaymentTypes::ACSS && ! $method->paysBills ? null : $method;
    }

    /** @return array<string, PaymentMethod> By ID, oldest first. */
    public function cards(?string $account): array
    {
        return array_filter($this->cards, fn (PaymentMethod $card): bool => $card->account === $account);
    }

    /** @return list<string|null> The accounts that have a payment method. */
    public function accounts(): array
    {
        return array_values(array_unique(array_map(fn (PaymentMethod $card): ?string => $card->account, array_values($this->cards)), SORT_REGULAR));
    }

    /**
     * A card or a bank account in the way from before payment methods.
     *
     * @param  string  $kind  Source::CARD or Source::BANK_ACCOUNT.
     */
    public function makeSource(string $testCard, ?string $account, string $kind, string $status): PaymentMethod
    {
        $method = $this->makeCard($testCard, $account, prefix: Source::prefix($kind));
        $method->source = new Source($method, $status);
        if ($method->source->isBankAccount()) {
            $method->billingDetails = new BillingDetails(['name' => 'Jenny Rosen'], ['country' => 'US']); // Checked in Stripe test mode on 2026-12-30.
        }

        return $method;
    }

    /** @return array<string, PaymentMethod> The sources of a customer by ID: their default first, and then the newest first. */
    public function sources(Customer $customer): array
    {
        $all = array_reverse(array_filter($this->cards, fn (PaymentMethod $method): bool => $method->source !== null && $method->customer === $customer->id));

        return isset($all[$customer->defaultSource ?? '']) ? [$customer->defaultSource => $all[$customer->defaultSource]] + $all : $all;
    }

    public function source(string $id, ?Customer $customer): ?PaymentMethod
    {
        return $customer === null ? null : $this->sources($customer)[$id] ?? null;
    }

    /** @return array<string, Source> By ID, oldest first. */
    public function allSources(?string $account): array
    {
        return array_filter(array_map(fn (PaymentMethod $method): ?Source => $method->source, $this->cards($account)));
    }

    public function addSource(PaymentMethod $method, Customer $customer): void
    {
        $method->customer = $customer->id;
        $method->isChecked = $method->isUsed = true;
        $customer->defaultSource ??= $method->id;
    }

    public function makeCard(string $testCard, ?string $account, ?PresentedCard $presented = null, string $prefix = 'pm'): PaymentMethod
    {
        $testCard = TestCards::named($testCard);
        $card = new PaymentMethod($testCard, $account, presented: $presented, prefix: $prefix);
        if ($presented === null && TestCards::isKnown($testCard)) {
            $card->billingDetails = BillingDetails::ofTestCard($testCard);
        }

        $this->cards[$card->id] = $card;
        $this->events->thin('payment_method.created', $card);

        return $card;
    }

    /** A card whose number someone typed in on a reader. */
    public function makeTyped(string $testCard, ?string $account, int $month, int $year, ?string $allowRedisplay): PaymentMethod
    {
        $card = $this->makeCard($testCard, $account);
        $card->expiryMonth = $month;
        $card->expiryYear = $year;
        $card->isUsed = true;
        $card->allowRedisplay = $allowRedisplay ?? $card->allowRedisplay;

        return $card;
    }

    /**
     * The card that Stripe makes from one on a reader, for payments without the reader.
     *
     * @link https://docs.stripe.com/terminal/features/saving-payment-details/overview
     */
    public function generateCard(PaymentMethod $from, PresentedCard $presented, string $usage, string $allowRedisplay): PaymentMethod
    {
        $card = $this->makeCard($from->testCard, $from->account);
        $card->generatedBy = $presented;
        $card->allowRedisplay = $allowRedisplay;
        $card->isUsed = true;
        $card->isSpent = true;
        $card->setUpFor = $usage;
        $presented->generatedCard = $card->id;

        return $card;
    }

    /**
     * A payment method that the customer uses somewhere else, such as on another page.
     *
     * @param  Parameters  $params  Which can have billing_details.
     */
    public function makeRedirect(string $type, ?string $account, Parameters $params, ApiVersion $version): PaymentMethod
    {
        if (! Specification::has('payment_method', $type, $version)) {
            throw $params->unsupported("the payment method type {$type}, which this API version does not know,");
        }
        if ($type === RedirectMethods::LINK) {
            throw StripeError::refusedValue('A payment method of type link cannot be made directly. The customer uses Link on a page of Stripe or with Stripe.js.'); // Checked in Stripe test mode on 2026-12-30.
        }
        $details = (new BillingDetails)->with($params, hasTaxId: $type === 'pix');
        if ($type === 'boleto') {
            if (! $params->has($type)) {
                throw StripeError::missingParameter($params->name($type)); // Checked in Stripe test mode on 2026-12-30.
            }
            $details = $details->withTaxId($params->nested($type, ['tax_id'])->required('tax_id'));
        }
        RedirectMethods::ensureDetails($type, $details, $params);
        $details = $type === 'pix' ? $details->withDigits() : $details;
        $given = Specification::parameters('POST /v1/payment_intents', $version)['payment_method_data'] ?? [];
        $about = $params->typed($type, is_array($given) && is_array($given[$type] ?? null) ? $given[$type] : null) ?? []; // The specification has it in the same way for a new payment method.
        $bank = match (true) {
            $type === 'fpx' => $params->nested('fpx', null)->required('bank'),
            $type === 'naver_pay' => is_string($about['funding'] ?? null) ? $about['funding'] : null,
            default => is_string($about['bank'] ?? null) ? $about['bank'] : null,
        };
        if ($type === 'sofort') { // Checked in Stripe test mode on 2026-12-30.
            $given = $params->has($type) ? $params->nested($type, ['country']) : throw StripeError::missingParameter($params->name($type));
            $bank = $given->required('country');
            if (! in_array($bank, RedirectMethods::SOFORT, true)) {
                throw StripeError::refusedValue('sofort is for accounts in '.implode(', ', RedirectMethods::SOFORT).'.', $given->name('country'));
            }
        }
        $method = $this->makeCard($type, $account);
        $method->bank = $bank;
        if ($type === 'payto') {
            [$method->holder, $method->testsPayTo] = self::payTo($params);
        }
        $method->billingDetails = $details;

        return $method;
    }

    /**
     * How a customer in Australia is found: by a PayID, or by one of Stripe's test accounts.
     *
     * @link https://docs.stripe.com/billing/subscriptions/payto?api-integration=subscription#test-your-integration
     *
     * @return array{array<string, string|null>, string} With what they do in Stripe test mode.
     */
    private static function payTo(Parameters $params): array
    {
        $given = $params->nested('payto', ['account_number', 'bsb_number', 'pay_id']);
        $number = $given->string('account_number');
        if ($number !== null && ! isset(RedirectMethods::PAYTO_ACCOUNTS[$number])) {
            throw $given->unsupported('an account number that is none of https://docs.stripe.com/billing/subscriptions/payto?api-integration=subscription#test-your-integration');
        }
        $payId = $given->string('pay_id');
        if ($number === null && $payId === null) { // Checked in Stripe test mode on 2026-12-30, like the rest about a PayID.
            throw StripeError::rule('PayTo needs a pay_id, or a bsb_number with an account_number.', code: 'parameter_missing');
        }
        if ($number === null && filter_var($payId, FILTER_VALIDATE_EMAIL) === false && preg_match('/^\\+?[0-9() -]{6,}$/', (string) $payId) !== 1) {
            throw StripeError::rule('The PayTo pay_id must be a phone number or email.', code: 'payment_method_invalid_parameter');
        }
        if ($number === null && preg_match('/\\+('.implode('|', RedirectMethods::PAYTO_ACCOUNTS).')@/', (string) $payId, $found) !== 1) {
            throw StripeError::rule('Stripe test mode only knows a pay_id such as ada+succeed@example.com. The others are in https://docs.stripe.com/payments/payto/accept-a-payment?payment-ui=direct-api#web-test-integration.', code: 'payment_method_invalid_parameter_testmode');
        }

        return [
            ['bsb_number' => $given->string('bsb_number'), 'last4' => $number === null ? null : substr($number, -4), 'pay_id' => $payId],
            $number === null ? $found[1] : RedirectMethods::PAYTO_ACCOUNTS[$number],
        ];
    }

    /**
     * What a request changes about the account behind a payment method. Stripe ignores it for another type. Checked in Stripe test mode on
     * 2026-12-31 for a bank account in the United States. The others follow the documentation.
     *
     * @return array{array<string, string|null>|null, string|null, string|null}
     */
    public function accountAfter(PaymentMethod $method, Parameters $params): array
    {
        $about = [$method->holder, $method->bank, $method->testsPayTo];
        if ($params->has(PaymentTypes::BANK_ACCOUNT)) {
            $given = $params->nested(PaymentTypes::BANK_ACCOUNT, ['account_holder_type', 'account_type']);
            $about[0] = array_filter(['account_holder_type' => $given->choice('account_holder_type', ['company', 'individual']), 'account_type' => $given->choice('account_type', ['checking', 'savings'])]) + ($method->holder ?? []);
        }
        if ($params->has('naver_pay')) {
            $about[1] = $params->nested('naver_pay', ['funding'])->choice('funding', ['card', 'points']) ?? $method->bank;
        }
        if ($params->has('payto')) {
            [$about[0], $about[2]] = self::payTo($params);
        }
        $other = match ($method->type()) {
            PaymentTypes::BANK_ACCOUNT => $params->has(PaymentTypes::BANK_ACCOUNT),
            'naver_pay' => $params->has('naver_pay'),
            'payto' => $params->has('payto'),
            default => false,
        };

        return $other ? $about : [$method->holder, $method->bank, $method->testsPayTo];
    }

    /** The cash that a customer has with Stripe. */
    public function makeCash(?string $account, Parameters $params): PaymentMethod
    {
        $method = $this->makeCard(PaymentTypes::CASH, $account);
        $method->billingDetails = (new BillingDetails)->with($params);

        return $method;
    }

    /**
     * A payment method that a request describes, as payment_method_data does.
     *
     * @param  Parameters  $params  With type, billing_details and the details of the type.
     */
    public function makeFromDetails(string $type, ?string $account, Parameters $params, ApiVersion $version): PaymentMethod
    {
        RadarOptions::ensure($params, $this->library, $account);
        foreach ([PaymentTypes::CARD, ...PaymentTypes::debits(), ...RedirectMethods::types()] as $other) {
            if ($other !== $type && $params->has($other)) {
                throw StripeError::refusedValue("The {$params->name($other)} parameter does not belong to a payment method of type {$type}.", $params->name($other)); // Checked in Stripe test mode on 2026-12-30.
            }
        }
        $method = match (true) {
            $type === PaymentTypes::CARD => $this->makeOfCard($account, $params),
            PaymentTypes::isDebit($type) => $this->makeDebit($type, $account, $params),
            $type === PaymentTypes::CUSTOM => $this->makeCustom($account, $params),
            default => $this->makeRedirect($type, $account, $params, $version),
        };
        $method->allowRedisplay = $params->oneOf('allow_redisplay', ['always', 'limited', 'unspecified']) ?? $method->allowRedisplay;
        $method->metadata = Metadata::merge([], $params->map('metadata'));

        return $method;
    }

    /**
     * One that you made in the Dashboard, and that Stripe does not charge. An unknown one was checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/payments/payment-methods/custom-payment-methods
     */
    private function makeCustom(?string $account, Parameters $params): PaymentMethod
    {
        $given = $params->nested(PaymentTypes::CUSTOM, ['type']);
        $id = $given->required('type');
        $kind = $this->library->record(PaymentTypes::CUSTOM_KIND, $id, null) ?? throw StripeError::noSuch(400, 'CustomPaymentMethodType', $id, $given->name('type'));
        $method = $this->makeCard(PaymentTypes::CUSTOM, $account);
        $method->custom = ['display_name' => $kind->text('name'), 'logo' => null, 'type' => $id];
        $method->billingDetails = (new BillingDetails)->with($params);

        return $method;
    }

    /** A card, by its number or by one of Stripe's test tokens. */
    private function makeOfCard(?string $account, Parameters $params): PaymentMethod
    {
        $card = $params->nested('card', null);
        if (! $params->has('card')) {
            throw StripeError::missingParameter($params->name('card'));
        }
        if ($card->has('number')) {
            return $this->makeFromNumber($account, $params);
        }
        $token = $params->nested('card', ['networks', 'token'])->required('token');
        if ($card->has('networks')) {
            throw StripeError::unknownParameter($card->name('networks')); // Only together with a number. Checked in Stripe test mode on 2026-12-30.
        }
        $made = $this->library->record('token', $token, $account);
        $method = $this->card($made?->text('_method'));
        if ($made !== null && $method !== null) { // By its number, for an account that may handle those.
            if ($made->is('used')) {
                throw StripeError::rule("The token {$token} was used before, and works only once.", code: 'token_already_used');
            }
            $made->values['used'] = true;
            $method->billingDetails = $method->billingDetails->with($params);

            return $method;
        }
        $testCard = TestCards::fromToken($token) ?? throw StripeError::refusedValue("There is no token '{$token}'. The fake knows Stripe's test tokens, such as tok_visa.", 'token'); // Checked in Stripe test mode on 2026-12-30.
        $billingDetails = BillingDetails::ofTestCard($testCard)->with($params);
        $method = $this->makeCard($testCard, $account);
        $method->billingDetails = $billingDetails;

        return $method;
    }

    /**
     * The network that a request wants for a card. Stripe also takes one that the card does not have, and says so in the card.
     *
     * Checked in Stripe test mode on 2026-12-30.
     */
    public static function preferredNetwork(Parameters $card, ?string $before = null): ?string
    {
        $networks = $card->nested('networks', ['preferred']);
        $preferred = $networks->string('preferred') ?? $before;
        if ($preferred !== null && $preferred !== '' && ! in_array($preferred, ['cartes_bancaires', 'mastercard', 'visa'], true)) {
            throw StripeError::refusedValue('The network to prefer is cartes_bancaires, mastercard or visa.', $networks->name('preferred'));
        }

        return $preferred === '' ? null : $preferred;
    }

    /** A bank account that is debited, by its number. */
    private function makeDebit(string $type, ?string $account, Parameters $params): PaymentMethod
    {
        if (! $params->has($type)) {
            throw StripeError::missingParameter($params->name($type));
        }
        $given = $params->nested($type, match ($type) {
            PaymentTypes::BANK_ACCOUNT => ['account_holder_type', 'account_number', 'account_type', 'financial_connections_account', 'routing_number'],
            PaymentTypes::BACS => ['account_number', 'sort_code'],
            PaymentTypes::SEPA => ['iban'],
            PaymentTypes::AU_BECS => ['account_number', 'bsb_number'],
            PaymentTypes::NZ_BANK_ACCOUNT => ['account_holder_name', 'account_number', 'bank_code', 'branch_code', 'reference', 'suffix'],
            default => ['account_number', 'institution_number', 'transit_number'],
        });
        $connected = $given->string('financial_connections_account');
        if ($connected !== null && $this->connected !== null) {
            return ($this->connected)($connected, (new BillingDetails)->with($params), $account);
        }
        $name = TestBankAccounts::fromDetails($type, $given);
        $details = (new BillingDetails)->with($params);
        // The documentation of each type names what a debit needs.
        $needed = match ($type) {
            PaymentTypes::BANK_ACCOUNT => ['name'],
            PaymentTypes::BACS => ['name', 'email', 'address'],
            default => ['name', 'email'],
        };
        foreach ($needed as $part) {
            if (! $details->has($part)) {
                throw $params->unsupported("a payment method of type {$type} without billing_details[{$part}], which its payments need,");
            }
        }
        $method = $this->makeCard($name, $account);
        $method->billingDetails = $details;
        $method->holder = ['account_holder_name' => $given->string('account_holder_name'), 'account_holder_type' => $given->string('account_holder_type'), 'account_type' => $given->string('account_type')];

        return $method;
    }

    /**
     * Stripe takes the number of a card only from accounts that may handle them.
     *
     * @link https://support.stripe.com/questions/enabling-access-to-raw-card-data-apis
     */
    private function makeFromNumber(?string $account, Parameters $params): PaymentMethod
    {
        $given = $params->nested('card', ['cvc', 'exp_month', 'exp_year', 'networks', 'number']);
        $number = (string) preg_replace('/[\s-]+/', '', $given->required('number'));
        if (! AccountSettings::current()->takesCardNumbers) {
            throw $given->unsupported('a card number, which Stripe refuses unless your account may handle them. Use a test token, such as tok_visa, or call acceptsCardNumbers(),');
        }
        if (! TestCards::isNumber($number)) {
            throw StripeError::invalidCard('incorrect_number', 'number');
        }
        $cvc = $given->string('cvc');
        if ($cvc !== null && preg_match('/^[0-9]{3,4}$/', $cvc) !== 1) {
            throw StripeError::invalidCard('invalid_cvc', 'cvc');
        }
        $given->required('exp_month');
        $given->required('exp_year');
        $card = $this->makeCard(TestCards::fromNumber($number) ?? throw $given->unsupported('a card number that is none of the common ones on https://docs.stripe.com/testing#cards'), $account);
        [$card->expiryMonth, $card->expiryYear] = $card->expiry($given);
        $last4 = substr($number, -4);
        $card->renewedAs = $last4 === TestCards::details($card->testCard)[1] ? null : $last4;
        $card->billingDetails = (new BillingDetails)->with($params);
        $card->preferredNetwork = self::preferredNetwork($given);

        return $card;
    }

    /**
     * The card with this ID. The name of a test card, such as pm_card_visa, makes a new one.
     *
     * @link https://docs.stripe.com/testing
     */
    public function find(string $id, ?string $account, Parameters $params, bool $isInPath = false): PaymentMethod
    {
        if (TestCards::isKnown($id) || TestBankAccounts::isNamed($id)) {
            return $this->makeCard($id, $account);
        }
        $card = $this->card($id);

        if ($card?->source !== null && $card->account === $account && $card->isUnverified()) {
            throw StripeError::unverifiedBankAccount();
        }

        return $card?->account === $account && $card !== null ? $card : throw StripeError::noSuchPaymentMethod($id, $isInPath);
    }

    /**
     * The card for a payment or a setup.
     *
     * @link https://docs.stripe.com/api/payment_intents/create "Payment methods attached to other Customers cannot be used"
     * @link https://docs.stripe.com/api/setup_intents/create The same rule.
     */
    public function useCard(string $id, ?string $customer, ?string $account, Parameters $params, bool $isPayment = false): PaymentMethod
    {
        $card = $this->find($id, $account, $params);
        if ($card->isDetached || $card->isOrphaned) {
            throw StripeError::detachedCard($id);
        }
        if ($card->type() === PaymentTypes::CUSTOM) { // Stripe does not take the money, so it follows the documentation.
            throw StripeError::refusedValue('Stripe cannot charge a custom payment method. Report what the customer paid with a payment record.', 'payment_method');
        }
        if ($card->customer !== null && $card->customer !== $customer) {
            // A setup without a customer gets the same error as one with the wrong customer. Checked in Stripe test mode on 2026-12-28.
            throw $customer === null && $isPayment
                ? StripeError::missingCardOwner($id)
                : StripeError::cardOfAnotherCustomer($id, 'payment_method');
        }
        if ($card->customer === null) {
            if ($card->setUpFor !== null && ! $card->isOwn) {
                throw StripeError::cardUsedBefore($id); // It can only be attached. Checked in Stripe test mode on 2026-12-28.
            }
            $this->ensureUnused($card);
        }
        $card->isUsed = true;

        return $card;
    }

    public function isDeleted(?string $customer): bool
    {
        return $customer !== null && ($this->customers[$customer] ?? null)?->isDeleted === true;
    }

    /** For actions in the browser, where no request is there to answer with an error. */
    public function ensureUsable(?string $id): void
    {
        $card = $this->card($id);
        if ($card !== null && ($card->isDetached || $card->isOrphaned)) {
            throw new StripeFakeException("The card {$id} was detached or its customer was deleted, so it cannot be used any more.");
        }
    }

    /** @link https://docs.stripe.com/api/payment_methods/attach */
    public function attach(PaymentMethod $card, string $customer, Parameters $params): void
    {
        if ($card->isDetached) {
            throw StripeError::detachedCard($card->id);
        }
        if (PaymentTypes::isPresent($card->type())) {
            throw StripeError::refusedValue("A payment method of type {$card->type()} cannot be attached to a customer. Attach the card that was generated from it.");
        }
        if ($card->type() === PaymentTypes::CASH) {
            throw StripeError::refusedValue('A payment method of type customer_balance cannot be attached to a customer, because their cash belongs to them already.'); // Checked in Stripe test mode on 2026-12-30.
        }
        // Checked in Stripe test mode on 2026-12-30.
        if (RedirectMethods::isKnown($card->type()) && $card->setUpFor === null && ! RedirectMethods::isAttachedDirectly($card->type())) {
            throw StripeError::refusedValue("A payment method of type {$card->type()} cannot be attached to a customer".(RedirectMethods::usages($card->type()) === [] || RedirectMethods::accountOf($card->type()) !== null ? '.' : ' before it was set up. Use a SetupIntent or setup_future_usage.'));
        }
        if ($card->isNeverSaved) {
            throw StripeError::cardUsedBefore($card->id);
        }
        if ($card->customer === $customer) {
            return; // Nothing changes. Checked in Stripe test mode on 2026-12-28.
        }
        if ($card->customer !== null) {
            throw StripeError::cardOfAnotherCustomer($card->id);
        }
        if ($card->isUnverified()) {
            throw StripeError::refusedValue('A bank account has to be verified before it can be attached to a customer.'); // Checked in Stripe test mode on 2026-12-29.
        }
        // After a setup it is allowed: https://docs.stripe.com/payments/paymentintents/lifecycle
        if ($card->setUpFor === null) {
            $this->ensureUnused($card);
        }
        // https://docs.stripe.com/testing "You can't attach cards that simulate issuer declines to a Customer object."
        $code = TestCards::declineAttached($card->testCard);
        if ($code !== null) {
            throw StripeError::cannotAttach($code);
        }
        $card->customer = $customer;
        $card->isChecked = true;
        $this->events->record('payment_method.attached', $card);
    }

    /**
     * Without a customer a card is used only once, whatever came of it: also by a payment or a setup that is unfinished, was canceled or is
     * not even confirmed. Checked in Stripe test mode on 2026-12-28 and 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/save-and-reuse
     */
    private function ensureUnused(PaymentMethod $card): void
    {
        if ($card->isOwn) {
            return; // Checked in Stripe test mode on 2026-12-30.
        }
        if ($card->isSpent || $card->isUsed) {
            throw StripeError::cardUsedBefore($card->id);
        }
    }

    /**
     * Shares a payment method of your platform with a connected account. One without a customer is used up by it, as by a payment.
     *
     * The rules come from Stripe test mode, checked on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/direct-charges-multiple-accounts
     */
    public function share(Parameters $params, ?string $account): PaymentMethod
    {
        $customer = $this->customerFrom($params, null); // Your platform's.
        $id = $params->string('payment_method') ?? throw StripeError::customerOfNewCard();
        if ($account === null) {
            throw StripeError::refusedValue('A payment method is shared with a connected account. Send its ID as the Stripe-Account header.', 'payment_method');
        }
        $card = $this->card($id);
        if ($card === null || $card->account !== null) {
            throw StripeError::noSuchPaymentMethod($id);
        }
        if ($card->customer === null) {
            if ($card->isDetached) {
                throw StripeError::cardUsedBefore($id);
            }
            $this->ensureUnused($card);
        } elseif ($customer === null) {
            throw StripeError::refusedValue('The payment method belongs to a customer. Send that customer as well.');
        } elseif ($card->customer !== $customer) {
            throw StripeError::cardOfAnotherCustomer($id);
        }
        if (! in_array($card->type(), [PaymentTypes::CARD, PaymentTypes::BANK_ACCOUNT], true)) {
            throw StripeError::refusedValue("Payment methods of type {$card->type()} cannot be shared with a connected account.");
        }
        $card->isUsed = true;
        $shared = $card->sharedWith($account);

        return $this->cards[$shared->id] = $shared;
    }

    /** A setup was canceled, so its card has been used without anything coming of it. Checked in Stripe test mode on 2026-12-28. */
    public function wasGivenUp(?string $id): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->isSpent = true;
        }
    }

    public function hasPaid(?string $id): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->isSpent = true;
            $card->isChecked = true;
        }
    }

    public function wasDeclined(?string $id): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->isSpent = true;
            $card->isChecked = true;
        }
    }

    /** A payment or a setup succeeded, and the card may be used again in the way that it asked for. */
    public function save(?string $id, string $usage, ?string $customer): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->setUpFor = $usage;
            $card->isChecked = true;
            if ($card->customer === null && $customer !== null) {
                $card->customer = $customer;
                $this->events->record('payment_method.attached', $card);
            }
        }
    }

    /** The bank account belongs to the Stripe account now. Checked in Stripe test mode on 2026-12-30. */
    public function keepForSelf(PaymentMethod $account): void
    {
        if (! $account->isOwn) {
            $account->isOwn = true;
            $this->events->record('payment_method.attached', $account);
        }
    }

    /** Saves the bank account that Stripe learns from a payment by iDEAL or Bancontact, for debits by SEPA. @link https://docs.stripe.com/payments/ideal/set-up-payment */
    public function saveAccountOf(PaymentMethod $method, string $name, string $usage, ?string $customer): PaymentMethod
    {
        $account = $this->makeCard($name, $method->account);
        $account->billingDetails = $method->billingDetails->ownedBy(RedirectMethods::ownerOf($method->type()));
        $account->isUsed = $account->isSpent = true;
        $account->mandate = $method->mandate ??= Id::make('mandate');
        $method->generatedAccount = $account->id;
        $this->save($account->id, $usage, $customer);

        return $account;
    }

    public function detach(PaymentMethod $card): void
    {
        if ($card->source !== null) {
            $this->removeSource($card, $card->source);

            return;
        }
        foreach ($this->customers as $customer) {
            if ($customer->defaultPaymentMethod === $card->id) {
                $before = clone $customer;
                $customer->defaultPaymentMethod = null;
                $this->events->changed('customer.updated', $before, $customer);
            }
        }
        $previous = $card->customer;
        $card->detach();
        $this->events->record('payment_method.detached', $card, $previous === null ? [] : ['customer' => $previous]);
    }

    /**
     * The newest of the other ones becomes the default. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/cards/delete
     */
    private function removeSource(PaymentMethod $method, Source $source): void
    {
        $customer = $this->customers[$method->customer ?? ''] ?? throw new LogicException('A source belongs to a customer.');
        $before = clone $customer;
        $gone = clone $method;
        $method->detach();
        $customer->defaultSource = $before->defaultSource === $method->id ? array_key_first($this->sources($customer)) : $before->defaultSource;
        if ($before->defaultPaymentMethod === $method->id) {
            $customer->defaultPaymentMethod = null;
            $this->events->changed('customer.updated', $before, $customer);
            $before->defaultPaymentMethod = null;
        }
        $shown = new Source($gone, $source->status);
        $shown->metadata = $source->metadata;
        $this->events->record('customer.source.deleted', $shown);
        $this->events->afterwards(fn () => $this->events->changed('customer.updated', $before, $customer));
    }

    /**
     * "Deleting customers removes all credit card details", but Stripe test mode still returns the card, with
     * its customer. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/customers/delete
     */
    public function delete(Customer $customer): void
    {
        $customer->isDeleted = true;
        foreach ($this->cards as $card) {
            if ($card->customer === $customer->id) {
                $card->isOrphaned = true;
            }
        }
    }
}
