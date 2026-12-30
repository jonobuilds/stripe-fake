<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\CashBalances;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\PaymentIntent;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\SetupIntent;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\Tree;

/**
 * The pages about the bank account of a customer: where they confirm microdeposits, read their mandate, and see where to send a bank transfer.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#verify-with-microdeposits
 */
final readonly class BankScreen
{
    public function __construct(private Inside $inside) {}

    /** @param  array<array-key, mixed>  $form */
    public function microdeposits(PaymentIntent|SetupIntent $of, string $method, array $form, ApiVersion $version): Answer
    {
        Words::speak('auto');
        $isPayment = $of instanceof PaymentIntent;
        if (($of->nextAction['type'] ?? null) !== 'verify_with_microdeposits') {
            return Html::say('There is nothing to verify', Words::in('The status is {status}.', ['status' => $of->status]));
        }
        $areAmounts = Html::text($of->nextAction, 'verify_with_microdeposits.microdeposit_type') === 'amounts';
        $problem = null;
        if ($method === 'POST') {
            $proof = $areAmounts
                ? ['amounts' => array_map(fn (string $name): string => (string) (int) Html::text($form, $name), ['first', 'second'])]
                : ['descriptor_code' => strtoupper(trim(Html::text($form, 'code')))];
            try {
                $this->inside->call('POST /v1/'.($isPayment ? 'payment_intents' : 'setup_intents').'/{id}/verify_microdeposits', $proof, $of->account, $version, $of->id);
            } catch (StripeError|StripeFakeException $refused) {
                $problem = $refused->getMessage();
            }
            if ($problem === null) {
                return in_array($of->status, ['requires_payment_method', 'requires_action'], true)
                    ? Html::say('This account was not verified', 'Your application learns it from a webhook, or when it looks the payment up.')
                    : Html::say('Your bank account is verified', $isPayment ? 'The money is on its way.' : 'It is saved for later payments.');
            }
        }
        $fields = $areAmounts
            ? '<div class="pair">'.Html::field('First amount, in cents', 'first', Html::text($form, 'first'), ['inputmode' => 'numeric', 'placeholder' => '32']).Html::field('Second amount, in cents', 'second', Html::text($form, 'second'), ['inputmode' => 'numeric', 'placeholder' => '45']).'</div>'
            : Html::field('Code on your bank statement', 'code', Html::text($form, 'code'), ['placeholder' => 'SM11AA', 'autocomplete' => 'off']);
        $hint = $areAmounts ? '32 and 45 are right, 10 and 11 are too many attempts, and 40 and 41 are too late.' : 'SM11AA is right, SM33CC is too many attempts, and SM44DD is too late.';

        return Html::page('Verify your bank account', '<div class="box"><h1>'.Html::in('Verify your bank account').'</h1><p>'.Html::in($areAmounts ? 'We sent two small amounts to your account.' : 'We sent a small amount to your account. Its description has a code that begins with SM.').'</p>'
            .Html::problem($problem)."<form method=\"post\">{$fields}<p class=\"soft\">".Html::in($hint)."</p><button class=\"main wide\">".Html::in('Verify').'</button></form></div>', isNarrow: true);
    }

    public function mandate(Record $mandate): Answer
    {
        Words::speak('auto');
        $type = Html::text($mandate->values, 'payment_method_details.type');
        $details = Tree::map($mandate->values, "payment_method_details.{$type}");
        $rows = '';
        foreach (['ID' => $mandate->id, 'Payment method' => CardForm::nameOf($type), 'Reference' => Html::text($details, 'reference'), 'Status' => Words::in(Html::text($mandate->values, 'status'))] as $name => $value) {
            $rows .= $value === '' ? '' : Html::row($name, $value);
        }
        $accepted = Html::number($mandate->values, 'customer_acceptance.accepted_at');

        return Html::page('Mandate', '<div class="box"><h1>'.Html::in('Mandate').'</h1><p>'.Html::in('The customer allows the business to debit their account.')."</p><dl>{$rows}".($accepted === 0 ? '' : Html::row('Accepted on', Html::date($accepted))).'</dl></div>', isNarrow: true);
    }

    /**
     * Where the customer sends the money, and a button that sends it.
     *
     * @link https://docs.stripe.com/payments/bank-transfers/accept-a-payment#hosted-instructions
     *
     * @param  array<array-key, mixed>  $form
     */
    public function transfer(PaymentIntent $payment, string $method, array $form, ApiVersion $version): Answer
    {
        Words::speak('auto');
        $told = $payment->nextAction['display_bank_transfer_instructions'] ?? null;
        if (! is_array($told) || $payment->customer === null) {
            return Html::say('There is nothing to transfer', Words::in('The status is {status}.', ['status' => $payment->status]));
        }
        $problem = null;
        if ($method === 'POST') {
            try {
                $this->inside->call(CashBalances::FUND, ['amount' => (string) (int) Html::text($form, 'amount'), 'currency' => $payment->currency, 'reference' => Html::text($told, 'reference')], $payment->account, $version, $payment->customer);

                return Html::go("/bank_transfers/{$payment->id}");
            } catch (StripeError|StripeFakeException $refused) {
                $problem = $refused->getMessage();
            }
        }
        $rows = Html::row('Reference', Html::text($told, 'reference'));
        $address = Tree::map($told, 'financial_addresses')[0] ?? null;
        foreach (is_array($address) ? Tree::map($address, Html::text($address, 'type')) : [] as $name => $value) {
            $rows .= is_string($value) ? Html::row(ucfirst(str_replace('_', ' ', (string) $name)), $value) : '';
        }
        $left = Html::number($told, 'amount_remaining');

        return Html::page('Bank transfer', '<div class="box"><h1>'.Html::in('Send {amount} by bank transfer', ['amount' => Html::money($left, $payment->currency)]).'</h1>'.Html::problem($problem)."<dl>{$rows}</dl><form method=\"post\">"
            .Html::field('Amount to send, in the smallest unit', 'amount', (string) $left, ['inputmode' => 'numeric']).'<button class="main wide">'.Html::in('Send the money now').'</button></form></div>', isNarrow: true);
    }
}
