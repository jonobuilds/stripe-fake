<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use LogicException;

/**
 * Refunds of money that a customer sent by bank transfer and that no payment has used. They belong to no payment.
 *
 * Stripe test mode sends the email that asks for a bank account only to addresses of the account itself, so a refund that works was never
 * compared. The errors were, on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/customer-balance/refunding
 */
final readonly class CashRefunds
{
    public function __construct(private Library $library, private Vault $vault, private Events $events, private CashBalances $cash) {}

    /** @link https://docs.stripe.com/api/refunds/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        if (array_key_exists('reason', $request->params)) {
            throw StripeError::unknownParameter('reason');
        }
        $params = Parameters::read($request, $version, 'POST /v1/refunds', ['amount', 'currency', 'customer', 'instructions_email', 'metadata', 'origin']);
        $params->oneOf('origin', ['customer_balance']);
        $given = $params->required('amount');
        $currency = strtolower($params->required('currency'));
        $id = $params->required('customer');
        $amount = $params->amount('amount', $given);
        $metadata = $params->map('metadata');

        $customer = $this->vault->customer($id, $request->account());
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id, 400, 'customer');
        }
        $email = $params->string('instructions_email') ?? $customer->email
            ?? throw StripeError::rule('Stripe asks the customer by email where the money should go. Give the customer an email address, or send instructions_email.');
        $available = $this->cash->holds($id, $request->account(), $currency);
        if ($amount > $available) {
            throw StripeError::rule("The refund of {$amount} is more than the {$available} {$currency} that the customer has left with you.", 'amount');
        }

        $refund = $this->library->add(new Record('refund', Id::make('pyr'), $request->account(), [
            'amount' => $amount,
            'currency' => $currency,
            'customer' => $id,
            'instructions_email' => $email,
            'metadata' => Metadata::merge([], $metadata),
            'status' => 'requires_action',
        ]));
        $refund->values['next_action'] = Refund::asksByEmail($email, $refund->created);
        $this->cash->return($refund);
        $this->events->refundCreated($refund);

        return new Response(200, $refund->toArray($version));
    }

    /** Whether it is one of these, and not what a reversed transfer looks like to a connected account. */
    public static function isOne(Record $refund): bool
    {
        return $refund->text('instructions_email') !== null;
    }

    /**
     * It goes on, or ends. When the customer does not get the money, it is theirs to spend with you again.
     *
     * @param  string|null  $reason  Why it failed.
     */
    public function become(Record $refund, string $status, ?string $reason = null): WebhookEvent
    {
        $before = clone $refund;
        $refund->values['status'] = $status;
        unset($refund->values['next_action']);
        if ($status === 'pending') {
            $refund->values['pending_reason'] = 'processing';
        } else {
            unset($refund->values['pending_reason']);
        }
        if ($reason !== null) {
            $refund->values['failure_reason'] = $reason;
        }
        if (in_array($status, ['canceled', 'failed'], true)) {
            $this->cash->return($refund, isUndone: true);
        }

        return $this->events->refundChanged($before, $refund) ?? throw new LogicException('The refund did not change.');
    }

    /** @return list<Record> Of every account, oldest first. */
    public function all(): array
    {
        return array_values(array_filter($this->library->everywhere('refund'), self::isOne(...)));
    }
}
