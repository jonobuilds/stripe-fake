<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** Parameters as they are in an address. */
function inQuery(string $query): array
{
    parse_str($query, $given);

    return $given;
}

function sold(bool $recurs = false): array
{
    return ['line_items' => [['price' => stripe()->prices->create(['currency' => 'usd', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']] + ($recurs ? ['recurring' => ['interval' => 'month']] : []))->id, 'quantity' => 1]]];
}

/** What Stripe says about a Checkout Session, or null when it makes one. */
function saidOfSession(string $mode, string $query): ?string
{
    $given = array_replace_recursive(['mode' => $mode, 'success_url' => 'https://example.com'] + ($mode === 'setup' ? ['currency' => 'usd'] : sold($mode === 'subscription')), inQuery($query));
    if (($given['customer'] ?? null) === 'known') {
        $given['customer'] = customer();
    }

    return said(fn () => stripe()->checkout->sessions->create($given));
}

function saidOfLink(bool $recurs, string $query): ?string
{
    return said(fn () => stripe()->paymentLinks->create(array_replace_recursive(sold($recurs), inQuery($query))));
}

function said(Closure $call): ?string
{
    try {
        $call();
    } catch (InvalidRequestException $error) {
        return $error->getError()->message;
    }

    return null;
}

const FIELD = 'custom_fields[0][key]=a&custom_fields[0][label][type]=custom&custom_fields[0][label][custom]=A&';

// Everything here was checked in Stripe test mode on 2027-01-01.
it('refuses a Checkout Session whose settings do not fit together', function (string $mode, string $query, string $message, string $since = '') {
    onlySince($since);

    expect(saidOfSession($mode, $query))->toBe($message);
})->with([
    ['payment', 'submit_type=subscribe', 'You can not pass `submit_type: \'subscribe\'` in `payment` mode.', '2024-09-30'],
    ['subscription', 'submit_type=pay', 'You can not pass `submit_type: \'pay\'` in `subscription` mode.'],
    ['setup', 'submit_type=pay', 'You can not pass `submit_type` in `setup` mode.'],
    ['payment', 'payment_method_collection=always', 'You can only set `payment_method_collection` if there are recurring prices.'],
    ['payment', 'customer_update[name]=auto', '`customer_update` can only be used with `customer` or `customer_account`.'],
    ['payment', 'customer=known&tax_id_collection[enabled]=true', 'Tax ID collection requires updating business name on the customer. To enable tax ID collection for an existing customer, please set `customer_update[name]` to `auto`.'],
    ['payment', 'customer=known&customer_creation=always', 'You may only specify one of these parameters: customer, customer_creation.'],
    ['subscription', 'customer_creation=always', '`customer_creation` can only be used in `payment` mode.'],
    ['payment', 'return_url=https://example.com', 'The `return_url` parameter can only be used with `ui_mode: embedded_page`, `ui_mode: elements`, or `ui_mode: form`.'],
    ['payment', 'custom_text[shipping_address][message]=x', 'You must provide shipping address collection when using `custom_text[shipping_address]`'],
    ['payment', 'custom_text[terms_of_service_acceptance][message]=x', 'You must set consent_collection[terms_of_service] to required when using `custom_text[terms_of_service_acceptance]`'],
    ['payment', 'line_items[0][adjustable_quantity][enabled]=true&line_items[0][adjustable_quantity][minimum]=5', 'The `quantity` must be greater than or equal to `adjustable_quantity[minimum]`.'],
    ['payment', 'line_items[0][adjustable_quantity][enabled]=false&line_items[0][adjustable_quantity][maximum]=5', 'You cannot specify `adjustable_quantity[maximum]` when `adjustable_quantity[enabled]=false`.'],
    ['payment', FIELD.'custom_fields[0][type]=dropdown', 'You must specify `dropdown` when `type=dropdown`.'],
    ['payment', FIELD.'custom_fields[0][type]=text&custom_fields[0][text][minimum_length]=9&custom_fields[0][text][maximum_length]=2', '`minimum_length` cannot be longer than `maximum_length`.'],
    ['payment', 'invoice_creation[enabled]=true&invoice_creation[invoice_data][issuer][type]=account', 'Must provide `account` if you provide `type=account`', '2023-10-16'],
    ['payment', 'invoice_creation[enabled]=true&invoice_creation[invoice_data][rendering_options][template]=inrtem_x', 'No such invoice rendering template: \'inrtem_x\'', '2025-03-31'],
    ['payment', 'payment_method_options[acss_debit][mandate_options][transaction_type]=personal', 'You must provide `payment_schedule` when using `payment_method_options` to signify you want to create an acss_debit mandate.'],
]);

it('refuses what newer API versions have in a Checkout Session, when it does not fit', function (string $mode, string $query, string $message) {
    onlySince('2026-12-16');

    expect(saidOfSession($mode, $query))->toBe($message);
})->with([
    ['payment', 'ui_mode=elements&return_url=https://example.com', 'The following parameters are not supported with `ui_mode: elements`: success_url.'],
    ['payment', 'ui_mode=embedded_page&return_url=https://example.com', '`success_url` is not supported with `ui_mode: embedded_page`.'],
    ['payment', 'saved_payment_method_options[payment_method_save]=enabled', '`saved_payment_method_options` requires a customer. You can attach a customer and set this option together later via the update endpoint.'],
    ['payment', 'branding_settings[icon][type]=url', 'A URL must be supplied when creating an icon of type `url`.'],
    ['payment', 'branding_settings[icon][type]=url&branding_settings[icon][url]=https://example.com/a.gif', 'The icon URL path must end with `.png`, `.jpg`, `.jpeg`, `.jfif`, `.pjpeg`, `.pjp`, or `.svg`.'],
    ['payment', 'branding_settings[button_color]=red', 'The button_color has to be a hex code with 6 digits, such as #ababab.'],
    ['payment', 'branding_settings[font_family]=comic', 'Invalid branding_settings[font_family]: must be one of be_vietnam_pro, bitter, chakra_petch, default, hahmlet, inconsolata, inter, lato, lora, m_plus_1_code, montserrat, noto_sans, noto_sans_jp, noto_serif, nunito, open_sans, pridi, pt_sans, pt_serif, raleway, roboto, roboto_slab, source_sans_pro, titillium_web, ubuntu_mono, or zen_maru_gothic'],
    ['payment', 'allowed_payment_method_types[0]=bancontact', '`payment_method_types` must include at least one payment method supported by the default currency `usd`.'],
    ['payment', 'payment_method_options[pix][expires_after_seconds]=5', "This value must be greater than or equal to 60 (it currently is '5')."],
    ['subscription', 'payment_method_options[payto][mandate_options][amount]=100', 'The `payment_method_options[payto][mandate_options][amount]` must be greater than or equal to the total amount of the line items in subscription mode.', '2025-12-15'],
    ['payment', 'locale=hi-IN', 'Invalid locale: must be one of auto, ar, bg, cs, da, de, el, en, en-GB, es, es-419, et, fi, fil, fr, fr-CA, he, hr, hu, id, it, ja, ko, lt, lv, ms, mt, nb, nl, pl, pt, pt-BR, ro, ru, sk, sl, sv, th, tr, vi, zh, zh-HK, or zh-TW', '2026-10-28'],
    ['setup', 'allowed_payment_method_types[0]=sepa_debit', 'None of the types in allowed_payment_method_types is switched on in your Stripe account.', '2026-09-30'],
    ['payment', 'payment_method_options[us_bank_account][target_date]=2020-01-01', 'payment_method_options[us_bank_account][target_date] has to be between 3 and 15 days from now.'],
    ['payment', 'payment_method_options[bacs_debit][mandate_options][reference_prefix]=DDICA', 'payment_method_options[bacs_debit][mandate_options][reference_prefix] takes capitals, digits, spaces and / _ - & . only, and does not start with DDIC or STRIPE.'],
    ['payment', 'payment_method_options[sepa_debit][mandate_options][reference_prefix]=STRIPE', 'payment_method_options[sepa_debit][mandate_options][reference_prefix] takes capitals, digits, spaces and / _ - & . only, and does not start with STRIPE.'],
    ['subscription', 'subscription_data[invoice_settings][issuer][type]=account', 'Must provide `account` if you provide `type=account`'],
    ['subscription', 'subscription_data[invoice_settings][custom_fields][0][name]=x', 'Missing required param: subscription_data[invoice_settings][custom_fields][0][value].'],
]);

it('refuses a payment link whose settings do not fit together', function (bool $recurs, string $query, string $message, string $since = '') {
    onlySince($since);

    expect(saidOfLink($recurs, $query))->toBe($message);
})->with([
    [false, 'submit_type=subscribe', '`submit_type: \'subscribe\'` can only be used if the payment link contains recurring prices.', '2024-09-30'],
    [false, 'payment_method_collection=always', '`payment_method_collection` can only be used if the payment link contains recurring prices.'],
    [false, 'payment_method_types[0]=eps', 'Invalid currency options `usd`. The payment method `eps` only supports the following currencies: `eur`.'],
    [false, 'after_completion[type]=redirect', 'Missing required param: after_completion[redirect].'],
    [false, 'custom_text[shipping_address][message]=x', 'You must provide shipping address collection when using `custom_text[shipping_address]`'],
    [false, FIELD.'custom_fields[0][type]=dropdown', 'You must specify `dropdown` when `type=dropdown`.'],
    [false, 'invoice_creation[enabled]=true&invoice_creation[invoice_data][account_tax_ids][0]=txi_x', 'No such account_tax_ids: \'txi_x\''],
    [true, 'submit_type=pay', '`submit_type: \'pay\'` can only be used if the payment link does not contain any recurring prices.'],
    [true, 'customer_creation=always', '`customer_creation` can only be used if the payment link does not contain any recurring prices.'],
    [true, 'invoice_creation[enabled]=true', '`invoice_creation` can only be used if the payment link does not contain any recurring prices.'],
    [true, 'payment_intent_data[description]=x', '`payment_intent_data` can only be used if the payment link does not contain any recurring prices.', '2023-10-16'],
    [true, 'payment_method_types[0]=wechat_pay', 'The payment method `wechat_pay` cannot be used with a payment link when using a recurring price.'],
    [true, 'subscription_data[invoice_settings][issuer][type]=account', 'Must provide `account` if you provide `type=account`', '2023-10-16'],
]);

it('checks a payment link again when it changes', function () {
    onlySince('2024-09-30');
    $link = stripe()->paymentLinks->create(sold(recurs: true));

    expect(said(fn () => stripe()->paymentLinks->update($link->id, ['submit_type' => 'pay'])))->toContain('does not contain any recurring prices')
        ->and(said(fn () => stripe()->paymentLinks->update($link->id, ['after_completion' => ['type' => 'redirect']])))->toBe('Missing required param: after_completion[redirect].')
        ->and(stripe()->paymentLinks->update($link->id, ['active' => false])->active)->toBeFalse();
});

it('says on invoices what the Checkout Session said about them', function () {
    onlySince('2026-12-16');
    $taxId = stripe()->taxIds->create(['type' => 'gb_vat', 'value' => 'GB123456789'])->id;
    $settings = ['account_tax_ids' => [$taxId], 'custom_fields' => [['name' => 'Order', 'value' => '12']], 'description' => 'Thank you', 'footer' => 'See you soon'];
    $session = stripe()->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://example.com', 'subscription_data' => ['invoice_settings' => $settings]] + sold(recurs: true));
    $this->fake->checkout($session->id)->completes();

    $subscription = stripe()->subscriptions->retrieve(stripe()->checkout->sessions->retrieve($session->id)->subscription, ['expand' => ['latest_invoice']]);

    expect($subscription->invoice_settings->toArray())->toMatchArray($settings)
        ->and($subscription->latest_invoice->description)->toBe('Thank you')
        ->and($subscription->latest_invoice->footer)->toBe('See you soon')
        ->and($subscription->latest_invoice->account_tax_ids)->toBe([$taxId])
        ->and($subscription->latest_invoice->custom_fields[0]->value)->toBe('12');
});

it('lists nothing for some objects that do not exist, and refuses others', function () {
    expect(stripe()->disputes->all(['charge' => 'ch_unknown'])->data)->toBe([])
        ->and(stripe()->checkout->sessions->all(['payment_intent' => 'pi_unknown'])->data)->toBe([])
        ->and(said(fn () => stripe()->refunds->all(['charge' => 'ch_unknown'])))->toBe("No such charge: 'ch_unknown'");
});

it('keeps what a payment link says about invoices', function () {
    onlySince('2026-12-16');
    $link = stripe()->paymentLinks->create(['subscription_data' => ['invoice_settings' => ['footer' => 'See you soon']]] + sold(recurs: true));
    $this->fake->openPaymentLink($link->id)->completes();

    expect(stripe()->subscriptions->all()->data[0]->invoice_settings->footer)->toBe('See you soon');
});
