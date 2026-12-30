<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\CardDecline;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Checkout;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\PaymentTypes;
use JonoBuilds\StripeFake\Price;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\RedirectMethods;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\TestBankAccounts;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tree;

/**
 * The page of a Checkout Session.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/checkout/how-checkout-works
 */
final readonly class CheckoutScreen
{
    public function __construct(private Library $library, private Checkout $checkout) {}

    /** @param  array<array-key, mixed>  $form */
    public function answer(Record $session, string $method, array $form): Answer
    {
        $isInFrame = str_starts_with($session->text('ui_mode') ?? '', 'embedded');
        if (! $isInFrame && ! str_starts_with($session->text('ui_mode') ?? '', 'hosted')) {
            return Html::say('This session has no page', 'Its ui_mode is '.$session->text('ui_mode').', so your own page shows it, with the elements of Stripe.js.', status: 404);
        }
        $answer = $this->open($session, $method, $form);

        return $isInFrame ? Html::inFrame($answer) : $answer;
    }

    /** @param  array<array-key, mixed>  $form */
    private function open(Record $session, string $method, array $form): Answer
    {
        if ($session->text('status') === 'complete') {
            return Html::say('You have paid already', 'This Checkout page was completed.', $this->after($session), 'Go on');
        }
        if ($session->text('status') !== 'open') {
            return Html::say('This page has expired', 'Nobody paid in time.', $session->text('cancel_url'), 'Go back');
        }
        if ($method !== 'POST') {
            return $this->show($session, []);
        }
        try {
            return $this->act($session, $form);
        } catch (Refused|StripeFakeException|StripeError $problem) {
            return $this->show($session, $form, $problem->getMessage());
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function act(Record $session, array $form): Answer
    {
        switch (Html::text($form, 'do')) {
            case 'code':
                $this->checkout->enterPromotionCode($session->id, Html::text($form, 'code'));

                return $this->show($session, $form);
            case 'shipping':
                $this->checkout->chooseShipping($session->id, Html::text($form, 'rate'));

                return $this->show($session, $form);
            case 'amount':
                $this->chooseAmount($session, $form);

                return $this->show($session, $form);
            case 'approve':
                return $this->complete($session, Html::text($form, 'method'), $form);
            case 'refuse':
                return $this->refuse($session, Html::text($form, 'method'), $form);
            default:
                return $this->pay($session, $form);
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function chooseAmount(Record $session, array $form): void
    {
        $typed = str_replace(',', '', Html::text($form, 'amount'));
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $typed) !== 1) {
            throw new Refused('Type an amount, such as 25.00.');
        }
        $this->checkout->chooseAmount($session->id, (int) round((float) $typed * 10 ** ChargeLimits::places($session->text('currency') ?? '')));
    }

    /** @param  array<array-key, mixed>  $form */
    private function pay(Record $session, array $form): Answer
    {
        if ($this->checkout->basketOf($session->id)->custom() !== null && Html::text($form, 'amount') !== '') {
            $this->chooseAmount($session, $form); // Whoever types an amount and pays at once.
        }
        $this->ensureFilledIn($session, $form);
        if (! $this->checkout->asksForCard($session->id)) {
            return $this->complete($session, null, $form);
        }
        $way = Html::text($form, 'way');
        $method = $way === '' || $way === PaymentTypes::CARD ? CardForm::read($form) : TestBankAccounts::SUCCESS[$way] ?? $way;
        $takesMoney = $this->checkout->takesMoney($session->id);
        $planned = TestCards::isKnown($method) ? TestCards::onPage($method, $takesMoney) : null;
        if ($planned?->outcome === Outcome::Declines) {
            $code = $planned->code ?? 'generic_decline';
            if ($takesMoney) {
                $this->checkout->decline($session->id, $code, $this->details($session, $form));
            }

            return $this->show($session, $form, CardDecline::error($code)['message']);
        }
        if (CardForm::needsApproval($method, $takesMoney)) {
            return CardForm::approve($method, $takesMoney ? 'To pay: '.$this->total($session) : 'To save it for later payments.', Html::hidden(['method' => $method] + array_diff_key($form, ['do' => 1, 'number' => 1, 'expiry' => 1, 'cvc' => 1])), $takesMoney);
        }

        return $this->complete($session, $method, $form);
    }

    /** @param  array<array-key, mixed>  $form */
    private function complete(Record $session, ?string $method, array $form): Answer
    {
        $this->checkout->complete($session->id, $method, $this->details($session, $form));
        if (str_starts_with($session->text('ui_mode') ?? '', 'embedded')) {
            $isLeaving = $session->text('redirect_on_completion') === 'always' || ($session->text('redirect_on_completion') === 'if_required' && RedirectMethods::isKnown($method ?? ''));

            return Html::done($isLeaving ? CheckoutElements::returnUrl($session) : null);
        }

        return Html::go($this->after($session));
    }

    /** @param  array<array-key, mixed>  $form */
    private function refuse(Record $session, string $method, array $form): Answer
    {
        if ($this->checkout->takesMoney($session->id)) {
            $this->checkout->refuse($session->id, $method, $this->details($session, $form));
        }

        return $this->show($session, $form, TestCards::isKnown($method)
            ? 'We could not authenticate your card. Try again, or use another one.'
            : 'You did not approve the payment. Try again, or choose another way to pay.');
    }

    /** Where the customer goes once they have paid. */
    private function after(Record $session): string
    {
        $link = $session->text('payment_link');
        $address = $link === null
            ? $session->text('success_url') ?? ''
            : Html::text($this->library->onAnyAccount('payment_link', $link)?->map('after_completion'), 'redirect.url');

        return $address === '' ? "/c/pay/{$session->id}/thanks" : str_replace(['{CHECKOUT_SESSION_ID}', '%7BCHECKOUT_SESSION_ID%7D'], $session->id, $address);
    }

    /** What a payment link shows when it sends the customer nowhere. */
    public function thanks(Record $session): Answer
    {
        if ($session->text('status') !== 'complete') {
            return Html::go("/c/pay/{$session->id}");
        }
        $link = $this->library->onAnyAccount('payment_link', $session->text('payment_link') ?? '');
        $own = Html::text($link?->map('after_completion'), 'hosted_confirmation.custom_message');

        return Html::say('Thank you', $own !== '' ? $own : 'Your order is complete.');
    }

    /** @param  array<array-key, mixed>  $form */
    private function ensureFilledIn(Record $session, array $form): void
    {
        $needed = [
            ...($this->email($session) === null ? ['email' => 'your email address'] : []),
            ...($this->asksForPhone($session) ? ['phone' => 'your phone number'] : []),
            ...($this->asksForShipping($session) ? ['shipping.name' => 'the name for the delivery', 'shipping.address.country' => 'the country for the delivery', 'shipping.address.line1' => 'the address for the delivery'] : []),
            ...($this->asksForAddress($session) ? ['address.country' => 'the country of your billing address', 'address.line1' => 'your billing address'] : []),
        ];
        foreach ($session->map('custom_fields') as $field) {
            if (is_array($field) && ($field['optional'] ?? false) !== true) {
                $needed['fields.'.Html::text($field, 'key')] = Html::text($field, 'label.custom');
            }
        }
        foreach ($needed as $path => $what) {
            if (Html::text($form, $path) === '') {
                throw new Refused("Fill in {$what}.");
            }
        }
        $email = Html::text($form, 'email');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new Refused('This is no email address.');
        }
        if ($this->asksForTerms($session) && Html::text($form, 'terms') === '') {
            throw new Refused('Agree to the terms of service first.');
        }
        foreach ($session->map('custom_fields') as $field) {
            $answer = Html::text($form, 'fields.'.Html::text($field, 'key'));
            $type = Html::text($field, 'type');
            [$least, $most] = [Html::number($field, "{$type}.minimum_length"), Html::number($field, "{$type}.maximum_length")];
            $isWrong = match ($type) {
                'numeric' => ! ctype_digit($answer),
                'dropdown' => ! in_array($answer, array_column(Tree::map(is_array($field) ? $field : [], 'dropdown.options'), 'value'), true),
                default => false,
            };
            if ($answer !== '' && ($isWrong || mb_strlen($answer) < $least || ($most > 0 && mb_strlen($answer) > $most))) {
                throw new Refused('The answer to "'.Html::text($field, 'label.custom').'" does not fit.');
            }
        }
    }

    /**
     * What completes() takes from a test.
     *
     * @param  array<array-key, mixed>  $form
     * @return array<string, mixed>
     */
    private function details(Record $session, array $form): array
    {
        $filled = fn (string $path): array => array_filter(Tree::map($form, $path), fn (mixed $line): bool => is_string($line) && trim($line) !== '');
        $details = array_filter(['email' => $this->email($session) ?? Html::text($form, 'email'), 'name' => Html::text($form, 'name'), 'phone' => Html::text($form, 'phone')], fn (string $value): bool => $value !== '');
        if ($filled('address') !== []) {
            $details['address'] = $filled('address');
        }
        if ($this->asksForShipping($session)) {
            $details['shipping'] = ['name' => Html::text($form, 'shipping.name'), 'address' => $filled('shipping.address')];
        }
        if ($filled('fields') !== []) {
            $details['custom_fields'] = $filled('fields');
        }
        if ($this->asksForTerms($session) || Html::text($session->map('consent_collection'), 'promotions') === 'auto') {
            $details['consent'] = [
                'promotions' => Html::text($session->map('consent_collection'), 'promotions') === 'auto' ? (Html::text($form, 'promotions') === '' ? 'opt_out' : 'opt_in') : null,
                'terms_of_service' => $this->asksForTerms($session) ? 'accepted' : null,
            ];
        }

        return $details;
    }

    /** @param  array<array-key, mixed>  $form */
    private function show(Record $session, array $form, ?string $problem = null): Answer
    {
        $cancel = $session->text('cancel_url');
        $back = $cancel !== null && Html::opens($cancel) ? '<p><a href="'.Html::e($cancel).'">Back</a></p>' : '';
        $names = array_map(fn (Record $line): string => $line->text('description') ?? '', $this->lines($session));
        $mode = $session->text('mode');
        $title = match (true) {
            $mode === 'setup' => 'Save a payment method',
            $mode === 'subscription' => 'Subscribe to '.implode(' and ', $names),
            count($names) === 1 => $names[0],
            default => 'Your order',
        };

        return Html::page($title, "<form method=\"post\" action=\"/c/pay/{$session->id}\"><button class=\"first\" name=\"do\" value=\"pay\" tabindex=\"-1\" aria-hidden=\"true\">Pay</button>"
            ."<div class=\"two\"><section>{$back}<h1>".Html::e($title).'</h1>'.($mode === 'setup' ? '<p>No money is taken now.</p>' : $this->order($session, $form)).'</section>'
            .'<section class="box">'.Html::problem($problem).$this->form($session, $form).'</section></div></form>');
    }

    /** @param  array<array-key, mixed>  $form */
    private function order(Record $session, array $form): string
    {
        $currency = $session->text('currency') ?? '';
        $basket = $this->checkout->basketOf($session->id);
        $custom = $this->checkout->basketOf($session->id)->custom();
        $written = '<p class="big">'.Html::e($this->total($session)).'</p>';
        if ($custom !== null) {
            $chosen = Html::text($form, 'amount');
            $total = $basket->subtotal();
            $places = ChargeLimits::places($currency);
            $written .= '<div class="inline">'.Html::field('Choose what to pay ('.strtoupper($currency).')', 'amount', $chosen !== '' ? $chosen : ($total > 0 ? number_format($total / 10 ** $places, $places, '.', '') : ''), ['inputmode' => 'decimal'])
                .'<button name="do" value="amount" formnovalidate>Update</button></div>';
        }
        $written .= '<ul class="rows">';
        foreach ($this->lines($session) as $line) {
            $price = $line->values['price'] ?? null;
            $recurring = $price instanceof Price ? $price->recurring : null;
            $count = $line->number('quantity');
            $written .= '<li class="row"><span>'.Html::e($line->text('description') ?? '').($count > 1 ? ' <span class="soft">× '.$count.'</span>' : '')
                .($recurring === null ? '' : '<br><span class="soft">'.Html::e($this->plan($price, $count)).'</span>').'</span><span>'.Html::e(Html::money($line->number('amount_subtotal'), $currency)).'</span></li>';
        }
        $written .= '</ul><dl>'.Html::row('Subtotal', Html::money($basket->subtotal(), $currency));
        $details = $basket->details();
        foreach (['amount_discount' => 'Discount', 'amount_shipping' => 'Delivery', 'amount_tax' => 'Tax'] as $name => $what) {
            $amount = Html::number($details, $name);
            if ($amount !== 0) {
                $written .= Html::row($what, Html::money($name === 'amount_discount' ? -$amount : $amount, $currency));
            }
        }
        $written .= Html::row('To pay now', $this->total($session), true).'</dl>';
        $trial = $this->trial($session);
        if ($trial !== null) {
            $written .= '<p class="soft">'.Html::e($trial).'</p>';
        }
        if (Html::text($session->map('automatic_tax'), 'status') === 'requires_location_inputs') {
            $written .= '<p class="soft">Tax is added from your address when you pay.</p>';
        }

        return $written.($session->is('allow_promotion_codes')
            ? '<div class="inline">'.Html::field('Promotion code', 'code', Html::text($form, 'code'), ['autocomplete' => 'off'], false).'<button name="do" value="code" formnovalidate>Apply</button></div>'
            : '');
    }

    private function trial(Record $session): ?string
    {
        $wanted = $this->checkout->subscriptionDataOf($session->id);
        $days = Html::number($wanted, 'trial_period_days');
        $end = Html::number($wanted, 'trial_end');

        return match (true) {
            $days > 0 => $days === 1 ? 'The first day is free.' : "The first {$days} days are free.",
            $end > 0 => 'Free until '.Html::date($end).'.',
            default => null,
        };
    }

    /** Such as "£10.00 per month". */
    private function plan(Price $price, int $count): string
    {
        if ($price->isMetered()) {
            return 'Billed '.Html::interval($price->recurring).', by usage';
        }

        return Html::money($price->total(max(1, $count)), $price->currency).' '.Html::interval($price->recurring);
    }

    /** @param  array<array-key, mixed>  $form */
    private function form(Record $session, array $form): string
    {
        $email = $this->email($session);
        $written = Html::field('Email', 'email', $email ?? Html::text($form, 'email'), ['type' => 'email', 'autocomplete' => 'email'] + ($email === null ? [] : ['readonly' => 'readonly']));
        if ($this->asksForPhone($session)) {
            $written .= Html::field('Phone', 'phone', Html::text($form, 'phone'), ['type' => 'tel', 'autocomplete' => 'tel']);
        }
        if ($this->asksForShipping($session)) {
            $written .= '<h2>Delivery</h2>'.Html::field('Name', 'shipping[name]', Html::text($form, 'shipping.name'), ['autocomplete' => 'name'])
                .Html::address('shipping[address]', Tree::map($form, 'shipping.address'), Tree::words($session->map('shipping_address_collection'), 'allowed_countries')).$this->message($session, 'shipping_address');
        }
        $written .= $this->shipping($session);
        foreach ($session->map('custom_fields') as $field) {
            $written .= $this->customField($field, $form);
        }
        if ($this->checkout->asksForCard($session->id)) {
            $written .= '<h2>Payment</h2>'.$this->ways($session, $form);
        }
        if ($this->asksForAddress($session)) {
            $written .= '<h2>Billing address</h2>'.Html::address('address', Tree::map($form, 'address'));
        } elseif ($this->checkout->asksForCard($session->id)) {
            $written .= Html::shortAddress(Html::text($form, 'address.country'), Html::text($form, 'address.postal_code'));
        }
        foreach (['terms' => [$this->asksForTerms($session), 'I agree to the terms of service', ' required'], 'promotions' => [Html::text($session->map('consent_collection'), 'promotions') === 'auto', 'Send me news and offers', '']] as $name => [$isAsked, $text, $required]) {
            $written .= $isAsked ? "<label class=\"choice\"><input type=\"checkbox\" name=\"{$name}\" value=\"yes\"".(Html::text($form, $name) === '' ? '' : ' checked')."{$required}><span>{$text}</span></label>" : '';
        }

        return $written.$this->message($session, 'terms_of_service_acceptance').'<button class="main wide" name="do" value="pay">'.Html::e($this->verb($session)).'</button>'.$this->message($session, 'submit').$this->message($session, 'after_submit');
    }

    private function verb(Record $session): string
    {
        $total = $this->checkout->basketOf($session->id)->total() === 0 ? '' : $this->total($session); // Not chosen yet.

        return trim(match (true) {
            $session->text('mode') === 'setup' => 'Save',
            $session->text('mode') === 'subscription' => $this->checkout->takesMoney($session->id) ? "Subscribe and pay {$total}" : 'Start',
            ! $this->checkout->takesMoney($session->id) => 'Complete order',
            default => ['book' => 'Book for ', 'donate' => 'Donate '][$session->text('submit_type') ?? ''] ?? 'Pay ',
        }.($session->text('mode') === 'payment' && $this->checkout->takesMoney($session->id) ? $total : ''));
    }

    /** @param  array<array-key, mixed>  $form */
    private function ways(Record $session, array $form): string
    {
        $ways = $this->checkout->waysToPay($session->id);
        if ($ways === []) {
            return '<p class="problem">stripe-fake can complete this page with none of the payment methods that the session names.</p>';
        }
        $chosen = in_array(Html::text($form, 'way'), $ways, true) ? Html::text($form, 'way') : $ways[0];
        $written = '<fieldset><legend>How to pay</legend>';
        foreach ($ways as $way) {
            $written .= '<label class="choice"><input type="radio" name="way" value="'.$way.'"'.($way === $chosen ? ' checked' : '').'><span>'.Html::e(CardForm::nameOf($way)).(PaymentTypes::isDebit($way) ? ' <span class="soft">(a test account, whose money comes later)</span>' : '').'</span></label>';
        }

        return "{$written}</fieldset>".(in_array(PaymentTypes::CARD, $ways, true) ? '<div class="only for-card">'.Html::card($form).Html::field('Name on the card', 'name', Html::text($form, 'name'), ['autocomplete' => 'cc-name', 'data-late' => 1]).'</div>' : '');
    }

    private function shipping(Record $session): string
    {
        $options = $session->map('shipping_options');
        if ($options === []) {
            return '';
        }
        $chosen = Html::text($session->map('shipping_cost'), 'shipping_rate');
        $written = '<fieldset><legend>Delivery option</legend>';
        foreach ($options as $option) {
            $rate = $this->library->onAnyAccount('shipping_rate', Html::text($option, 'shipping_rate'));
            $written .= '<label class="choice"><input type="radio" name="rate" data-send="shipping" value="'.Html::e($rate->id ?? '').'"'.($rate?->id === $chosen ? ' checked' : '').'><span>'.Html::e($rate?->text('display_name') ?? '').'</span><span>'
                .Html::e(Html::money(Html::number($option, 'shipping_amount'), $session->text('currency') ?? '')).'</span></label>';
        }

        return $written.(count($options) > 1 ? '<button name="do" value="shipping" formnovalidate>Update the total</button>' : '').'</fieldset>';
    }

    /** @param  array<array-key, mixed>  $form */
    private function customField(mixed $field, array $form): string
    {
        $key = Html::text($field, 'key');
        $type = Html::text($field, 'type');
        $value = Html::text($form, "fields.{$key}");
        $value = $value !== '' || $form !== [] ? $value : Html::text($field, "{$type}.default_value");
        $isRequired = ! is_array($field) || ($field['optional'] ?? false) !== true;
        if ($type === 'dropdown') {
            $options = array_column(Tree::map(is_array($field) ? $field : [], 'dropdown.options'), 'label', 'value');

            return Html::select(Html::text($field, 'label.custom'), "fields[{$key}]", array_filter($options, is_string(...)), $value, $isRequired);
        }

        return Html::field(Html::text($field, 'label.custom'), "fields[{$key}]", $value, array_filter([
            'inputmode' => $type === 'numeric' ? 'numeric' : '', 'minlength' => Html::text($field, "{$type}.minimum_length"), 'maxlength' => Html::text($field, "{$type}.maximum_length"),
        ], fn (string $one): bool => $one !== ''), $isRequired);
    }

    private function message(Record $session, string $name): string
    {
        $text = Html::text($session->map('custom_text'), "{$name}.message");

        return $text === '' ? '' : '<p class="soft">'.Html::e($text).'</p>';
    }

    private function total(Record $session): string
    {
        return Html::money($this->checkout->basketOf($session->id)->total(), $session->text('currency') ?? '');
    }

    /** @return list<Record> */
    private function lines(Record $session): array
    {
        return array_values(array_filter(Tree::map($session->map('line_items'), 'data'), fn (mixed $line): bool => $line instanceof Record));
    }

    /** What the page knows already, and the customer cannot change. */
    private function email(Record $session): ?string
    {
        $email = Html::text($session->map('customer_details'), 'email');

        return $email === '' ? null : $email;
    }

    private function asksForPhone(Record $session): bool
    {
        return Html::text($session->map('phone_number_collection'), 'enabled') === '1';
    }

    private function asksForShipping(Record $session): bool
    {
        return $session->map('shipping_address_collection') !== [];
    }

    private function asksForAddress(Record $session): bool
    {
        return $session->text('billing_address_collection') === 'required' || (Html::text($session->map('automatic_tax'), 'status') === 'requires_location_inputs' && ! $this->asksForShipping($session));
    }

    private function asksForTerms(Record $session): bool
    {
        return Html::text($session->map('consent_collection'), 'terms_of_service') === 'required';
    }
}
