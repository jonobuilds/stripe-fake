<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\TaxIds;

/**
 * The number that a business has for its taxes, on the pages that ask for one.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/checkout/tax-ids
 */
final class TaxIdForm
{
    /** The kinds that a customer can choose from. Each begins with a country, except those of the European Union. */
    public const TYPES = [
        'ad_nrt', 'ae_trn', 'al_tin', 'am_tin', 'ao_tin', 'ar_cuit', 'au_abn', 'au_arn', 'ba_tin', 'bb_tin', 'bg_uic', 'bh_vat', 'bo_tin', 'br_cnpj', 'br_cpf', 'bs_tin', 'by_tin', 'ca_bn', 'ca_gst_hst',
        'ca_pst_bc', 'ca_pst_mb', 'ca_pst_sk', 'ca_qst', 'cd_nif', 'ch_uid', 'ch_vat', 'cl_tin', 'cn_tin', 'co_nit', 'cr_tin', 'de_stn', 'do_rcn', 'ec_ruc', 'eg_tin', 'es_cif', 'eu_oss_vat', 'eu_vat',
        'gb_vat', 'ge_vat', 'gn_nif', 'hk_br', 'hr_oib', 'hu_tin', 'ic_nif', 'id_npwp', 'il_vat', 'in_gst', 'is_vat', 'jp_cn', 'jp_rn', 'jp_trn', 'ke_pin', 'kh_tin', 'kr_brn', 'kz_bin', 'li_uid',
        'li_vat', 'lk_vat', 'ma_vat', 'md_vat', 'me_pib', 'mk_vat', 'mr_nif', 'mx_rfc', 'my_frp', 'my_itn', 'my_sst', 'ng_tin', 'no_vat', 'no_voec', 'np_pan', 'nz_gst', 'om_vat', 'pe_ruc', 'ph_tin',
        'ro_tin', 'rs_pib', 'ru_inn', 'ru_kpp', 'sa_vat', 'sg_gst', 'sg_uen', 'si_tin', 'sn_ninea', 'sr_fin', 'sv_nit', 'th_vat', 'tj_tin', 'tr_tin', 'tw_vat', 'tz_vat', 'ua_vat', 'ug_tin', 'us_ein',
        'uy_ruc', 'uz_tin', 'uz_vat', 've_rif', 'vn_tin', 'za_vat', 'zm_tin', 'zw_tin',
    ];

    /** The kind and the number. */
    public static function fields(string $type, string $value, bool $isRequired): string
    {
        return '<div class="pair">'.Html::select('Kind of tax ID', 'tax_id[type]', array_combine(self::TYPES, array_map(self::nameOf(...), self::TYPES)), $type, $isRequired)
            .Html::field('Tax ID', 'tax_id[value]', $value, ['autocomplete' => 'off'], $isRequired).'</div>';
    }

    /** Whether a country has a kind. The European Union has one for all of its countries. */
    public static function isAskedIn(string $country): bool
    {
        return in_array($country, ['at', 'be', 'bg', 'cy', 'cz', 'de', 'dk', 'ee', 'es', 'fi', 'fr', 'gr', 'hr', 'hu', 'ie', 'it', 'lt', 'lu', 'lv', 'mt', 'nl', 'pl', 'pt', 'ro', 'se', 'si', 'sk'], true)
            || array_filter(self::TYPES, fn (string $type): bool => str_starts_with($type, "{$country}_")) !== [];
    }

    /** Such as "GB VAT". */
    public static function nameOf(string $type): string
    {
        return strtoupper(str_replace('_', ' ', $type));
    }

    /**
     * What a customer filled in, or null when they left it out.
     *
     * @return array{type: string, value: string}|null
     */
    public static function read(string $type, string $value): ?array
    {
        if ($value === '') {
            return null;
        }
        if (! in_array($type, self::TYPES, true)) {
            throw new Refused('Choose the kind of tax ID.');
        }
        try {
            TaxIds::ensureValid($type, $value, 'value');
        } catch (StripeError) {
            throw new Refused(Words::in('This is no valid tax ID of the kind {kind}.', ['kind' => self::nameOf($type)]));
        }

        return ['type' => $type, 'value' => $value];
    }
}
