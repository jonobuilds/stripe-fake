<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\CardDecline;
use JonoBuilds\StripeFake\ChargeLimits;
use JonoBuilds\StripeFake\Checkout;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\PaymentMethod;
use JonoBuilds\StripeFake\PaymentTypes;
use JonoBuilds\StripeFake\Price;
use JonoBuilds\StripeFake\Product;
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
    /** What the fields are called that a customer has to fill in. */
    private const LABELS = [
        'email' => 'Email', 'phone' => 'Phone', 'name' => 'Name', 'country' => 'Country', 'line1' => 'Address', 'individual_name' => 'Full name', 'business_name' => 'Business name', 'value' => 'Tax ID',
    ];

    public function __construct(private Library $library, private Checkout $checkout) {}

    /** @param  array<array-key, mixed>  $form */
    public function answer(Record $session, string $method, array $form): Answer
    {
        $locale = $session->text('locale');
        Words::speak($locale === 'pt' ? 'pt-BR' : $locale); // Checkout shows Brazilian Portuguese for both.
        $isInFrame = str_starts_with($session->text('ui_mode') ?? '', 'embedded');
        if (! $isInFrame && ! str_starts_with($session->text('ui_mode') ?? '', 'hosted')) {
            return Html::say('This session has no page', Words::in('Its ui_mode is {mode}, so your own page shows it, with the elements of Stripe.js.', ['mode' => $session->text('ui_mode') ?? '']), status: 404);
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
        $this->checkout->see($session->id);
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
        [$do, $which] = explode(':', Html::text($form, 'do').':');
        switch ($do) {
            case 'quantity':
                $this->changeQuantities($session, $form);

                return $this->show($session, $form);
            case 'add':
                $this->checkout->takeOptional($session->id, $which);

                return $this->show($session, $form);
            case 'drop':
                $this->checkout->changeQuantity($session->id, $this->checkout->optionalLines($session->id)[$which] ?? '', 0);

                return $this->show($session, $form);
            case 'currency':
                $this->checkout->chooseCurrency($session->id, Html::text($form, 'currency'));

                return $this->show($session, $form);
            case 'tax':
                if (! $this->checkout->locate($session->id, $this->details($session, $form))) {
                    throw new Refused('Choose a country first, and type the postcode where the country has one.');
                }

                return $this->show($session, $form);
            case 'forget':
                $this->checkout->removeSavedCard($session->id, $which);

                return $this->show($session, $form);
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
                $this->ensureFilledIn($session, $form);
                $method = $this->chosen($session, $form);
                $code = TestCards::isKnown($method) ? TestCards::refusal($method, $this->checkout->takesMoney($session->id)) : null;

                return $code === null ? $this->complete($session, Html::text($form, 'method'), $form) : $this->decline($session, Html::text($form, 'method'), $code, $form);
            case 'refuse':
                $this->chosen($session, $form);

                return $this->refuse($session, Html::text($form, 'method'), $form);
            default:
                return $this->pay($session, $form);
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function chooseAmount(Record $session, array $form): void
    {
        $typed = Words::typed(Html::text($form, 'amount'));
        if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $typed) !== 1) {
            throw new Refused('Type an amount, such as 25.00.');
        }
        $this->checkout->chooseAmount($session->id, (int) round((float) $typed * 10 ** ChargeLimits::places($session->text('currency') ?? '')));
    }

    /**
     * Those that the customer typed. A line that they leave alone stays.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function changeQuantities(Record $session, array $form): void
    {
        foreach ($this->lines($session) as $line) {
            $typed = Html::text($form, "quantity.{$line->id}");
            if ($typed === '' || $typed === (string) $line->number('quantity')) {
                continue;
            }
            if (preg_match('/^\d{1,9}$/', $typed) !== 1) {
                throw new Refused('Type a quantity, such as 2.');
            }
            $this->checkout->changeQuantity($session->id, $line->id, (int) $typed);
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function pay(Record $session, array $form): Answer
    {
        $this->changeQuantities($session, $form);
        if ($this->checkout->basketOf($session->id)->custom() !== null && Html::text($form, 'amount') !== '') {
            $this->chooseAmount($session, $form); // Whoever types an amount and pays at once.
        }
        $this->ensureFilledIn($session, $form);
        if (! $this->checkout->asksForCard($session->id)) {
            return $this->complete($session, null, $form);
        }
        $way = Html::text($form, 'way');
        $method = match (true) {
            $way === '' || $way === PaymentTypes::CARD => CardForm::read($form),
            PaymentTypes::isDebit($way) => array_key_exists(Html::text($form, "account.{$way}"), self::accounts($session, $way)) ? Html::text($form, "account.{$way}") : TestBankAccounts::SUCCESS[$way],
            default => $way,
        };
        $card = $this->checkout->testCardOf($session->id, $method);
        $takesMoney = $this->checkout->takesMoney($session->id);
        $planned = TestCards::isKnown($card) ? TestCards::onPage($card, $takesMoney) : null;
        if ($planned?->outcome === Outcome::Declines) {
            return $this->decline($session, $method, $planned->code ?? 'generic_decline', $form);
        }
        if (CardForm::needsApproval($card, $takesMoney) || $this->checkout->wantsAnswer($session->id, $card)) {
            return CardForm::approve($card, $takesMoney ? Words::in('To pay: {amount}', ['amount' => $this->total($session)]) : Words::in('To save it for later payments.'), Html::hidden(['method' => $method] + array_diff_key($form, ['do' => 1, 'number' => 1, 'cvc' => 1])), $takesMoney);
        }

        return $this->complete($session, $method, $form);
    }

    /**
     * The card or other way to pay that the customer chose before their bank asked them.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function chosen(Record $session, array $form): string
    {
        $method = $this->checkout->testCardOf($session->id, Html::text($form, 'method'));

        return TestCards::isKnown($method) || RedirectMethods::isKnown($method) || TestBankAccounts::isNamed($method) ? $method : throw new Refused('Choose how to pay first.');
    }

    /** @param  array<array-key, mixed>  $form */
    private function decline(Record $session, string $method, string $code, array $form): Answer
    {
        if ($this->checkout->takesMoney($session->id)) {
            $this->checkout->decline($session->id, $code, $this->details($session, $form));
        } else {
            $this->checkout->failToSave($session->id, $method, $code, $this->details($session, $form));
        }

        return $this->show($session, $form, Words::language() === 'en' ? CardDecline::onPage($code) : CardDecline::error($code)['message']);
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
        } else {
            $this->checkout->failToSave($session->id, $method, null, $this->details($session, $form));
        }

        return $this->show($session, $form, TestCards::isKnown($this->checkout->testCardOf($session->id, $method))
            ? 'We are unable to authenticate your payment method. Please choose a different payment method and try again.'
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

        Words::speak($session->text('locale'));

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
        foreach ($this->names($session) as $name => [$what, $isRequired]) {
            if ($isRequired) {
                $needed[$name] = $what;
            }
        }
        if ($this->requiresTaxId($session, $form)) {
            $needed['tax_id.value'] = 'your tax ID';
        }
        foreach ($session->map('custom_fields') as $field) {
            if (is_array($field) && ($field['optional'] ?? false) !== true) {
                $needed['fields.'.Html::text($field, 'key')] = Html::text($field, 'label.custom');
            }
        }
        foreach ($needed as $path => $what) {
            if (Html::text($form, $path) === '') {
                throw new Refused(Words::language() === 'en' ? "Fill in {$what}." : Words::in('Fill in this field: {name}', ['name' => Words::in(self::LABELS[preg_replace('/^.*\./', '', $path)] ?? $what)]));
            }
        }
        $email = Html::text($form, 'email');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new Refused('This is no email address.');
        }
        TaxIdForm::read(Html::text($form, 'tax_id.type'), Html::text($form, 'tax_id.value'));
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
                throw new Refused(Words::in('The answer to “{name}” does not fit.', ['name' => Html::text($field, 'label.custom')]));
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
        foreach (array_keys($this->names($session)) as $name) {
            if (Html::text($form, $name) !== '') {
                $details[$name] = Html::text($form, $name);
            }
        }
        $taxId = $this->asksForTaxId($session) ? TaxIdForm::read(Html::text($form, 'tax_id.type'), Html::text($form, 'tax_id.value')) : null;
        if ($taxId !== null) {
            $details['tax_id'] = $taxId;
        }
        $name = $details['business_name'] ?? $details['individual_name'] ?? null;
        if ($name !== null) {
            $details['name'] = $name;
        }
        $expiry = CardForm::expiry($form);
        if ($expiry !== null) {
            $details['expiry'] = $expiry;
        }
        if (Html::text($form, 'save') !== '' && $this->maySave($session)) {
            $details['save'] = true;
        }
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
        $back = $cancel !== null && Html::opens($cancel) ? '<p><a href="'.Html::e($cancel).'">'.Html::e(Words::in('Back')).'</a></p>' : '';
        $names = array_map(fn (Record $line): string => $line->text('description') ?? '', $this->lines($session));
        $mode = $session->text('mode');
        $title = match (true) {
            $mode === 'setup' => Words::in('Save a payment method'),
            $mode === 'subscription' => Words::in('Subscribe to {name}', ['name' => implode(Words::language() === 'en' ? ' and ' : ', ', $names)]),
            count($names) === 1 => $names[0],
            default => Words::in('Your order'),
        };

        return Html::page($title, "<form method=\"post\" action=\"/c/pay/{$session->id}\"><button class=\"first\" name=\"do\" value=\"pay\" tabindex=\"-1\" aria-hidden=\"true\">Pay</button>"
            ."<div class=\"two\"><section>{$back}<h1>".Html::e($title).'</h1>'.($mode === 'setup' ? '<p>'.Html::e(Words::in('No money is taken now.')).'</p>' : $this->order($session, $form)).'</section>'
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
            $written .= '<div class="inline">'.Html::field(Words::in('Choose what to pay').' ('.strtoupper($currency).')', 'amount', $chosen !== '' ? $chosen : ($total > 0 ? number_format($total / 10 ** $places, $places, '.', '') : ''), ['inputmode' => 'decimal'])
                .'<button name="do" value="amount" formnovalidate>'.Html::e(Words::in('Update')).'</button></div>';
        }
        $written .= '<ul class="rows">';
        foreach ($this->lines($session) as $line) {
            $price = $line->values['price'] ?? null;
            $recurring = $price instanceof Price ? $price->recurring : null;
            $count = $line->number('quantity');
            $rules = $line->map('adjustable_quantity');
            $written .= '<li class="row"><span>'.Html::e($line->text('description') ?? '').($count > 1 ? ' <span class="soft">× '.$count.'</span>' : '')
                .($recurring === null ? '' : '<br><span class="soft">'.Html::e($this->plan($price, $count)).'</span>').'</span><span>'.Html::e(Html::money($line->number('amount_subtotal'), $currency)).'</span></li>';
            if ($rules !== []) {
                $written .= '<li>'.Html::field(Words::language() === 'en' ? 'Quantity of '.($line->text('description') ?? '') : Words::in('Quantity').': '.($line->text('description') ?? ''), "quantity[{$line->id}]", (string) $count, ['type' => 'number', 'min' => Html::number($rules, 'minimum'), 'max' => isset($rules['maximum']) ? Html::number($rules, 'maximum') : 99], false).'</li>';
                $isAdjustable = true;
            }
        }
        $written .= '</ul>'.(isset($isAdjustable) ? '<p><button name="do" value="quantity" formnovalidate>'.Html::e(Words::language() === 'en' ? 'Update quantities' : Words::in('Update')).'</button></p>' : '').$this->optional($session).$this->currencies($session).'<dl>'.Html::row('Subtotal', Html::money($basket->subtotal(), $currency));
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
            $written .= '<p class="soft">'.Html::e(Words::in('Tax is added from your address.')).'</p>';
        }

        return $written.($session->is('allow_promotion_codes')
            ? '<div class="inline">'.Html::field('Promotion code', 'code', Html::text($form, 'code'), ['autocomplete' => 'off'], false).'<button name="do" value="code" formnovalidate>'.Html::e(Words::in('Apply')).'</button></div>'
            : '');
    }

    /** What the session offers on the side. */
    private function optional(Record $session): string
    {
        $written = '';
        $added = $this->checkout->optionalLines($session->id);
        foreach ($session->map('optional_items') as $item) {
            $price = $this->library->find('price', Html::text($item, 'price'), $session->account);
            if ($price instanceof Price) {
                $product = $this->library->find('product', $price->product, $session->account);
                $name = Html::e($product instanceof Product ? $product->name : '');
                $here = $price->in($session->text('currency') ?? '') ?? $price;
                $written .= '<li class="row"><span>'.$name.'<br><span class="soft">'.Html::e(trim(Html::money($here->total(max(1, Html::number($item, 'quantity'))), $here->currency).' '.Html::interval($here->recurring))).'</span></span><span><button name="do" value="'
                    .(isset($added[$price->id]) ? 'drop' : 'add').':'.Html::e($price->id).'" formnovalidate>'.Html::e(Words::in(isset($added[$price->id]) ? 'Remove' : 'Add'))." {$name}</button></span></li>";
            }
        }

        return $written === '' ? '' : '<h2>'.Html::e(Words::in('Add to your order'))."</h2><ul class=\"rows\">{$written}</ul>";
    }

    private function currencies(Record $session): string
    {
        $currencies = $this->checkout->currencies($session->id);
        if (count($currencies) < 2) {
            return '';
        }
        $written = '';
        foreach ($currencies as $currency) {
            $written .= '<label class="choice"><input type="radio" name="currency" data-send="currency" value="'.$currency.'"'.($currency === $session->text('currency') ? ' checked' : '').'><span>'.strtoupper($currency).'</span><span>'.Html::e(Html::money($this->checkout->basketOf($session->id)->soldIn($currency)->total(), $currency)).'</span></label>';
        }

        return '<fieldset><legend>'.Html::e(Words::in('Currency'))."</legend>{$written}<button name=\"do\" value=\"currency\" formnovalidate>".Html::e(Words::in('Pay in this currency')).'</button></fieldset>';
    }

    private function trial(Record $session): ?string
    {
        $wanted = $this->checkout->subscriptionDataOf($session->id);
        $days = Html::number($wanted, 'trial_period_days');
        $end = Html::number($wanted, 'trial_end');

        return match (true) {
            $days > 0 => $days === 1 ? Words::in('The first day is free.') : Words::in('The first {count} days are free.', ['count' => $days]),
            $end > 0 => Words::in('Free until {date}', ['date' => Html::date($end)]).(Words::language() === 'en' ? '.' : ''),
            default => null,
        };
    }

    /** Such as "£10.00 per month". */
    private function plan(Price $price, int $count): string
    {
        if ($price->isMetered()) {
            return (Words::language() === 'en' ? 'Billed ' : '').Html::interval($price->recurring).', '.Words::in('by usage');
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
        foreach ($this->names($session) as $name => [$what, $isRequired]) {
            $written .= Html::field(ucfirst($what), $name, Html::text($form, $name), [], $isRequired);
        }
        if ($this->asksForTaxId($session)) {
            $written .= TaxIdForm::fields(Html::text($form, 'tax_id.type'), Html::text($form, 'tax_id.value'), $this->requiresTaxId($session, $form));
        }
        if ($this->asksForShipping($session)) {
            $written .= '<h2>'.Html::e(Words::in('Delivery')).'</h2>'.Html::field('Name', 'shipping[name]', Html::text($form, 'shipping.name'), ['autocomplete' => 'name'])
                .Html::address('shipping[address]', Tree::map($form, 'shipping.address'), Tree::words($session->map('shipping_address_collection'), 'allowed_countries')).$this->message($session, 'shipping_address');
        }
        $written .= $this->shipping($session);
        foreach ($session->map('custom_fields') as $field) {
            $written .= $this->customField($field, $form);
        }
        if ($this->checkout->asksForCard($session->id)) {
            $written .= '<h2>'.Html::e(Words::in('Payment')).'</h2>'.$this->ways($session, $form);
        }
        if ($this->asksForAddress($session)) {
            $written .= '<h2>'.Html::e(Words::in('Billing address')).'</h2>'.Html::address('address', Tree::map($form, 'address'));
        } elseif ($this->checkout->asksForCard($session->id)) {
            $written .= Html::shortAddress(Html::text($form, 'address.country'), Html::text($form, 'address.postal_code'));
        }
        if ($this->checkout->needsPlace($session->id)) {
            $written .= '<p><button name="do" value="tax" formnovalidate>'.Html::e(Words::in('Show the tax')).'</button></p>';
        }
        foreach (['save' => [$this->maySave($session), 'Save this card for my next payment here', ''], 'terms' => [$this->asksForTerms($session), 'I agree to the terms of service', ' required'], 'promotions' => [Html::text($session->map('consent_collection'), 'promotions') === 'auto', 'Send me news and offers', '']] as $name => [$isAsked, $text, $required]) {
            $written .= $isAsked ? "<label class=\"choice\"><input type=\"checkbox\" name=\"{$name}\" value=\"yes\"".(Html::text($form, $name) === '' ? '' : ' checked')."{$required}><span>".Html::e(Words::in($text)).'</span></label>' : '';
        }

        return $written.$this->message($session, 'terms_of_service_acceptance').'<button class="main wide" name="do" value="pay">'.Html::e($this->verb($session)).'</button>'.$this->message($session, 'submit').$this->message($session, 'after_submit');
    }

    private function verb(Record $session): string
    {
        $total = $this->checkout->basketOf($session->id)->total() === 0 ? '' : $this->total($session); // Not chosen yet.
        $of = fn (string $text): string => Words::in($text, ['amount' => $total]);

        return trim(match (true) {
            $session->text('mode') === 'setup' => Words::in('Save'),
            $session->text('mode') === 'subscription' => $this->checkout->takesMoney($session->id) ? $of('Subscribe and pay {amount}') : Words::in('Start'),
            ! $this->checkout->takesMoney($session->id) => Words::in('Complete order'),
            default => $of(['book' => 'Book for {amount}', 'donate' => 'Donate {amount}'][$session->text('submit_type') ?? ''] ?? 'Pay {amount}'),
        });
    }

    /** @param  array<array-key, mixed>  $form */
    private function ways(Record $session, array $form): string
    {
        $ways = $this->checkout->waysToPay($session->id);
        if ($ways === []) {
            return '<p class="problem">'.Html::in('stripe-fake can complete this page with none of the payment methods that the session names.').'</p>';
        }
        $saved = $this->checkout->savedCards($session->id);
        $all = [...array_map(fn (PaymentMethod $card): string => $card->id, $saved), ...$ways];
        $chosen = in_array(Html::text($form, 'way'), $all, true) ? Html::text($form, 'way') : $all[0];
        $written = '<fieldset><legend>'.Html::e(Words::in('How to pay')).'</legend>';
        foreach ($saved as $card) {
            [$brand, $last4] = TestCards::details($card->testCard);
            $name = Words::in('{name} ending in {digits}', ['name' => ucfirst($brand), 'digits' => $last4]);
            $written .= '<label class="choice"><input type="radio" name="way" value="'.$card->id.'"'.($card->id === $chosen ? ' checked' : '').'><span>'.Html::e($name).'</span></label>'
                .(Html::text($session->map('saved_payment_method_options'), 'payment_method_remove') === 'enabled' ? '<p><button name="do" value="forget:'.$card->id.'" formnovalidate>'.Html::e(Words::in('Remove').' '.$name).'</button></p>' : '');
        }
        $accounts = '';
        foreach ($ways as $way) {
            $written .= '<label class="choice"><input type="radio" name="way" value="'.$way.'"'.($way === $chosen ? ' checked' : '').'><span>'.Html::e(CardForm::nameOf($way)).(PaymentTypes::isDebit($way) ? ' <span class="soft">('.Html::in('Its money comes later').')</span>' : '').'</span></label>';
            if (PaymentTypes::isDebit($way)) {
                $accounts .= Html::select(Words::in('Test account for {name}', ['name' => CardForm::nameOf($way)]), "account[{$way}]", self::accounts($session, $way), Html::text($form, "account.{$way}") ?: TestBankAccounts::SUCCESS[$way]);
            }
        }

        return "{$written}</fieldset>".($accounts === '' ? '' : "<div class=\"only for-debit\">{$accounts}</div>").(in_array(PaymentTypes::CARD, $ways, true) ? '<div class="only for-card">'.Html::card($form).Html::field('Name on the card', 'name', Html::text($form, 'name'), ['autocomplete' => 'cc-name', 'data-late' => 1]).'</div>' : '');
    }

    /** @return array<string, string> The test accounts to choose from. Stripe does not say how a subscription begins while it waits for microdeposits. */
    private static function accounts(Record $session, string $way): array
    {
        return Words::each(TestBankAccounts::choices($way) + ($way === PaymentTypes::BANK_ACCOUNT && $session->text('mode') !== 'subscription' ? ['pm_usBankAccount_failMicrodeposits' => 'Waits until the customer verifies it with microdeposits'] : []));
    }

    private function shipping(Record $session): string
    {
        $options = $session->map('shipping_options');
        if ($options === []) {
            return '';
        }
        $chosen = Html::text($session->map('shipping_cost'), 'shipping_rate');
        $written = '<fieldset><legend>'.Html::e(Words::in('Delivery option')).'</legend>';
        foreach ($options as $option) {
            $rate = $this->library->onAnyAccount('shipping_rate', Html::text($option, 'shipping_rate'));
            $written .= '<label class="choice"><input type="radio" name="rate" data-send="shipping" value="'.Html::e($rate->id ?? '').'"'.($rate?->id === $chosen ? ' checked' : '').'><span>'.Html::e($rate?->text('display_name') ?? '').'</span><span>'
                .Html::e(Html::money(Html::number($option, 'shipping_amount'), $session->text('currency') ?? '')).'</span></label>';
        }

        return $written.(count($options) > 1 ? '<button name="do" value="shipping" formnovalidate>'.Html::e(Words::language() === 'en' ? 'Update the total' : Words::in('Update')).'</button>' : '').'</fieldset>';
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

            return self::named(Html::text($field, 'label.custom'), Html::select('{label}', "fields[{$key}]", array_filter($options, is_string(...)), $value, $isRequired));
        }

        return self::named(Html::text($field, 'label.custom'), Html::field('{label}', "fields[{$key}]", $value, array_filter([
            'inputmode' => $type === 'numeric' ? 'numeric' : '', 'minlength' => Html::text($field, "{$type}.minimum_length"), 'maxlength' => Html::text($field, "{$type}.maximum_length"),
        ], fn (string $one): bool => $one !== ''), $isRequired));
    }

    /** A field with the name that the application gave it, which no page translates. */
    private static function named(string $label, string $field): string
    {
        return str_replace('{label}</label>', Html::e($label).'</label>', str_replace('{label} <span', Html::e($label).' <span', $field));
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
        return $session->text('billing_address_collection') === 'required' || ($this->checkout->needsPlace($session->id) && ! $this->asksForShipping($session));
    }

    /** @return array<string, array{string, bool}> The names that the page asks for, what they are called and whether they are required. */
    private function names(Record $session): array
    {
        $names = [];
        foreach (['individual' => 'your full name', 'business' => 'your business name'] as $kind => $what) {
            $asks = Tree::map($session->map('name_collection'), $kind);
            if (($asks['enabled'] ?? false) === true) {
                $names["{$kind}_name"] = [$what, ($asks['optional'] ?? false) !== true];
            }
        }

        return $names === [] && $this->asksForTaxId($session) ? ['business_name' => ['your business name', false]] : $names;
    }

    private function asksForTaxId(Record $session): bool
    {
        return Html::text($session->map('tax_id_collection'), 'enabled') === '1';
    }

    /**
     * With "if_supported", the customer has to give one where Stripe collects them in their country.
     *
     * @link https://docs.stripe.com/tax/checkout/tax-ids#requiring-tax-ids
     *
     * @param  array<array-key, mixed>  $form
     */
    private function requiresTaxId(Record $session, array $form): bool
    {
        if (Html::text($session->map('tax_id_collection'), 'required') !== 'if_supported') {
            return false;
        }
        $country = strtolower(Html::text($form, 'address.country') ?: Html::text($form, 'shipping.address.country'));

        return $country !== '' && TaxIdForm::isAskedIn($country);
    }

    private function maySave(Record $session): bool
    {
        return Html::text($session->map('saved_payment_method_options'), 'payment_method_save') === 'enabled' && $this->checkout->asksForCard($session->id);
    }

    private function asksForTerms(Record $session): bool
    {
        return Html::text($session->map('consent_collection'), 'terms_of_service') === 'required';
    }
}
