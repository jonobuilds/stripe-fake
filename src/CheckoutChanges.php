<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What a customer can change on the page of Checkout before they pay, besides the discount and the shipping.
 *
 * It follows the documentation.
 *
 * @internal
 */
trait CheckoutChanges
{
    /**
     * Zero takes the line away.
     *
     * @link https://docs.stripe.com/payments/checkout/adjustable-quantity
     *
     * @param  string  $line  The ID that the session shows, li_...
     */
    public function changeQuantity(string $id, string $line, int $quantity): void
    {
        [$session, $cart] = $this->changeable($id);
        $optional = array_search($line, $cart->optional, true);
        $rules = $cart->basket->adjustable($line);
        if ($rules === null && ! ($quantity === 0 && is_string($optional))) {
            throw new StripeFakeException("The customer cannot change the quantity of {$line}. Create the Checkout Session with adjustable_quantity for that line.");
        }
        [$least, $most] = [is_int($rules['minimum'] ?? null) ? $rules['minimum'] : 0, is_int($rules['maximum'] ?? null) ? $rules['maximum'] : 99];
        if ($quantity !== 0 || ! is_string($optional)) {
            if ($quantity < $least || $quantity > $most) {
                throw new StripeFakeException("The customer can choose {$least} to {$most} of this.");
            }
            if ($quantity === 0 && count($cart->basket->lines) === 1) {
                throw new StripeFakeException('The customer cannot take away the only thing that they buy.');
            }
        }
        if ($quantity === 0 && is_string($optional)) {
            unset($cart->optional[$optional]);
        }
        $this->refill($session, $cart, $cart->basket->counting($line, $quantity));
    }

    /**
     * Adds something that the session offers on the side.
     *
     * @link https://docs.stripe.com/payments/checkout/optional-items
     */
    public function takeOptional(string $id, string $price, ?int $quantity = null): void
    {
        [$session, $cart] = $this->changeable($id);
        $offers = array_filter($cart->data('optional_items'), fn (mixed $one): bool => is_array($one) && ($one['price'] ?? null) === $price);
        $offer = array_values($offers)[0] ?? null;
        if (! is_array($offer)) {
            throw new StripeFakeException("The Checkout Session {$id} does not offer the price {$price} as one of its optional_items.");
        }
        if (isset($cart->optional[$price])) {
            throw new StripeFakeException("The customer has added {$price} already.");
        }
        $data = $cart->data('subscription_data');
        $more = $this->reader->read([['quantity' => $quantity ?? $offer['quantity'] ?? 1] + $offer], $session->account, isset($data['trial_period_days']) || isset($data['trial_end']), wanted: $cart->basket->currency());
        if ($session->text('mode') !== 'subscription' && $more->isRecurring()) {
            throw new StripeFakeException('A session with mode=payment cannot offer a price for a subscription.');
        }
        $cart->tax?->ensureFits($more->items(), $cart->basket->rates);
        $cart->optional[$price] = 'li_'.substr($more->lines[0]->id, 3);
        $this->refill($session, $cart, $cart->basket->including($more));
    }

    /**
     * The currencies that every price has, with the one of the session first.
     *
     * @link https://docs.stripe.com/payments/currencies/localize-prices/manual-currency-prices
     *
     * @return list<string>
     */
    public function currencies(string $id): array
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        $items = $cart->basket->items();
        $customer = $this->vault->customer($session->text('customer') ?? '', $session->account);
        if ($items === [] || isset($cart->given['currency']) || $cart->subscription !== null || ($customer?->currency !== null && $session->text('mode') === 'subscription')) {
            return [$cart->basket->currency()];
        }
        $common = array_intersect(...array_map(fn (InvoiceItem $item): array => $item->price->currencies(), $items));

        return array_values(array_unique([$cart->basket->currency(), ...$common]));
    }

    /** The customer opens the page, which shows the currency of where they are when every price has it. */
    public function see(string $id): void
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if ($cart->isSeen) {
            return;
        }
        $cart->isSeen = true;
        $email = $session->map('customer_details')['email'] ?? null;
        $currency = LocalCurrency::byEmail(is_string($email) ? $email : null);
        if ($currency !== null && $cart->subscription === null && in_array($currency, $this->currencies($id), true)) {
            $this->chooseCurrency($id, $currency);
        }
    }

    public function chooseCurrency(string $id, string $currency): void
    {
        [$session, $cart] = $this->changeable($id);
        if (! in_array($currency, $this->currencies($id), true)) {
            throw new StripeFakeException("The prices of the Checkout Session {$id} are not all sold in {$currency}. Give them currency_options.");
        }
        if ($currency === $cart->basket->currency()) {
            return;
        }
        if ($cart->payment !== null) { // Of an attempt that failed. A payment keeps its currency.
            $cart->payment->cancel('automatic');
            $this->payments->announce($cart->payment);
            $cart->payment = null;
        }
        $basket = $cart->basket->soldIn($currency);
        $session->values['currency'] = $currency;
        $session->values['shipping_options'] = array_map(function (mixed $option) use ($session, $currency): mixed {
            $rate = is_array($option) && is_string($option['shipping_rate'] ?? null) ? $this->library->record('shipping_rate', $option['shipping_rate'], $session->account) : null;

            return $rate === null ? $option : ['shipping_amount' => ShippingRates::amount($rate, $currency), 'shipping_rate' => $rate->id];
        }, $session->map('shipping_options'));
        $this->refill($session, $cart, $basket);
    }

    /**
     * Shows the tax for an address before the customer pays.
     *
     * @param  array<string, mixed>  $details  As completes() takes them.
     * @return bool Whether Stripe can tell the tax from it.
     */
    public function locate(string $id, array $details): bool
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        if ($cart->tax === null || $cart->tax->isLocated()) {
            return true;
        }
        $shipping = is_array($details['shipping'] ?? null) && is_array($details['shipping']['address'] ?? null) ? $details['shipping']['address'] : null;
        $tax = $this->taxFor($session, $cart, $shipping, is_array($details['address'] ?? null) ? $details['address'] : null);
        $cart->basket = $cart->basket->taxed($tax);
        $this->showBasket($session, $cart);

        return $tax->isLocated();
    }

    /**
     * @param  array<array-key, mixed>|null  $shipping
     * @param  array<array-key, mixed>|null  $billing
     */
    private function taxFor(Record $session, Cart $cart, ?array $shipping, ?array $billing): AutomaticTax
    {
        assert($cart->tax !== null);

        return $cart->tax->entered($shipping, $billing, $this->vault->customer($session->text('customer') ?? '', $session->account)->taxExempt ?? 'none');
    }

    /**
     * The cards of the customer that the page shows.
     *
     * @link https://docs.stripe.com/payments/save-during-payment
     *
     * @return list<PaymentMethod>
     */
    public function savedCards(string $id): array
    {
        $session = $this->open($id);
        $customer = $session->text('customer');
        $options = $session->map('saved_payment_method_options');
        if ($customer === null || $session->text('mode') === 'setup') {
            return [];
        }
        $shown = Tree::words($options, 'allow_redisplay_filters') ?: ['always'];
        $named = $this->carts[$id]->given['payment_method_types'] ?? $this->carts[$id]->given['allowed_payment_method_types'] ?? null;

        return is_array($named) && ! in_array(PaymentTypes::CARD, $named, true) ? [] : array_values(array_reverse(array_filter(
            $this->vault->cards($session->account),
            fn (PaymentMethod $card): bool => $card->customer === $customer && ! $card->isOrphaned && $card->type() === PaymentTypes::CARD && in_array($card->allowRedisplay, $shown, true),
        )));
    }

    private function savedCard(string $id, Record $session): ?PaymentMethod
    {
        return array_values(array_filter($this->savedCards($session->id), fn (PaymentMethod $card): bool => $card->id === $id))[0] ?? null;
    }

    /** The test card behind a card that the page shows, or what the customer named. */
    public function testCardOf(string $id, string $way): string
    {
        return $this->savedCard($way, $this->open($id))->testCard ?? $way;
    }

    /** Whether automatic tax waits for an address. */
    public function needsPlace(string $id): bool
    {
        $tax = $this->carts[$id]->tax;

        return $tax !== null && ! $tax->isLocated();
    }

    /** @return array<string, string> The lines of the optional items that the customer added, by price. */
    public function optionalLines(string $id): array
    {
        return $this->carts[$id]->optional;
    }

    public function versionOf(string $id): ApiVersion
    {
        return $this->carts[$id]->version;
    }

    /** With saved_payment_method_options[payment_method_remove]. */
    public function removeSavedCard(string $id, string $card): void
    {
        $session = $this->open($id);
        $saved = $this->savedCard($card, $session);
        if ($saved === null || ($session->map('saved_payment_method_options')['payment_method_remove'] ?? null) !== 'enabled') {
            throw new StripeFakeException("The customer cannot remove {$card} on the page of the Checkout Session {$id}.");
        }
        $this->inside->call('POST /v1/payment_methods/{id}/detach', [], $session->account, $this->carts[$id]->version, $card);
    }

    /** @return array{Record, Cart} */
    private function changeable(string $id): array
    {
        $session = $this->open($id);
        $cart = $this->carts[$id];
        $this->see($id);
        if ($cart->subscription !== null) {
            throw new StripeFakeException("The customer cannot change the order of the Checkout Session {$id} after the first payment was declined, because in this API version the invoice of the subscription is final by then.");
        }

        return [$session, $cart];
    }

    private function refill(Record $session, Cart $cart, Basket $basket): void
    {
        $cart->basket = $this->shorten($session, $cart, $basket);
        $this->showBasket($session, $cart);
    }

    /** @param  array<string, mixed>  $details */
    private function ensureTakesTaxId(Record $session, array $details): void
    {
        $id = $details['tax_id'] ?? null;
        if ($id === null) {
            return;
        }
        if (($session->map('tax_id_collection')['enabled'] ?? false) !== true) {
            throw new StripeFakeException("The page of the Checkout Session {$session->id} does not ask for a tax ID. Create the session with tax_id_collection[enabled].");
        }
        if (! is_array($id) || ! is_string($id['type'] ?? null) || ! is_string($id['value'] ?? null)) {
            throw new StripeFakeException('The tax_id takes a type, such as gb_vat, and a value.');
        }
        try {
            TaxIds::ensureValid($id['type'], $id['value'], 'value');
        } catch (StripeError $error) {
            throw new StripeFakeException($error->getMessage());
        }
    }

    /**
     * Saves the tax ID of the customer, and shows what they are called.
     *
     * @link https://docs.stripe.com/tax/checkout/tax-ids
     *
     * @param  array<string, mixed>  $details
     */
    private function saveTaxId(array $details, Record $session, Cart $cart, ?string $customer): void
    {
        $id = $details['tax_id'] ?? null;
        if ($customer === null || ! is_array($id)) {
            return;
        }
        $known = $this->inside->call('GET /v1/customers/{id}/tax_ids', [], $session->account, $cart->version, $customer);
        foreach (is_array($known['data'] ?? null) ? $known['data'] : [] as $one) {
            if (is_array($one) && ($one['type'] ?? null) === ($id['type'] ?? null) && ($one['value'] ?? null) === ($id['value'] ?? null)) {
                return;
            }
        }
        $this->inside->call('POST /v1/customers/{id}/tax_ids', Library::named($id), $session->account, $cart->version, $customer);
    }

    /**
     * What the session shows about who bought it, when it asked for the names.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, string|null>
     */
    private static function names(array $details, Cart $cart): array
    {
        if ($cart->version->isBefore(ApiVersion::September2025)) {
            return [];
        }

        return array_map(fn (mixed $name): ?string => is_string($name) && $name !== '' ? $name : null, ['business_name' => $details['business_name'] ?? null, 'individual_name' => $details['individual_name'] ?? null]);
    }
}
