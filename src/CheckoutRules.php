<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Which parameters of a Checkout Session or a payment link go together.
 *
 * Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/checkout/sessions/create
 */
final readonly class CheckoutRules
{
    private const PICTURES = ['jfif', 'jpeg', 'jpg', 'pjp', 'pjpeg', 'png', 'svg'];

    /** How many of something a customer can choose at most, when a request does not say. */
    private const USUAL_MOST = 99;

    private const MOST = 999_999;

    private const LOCALES = 'auto ar bg cs da de el en en-GB es es-419 et fi fil fr fr-CA he hr hu id it ja ko lt lv ms mt nb nl pl pt pt-BR ro ru sk sl sv th tr vi zh zh-HK zh-TW';

    /** What a payment link with a recurring price does not take. Checked in Stripe test mode on 2027-01-01. */
    private const PAID_ONCE = ['affirm', 'afterpay_clearpay', 'alipay', 'bizum', 'eps', 'mb_way', 'multibanco', 'oxxo', 'p24', 'pay_by_bank', 'scalapay', 'sunbit', 'wechat_pay', 'wero', 'zip'];

    /** @param  Closure(string): (bool|null)  $isRecurring  Whether a price recurs, or null when there is none with this ID. */
    public function __construct(private Library $library, private Accounts $accounts, private ?string $account, private Closure $isRecurring) {}

    /** @param  array<string, mixed>  $given */
    public function ensureSession(array $given, string $mode, ?string $currency, ?Customer $customer): void
    {
        $this->ensurePage($given, is_string($given['ui_mode'] ?? null) ? $given['ui_mode'] : 'hosted');
        $this->ensureMode($given, $mode);
        $this->ensureCustomer($given, $mode, $customer);
        $this->ensureBranding(Tree::map($given, 'branding_settings'));
        $this->ensureShared($given, $mode === 'subscription');
        if ($mode === 'payment') {
            self::ensureCanadianMandate(Tree::map($given, 'payment_method_options.acss_debit.mandate_options'));
        }
        foreach (Tree::map($given, 'payment_method_options') as $type => $options) {
            self::ensureDebit((string) $type, is_array($options) ? $options : [], $mode);
        }
        if (($given['locale'] ?? null) === 'hi-IN') { // The specification has it, but Stripe does not. Checked in Stripe test mode on 2027-01-01.
            throw StripeError::notOneOf('locale', explode(' ', self::LOCALES));
        }
        $allowed = array_filter(Tree::map($given, 'allowed_payment_method_types'), is_string(...));
        if ($currency !== null && $mode !== 'setup' && $allowed !== [] && array_filter($allowed, fn (string $type): bool => PaymentTypes::isTaken($type, $currency)) === []) {
            throw StripeError::refusedValue("`payment_method_types` must include at least one payment method supported by the default currency `{$currency}`.");
        }
        $wanted = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : null;
        if ($mode === 'setup' && $wanted !== null && $allowed !== [] && array_filter($allowed, fn (string $type): bool => PaymentTypes::isTaken($type, $wanted)) === []) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::allTypesSwitchedOff('allowed_payment_method_types');
        }
    }

    /** @param  array<string, mixed>  $given */
    public function ensureLink(array $given, bool $isPlan, string $currency): void
    {
        $recurs = 'can only be used if the payment link contains recurring prices.';
        if (! $isPlan && ($given['submit_type'] ?? null) === 'subscribe') {
            throw StripeError::refusedValue("`submit_type: 'subscribe'` {$recurs}");
        }
        if (! $isPlan && isset($given['payment_method_collection'])) {
            throw StripeError::refusedValue("`payment_method_collection` {$recurs}");
        }
        if ($isPlan) {
            self::ensureFitsPlan($given);
        }
        foreach (array_filter(Tree::map($given, 'payment_method_types'), is_string(...)) as $type) {
            $currencies = PaymentTypes::isTaken($type, $currency) ? null : PaymentTypes::currencies($type);
            if ($currencies !== null) {
                throw StripeError::refusedValue("Invalid currency options `{$currency}`. The payment method `{$type}` only supports the following currencies: ".implode(', ', array_map(fn (string $one): string => "`{$one}`", $currencies)).'.');
            }
            if ($isPlan && in_array($type, self::PAID_ONCE, true)) {
                throw StripeError::refusedValue("The payment method `{$type}` cannot be used with a payment link when using a recurring price.");
            }
        }
        $this->accounts->ensureIssuer(Tree::map($given, 'subscription_data.invoice_settings.issuer'), 'subscription_data[invoice_settings][issuer]');
        if (Tree::get($given, 'after_completion.type') === 'redirect' && ! Tree::has($given, 'after_completion.redirect')) {
            throw StripeError::missingParameter('after_completion[redirect]');
        }
        $sold = array_column(array_filter(Tree::map($given, 'line_items'), is_array(...)), 'price');
        foreach (array_filter(Tree::map($given, 'optional_items'), is_array(...)) as $place => $item) {
            if (is_string($item['price'] ?? null) && in_array($item['price'], $sold, true)) {
                throw StripeError::refusedValue("Price `{$item['price']}` cannot be included in both line items and optional items.", "optional_items[{$place}][price]");
            }
        }
        $this->ensureShared($given, $isPlan);
    }

    /**
     * What a link with a recurring price cannot have.
     *
     * @param  array<string, mixed>  $given
     */
    private static function ensureFitsPlan(array $given): void
    {
        $once = 'can only be used if the payment link does not contain any recurring prices.';
        foreach (['customer_creation', 'payment_intent_data', 'invoice_creation'] as $name) {
            if (isset($given[$name]) && $given[$name] !== []) {
                throw StripeError::refusedValue("`{$name}` {$once}");
            }
        }
        if (in_array($submit = $given['submit_type'] ?? null, ['book', 'donate', 'pay'], true)) {
            throw StripeError::refusedValue("`submit_type: '{$submit}'` {$once}");
        }
    }

    /**
     * Where the customer goes afterwards.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensurePage(array $given, string $page): void
    {
        $isEmbedded = str_starts_with($page, 'embedded');
        if (str_starts_with($page, 'hosted') && isset($given['return_url'])) {
            throw StripeError::refusedValue('The `return_url` parameter can only be used with `ui_mode: embedded_page`, `ui_mode: elements`, or `ui_mode: form`.');
        }
        if (! $isEmbedded && isset($given['redirect_on_completion'])) {
            throw StripeError::refusedValue('The `redirect_on_completion` parameter can only be used with `ui_mode: embedded_page`.');
        }
        foreach (str_starts_with($page, 'hosted') ? [] : ['success_url', 'cancel_url'] as $name) {
            if (isset($given[$name])) {
                throw $isEmbedded
                    ? StripeError::refusedValue("`{$name}` is not supported with `ui_mode: {$page}`.")
                    : StripeError::refusedValue("The following parameters are not supported with `ui_mode: {$page}`: {$name}.", $name);
            }
        }
        $stays = ($given['redirect_on_completion'] ?? null) === 'never';
        if ($isEmbedded && ! $stays && ! isset($given['return_url'])) {
            throw StripeError::refusedValue("Sessions with `ui_mode: {$page}` utilize redirects and require a `return_url`. Please specify `return_url` or disable redirects by passing `redirect_on_completion: never`.");
        }
        if ($isEmbedded && $stays && isset($given['return_url'])) {
            throw StripeError::refusedValue("You cannot pass a `return_url` when `ui_mode: {$page}` and `redirect_on_completion: never`. No `return_url` is required for these sessions.");
        }
    }

    /** @param  array<string, mixed>  $given */
    private function ensureMode(array $given, string $mode): void
    {
        $button = $given['submit_type'] ?? null;
        if ($button !== null && $mode === 'setup') {
            throw StripeError::refusedValue('You can not pass `submit_type` in `setup` mode.');
        }
        if (is_string($button) && $button !== 'auto' && ($button === 'subscribe') !== ($mode === 'subscription')) {
            throw StripeError::refusedValue("You can not pass `submit_type: '{$button}'` in `{$mode}` mode.");
        }
        if ($mode !== 'subscription' && isset($given['payment_method_collection'])) {
            throw StripeError::refusedValue('You can only set `payment_method_collection` if there are recurring prices.');
        }
        if ($mode === 'subscription' && isset($given['customer_creation'])) {
            throw StripeError::refusedValue('`customer_creation` can only be used in `payment` mode.');
        }
        if ($mode === 'payment' && Tree::get($given, 'payment_method_data.allow_redisplay') === 'always' && ! Tree::has($given, 'payment_intent_data.setup_future_usage')) {
            throw StripeError::refusedValue('To allow a payment method to be redisplayed, the payment method must be saved to the Customer. Use `payment_intent_data.setup_future_usage` or use setup or subscription mode to save the payment method to a Customer.');
        }
    }

    /** @param  array<string, mixed>  $given */
    private function ensureCustomer(array $given, string $mode, ?Customer $customer): void
    {
        $isKnown = isset($given['customer']) || isset($given['customer_account']);
        if ($isKnown && isset($given['customer_creation'])) {
            throw StripeError::refusedValue('You may only specify one of these parameters: customer, customer_creation.', 'customer');
        }
        if (! $isKnown && isset($given['customer_update'])) {
            throw StripeError::refusedValue('`customer_update` can only be used with `customer` or `customer_account`.');
        }
        if (isset($given['saved_payment_method_options'])) {
            if (! $isKnown && $mode !== 'subscription' && ($given['customer_creation'] ?? null) !== 'always') {
                throw StripeError::refusedValue('`saved_payment_method_options` requires a customer. You can attach a customer and set this option together later via the update endpoint.');
            }
            if ($mode === 'setup') {
                throw StripeError::refusedValue('`saved_payment_method_options` may not be specified in setup mode');
            }
        }
        if ($customer === null || Tree::get($given, 'tax_id_collection.enabled') !== true) {
            return;
        }
        if (Tree::get($given, 'customer_update.name') !== 'auto') {
            throw StripeError::refusedValue('Tax ID collection requires updating business name on the customer. To enable tax ID collection for an existing customer, please set `customer_update[name]` to `auto`.');
        }
        if (Tree::get($given, 'customer_update.address') !== 'auto' && ($customer->address['country'] ?? null) === null) {
            throw StripeError::refusedValue('We could not find a valid address on the provided customer. To enable tax ID collection, please set `customer_update[address]` to `auto`.');
        }
    }

    /**
     * @link https://docs.stripe.com/payments/checkout/customization/appearance
     *
     * @param  array<array-key, mixed>  $branding
     */
    private function ensureBranding(array $branding): void
    {
        foreach (['icon' => 'an icon', 'logo' => 'a logo'] as $name => $words) {
            $picture = Tree::map($branding, $name);
            $url = $picture['url'] ?? null;
            $file = $picture['file'] ?? null;
            if (($picture['type'] ?? null) === 'url') {
                if (! is_string($url)) {
                    throw StripeError::refusedValue("A URL must be supplied when creating {$words} of type `url`.");
                }
                if (! in_array(strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION)), self::PICTURES, true)) {
                    throw StripeError::refusedValue("The {$name} URL path must end with `.png`, `.jpg`, `.jpeg`, `.jfif`, `.pjpeg`, `.pjp`, or `.svg`.");
                }
            }
            if (($picture['type'] ?? null) === 'file') {
                if (! is_string($file)) {
                    throw StripeError::refusedValue("A file must be supplied when creating {$words} of type `file`.");
                }
                if ($this->library->record('file', $file, $this->account) === null) {
                    throw StripeError::noSuch(400, 'file_upload', $file, "branding_settings[{$name}][file]");
                }
            }
        }
    }

    /**
     * What a session and a link have in common.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensureShared(array $given, bool $isPlan): void
    {
        $this->ensureFields(array_values(array_filter(Tree::map($given, 'custom_fields'), is_array(...))));
        if (Tree::has($given, 'custom_text.shipping_address.message') && ! isset($given['shipping_address_collection'])) {
            throw StripeError::refusedValue('You must provide shipping address collection when using `custom_text[shipping_address]`', code: 'parameter_missing');
        }
        if (Tree::has($given, 'custom_text.terms_of_service_acceptance.message') && Tree::get($given, 'consent_collection.terms_of_service') !== 'required') {
            throw StripeError::refusedValue('You must set consent_collection[terms_of_service] to required when using `custom_text[terms_of_service_acceptance]`', code: 'parameter_missing');
        }
        foreach (['line_items', 'optional_items'] as $list) {
            foreach (array_filter(Tree::map($given, $list), is_array(...)) as $place => $item) {
                if (is_array($item['adjustable_quantity'] ?? null)) {
                    self::ensureAdjustable($item['adjustable_quantity'], $item['quantity'] ?? null, "{$list}[{$place}][adjustable_quantity]");
                }
                $price = $item['price'] ?? null;
                if ($list === 'optional_items' && ! $isPlan && is_string($price) && ($this->isRecurring)($price) === true) {
                    throw StripeError::refusedValue("The optional price `{$price}` recurs, but what is sold here is paid once. Use one-time prices, or a recurring one in line_items.", "{$list}[{$place}][price]");
                }
            }
        }
        $this->ensureInvoice(Tree::map($given, 'invoice_creation.invoice_data'));
    }

    /** @param  array<array-key, mixed>  $invoice */
    private function ensureInvoice(array $invoice): void
    {
        $this->accounts->ensureIssuer(Tree::map($invoice, 'issuer'), 'invoice_creation[invoice_data][issuer]');
        foreach (array_filter(Tree::map($invoice, 'account_tax_ids'), is_string(...)) as $place => $id) {
            $known = $this->library->record('tax_id', $id, $this->account);
            if ($known === null || $known->text('customer') !== null) {
                throw StripeError::noSuch(400, 'account_tax_ids', $id, "invoice_creation[invoice_data][account_tax_ids][{$place}]");
            }
        }
        $template = Tree::get($invoice, 'rendering_options.template');
        if (is_string($template) && $template !== '' && $this->library->record('invoice_rendering_template', $template, $this->account) === null) {
            throw StripeError::noSuch(400, 'invoice rendering template', $template, 'invoice_creation[invoice_data][rendering_options][template]');
        }
    }

    /** @param  array<array-key, mixed>  $rule */
    private static function ensureAdjustable(array $rule, mixed $quantity, string $param): void
    {
        $limits = array_filter(array_intersect_key($rule, ['minimum' => 1, 'maximum' => 1]), is_int(...));
        foreach ($limits as $name => $limit) {
            if ($limit > self::MOST) {
                StripeError::ensureWithin($limit, [0, self::MOST], "{$param}[{$name}]");
            }
            if (($rule['enabled'] ?? null) !== true) {
                throw StripeError::refusedValue("You cannot specify `adjustable_quantity[{$name}]` when `adjustable_quantity[enabled]=false`.", "{$param}[{$name}]");
            }
        }
        $least = $limits['minimum'] ?? null;
        $most = $limits['maximum'] ?? self::USUAL_MOST;
        if ($least !== null && $least >= $most) {
            throw StripeError::refusedValue("`adjustable_quantity[minimum]` must be less than `adjustable_quantity[maximum]`, which was {$most}.", "{$param}[minimum]");
        }
        if (is_int($quantity) && $least !== null && $quantity < $least) {
            throw StripeError::refusedValue('The `quantity` must be greater than or equal to `adjustable_quantity[minimum]`.', "{$param}[minimum]");
        }
        if (is_int($quantity) && isset($limits['maximum']) && $quantity > $most) {
            throw StripeError::refusedValue('The `quantity` must be less than or equal to `adjustable_quantity[maximum]`.', "{$param}[maximum]");
        }
    }

    /**
     * @link https://docs.stripe.com/payments/checkout/custom-fields
     *
     * @param  list<array<array-key, mixed>>  $fields
     */
    private function ensureFields(array $fields): void
    {
        $seen = [];
        foreach ($fields as $place => $field) {
            $param = "custom_fields[{$place}]";
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if (Tree::get($field, 'label.custom') === '') {
                throw StripeError::emptyParameter("{$param}[label][custom]");
            }
            match ($field['type'] ?? null) {
                'dropdown' => self::ensureDropdown(is_array($field['dropdown'] ?? null) ? $field['dropdown'] : throw StripeError::refusedValue('You must specify `dropdown` when `type=dropdown`.', $param), $key, "{$param}[dropdown]"),
                'numeric' => self::ensureLength(Tree::map($field, 'numeric'), "{$param}[numeric]", isNumber: true),
                'text' => self::ensureLength(Tree::map($field, 'text'), "{$param}[text]", isNumber: false),
                default => null,
            };
            if (isset($seen[$key])) {
                throw StripeError::refusedValue("There are custom fields with duplicate key properties of {$key}. Ensure `key` is unique on each custom field.");
            }
            $seen[$key] = true;
        }
    }

    /** @param  array<array-key, mixed>  $menu */
    private static function ensureDropdown(array $menu, string $key, string $param): void
    {
        $values = [];
        foreach (Tree::map($menu, 'options') as $place => $option) {
            $value = is_array($option) ? $option['value'] ?? null : null;
            if (! is_string($value)) {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9]+$/', $value) !== 1) {
                throw StripeError::refusedValue('You can only specify alphanumeric characters for `custom_fields[][dropdown][options][value]`.', "{$param}[options][{$place}][value]");
            }
            if (in_array($value, $values, true)) {
                throw StripeError::refusedValue("`custom_fields` object with key {$key} has the same value for different `dropdown.options`. Ensure each `value` is unique. Duplicate value: {$value}.", "{$param}[options]");
            }
            $values[] = $value;
        }
        $usual = $menu['default_value'] ?? null;
        if (is_string($usual) && ! in_array($usual, $values, true)) {
            throw StripeError::refusedValue("`custom_fields` object with key `{$key}` has a `dropdown.default_value` of `{$usual}` that does not match any of the provided `dropdown.options` values.", "{$param}[default_value]");
        }
    }

    /** @param  array<array-key, mixed>  $rule */
    private static function ensureLength(array $rule, string $param, bool $isNumber): void
    {
        $limits = array_filter(array_intersect_key($rule, ['minimum_length' => 1, 'maximum_length' => 1]), is_int(...));
        foreach ($limits as $name => $limit) {
            StripeError::ensureWithin($limit, [1, 255], "{$param}[{$name}]");
        }
        $least = $limits['minimum_length'] ?? 0;
        $most = $limits['maximum_length'] ?? 255;
        if ($least > $most) {
            throw StripeError::refusedValue('`minimum_length` cannot be longer than `maximum_length`.', $param);
        }
        $usual = $rule['default_value'] ?? null;
        if (! is_string($usual)) {
            return;
        }
        if ($isNumber && preg_match('/^\d*$/', $usual) !== 1) {
            throw StripeError::refusedValue('You can only specify numeric characters for `custom_fields[][numeric][value]`.', "{$param}[default_value]", 'custom_fields_invalid_numeric');
        }
        if (mb_strlen($usual) < $least) {
            throw StripeError::refusedValue("`default_value` cannot be shorter than {$least} characters.", "{$param}[default_value]");
        }
        if (mb_strlen($usual) > $most) {
            throw StripeError::refusedValue("`default_value` cannot be longer than {$most} characters.", "{$param}[default_value]");
        }
    }

    /**
     * A single payment by pre-authorised debit says everything about its mandate. The other modes fill it in.
     *
     * @link https://docs.stripe.com/payments/acss-debit/accept-a-payment
     *
     * @param  array<array-key, mixed>  $mandate
     */
    private static function ensureCanadianMandate(array $mandate): void
    {
        $param = 'payment_method_options[acss_debit][mandate_options]';
        if (count(array_unique(array_filter(Tree::map($mandate, 'default_for'), is_string(...)))) === 1) {
            throw StripeError::refusedValue("The following enums must be provided together inside `{$param}[default_for]`: [\"subscription\", \"invoice\"].");
        }
        if (! isset($mandate['payment_schedule']) && ! isset($mandate['transaction_type']) && ! isset($mandate['interval_description'])) {
            return;
        }
        $schedule = $mandate['payment_schedule'] ?? null;
        foreach ($schedule === null ? ['payment_schedule'] : ['interval_description', 'transaction_type'] as $name) {
            if ($name === 'interval_description' && $schedule !== 'sporadic' && ! isset($mandate[$name])) {
                throw StripeError::refusedValue('You must provide an interval description for a mandate with a payment schedule of type `interval` or `combined`.', "{$param}[{$name}]");
            }
            if ($name !== 'interval_description' && ! isset($mandate[$name])) {
                throw StripeError::refusedValue("You must provide `{$name}` when using `payment_method_options` to signify you want to create an acss_debit mandate.", "{$param}[{$name}]");
            }
        }
    }

    /** @param  array<array-key, mixed>  $options */
    private static function ensureDebit(string $type, array $options, string $mode): void
    {
        $name = "payment_method_options[{$type}]";
        if (is_string($options['target_date'] ?? null)) {
            if ($mode !== 'payment') {
                throw StripeError::refusedValue("You can not pass `{$name}[target_date]` in `{$mode}` mode.");
            }
            MethodOptions::ensureTarget($options['target_date'], "{$name}[target_date]");
        }
        $prefix = Tree::get($options, 'mandate_options.reference_prefix');
        if (is_string($prefix) && $prefix !== '') {
            MethodOptions::ensurePrefix($type, $prefix, "{$name}[mandate_options][reference_prefix]");
        }
    }
}
