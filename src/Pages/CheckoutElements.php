<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\CardDecline;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Checkout;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\InvoiceItem;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\PaymentTypes;
use JonoBuilds\StripeFake\Price;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tree;
use SensitiveParameter;

/**
 * A Checkout Session inside a page of the application, which stripe.js shows with a frame or with elements.
 *
 * @internal
 *
 * @link https://docs.stripe.com/js/custom_checkout
 */
final readonly class CheckoutElements
{
    public function __construct(private Library $library, private Checkout $checkout) {}

    /** @return Record|null The session of a client secret, which it only has until it is complete. */
    public function session(#[SensitiveParameter] string $secret): ?Record
    {
        $session = str_starts_with($secret, 'cs_') ? $this->library->onAnyAccount('checkout.session', explode('_secret_', $secret, 2)[0]) : null;

        return $session !== null && hash_equals($session->text('client_secret') ?? '', $secret) ? $session : null;
    }

    /**
     * @param  array<string, mixed>  $asked
     * @param  string|null  $way  How the customer pays: the name of a test card or of a test account, or a type such as klarna.
     * @return array<string, mixed>
     */
    public function answer(#[SensitiveParameter] array $asked, ?string $account, ?string $way): array
    {
        $session = $this->session(Html::text($asked, 'secret'));
        if ($session === null || $session->account !== $account) {
            throw StripeError::rule('This client secret belongs to no Checkout Session that is still open.', 'client_secret', 'resource_missing');
        }
        try {
            switch (Html::text($asked, 'do')) {
                case 'session_code':
                    $this->checkout->enterPromotionCode($session->id, Html::text($asked, 'code'));
                    break;
                case 'session_no_code':
                    $this->checkout->removePromotionCode($session->id);
                    break;
                case 'session_shipping':
                    $this->checkout->chooseShipping($session->id, Html::text($asked, 'rate'));
                    break;
                case 'session_confirm':
                    return $this->confirm($session, $asked, $way);
            }
        } catch (StripeFakeException $problem) { // The customer sees it, as on the page of Checkout, and it is no mistake of the test.
            return ['error' => ['type' => 'invalid_request_error', 'message' => $problem->getMessage()], 'session' => $this->show($session)];
        }

        return ['session' => $this->show($session), 'uiMode' => $session->text('ui_mode'), 'redirectOnCompletion' => $session->text('redirect_on_completion')];
    }

    /**
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    private function confirm(Record $session, array $asked, ?string $way): array
    {
        $details = Library::named(Tree::map($asked, 'details'));
        $email = Html::text($session->map('customer_details'), 'email');
        if ($email !== '') {
            $details['email'] = $email;
        }
        if (Html::text($details, 'email') === '') {
            throw new StripeFakeException('The customer has to give an email address first. Use updateEmail() or pass email to confirm().');
        }
        if (Html::text($session->map('phone_number_collection'), 'enabled') === '1' && Html::text($details, 'phone') === '') {
            throw new StripeFakeException('The session asks for a phone number. Use updatePhoneNumber() or pass phoneNumber to confirm().');
        }
        if ($session->map('shipping_address_collection') === []) {
            unset($details['shipping']);
        } elseif (Html::text($details, 'shipping.address.country') === '') {
            throw new StripeFakeException('The session asks for a shipping address. Use a Shipping Address Element or updateShippingAddress().');
        }
        if ($session->text('billing_address_collection') === 'required' && Html::text($details, 'address.line1') === '') {
            throw new StripeFakeException('The session asks for a billing address. Use a Billing Address Element or updateBillingAddress().');
        }
        if (Html::text($session->map('consent_collection'), 'terms_of_service') === 'required') {
            throw new StripeFakeException('stripe-fake does not support consent_collection[terms_of_service] with Checkout elements yet.');
        }
        if (! $this->checkout->asksForCard($session->id)) {
            return $this->complete($session, null, $details);
        }
        if ($way === null) {
            throw new StripeFakeException('The customer has not chosen how to pay yet.');
        }
        $takesMoney = $this->checkout->takesMoney($session->id);
        $planned = TestCards::isKnown($way) ? TestCards::onPage($way, $takesMoney) : null;
        if ($planned?->outcome === Outcome::Declines) {
            $code = $planned->code ?? 'generic_decline';
            if ($takesMoney) {
                $this->checkout->decline($session->id, $code, $details);
            }

            return ['error' => CardDecline::error($code), 'session' => $this->show($session)];
        }
        $answer = Html::text($asked, 'answer');
        if (CardForm::needsApproval($way, $takesMoney)) {
            if ($answer === '') {
                return ['approve' => TestCards::isKnown($way) ? PaymentTypes::CARD : CardForm::nameOf($way), 'what' => $takesMoney ? 'To pay: '.Html::money($this->checkout->basketOf($session->id)->total(), $session->text('currency') ?? '') : 'To save it for later payments.'];
            }
            if ($answer === 'refuse') {
                if ($takesMoney) {
                    $this->checkout->refuse($session->id, $way, $details);
                }

                return ['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_authentication_failure', 'message' => 'The payment method failed authentication.'], 'session' => $this->show($session)];
            }
        }

        return $this->complete($session, $way, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function complete(Record $session, ?string $way, array $details): array
    {
        $this->checkout->complete($session->id, $way, $details);

        return ['session' => $this->show($session), 'returnUrl' => self::returnUrl($session)];
    }

    public static function returnUrl(Record $session): ?string
    {
        $address = $session->text('return_url');

        return $address === null ? null : str_replace(['{CHECKOUT_SESSION_ID}', '%7BCHECKOUT_SESSION_ID%7D'], $session->id, $address);
    }

    /**
     * The ways that the elements offer: cards, unless the session names others. The page of Checkout offers more, so that a tester can try them.
     *
     * @return list<string>
     */
    private function ways(Record $session): array
    {
        if ($session->text('status') !== 'open' || ! $this->checkout->asksForCard($session->id)) {
            return [];
        }
        $named = Tree::words($session->values, 'allowed_payment_method_types') ?: Tree::words($session->values, 'payment_method_types');

        return array_values(array_intersect($this->checkout->waysToPay($session->id), $named === [] ? [PaymentTypes::CARD] : $named, StripeJs::WAYS));
    }

    /**
     * The session as Stripe's script shows it. The script adds what the customer has typed so far.
     *
     * @link https://docs.stripe.com/js/custom_checkout/session_object
     *
     * @return array<string, mixed>
     */
    private function show(Record $session): array
    {
        $currency = $session->text('currency') ?? '';
        $money = fn (int $amount): array => ['minorUnitsAmount' => $amount, 'amount' => ChargeLimits::written($amount, $currency)];
        $basket = $this->checkout->basketOf($session->id);
        [$onTop, $inside] = self::taxes($basket->breakdown()['taxes']);
        $details = $basket->details();
        $discounts = [];
        foreach ($basket->discounts as $place => $discount) {
            $amount = Html::number($basket->breakdown(), "discounts.{$place}.amount");
            $discounts[] = $money($amount) + [
                'displayName' => $discount->code?->text('code') ?? $discount->coupon->text('name') ?? $discount->coupon->id,
                'promotionCode' => $discount->code?->text('code'),
                'recurring' => match ($discount->coupon->text('duration')) {
                    'forever' => ['type' => 'forever'],
                    'repeating' => ['type' => 'repeating', 'durationInMonths' => $discount->coupon->number('duration_in_months')],
                    default => null,
                },
                'percentOff' => $discount->coupon->values['percent_off'] ?? null,
            ];
        }
        $options = [];
        foreach ($session->map('shipping_options') as $option) {
            $rate = $this->library->onAnyAccount('shipping_rate', Html::text($option, 'shipping_rate'));
            $options[] = $money(Html::number($option, 'shipping_amount')) + ['id' => $rate?->id, 'currency' => $currency, 'displayName' => $rate?->text('display_name'), 'deliveryEstimate' => $rate?->values['delivery_estimate'] ?? null];
        }
        $chosen = Html::text($session->map('shipping_cost'), 'shipping_rate');
        $tax = Html::text($session->map('automatic_tax'), 'status');
        $status = $session->text('status');

        return [
            'id' => $session->id,
            'livemode' => false,
            'businessName' => null,
            'currency' => $currency,
            'currencyOptions' => null,
            'discountAmounts' => $discounts === [] ? null : $discounts,
            'email' => Html::text($session->map('customer_details'), 'email') ?: null,
            'lastPaymentError' => null,
            'lineItems' => array_map(fn (Record $line): array => $this->line($line, $money), array_values(array_filter(Tree::map($session->map('line_items'), 'data'), fn (mixed $line): bool => $line instanceof Record))),
            'minorUnitsAmountDivisor' => 10 ** ChargeLimits::places($currency),
            'nameCollection' => null,
            'optionalItems' => null,
            'recurring' => $session->text('mode') === 'subscription' ? $this->recurring($session, $money) : null,
            'savedPaymentMethods' => null,
            'shipping' => array_values(array_map(fn (array $one): array => ['shippingOption' => $one, 'taxAmounts' => null], array_filter($options, fn (array $one): bool => $one['id'] === $chosen)))[0] ?? null,
            'shippingOptions' => $options,
            'status' => $status === 'complete' ? ['type' => 'complete', 'paymentStatus' => $session->text('payment_status')] : ['type' => $status],
            'surcharge' => null,
            'tax' => ['status' => $tax === 'requires_location_inputs' ? ($session->map('shipping_address_collection') === [] ? 'requires_billing_address' : 'requires_shipping_address') : 'ready'],
            'taxAmounts' => $this->shownTaxes($basket->breakdown()['taxes'], $money),
            'taxIdInfo' => null,
            'total' => [
                'appliedBalance' => $money(0), 'balanceAppliedToNextInvoice' => false, 'discount' => $money($details['amount_discount']), 'shippingRate' => $money($details['amount_shipping']), 'subtotal' => $money($basket->subtotal()),
                'surcharge' => $money(0), 'taxExclusive' => $money($onTop), 'taxInclusive' => $money($inside), 'total' => $money($basket->total()),
            ],
            // Only for stripe.js.
            '_ways' => $this->ways($session),
            '_asksForCard' => $status === 'open' && $this->checkout->asksForCard($session->id),
            '_mode' => $session->text('mode'),
        ];
    }

    /**
     * @param  callable(int): array<string, mixed>  $money
     * @return array<string, mixed>
     */
    private function line(Record $line, callable $money): array
    {
        $price = $line->values['price'] ?? null;
        $recurring = $price instanceof Price ? $price->recurring : null;
        $taxes = $line->values['taxes'] ?? [];
        [$onTop, $inside] = self::taxes($taxes);
        $product = $price instanceof Price ? $this->library->find('product', $price->product, $line->account) : null;
        $discount = $line->number('amount_discount');

        return [
            'id' => $line->id,
            'name' => $line->text('description') ?? '',
            'description' => $product->description ?? null,
            'images' => $product->images ?? [],
            'quantity' => $line->number('quantity'),
            'unitAmount' => $money($price instanceof Price ? (Price::whole($price->amount) ?? $price->total(1)) : 0),
            'unitAmountDecimal' => null,
            'unitLabel' => null,
            'subtotal' => $money($line->number('amount_subtotal')),
            'discount' => $money($discount),
            'taxExclusive' => $money($onTop),
            'taxInclusive' => $money($inside),
            'total' => $money($line->number('amount_total')),
            'discountAmounts' => null,
            'taxAmounts' => $this->shownTaxes($taxes, $money),
            'recurring' => $recurring === null ? null : ['interval' => $recurring['interval'], 'intervalCount' => $recurring['interval_count'], 'usageType' => $price->usageType],
            'adjustableQuantity' => null,
            'priceId' => $price instanceof Price ? $price->id : '',
            'isRemovable' => false,
            'pricing' => null,
            'transformQuantity' => null,
        ];
    }

    /**
     * What is paid again and again. The amounts after the first payment are without tax that is only known then.
     *
     * @param  callable(int): array<string, mixed>  $money
     * @return array<string, mixed>|null
     */
    private function recurring(Record $session, callable $money): ?array
    {
        $basket = $this->checkout->basketOf($session->id);
        $items = array_values(array_filter($basket->items(), fn (InvoiceItem $item): bool => $item->price->recurring !== null));
        $interval = $items === [] ? null : $items[0]->price->recurring;
        if ($interval === null) {
            return null;
        }
        $subtotal = array_sum(array_map(fn (InvoiceItem $item): int => $item->price->total($item->quantity), $items));
        $off = 0;
        foreach ($basket->discounts as $discount) {
            $off += $discount->isOnce() ? 0 : $discount->of($subtotal, $basket->currency());
        }
        [$onTop, $inside] = self::taxes($basket->breakdown()['taxes']);
        $wanted = $this->checkout->subscriptionDataOf($session->id);
        $days = Html::number($wanted, 'trial_period_days');
        $end = Html::number($wanted, 'trial_end');

        return [
            'interval' => $interval['interval'],
            'intervalCount' => $interval['interval_count'],
            'isProrated' => false,
            'dueNext' => ['subtotal' => $money($subtotal), 'total' => $money(max(0, $subtotal - $off) + $onTop), 'discount' => $money($off), 'taxInclusive' => $money($inside), 'taxExclusive' => $money($onTop), 'billingCycleAnchor' => null],
            'trial' => $days === 0 && $end === 0 ? null : ['trialEnd' => $end > 0 ? $end : $session->created + $days * 86400, 'trialPeriodDays' => $days > 0 ? $days : (int) ceil(($end - $session->created) / 86400)],
        ];
    }

    /** @return array{int, int} What comes on top of the price, and what the price has inside. */
    private static function taxes(mixed $taxes): array
    {
        $sums = [0, 0];
        foreach (is_array($taxes) ? $taxes : [] as $tax) {
            $rate = is_array($tax) ? $tax['rate'] ?? null : null;
            $sums[$rate instanceof Record && $rate->is('inclusive') ? 1 : 0] += Html::number($tax, 'amount');
        }

        return $sums;
    }

    /**
     * @param  callable(int): array<string, mixed>  $money
     * @return list<array<string, mixed>>|null
     */
    private function shownTaxes(mixed $taxes, callable $money): ?array
    {
        $shown = [];
        foreach (is_array($taxes) ? $taxes : [] as $tax) {
            $rate = is_array($tax) ? $tax['rate'] ?? null : null;
            if ($rate instanceof Record) {
                $shown[] = $money(Html::number($tax, 'amount')) + ['inclusive' => $rate->is('inclusive'), 'displayName' => $rate->text('display_name') ?? '', 'percentage' => $rate->values['percentage'] ?? null];
            }
        }

        return $shown === [] ? null : $shown;
    }
}
