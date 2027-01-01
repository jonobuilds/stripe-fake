<?php

declare(strict_types=1);

// More of Stripe's test cards, with number, brand, funding and country, as Stripe test mode returned them on 2026-12-30. The numbers come
// from https://docs.stripe.com/testing, which has none for some. After those comes what is special about a card, which TestCards reads:
// last4: the digits, when the number is not known or ends in others
// fails: the checks that do not pass, and what they say instead
// risk: how Radar rates its payments
// rule: which rule of Radar blocks them
// asks: the customer has to authenticate, and the code with which the payment is declined afterwards, or null
// networks: which networks it has besides that of its brand
// is3ds: whether it knows 3D Secure
// secure: what 3D Secure says without asking the customer: frictionless or attempted
// declines: the code with which every use is declined
// charge: the code with which a payment is declined, although the card can be saved
//
// A name that begins with "number" belongs to a card that Stripe has no name for. It can only be typed.
return [
    // https://docs.stripe.com/testing#international-cards
    'pm_card_bypassPendingInternational' => ['4000003720000278', 'visa', 'credit', 'IE'],
    'pm_card_ar' => ['4000000320000021', 'visa', 'credit', 'AR'],
    'pm_card_br' => ['4000000760000002', 'visa', 'credit', 'BR'],
    'pm_card_ca' => ['4000001240000000', 'visa', 'credit', 'CA'],
    'pm_card_cl' => ['4000001520000001', 'visa', 'credit', 'CL'],
    'pm_card_co' => ['4000001700000003', 'visa', 'credit', 'CO'],
    'pm_card_cr' => ['4000001880000005', 'visa', 'credit', 'CR'],
    'pm_card_ec' => ['4000002180000000', 'visa', 'credit', 'EC'],
    'pm_card_mx' => ['4000004840008001', 'visa', 'credit', 'MX'],
    'pm_card_pa' => ['4000005910000000', 'visa', 'credit', 'PA'],
    'pm_card_py' => ['4000006000000066', 'visa', 'credit', 'PY'],
    'pm_card_pe' => ['4000006040000068', 'visa', 'credit', 'PE'],
    'pm_card_uy' => ['4000008580000003', 'visa', 'credit', 'UY'],
    'pm_card_ae' => ['4000007840000001', 'visa', 'credit', 'AE'],
    'pm_card_ae_mastercard' => ['5200007840000022', 'mastercard', 'debit', 'AE'],
    'pm_card_at' => ['4000000400000008', 'visa', 'credit', 'AT'],
    'pm_card_be' => ['4000000560000004', 'visa', 'credit', 'BE'],
    'pm_card_bg' => ['4000001000000000', 'visa', 'credit', 'BG'],
    'pm_card_by' => ['4000001120000005', 'visa', 'credit', 'BY'],
    'pm_card_hr' => ['4000001910000009', 'visa', 'credit', 'HR'],
    'pm_card_cy' => ['4000001960000008', 'visa', 'credit', 'CY'],
    'pm_card_cz' => ['4000002030000002', 'visa', 'credit', 'CZ'],
    'pm_card_dk' => ['4000002080000001', 'visa', 'credit', 'DK'],
    'pm_card_ee' => ['4000002330000009', 'visa', 'credit', 'EE'],
    'pm_card_fi' => ['4000002460000001', 'visa', 'credit', 'FI'],
    'pm_card_fr' => ['4000002500000003', 'visa', 'credit', 'FR'],
    'pm_card_de' => ['4000002760000016', 'visa', 'credit', 'DE'],
    'pm_card_gi' => ['4000002920000005', 'visa', 'credit', 'GI'],
    'pm_card_gr' => ['4000003000000030', 'visa', 'credit', 'GR'],
    'pm_card_hu' => ['4000003480000005', 'visa', 'credit', 'HU'],
    'pm_card_ie' => ['4000003720000005', 'visa', 'credit', 'IE'],
    'pm_card_it' => ['4000003800000008', 'visa', 'credit', 'IT'],
    'pm_card_lv' => ['4000004280000005', 'visa', 'credit', 'LV'],
    'pm_card_li' => ['4000004380000004', 'visa', 'credit', 'LI'],
    'pm_card_lt' => ['4000004400000000', 'visa', 'credit', 'LT'],
    'pm_card_lu' => ['4000004420000006', 'visa', 'credit', 'LU'],
    'pm_card_mt' => ['4000004700000007', 'visa', 'credit', 'MT'],
    'pm_card_nl' => ['4000005280000002', 'visa', 'credit', 'NL'],
    'pm_card_no' => ['4000005780000007', 'visa', 'credit', 'NO'],
    'pm_card_pl' => ['4000006160000005', 'visa', 'credit', 'PL'],
    'pm_card_pt' => ['4000006200000007', 'visa', 'credit', 'PT'],
    'pm_card_ro' => ['4000006420000001', 'visa', 'credit', 'RO'],
    'pm_card_si' => ['4000007050000006', 'visa', 'credit', 'SI'],
    'pm_card_sk' => ['4000007030000001', 'visa', 'credit', 'SK'],
    'pm_card_es' => ['4000007240000007', 'visa', 'credit', 'ES'],
    'pm_card_se' => ['4000007520000008', 'visa', 'credit', 'SE'],
    'pm_card_ch' => ['4000007560000009', 'visa', 'credit', 'CH'],
    'pm_card_gb' => ['4000008260000000', 'visa', 'credit', 'GB'],
    'pm_card_gb_debit' => ['4000058260000005', 'visa', 'debit', 'GB'],
    'pm_card_gb_mastercard' => ['5555558265554449', 'mastercard', 'credit', 'GB'],
    'pm_card_au' => ['4000000360000006', 'visa', 'credit', 'AU'],
    'pm_card_cn' => ['4000001560000002', 'visa', 'credit', 'CN'],
    'pm_card_hk' => ['4000003440000004', 'visa', 'credit', 'HK'],
    'pm_card_in' => ['4000003560000008', 'visa', 'credit', 'IN', ['asks' => null]],
    'pm_card_jp' => ['4000003920000003', 'visa', 'credit', 'JP'],
    'pm_card_my' => ['4000004580000002', 'visa', 'credit', 'MY'],
    'pm_card_nz' => ['4000005540000008', 'visa', 'credit', 'NZ'],
    'pm_card_sg' => ['4000007020000003', 'visa', 'credit', 'SG'],
    'pm_card_tw' => ['4000001580000008', 'visa', 'credit', 'TW'],
    'pm_card_th_credit' => ['4000007640000003', 'visa', 'credit', 'TH'],
    'pm_card_th_debit' => ['4000057640000008', 'visa', 'debit', 'TH'],

    // https://docs.stripe.com/testing#invalid-data and #cards by check and by risk
    'pm_card_avsFail' => ['4000000000000010', 'visa', 'credit', 'US', ['fails' => ['address_line1_check' => 'fail', 'address_postal_code_check' => 'fail']]],
    'pm_card_avsLine1Fail' => ['4000000000000028', 'visa', 'credit', 'US', ['fails' => ['address_line1_check' => 'fail']]],
    'pm_card_avsZipFail' => ['4000000000000036', 'visa', 'credit', 'US', ['fails' => ['address_postal_code_check' => 'fail']]],
    'pm_card_avsUnchecked' => ['4000000000000044', 'visa', 'credit', 'US', ['fails' => ['address_line1_check' => 'unavailable', 'address_postal_code_check' => 'unavailable']]],
    'pm_card_avsZipFailElevatedRisk' => ['4000058400306072', 'visa', 'credit', 'US', ['fails' => ['address_postal_code_check' => 'fail'], 'risk' => 'elevated']],
    'pm_card_cvcCheckFail' => ['4000000000000101', 'visa', 'credit', 'US', ['fails' => ['cvc_check' => 'fail']]],
    'pm_card_cvcCheckFailElevatedRisk' => ['4000058400307872', 'visa', 'credit', 'US', ['fails' => ['cvc_check' => 'fail'], 'risk' => 'elevated']],
    'pm_card_riskLevelElevated' => ['4000000000009235', 'visa', 'credit', 'US', ['risk' => 'elevated']],
    'pm_card_riskLevelHighest' => ['4000000000004954', 'visa', 'credit', 'US', ['risk' => 'highest', 'rule' => 'block_if_high_fraud_dispute_score']],
    'pm_card_chargeDeclinedFraudulent' => [null, 'visa', 'credit', 'US', ['last4' => '0019', 'risk' => 'highest', 'rule' => 'block_if_high_fraud_dispute_score']],
    'pm_card_radarBlock' => ['4100000000000019', 'visa', 'credit', 'US', ['last4' => '2537', 'risk' => 'highest', 'rule' => 'block_if_high_fraud_dispute_score']],
    'pm_card_highEfwScore' => ['4000008400000159', 'visa', 'credit', 'US', ['rule' => 'block_if_high_efw_score']],
    'pm_card_highFraudDisputeScore' => ['4000008400000407', 'visa', 'credit', 'US', ['rule' => 'block_if_high_fraud_dispute_score']],
    'pm_card_radarDynamicRiskThreshold' => ['4000008400001017', 'visa', 'credit', 'US'], // This one and the next do something only with a setting of Radar.
    'pm_card_freeTrialAbuseBlock' => ['4001858821843804', 'visa', 'debit', 'BR'],

    // https://docs.stripe.com/testing#disputes, where Disputes says what happens
    'pm_card_createAutoRepresentmentEligibleDispute' => ['4000000001000043', 'visa', 'credit', 'US'],
    'pm_card_createCe3BlockDispute' => ['4000000404005649', 'visa', 'credit', 'US'],
    'pm_card_createCe3EligibleDispute' => ['4000000404000038', 'visa', 'credit', 'US'],
    'pm_card_createComplianceDispute' => ['4000008400000779', 'visa', 'credit', 'US'],
    'pm_card_createEthocaAlert' => ['5105000300000018', 'mastercard', 'credit', 'US'],
    'pm_card_createMastercardComplianceDispute' => ['5105008400000002', 'mastercard', 'credit', 'US'],
    'pm_card_createMultipleDisputes' => ['4000000404000079', 'visa', 'credit', 'US'],
    'pm_card_createRapidDisputeResolutionDispute' => ['4000000404004816', 'visa', 'credit', 'US'],

    // https://docs.stripe.com/testing#regulatory-cards
    'pm_card_adaptive3dsChallenge' => ['4000008405600003', 'visa', 'credit', 'US', ['asks' => null]],
    'pm_card_authenticationRequiredChargeDeclinedInsufficientFunds' => ['4000008260003178', 'visa', 'credit', 'GB', ['asks' => 'insufficient_funds']],
    'pm_card_threeDSecureRequiredChargeDeclined' => ['4000008400001629', 'visa', 'credit', 'US', ['asks' => 'generic_decline']],
    'pm_card_threeDSecureRequiredProcessingError' => ['4000008400001280', 'visa', 'credit', 'US', ['asks' => 'generic_decline']],
    'pm_card_threeDSecureRequired' => ['4000000000003063', 'visa', 'credit', 'US', ['asks' => null]],
    'pm_card_threeDSecureOptional' => ['4000000000003055', 'visa', 'credit', 'US'],
    'pm_card_threeDSecureOptionalProcessingError' => ['4000000000003097', 'visa', 'credit', 'US'],
    'pm_card_amex_threeDSecureNotSupported' => ['378282246310005', 'amex', 'credit', 'US', ['is3ds' => false]],

    // https://docs.stripe.com/testing#cards, for co-branded and health cards
    'pm_card_visa_cartesBancaires' => ['4000002500001001', 'visa', 'credit', 'FR', ['networks' => ['cartes_bancaires']]],
    'pm_card_mastercard_cartesBancaires' => ['5555552500001001', 'mastercard', 'credit', 'FR', ['networks' => ['cartes_bancaires']]],
    'pm_card_visa_debit_eftposAuCoBranded' => ['4000050360000001', 'visa', 'debit', 'AU'],
    'pm_card_mastercard_debit_eftposAuCoBranded' => ['5555050360000080', 'mastercard', 'debit', 'AU'],
    'pm_card_debit_visaFsaProductCode' => ['4000051230000072', 'visa', 'credit', 'US'],
    'pm_card_debit_visaHsaProductCode' => [null, 'visa', 'credit', 'US', ['last4' => '2839']],
    // https://docs.stripe.com/testing#cards, by number only. Typed on Stripe's own Checkout page on 2027-01-01.
    'number 36227206271667' => ['36227206271667', 'diners', 'credit', 'US', ['is3ds' => false]],
    'number 3530111333300000' => ['3530111333300000', 'jcb', 'credit', 'JP', ['is3ds' => false]],
    'number 4000006820000007' => ['4000006820000007', 'visa', 'credit', 'SA'],
    'number 6011981111111113' => ['6011981111111113', 'discover', 'debit', 'US'],
    'number 6200000000000047' => ['6200000000000047', 'unionpay', 'debit', 'CN', ['secure' => 'attempted']],
    'number 6205500000000000004' => ['6205500000000000004', 'unionpay', 'debit', 'US'],
    'number 6555900000604105' => ['6555900000604105', 'discover', 'credit', 'US'],
    'number 4000008400000795' => ['4000008400000795', 'visa', 'credit', 'US'],
    'number 4000000001000050' => ['4000000001000050', 'visa', 'credit', 'US'],
    'number 4000000001000068' => ['4000000001000068', 'visa', 'credit', 'US'],
    'number 4054561192161907' => ['4054561192161907', 'visa', 'credit', 'US'],
    'number 4061219946393810' => ['4061219946393810', 'visa', 'credit', 'US'],
    'number 6026507838377928' => ['6026507838377928', 'discover', 'credit', 'US'],
    'number 4000000032200000' => ['4000000032200000', 'visa', 'credit', 'IE', ['secure' => 'frictionless']],
    'number 4000008400000027' => ['4000008400000027', 'visa', 'credit', 'US', ['asks' => null]],
    'number 4000582600000045' => ['4000582600000045', 'visa', 'credit', 'GB', ['asks' => null]], // These four look different in a mobile app.
    'number 4000582600000094' => ['4000582600000094', 'visa', 'credit', 'GB', ['asks' => null]],
    'number 4000582600000102' => ['4000582600000102', 'visa', 'credit', 'GB', ['asks' => null]],
    'number 4000582600000110' => ['4000582600000110', 'visa', 'credit', 'GB', ['asks' => null]],

    // Names that only Stripe's list of tokens has. Checked on 2027-01-01.
    'pm_card_visa_debit_chargeDeclinedInsufficientFunds' => [null, 'visa', 'debit', 'US', ['last4' => '0072', 'declines' => 'insufficient_funds']],
    'pm_card_visa_chargeCustomerFailLostCard' => [null, 'visa', 'credit', 'US', ['last4' => '7049', 'charge' => 'lost_card']],
    'pm_card_visa_chargeCustomerFailStolenCard' => [null, 'visa', 'credit', 'US', ['last4' => '7031', 'charge' => 'stolen_card']],
    'pm_card_mastercard_debit_mastercardFsaProductCode' => ['5200828282828897', 'mastercard', 'credit', 'US'],
];
