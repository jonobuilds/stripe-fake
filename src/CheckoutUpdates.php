<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What an application can change on a Checkout Session while the customer looks at it.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions/update
 */
trait CheckoutUpdates
{
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $session = $this->find($id, $request, 'session');
        $changes = array_diff_key($given, ['metadata' => 1]);
        if ($changes !== []) {
            if ($session->text('status') !== 'open') {
                throw StripeError::refusedValue("Only the metadata of this Checkout Session can still change, because it is no longer active. Its status is {$session->text('status')}.");
            }
            $this->change($session, $this->carts[$id], $changes, $request);
        }
        $session->values = Input::merge($session->values, array_intersect_key($given, ['metadata' => 1]));

        return new Response(200, $session->toArray($version));
    }

    /**
     * Everything is read before anything changes, so that a refused update leaves the session as it was.
     *
     * @param  array<string, mixed>  $given
     */
    private function change(Record $session, Cart $cart, array $given, RecordedRequest $request): void
    {
        $isElements = in_array($session->text('ui_mode'), ['custom', 'elements'], true);
        foreach (['line_items', 'payment_intent_data'] as $name) {
            if (array_key_exists($name, $given) && ! $isElements) {
                throw StripeError::refusedValue("{$name} can only change in a session for your own page, with ui_mode=elements.", $name);
            }
        }
        $basket = $cart->basket;
        if (is_array($given['line_items'] ?? null)) {
            $basket = $this->ordered($session, $cart, array_values($given['line_items']));
        }
        $rates = null;
        if (array_key_exists('shipping_options', $given)) {
            if ($session->text('mode') !== 'payment') {
                throw StripeError::refusedValue('shipping_options belong to mode=payment.', 'shipping_options');
            }
            $rates = $this->shipping->read($given['shipping_options'], $session->account, $basket->currency());
            $basket = $rates === [] ? $basket->unsent() : $basket->sentWith($rates[0]);
            $cart->basket->automaticTax?->ensureFitsShipping($rates, $basket->currency());
        }
        $sentTo = array_key_exists('collected_information', $given) ? self::collected($session, $given['collected_information']) : null;
        $data = $cart->data('payment_intent_data');
        if (is_array($given['payment_intent_data'] ?? null)) {
            if ($session->text('mode') !== 'payment') {
                throw StripeError::refusedValue('payment_intent_data belongs to mode=payment.', 'payment_intent_data');
            }
            $data = array_filter(Input::merge($data, Library::named($given['payment_intent_data'])), fn (mixed $value): bool => $value !== null);
            self::ensureDescriptors($request);
        }
        if ($basket !== $cart->basket) {
            ChargeLimits::ensureTotal($basket->total(), $basket->currency(), $session->text('mode') === 'subscription');
        }

        if ($data !== $cart->data('payment_intent_data')) {
            $cart->given['payment_intent_data'] = $data;
            if ($cart->payment !== null) { // Of an attempt that failed.
                self::describe($cart->payment, $data);
            }
        }
        if ($rates !== null) {
            $session->values['shipping_options'] = self::shippingOptions($rates, $basket->currency());
        }
        if ($sentTo !== null) {
            $cart->sentTo = $sentTo;
            $session->values = self::shownShipping($cart, $cart->version->isBefore(ApiVersion::September2025) ? [] : ['business_name' => null, 'individual_name' => null]) + $session->values;
            if ($cart->tax !== null && ! $cart->tax->isLocated()) {
                $basket = $basket->taxed($this->taxFor($session, $cart, $sentTo['address'], null));
            }
        }
        if ($basket !== $cart->basket) {
            $shown = array_map(fn (InvoiceLine $line): string => 'li_'.substr($line->id, 3), $basket->lines);
            $cart->optional = array_intersect($cart->optional, $shown);
            $this->refill($session, $cart, $basket);
        }
    }

    /**
     * What the customer buys from now on. A line that the request does not name is gone, and one that it names by its ID keeps what the request leaves out.
     *
     * @link https://docs.stripe.com/payments/checkout/dynamically-update-line-items
     *
     * @param  list<mixed>  $given
     */
    private function ordered(Record $session, Cart $cart, array $given): Basket
    {
        $data = $cart->data('subscription_data');
        $isTrial = isset($data['trial_period_days']) || isset($data['trial_end']);
        $currency = $cart->basket->currency();
        $basket = $cart->basket->emptied();
        $seen = [];
        foreach ($given as $place => $one) {
            $one = is_array($one) ? $one : [];
            $id = is_string($one['id'] ?? null) ? $one['id'] : null;
            $known = $id === null ? null : $cart->basket->only($id) ?? throw StripeError::refusedValue("The Checkout Session has no line '{$id}'.", 'line_items');
            if ($id !== null && in_array($id, $seen, true)) {
                throw StripeError::refusedValue("The line {$id} is in line_items twice.");
            }
            $seen[] = (string) $id;
            if (($one['quantity'] ?? 1) === 0) {
                throw StripeError::refusedValue('A line needs a quantity of at least 1. Leave the line out of line_items to remove it.', "line_items[{$place}][quantity]");
            }
            if ($known !== null && ! isset($one['price']) && ! isset($one['price_data'])) {
                $basket = $basket->including($known->changed(is_int($one['quantity'] ?? null) ? $one['quantity'] : null, $one, isset($one['tax_rates']) ? $this->reader->rates($one['tax_rates'], $session->account, "line_items[{$place}][tax_rates]") : null));

                continue;
            }
            if (! $this->reader->isSoldIn($one, $currency, $session->account)) {
                throw StripeError::refusedValue("The Checkout Session is in {$currency}, and this price is not.", "line_items[{$place}]");
            }
            // Another price keeps the rest of the line. Checked in Stripe test mode on 2026-12-31.
            $kept = $known === null ? [] : array_filter([
                'quantity' => $known->items()[0]->quantity,
                'tax_rates' => array_column($known->items()[0]->taxRates, 'id'),
                ...$known->extrasOf($known->lines[0]),
            ], fn (mixed $value): bool => $value !== null && $value !== []);
            $basket = $basket->including($this->reader->read([$one + $kept], $session->account, $isTrial, ids: $known === null ? [] : [$known->lines[0]->id], wanted: $currency, first: $place));
        }
        $this->ensureSellable($basket, $session->text('mode') === 'subscription');
        $cart->basket->automaticTax?->ensureFits($basket->items(), $basket->rates);

        return $basket;
    }

    /**
     * The address that the application found out and checked itself.
     *
     * @link https://docs.stripe.com/payments/checkout/custom-shipping-options
     *
     * @return array{name: string, address: array<string, string>}|null
     */
    private static function collected(Record $session, mixed $given): ?array
    {
        if (str_starts_with((string) $session->text('ui_mode'), 'hosted')) {
            throw StripeError::refusedValue('Checkout collects the information itself on its own page, so collected_information cannot change.', 'collected_information');
        }
        $shipping = is_array($given) ? $given['shipping_details'] ?? null : null;
        if (! is_array($shipping)) {
            return null;
        }
        if (($session->map('permissions')['update_shipping_details'] ?? null) !== 'server_only') {
            throw StripeError::refusedValue('Your server can only change the shipping details of a session that was created with permissions[update_shipping_details]=server_only.', 'permissions');
        }
        $countries = $session->map('shipping_address_collection')['allowed_countries'] ?? null;
        $address = array_filter(Library::named(is_array($shipping['address'] ?? null) ? $shipping['address'] : []), is_string(...));
        if (! in_array($address['country'] ?? null, is_array($countries) ? $countries : [], true)) {
            throw StripeError::refusedValue('The shipping_address_collection of this session does not allow this country.', 'collected_information[shipping_details][address][country]');
        }

        return ['name' => is_string($shipping['name'] ?? null) ? $shipping['name'] : '', 'address' => $address];
    }

    /** Checkout takes a statement_descriptor also with cards, unlike a payment. Checked in Stripe test mode on 2026-12-30. */
    private static function ensureDescriptors(RecordedRequest $request): void
    {
        $data = Parameters::inside($request, 'payment_intent_data');
        StatementDescriptor::read($data, 'statement_descriptor');
        StatementDescriptor::read($data, 'statement_descriptor_suffix');
    }

    /** @param  array<string, mixed>  $data  The payment_intent_data. */
    private static function describe(PaymentIntent $payment, array $data): void
    {
        $text = fn (string $name): ?string => is_string($data[$name] ?? null) ? $data[$name] : null;
        $payment->description = $text('description');
        $payment->metadata = Metadata::merge([], is_array($data['metadata'] ?? null) ? $data['metadata'] : []);
        $payment->setupFutureUsage = $text('setup_future_usage');
        $payment->statementDescriptor = $text('statement_descriptor');
        $payment->statementDescriptorSuffix = $text('statement_descriptor_suffix');
    }

    /**
     * @param  list<Record>  $rates
     * @return list<array{shipping_amount: int, shipping_rate: string}>
     */
    private static function shippingOptions(array $rates, string $currency): array
    {
        return array_map(fn (Record $rate): array => ['shipping_amount' => ShippingRates::amount($rate, $currency) ?? 0, 'shipping_rate' => $rate->id], $rates);
    }
}
