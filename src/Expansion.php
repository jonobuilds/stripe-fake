<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Puts whole objects in the place of their IDs when a request asks for that with "expand".
 *
 * @internal
 *
 * @link https://docs.stripe.com/expand
 */
final readonly class Expansion
{
    /** "Expansions have a maximum depth of four levels." */
    private const DEEPEST = 4;

    /** Fields that hold a list of IDs. */
    private const MANY = ['account_tax_ids' => 'tax_id', 'default_account_tax_ids' => 'tax_id', 'discounts' => 'discount'];

    /** Fields that hold something of a connected account, and the field with that account. */
    private const OF_ANOTHER_ACCOUNT = ['application_fee.charge' => 'account', 'transfer.destination_payment' => 'destination'];

    /** Objects that are always whole. */
    private const WHOLE = [
        'identity.verification_report.document.number' => 'identity.verification_report.document.number',
        'identity.verification_report.id_number.id_number' => 'identity.verification_report.id_number.id_number',
        'identity.verification_session.verified_outputs.id_number' => 'identity.verification_session.verified_outputs.id_number',
        'customer.discount' => 'discount',
        'item.price' => 'price',
        'invoice.discount' => 'discount',
        'invoice.parent.subscription_details' => 'invoice.parent.subscription_details',
        'invoiceitem.price' => 'price',
        'issuing.authorization.card' => 'issuing.card',
        'issuing.card.cardholder' => 'issuing.cardholder',
        'invoiceitem.plan' => 'plan',
        'line_item.plan' => 'plan',
        'line_item.price' => 'price',
        'reporting.report_run.result' => 'file',
        'scheduled_query_run.file' => 'file',
        'subscription.discount' => 'discount',
        'subscription.plan' => 'plan',
        'subscription_item.plan' => 'plan',
        'subscription_item.price' => 'price',
    ];

    /**
     * Objects inside a list of a parent, or in one of several fields. What a flow of money or an error is about has its own kind each time.
     */
    private const WHOLE_IN_OTHERS = [
        'dispute.balance_transactions' => 'balance_transaction',
        'issuing.authorization.balance_transactions' => 'balance_transaction',
        'issuing.authorization.transactions' => 'issuing.transaction',
        'issuing.dispute.balance_transactions' => 'balance_transaction',
        'payment_intent.last_payment_error.payment_method' => 'payment_method',
        'payment_intent.last_payment_error.source' => 'bank_account|card',
        'setup_attempt.setup_error.payment_method' => 'payment_method',
        'setup_intent.last_setup_error.payment_method' => 'payment_method',
        'token.bank_account' => 'bank_account',
        'token.card' => 'card',
        'topup.source' => 'source',
        'subscription.pending_update.discount' => 'discount',
        'subscription.pending_update.subscription_items' => 'subscription_item',
        'financial_connections.session.bank_account_token' => 'token',
        'terminal.reader.action.api_error.payment_method' => 'payment_method',
        'terminal.reader.action.api_error.source' => 'bank_account|card',
        'terminal.reader.action.collect_payment_method.payment_method' => 'payment_method',
        'account.individual' => 'person',
    ];

    /** What Stripe can expand in an error, although its specification lists more. Checked in Stripe test mode on 2026-12-31. */
    private const IN_ERRORS = [
        'invoice.last_finalization_error' => [],
        'payment_intent.last_payment_error' => ['payment_method', 'source'],
        'setup_attempt.setup_error' => ['payment_method'],
        'setup_intent.last_setup_error' => ['payment_method'],
        'terminal.reader.action.api_error' => ['payment_method', 'source'], // As in the others.
    ];

    /** Something inside a field that can hold one of several objects. Stripe takes any name there. Checked in Stripe test mode on 2026-12-31. */
    private const ANY = '?';

    /** What Stripe only expands for one invoice, and not in a list or search of them. Checked in Stripe test mode on 2026-12-31. */
    private const NOT_IN_LISTS_OF_INVOICES = ['data.lines.data.subscription', 'data.parent.subscription_details.subscription'];

    /** Lists inside an object, and what they contain. The name of a field in one goes through data, as in items.data.price. */
    private const LISTS = [
        'account.external_accounts' => 'bank_account|card',
        'application_fee.refunds' => 'fee_refund',
        'charge.refunds' => 'refund',
        'customer.sources' => Source::BANK_ACCOUNT, // Cards in it can expand the same: the customer.
        'customer.subscriptions' => 'subscription',
        'customer.tax_ids' => 'tax_id',
        'credit_note.lines' => 'credit_note_line_item',
        'file.links' => 'file_link',
        'financial_connections.session.accounts' => 'financial_connections.account',
        'transfer.reversals' => 'transfer_reversal',
        'treasury.transaction.entries' => 'treasury.transaction_entry',
        'invoice.lines' => 'line_item',
        'invoice.payments' => 'invoice_payment',
        'subscription.items' => 'subscription_item',
        'checkout.session.line_items' => 'item',
        'payment_link.line_items' => 'item',
        'quote.line_items' => 'item',
        'payment_intent.amount_details.line_items' => 'payment_intent_amount_details_line_item',
        'tax.calculation.line_items' => 'tax.calculation_line_item',
    ];

    /**
     * Results of a verification that Stripe only shows to a restricted key. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/identity/access-verification-results
     */
    private const SENSITIVE = [
        'identity.verification_report.document.dob', 'identity.verification_report.document.expiration_date', 'identity.verification_report.document.number',
        'identity.verification_report.id_number.dob', 'identity.verification_report.id_number.id_number',
        'identity.verification_session.verified_outputs.dob', 'identity.verification_session.verified_outputs.id_number',
    ];

    /** What a request asks of the currency_options of a price, such as eur.tiers. */
    private const TIERS_OF_CURRENCY = '/^[a-z]{3}\.tiers$/';

    /** API versions from 2025-03-31.basil no longer have these, and leave them out without an error. Checked in Stripe test mode on 2026-12-28. */
    private const REMOVED = [
        'invoice' => ['charge', 'payment_intent', 'subscription'],
        'invoiceitem' => ['plan', 'price', 'subscription'],
        'line_item' => ['invoice_item', 'plan', 'price', 'subscription_item'],
    ];

    public function __construct(
        private PaymentIntents $payments,
        private Billing $billing,
        private Library $library,
    ) {}

    /** Everything but the deletion of an object can expand what it returns. A subscription is cancelled, not deleted. */
    public static function isOffered(RecordedRequest $request): bool
    {
        return $request->method !== 'DELETE' || str_starts_with($request->path, '/v1/subscriptions/');
    }

    /**
     * The names to expand. All of them are checked before the request does anything, as Stripe takes no money
     * when one is wrong. Checked in Stripe test mode on 2026-12-28.
     *
     * @return list<string>
     */
    public function requested(RecordedRequest $request, ApiVersion $version): array
    {
        if (! self::isOffered($request) || ! array_key_exists('expand', $request->params)) {
            return [];
        }
        $names = $request->params['expand'];
        if (! is_array($names)) {
            throw StripeError::refusedValue('expand takes a list of names.', 'expand');
        }
        $checked = [];
        foreach ($names as $name) {
            if (! is_string($name)) {
                throw UnsupportedRequest::detail($request->method, $request->path, 'a nested value in expand');
            }
            $this->ensureExpandable($name, $request, $version);
            $checked[] = $name;
        }

        return $checked;
    }

    /** @param  list<string>  $names */
    public function apply(array $names, Response $response, RecordedRequest $request, ApiVersion $version): Response
    {
        $body = $response->body;
        foreach ($names as $name) {
            $refuse = fn (): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
            $steps = explode('.', $name);
            if (! $this->isList($request, $version)) {
                $body = $this->expand($body, $steps, $this->kind($request, $version), $request->account(), $version, $refuse);

                continue;
            }
            $objects = is_array($body['data'] ?? null) ? $body['data'] : [];
            $body['data'] = count($steps) === 1 ? $objects : array_map(
                fn (mixed $object): array => $this->expand(is_array($object) ? $object : [], array_slice($steps, 1), $this->kind($request, $version), $request->account(), $version, $refuse),
                $objects,
            );
        }

        return $response->withBody($body);
    }

    private function ensureExpandable(string $name, RecordedRequest $request, ApiVersion $version): void
    {
        $steps = explode('.', $name);
        if (count($steps) > self::DEEPEST) {
            throw StripeError::expandsTooDeep($name);
        }
        if ($this->isList($request, $version) && array_shift($steps) !== 'data') {
            throw StripeError::notExpandable($name, isInList: true);
        }
        $kind = $this->kind($request, $version);
        if ($kind === 'invoice' && in_array($name, self::NOT_IN_LISTS_OF_INVOICES, true)) {
            throw str_ends_with($request->path, '/search') ? StripeError::notExpandable($name) : StripeError::notExpandableInList($name);
        }
        foreach ($steps as $number => $step) {
            if ($kind === 'price.currency_options' && preg_match(self::TIERS_OF_CURRENCY, implode('.', array_slice($steps, $number))) === 1) {
                break;
            }
            if (! str_contains($kind, '|') && $kind !== self::ANY) {
                if (! isset(self::LISTS[$kind]) && ($kind === 'price.currency_options' || Specification::links($kind, $version) === null)) {
                    throw UnsupportedRequest::detail($request->method, $request->path, "expanding {$name}");
                }
                if (in_array("{$kind}.{$step}", self::SENSITIVE, true) && ! str_starts_with($request->headers['Authorization'] ?? '', 'Bearer rk_')) {
                    throw StripeError::restrictedKeyNeeded();
                }
            }
            $kind = self::next($kind, $step, $version) ?? throw StripeError::notExpandable($name);
        }
    }

    /** What a field holds, or null when it cannot be expanded. One of several objects has all of their names, as in "bank_account|card". */
    private static function next(string $kind, string $step, ApiVersion $version): ?string
    {
        if ($kind === self::ANY) {
            return self::ANY;
        }
        if (str_contains($kind, '|')) {
            $found = array_filter(array_map(fn (string $one): ?string => self::next($one, $step, $version), explode('|', $kind)));

            return $found === [] ? self::ANY : implode('|', array_unique(explode('|', implode('|', $found))));
        }
        if (isset(self::LISTS[$kind])) {
            return $step === 'data' ? self::LISTS[$kind] : null;
        }
        if (! in_array($step, self::IN_ERRORS[$kind] ?? [$step], true)) {
            return null;
        }
        $links = Specification::links($kind, $version) ?? [];
        if (in_array($step, self::REMOVED[$kind] ?? [], true)) {
            $links += Specification::links($kind, ApiVersion::February2025) ?? []; // The last version that had it.
        }

        return self::MANY[$step] ?? $links[$step] ?? self::whole("{$kind}.{$step}") ?? (array_key_exists($step, $links) ? "{$kind}.{$step}" : null);
    }

    /** The object that is always whole in a field. */
    private static function whole(string $name): ?string
    {
        if (preg_match('/^treasury\.(?:transaction|transaction_entry)\.flow_details\.(\w+)$/', $name, $match) === 1) {
            return $match[1] === 'issuing_authorization' ? 'issuing.authorization' : "treasury.{$match[1]}";
        }
        if (preg_match('/^treasury\.received_credit\.linked_flows\.source_flow_details\.(\w+)$/', $name, $match) === 1) {
            return $match[1] === 'payout' ? 'payout' : "treasury.{$match[1]}";
        }

        return self::WHOLE[$name] ?? self::WHOLE_IN_OTHERS[$name] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $object
     * @param  list<string>  $steps
     * @param  callable(): UnsupportedRequest  $refuse
     * @param  array{string, string}|null  $owner  The kind and the ID of what this is part of, when it has no ID of its own.
     * @return array<array-key, mixed>
     */
    private function expand(array $object, array $steps, string $kind, ?string $account, ApiVersion $version, callable $refuse, ?array $owner = null): array
    {
        $field = $steps[0];
        if (str_contains($kind, '|') || $kind === self::ANY) {
            $kind = is_string($object['object'] ?? null) ? $object['object'] : '';
            if (self::next($kind, $field, $version) === null) {
                return $object;
            }
        }
        $owner = is_string($object['id'] ?? null) ? [$kind, $object['id']] : $owner;
        if ($kind === 'price.currency_options') {
            return $this->withTiersOf($field, $object, $owner[1] ?? '', $account);
        }
        if (! $version->isBefore(ApiVersion::March2025) && in_array($field, self::REMOVED[$kind] ?? [], true)) {
            return $object;
        }
        $isVerification = in_array("{$kind}.{$field}", self::SENSITIVE, true) || "{$kind}.{$field}" === 'identity.verification_session.verified_outputs';
        if ($isVerification && ! array_key_exists($field, $object)) { // Null when there is no result yet.
            [$of, $id] = $owner ?? ['', ''];
            $name = substr("{$kind}.{$field}", strlen($of) + 1);
            $record = $this->library->record($of, $id, $account);
            $object[$field] = $name === $field && $record !== null ? Specification::hidden($of, $field, $record->values, $version) : $record->values[$name] ?? null;
        }
        if (! array_key_exists($field, $object) && $this->isAbsent($kind, $field, $object['id'] ?? null, $account, $version)) {
            return $object;
        }
        $linked = self::MANY[$field] ?? Specification::links($kind, $version)[$field] ?? null;
        if (! array_key_exists($field, $object)) {
            $object[$field] = $this->inner("{$kind}.{$field}", $owner, $account, $version) ?? $this->hidden("{$kind}.{$field}", $object['id'] ?? null, $account, $version, $linked !== null || count($steps) > 1 ? fn (): false => false : $refuse);
            if ($object[$field] === false) { // There is nothing to expand. Checked in Stripe test mode on 2026-12-31.
                unset($object[$field]);

                return $object;
            }
        }
        $value = $object[$field];
        if (is_string($value) && $linked !== null) {
            $owning = $object[self::OF_ANOTHER_ACCOUNT["{$kind}.{$field}"] ?? ''] ?? null;
            if ("{$kind}.{$field}" === 'transfer_reversal.destination_payment_refund' && is_string($object['transfer'] ?? null)) {
                $owning = $this->library->record('transfer', $object['transfer'], $account)?->text('destination');
            }
            $account = is_string($owning) ? $owning : $account;
            if ($linked === 'transfer' || $linked === 'transfer_reversal') { // Of the platform, which the connected account sees too. Checked in Stripe test mode on 2026-12-31.
                $sent = $this->library->onAnyAccount($linked, $value);
                $account = $sent === null ? $account : $sent->account;
            }
            $found = $this->find($linked, $value, $account, $version);
            if ($found === null && $linked === 'subscription_item') { // The subscription no longer has it. Checked in Stripe test mode on 2026-12-31.
                return $object;
            }
            $value = $found ?? throw $refuse();
        }
        $rest = array_slice($steps, 1);
        if (is_array($value) && $value !== [] && array_is_list($value) && $linked !== null) {
            $object[$field] = array_map(function (mixed $id) use ($linked, $account, $version, $refuse, $rest): mixed {
                $found = is_string($id) ? $this->find($linked, $id, $account, $version) ?? throw $refuse() : $id;

                return is_array($found) && $rest !== [] ? $this->expand($found, $rest, $linked, $account, $version, $refuse) : $found;
            }, $value);

            return $object;
        }
        $contained = self::LISTS["{$kind}.{$field}"] ?? null;
        if ($contained !== null && is_array($value) && is_array($value['data'] ?? null)) {
            $inside = array_slice($rest, 1); // After "data".
            $value['data'] = $inside === [] ? $value['data'] : array_map(
                fn (mixed $entry): array => $this->expand(is_array($entry) ? $entry : [], $inside, $contained, $account, $version, $refuse),
                $value['data'],
            );
            $object[$field] = $value;

            return $object;
        }
        if (is_array($value) && array_is_list($value) && $rest !== []) { // Such as total_tax_amounts.tax_rate, for which there may be no tax.
            $object[$field] = array_map(fn (mixed $entry): mixed => is_array($entry) ? $this->expand($entry, $rest, self::whole("{$kind}.{$field}") ?? "{$kind}.{$field}", $account, $version, $refuse, $owner) : $entry, $value);

            return $object;
        }
        $object[$field] = is_array($value) && $rest !== [] && ! isset($value['deleted'])
            ? $this->expand($value, $rest, $linked ?? self::whole("{$kind}.{$field}") ?? "{$kind}.{$field}", $account, $version, $refuse, $owner)
            : $value;

        return $object;
    }

    /**
     * A hidden field inside another one, such as total_details.breakdown.
     *
     * @param  array{string, string}|null  $owner
     * @return array<array-key, mixed>|string|null
     */
    private function inner(string $name, ?array $owner, ?string $account, ApiVersion $version): array|string|null
    {
        [$kind, $id] = $owner ?? ['', ''];
        $path = substr($name, strlen($kind) + 1);
        if ($name === 'payment_intent.amount_details.line_items') {
            return $this->payments->named($id, $account)?->details->listed($id, $version);
        }
        $value = str_contains($path, '.') ? $this->library->record($kind, $id, $account)?->values[$path] ?? null : null;

        return is_array($value) ? Specification::plain($value, $version) : (is_string($value) ? $value : null);
    }

    /** Whether a record does not have a field that a request names, which is no mistake. */
    private function isAbsent(string $kind, string $field, mixed $id, ?string $account, ApiVersion $version): bool
    {
        if ($kind === 'charge' && $field === 'transfer') { // Checked in Stripe test mode on 2026-12-30.
            return true;
        }
        if ($field === 'tiers') {
            return $this->tiers($id, $account) === [];
        }
        if ("{$kind}.{$field}" === 'charge.outcome.rule') { // No rule was about it. Checked in Stripe test mode on 2026-12-30.
            return true;
        }
        $record = is_string($id) ? $this->library->record($kind, $id, $account) : null;

        return $record !== null && $field !== 'tax_breakdown' && Specification::has($kind, $field, $version) && ! isset($record->values[$field]);
    }

    /** @param  callable(): (UnsupportedRequest|false)  $refuse */
    private function missing(string $name, callable $refuse): false
    {
        $answer = str_ends_with($name, '.tax_breakdown') ? self::unknownPlaces() : $refuse();

        return $answer === false ? false : throw $answer; // Stripe would add it.
    }

    /**
     * Without an error when the price has no such currency, or no tiers. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    private function withTiersOf(string $currency, array $options, string $price, ?string $account): array
    {
        $tiers = $this->price($price, $account)?->in($currency)->tiers ?? [];
        if ($tiers !== [] && is_array($options[$currency] ?? null)) {
            $options[$currency]['tiers'] = array_map(fn (Tier $tier): array => $tier->toArray(), $tiers);
        }

        return $options;
    }

    /** @return list<Tier> */
    private function tiers(mixed $price, ?string $account): array
    {
        return is_string($price) ? $this->price($price, $account)->tiers ?? [] : [];
    }

    private function price(string $id, ?string $account): ?Price
    {
        $price = $this->library->find('price', $id, $account);

        return $price instanceof Price ? $price : null;
    }

    /**
     * What an object shows only when a request asks for it.
     *
     * @param  callable(): (UnsupportedRequest|false)  $refuse  Or false for a field that may be missing.
     * @return array<array-key, mixed>|string|int|false|null
     */
    private function hidden(string $name, mixed $id, ?string $account, ApiVersion $version, callable $refuse): array|string|int|false|null
    {
        $id = is_string($id) ? $id : '';
        $invoice = $this->billing->invoice($id, $account);
        $customer = $this->library->find('customer', $id, $account);

        return match (true) {
            $name === 'customer.subscriptions' => [
                'object' => 'list',
                'data' => array_values(array_map(fn (Subscription $subscription): array => $subscription->toArray($version), array_reverse($this->billing->running($id)))),
                'has_more' => false,
                'total_count' => count($this->billing->running($id)), // Checked in Stripe test mode on 2026-12-31, as in the other lists of a customer.
                'url' => "/v1/customers/{$id}/subscriptions",
            ],
            $name === 'customer.sources' && $customer instanceof Customer => $this->customerSources($customer, $version),
            $name === 'customer.tax_ids' => $this->taxIds($id, $account, $version),
            $name === 'customer.tax' && $customer instanceof Customer && $customer->tax !== null => self::tax($customer->tax, $customer, $version),
            $name === 'price.currency_options' => $this->price($id, $account)?->showOptions(),
            $name === 'price.tiers', $name === 'plan.tiers' => array_map(fn (Tier $tier): array => $tier->toArray(), $this->tiers($id, $account)),
            $name === 'charge.refunds' => $this->refunds($id, $account, $version),
            $name === 'invoice.payments' && $invoice !== null => $invoice->payments($version),
            // Nobody pays a preview. Checked in Stripe test mode on 2026-12-29.
            $name === 'invoice.payments' && $this->billing->preview($id, $account) !== null => ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/invoices/payments'],
            // https://docs.stripe.com/changelog/dahlia/2026-05-27/invoice-object-amount-paid-off-stripe-property
            $name === 'invoice.amount_paid_off_stripe' && $invoice !== null => $invoice->paidWithoutStripe(),
            $name === 'invoice.confirmation_secret' && $invoice !== null => $invoice->confirmationSecret(),
            default => $this->recorded($name, $id, $account, $version) ?? $this->missing($name, $refuse),
        };
    }

    /** @return array<string, mixed> */
    private function taxIds(string $customer, ?string $account, ApiVersion $version): array
    {
        $all = array_filter($this->library->records('tax_id', $account), fn (Record $taxId): bool => $taxId->text('customer') === $customer);

        return [
            'object' => 'list',
            'data' => array_map(fn (Record $taxId): array => $taxId->toArray($version), array_reverse(array_values($all))),
            'has_more' => false,
            'total_count' => count($all),
            'url' => "/v1/customers/{$customer}/tax_ids",
        ];
    }

    /**
     * @param  callable(Customer): array<string, mixed>  $tax
     * @return array<array-key, mixed>|null
     */
    private static function tax(callable $tax, Customer $customer, ApiVersion $version): ?array
    {
        $shown = Specification::hidden('customer', 'tax', ['tax' => $tax($customer)], $version);

        return is_array($shown) ? $shown : null;
    }

    private static function unknownPlaces(): StripeFakeException
    {
        return new StripeFakeException('The fake does not know which places share this tax, so it cannot show tax_breakdown. For a state in which you collect tax, name them with $stripe->chargesSalesTax().');
    }

    /** @return array<array-key, mixed>|string|null */
    private function recorded(string $name, string $id, ?string $account, ApiVersion $version): array|string|null
    {
        $dot = (int) strrpos($name, '.');
        $record = $this->library->record(substr($name, 0, $dot), $id, $account);
        $value = $record === null ? null : Specification::hidden($record->kind, substr($name, $dot + 1), $record->values, $version);

        return is_array($value) || is_string($value) ? $value : null;
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, mixed>
     */
    private function customerSources(Customer $customer, ApiVersion $version): array
    {
        $all = $customer->sources === null ? [] : ($customer->sources)();

        return [
            'object' => 'list',
            'data' => array_map(fn (Source $source): array => $source->toArray($version), array_slice($all, 0, 10)),
            'has_more' => count($all) > 10,
            'total_count' => count($all),
            'url' => "/v1/customers/{$customer->id}/sources",
        ];
    }

    /** @return array<string, mixed> */
    private function refunds(string $charge, ?string $account, ApiVersion $version): array
    {
        $refunds = ($this->payments->withCharge($charge, $account)->charges[$charge] ?? null)?->refunds() ?? [];

        return [
            'object' => 'list',
            'data' => array_map(fn (Refund $refund): array => $refund->toArray($version), array_reverse($refunds)),
            'has_more' => false,
            'total_count' => count($refunds),
            'url' => "/v1/charges/{$charge}/refunds",
        ];
    }

    /** @return array<string, mixed>|null Null when the fake cannot describe it. */
    private function find(string $kind, string $id, ?string $account, ApiVersion $version): ?array
    {
        // Some fields can hold one of several objects.
        foreach (str_contains($kind, '|') ? explode('|', $kind) : [] as $one) {
            $found = $this->find($one, $id, $account, $version);
            if ($found !== null) {
                return $found;
            }
        }
        if ($kind === 'application') { // Checked in Stripe test mode on 2026-12-31, like a tax ID that was deleted.
            return ['id' => $id, 'object' => 'application', 'name' => null];
        }
        $object = $this->library->find($kind, $id, $kind === 'application_fee' ? null : $account) // A fee belongs to the platform.
            ?? ($kind === 'account' ? $this->library->find($kind, $id, null) : null);
        if ($object === null && $kind === 'subscription' && $this->billing->previewed?->subscription?->id === $id) {
            $object = $this->billing->previewed->subscription; // One that only a preview has. Checked in Stripe test mode on 2026-12-31, like the item below.
        }
        if ($object === null && $kind === 'invoiceitem') {
            foreach ($this->billing->previewed?->lines() ?? [] as $line) {
                $object ??= $line->item instanceof InvoiceItem && $line->item->id === $id ? $line->item : null;
            }
        }
        if ($object === null && $kind === 'subscription_item') {
            return $this->item($id, $account, $version);
        }
        if ($object === null && $kind === 'tax_id') {
            return ['id' => $id, 'object' => 'tax_id', 'deleted' => true];
        }
        if ($object === null && ($kind === Source::BANK_ACCOUNT || $kind === Source::CARD)) {
            $object = $this->library->find('payment_source', $id, $account);
        }

        return $object instanceof Charge && ! $object->isKnown() ? null : ($object === null ? null : Library::show($object, $version));
    }

    /** @return array<string, mixed>|null */
    private function item(string $id, ?string $account, ApiVersion $version): ?array
    {
        $previewed = $this->billing->previewed?->subscription;
        foreach ([...array_values($this->billing->subscriptions($account)), ...($previewed === null ? [] : [$previewed])] as $subscription) {
            foreach ($subscription->items as $item) {
                if ($item->id === $id) {
                    return $item->toArray($subscription, $version);
                }
            }
        }

        return null;
    }

    /** What an endpoint returns, or what the list it returns contains. */
    private function kind(RecordedRequest $request, ApiVersion $version): string
    {
        $answer = Specification::answer($request, $version);
        $answer = match ($answer) {
            'external_account', 'payment_source' => Source::BANK_ACCOUNT, // Or a card, which can expand the same.
            'deleted_discount' => 'discount',
            default => $answer,
        };
        if ($answer !== null) {
            return str_ends_with($answer, '[]') ? substr($answer, 0, -2) : $answer;
        }
        $parts = explode('/', trim($request->path, '/'));
        $inner = ['balance_transactions' => 'customer_balance_transaction', 'lines' => 'line_item', 'payment_methods' => 'payment_method'][$parts[3] ?? ''] ?? null;

        return $inner ?? rtrim($parts[1] ?? '', 's');
    }

    private function isList(RecordedRequest $request, ApiVersion $version): bool
    {
        $answer = Specification::answer($request, $version);
        if ($answer !== null) {
            return str_ends_with($answer, '[]');
        }

        return $request->method === 'GET' && $request->path !== '/v1/invoices/upcoming' && count(explode('/', trim($request->path, '/'))) % 2 === 0;
    }
}
