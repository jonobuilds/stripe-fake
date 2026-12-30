<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Specification;
use JonoBuilds\StripeFake\Tree;

/**
 * What a connected account chooses itself: its payment methods, and where it pays taxes.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/supported-embedded-components/payment-method-settings
 * @link https://docs.stripe.com/connect/supported-embedded-components/tax-settings
 * @link https://docs.stripe.com/connect/supported-embedded-components/tax-registrations
 */
final readonly class SellerSettings
{
    public const COMPONENTS = ['payment-method-settings', 'tax-settings', 'tax-registrations'];

    /** Those that Stripe lists for the component. */
    private const METHODS = [
        'acss_debit', 'affirm', 'afterpay_clearpay', 'alipay', 'amazon_pay', 'apple_pay', 'au_becs_debit', 'bacs_debit', 'bancontact', 'bizum', 'blik', 'boleto', 'card', 'cartes_bancaires', 'cashapp', 'eps', 'fpx', 'google_pay',
        'grabpay', 'ideal', 'jcb', 'kakao_pay', 'klarna', 'konbini', 'kr_card', 'link', 'mobilepay', 'multibanco', 'naver_pay', 'nz_bank_account', 'oxxo', 'p24', 'pay_by_bank', 'payco', 'paynow', 'pix', 'promptpay', 'revolut_pay',
        'samsung_pay', 'satispay', 'scalapay', 'sepa_debit', 'twint', 'upi', 'us_bank_account', 'wechat_pay', 'zip',
    ];

    private const CONFIGURATION = '/v1/payment_method_configurations';

    private const REGISTRATION = 'POST /v1/tax/registrations';

    private const BEHAVIOURS = ['inferred_by_currency' => 'As usual for the currency', 'inclusive' => 'Included in my prices', 'exclusive' => 'On top of my prices'];

    private const KINDS = ['' => 'A registration in this country', 'oss_union' => 'EU: One Stop Shop, Union scheme', 'oss_non_union' => 'EU: One Stop Shop, non-Union scheme', 'ioss' => 'EU: Import One Stop Shop', 'simplified' => 'A simplified registration'];

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    public function act(Seller $seller, string $component, array $form): array
    {
        return match ("{$component} ".Html::text($form, 'do')) {
            'payment-method-settings methods' => $this->offer($seller, $form),
            'tax-settings tax' => $this->saveTax($seller, $form),
            'tax-registrations register' => $this->register($seller, $form),
            'tax-registrations end' => $this->end($seller, Html::text($form, 'id')),
            default => throw new Refused('stripe-fake does not know this button.'),
        };
    }

    public function show(Seller $seller, string $component): string
    {
        return match ($component) {
            'tax-settings' => $this->tax($seller),
            'tax-registrations' => $this->registrations($seller),
            default => $this->methods($seller),
        };
    }

    /**
     * The one that the page names, or the default one of the account.
     *
     * @return array<array-key, mixed>
     */
    private function configuration(Seller $seller): array
    {
        $id = $seller->told('PaymentMethodConfiguration');
        if ($id !== '') {
            return $seller->ask('GET '.self::CONFIGURATION.'/{id}', id: $id);
        }
        $all = $seller->all('GET '.self::CONFIGURATION);
        foreach ($all as $one) {
            if (Html::text($one, 'is_default') === '1') {
                return $one;
            }
        }

        return $all[0] ?? throw new Refused('This account has no payment method configuration.');
    }

    private function methods(Seller $seller): string
    {
        $configuration = $this->configuration($seller);
        $written = '';
        foreach (self::METHODS as $method) {
            if (isset($configuration[$method])) {
                $isOn = Html::text($configuration, "{$method}.display_preference.value") === 'on';
                $written .= '<label class="choice"><input type="checkbox" name="on['.Html::e($method).']" value="1"'.($isOn ? ' checked' : '').'><span>'.Html::e(CardForm::nameOf($method)).'</span></label>';
            }
        }

        return '<div class="box"><h2>'.Html::in('Payment methods').'</h2><p>'.Html::in('Choose what your customers can pay with.').'</p><form method="post"><fieldset>'.$written.'</fieldset><button class="main" name="do" value="methods">'.Html::in('Save').'</button></form></div>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function offer(Seller $seller, array $form): array
    {
        $configuration = $this->configuration($seller);
        $changes = [];
        foreach (self::METHODS as $method) {
            $isWanted = Html::text($form, "on.{$method}") === '1';
            if (isset($configuration[$method]) && $isWanted !== (Html::text($configuration, "{$method}.display_preference.value") === 'on')) {
                $changes[$method] = ['display_preference' => ['preference' => $isWanted ? 'on' : 'off']];
            }
        }
        if ($changes === []) {
            return ['Nothing has changed.', ''];
        }
        $seller->ask('POST '.self::CONFIGURATION.'/{id}', $changes, Html::text($configuration, 'id'));
        // An account needs the capability of a method before it can take it.
        $known = Tree::map(Specification::parameters('POST /v1/accounts', ApiVersion::newest()) ?? [], 'capabilities');
        $wanted = [];
        foreach ($changes as $method => $change) {
            if ($change['display_preference']['preference'] === 'on' && isset($known["{$method}_payments"]) && Html::text($seller->account->values, "capabilities.{$method}_payments") === '') {
                $wanted["{$method}_payments"] = ['requested' => 'true'];
            }
        }
        if ($wanted !== []) {
            $seller->askAsPlatform('POST /v1/accounts/{id}', ['capabilities' => $wanted], $seller->account->id);
        }

        return ['Your payment methods were saved.', ''];
    }

    private function tax(Seller $seller): string
    {
        $settings = $seller->ask('GET /v1/tax/settings');
        $codes = '';
        if (! in_array($seller->told('HideProductTaxCodeSelector'), ['1', 'true'], true)) {
            $names = [];
            foreach ($seller->all('GET /v1/tax_codes') as $code) {
                $names[Html::text($code, 'id')] = Html::text($code, 'name');
            }
            $code = Html::text($settings, 'defaults.tax_code');
            $codes = Html::select('What you sell most', 'tax_code', $names + ($code === '' ? [] : [$code => $code]), $code)
                .Html::select('Tax in your prices', 'tax_behavior', Words::each(self::BEHAVIOURS), Html::text($settings, 'defaults.tax_behavior') ?: 'inferred_by_currency');
        }

        return '<div class="box"><h2>'.Html::in('Tax settings').'</h2><p>'.Html::in(Html::text($settings, 'status') === 'active' ? 'Taxes can be calculated.' : 'Add your head office before taxes can be calculated.').'</p><form method="post">'
            .Html::address('address', Tree::map($settings, 'head_office.address'), self::countries($seller, 'DisplayHeadOfficeCountries')).$codes.'<button class="main" name="do" value="tax">'.Html::in('Save').'</button></form></div>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function saveTax(Seller $seller, array $form): array
    {
        $address = [];
        foreach (['country', 'line1', 'line2', 'city', 'state', 'postal_code'] as $line) {
            $address[$line] = Html::text($form, "address.{$line}");
        }
        self::ensureCountry($seller, 'DisplayHeadOfficeCountries', $address['country']);
        $defaults = array_filter(['tax_code' => Html::text($form, 'tax_code'), 'tax_behavior' => Html::text($form, 'tax_behavior')]);
        $seller->ask('POST /v1/tax/settings', ['head_office' => ['address' => array_filter($address)]] + ($defaults === [] ? [] : ['defaults' => $defaults]));

        return ['Your tax settings were saved.', Seller::call('OnTaxSettingsUpdated', ['id' => 'taxsettings_'.substr($seller->account->id, 5)])];
    }

    private function registrations(Seller $seller): string
    {
        $written = '';
        foreach ($seller->all('GET /v1/tax/registrations') as $one) {
            $country = Html::text($one, 'country');
            $options = Tree::map($one, 'country_options.'.strtolower($country));
            $place = Html::text($options, 'state') ?: Html::text($options, 'province_standard.province');
            $isActive = Html::text($one, 'status') === 'active';
            $written .= '<li><div class="row"><span>'.Html::e($country.($place === '' ? '' : ", {$place}")).'<br><span class="soft">'.Html::in(self::KINDS[Html::text($options, 'type')] ?? self::KINDS['']).'</span></span><span>'
                .Html::e($isActive ? Words::in('since {date}', ['date' => Html::date(Html::number($one, 'active_from'))]) : Words::in(Html::text($one, 'status'))).'</span></div>'.($isActive ? Html::button('End it now', 'end', ['id' => Html::text($one, 'id')]) : '').'</li>';
        }
        $countries = self::countries($seller, 'DisplayCountries') ?: array_map(strtoupper(...), array_keys(self::options()));

        return Seller::list('Tax registrations', $written, 'There are none yet. Taxes are only collected where you are registered.')
            .'<div class="box"><h2>'.Html::in('Add a registration').'</h2><form method="post">'.Html::select('Country', 'country', array_combine($countries, $countries), '', areCountries: true)
            .Html::field('State or province, for the United States and Canada', 'state', '', ['maxlength' => 2, 'placeholder' => 'CA'], false)
            .'<div class="field"><label for="f-kind">'.Html::in('Kind').'</label><select id="f-kind" name="kind">'.implode('', array_map(fn (string $kind, string $name): string => "<option value=\"{$kind}\">".Html::in($name).'</option>', array_keys(self::KINDS), self::KINDS))
            .'</select></div><button class="main" name="do" value="register">'.Html::in('Add').'</button></form></div>';
    }

    /**
     * It begins at once, as in Stripe's component.
     *
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function register(Seller $seller, array $form): array
    {
        $country = strtoupper(Html::text($form, 'country'));
        self::ensureCountry($seller, 'DisplayCountries', $country);
        $types = explode('|', substr(Html::text(self::options(), strtolower($country).'.type'), 2));
        $state = strtoupper(Html::text($form, 'state'));
        $kind = Html::text($form, 'kind') ?: match (true) {
            $country === 'US' => 'state_sales_tax',
            $country === 'CA' && $state !== '' => 'province_standard',
            default => in_array('standard', $types, true) ? 'standard' : $types[0],
        };
        if (! in_array($kind, $types, true)) {
            throw new Refused('This country does not have this kind of registration.');
        }
        if ($country === 'US' && $state === '') {
            throw new Refused('Type the state in which you are registered, such as CA.');
        }
        $registration = $seller->ask(self::REGISTRATION, ['active_from' => 'now', 'country' => $country, 'country_options' => [strtolower($country) => ['type' => $kind] + match ($kind) {
            'state_sales_tax' => ['state' => $state],
            'province_standard' => ['province_standard' => ['province' => $state]],
            'standard' => is_array(Tree::get(self::options(), strtolower($country).'.standard')) ? ['standard' => ['place_of_supply_scheme' => 'standard']] : [],
            default => [],
        }]]);

        return ['Your registration was added.', Seller::call('OnAfterTaxRegistrationAdded', ['id' => Html::text($registration, 'id')])];
    }

    /** @return array{string, string} */
    private function end(Seller $seller, string $id): array
    {
        $seller->ask(self::REGISTRATION.'/{id}', ['expires_at' => 'now'], $id);

        return ['Your registration has ended.', Seller::call('OnAfterTaxRegistrationExpired', ['id' => $id])];
    }

    /** @return array<array-key, mixed> What each country takes. */
    private static function options(): array
    {
        return array_diff_key(Tree::map(Specification::parameters(self::REGISTRATION, ApiVersion::newest()) ?? [], 'country_options'), ['!' => 1, '?' => 1]);
    }

    /** @return list<string> Those that the page of the platform offers, or none for every one. */
    private static function countries(Seller $seller, string $setting): array
    {
        return array_values(array_intersect(explode(' ', Html::COUNTRIES), explode(',', strtoupper($seller->told($setting)))));
    }

    private static function ensureCountry(Seller $seller, string $setting, string $country): void
    {
        $offered = self::countries($seller, $setting);
        if ($country === '' || ($offered !== [] && ! in_array($country, $offered, true))) {
            throw new Refused('Choose one of the countries.');
        }
    }
}
