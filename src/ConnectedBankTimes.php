<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens to a bank account that a customer connected with Financial Connections.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/financial-connections/webhooks
 */
final readonly class ConnectedBankTimes
{
    /** The ID of the account, which starts with fca_. */
    public string $id;

    /** @internal */
    public function __construct(private FinancialConnections $connections, private Events $events, private Record $account)
    {
        $this->id = $account->id;
    }

    /**
     * The bank says how much money there is.
     *
     * @param  int|null  $available  What the customer can spend. The same as $current when null.
     */
    public function refreshesBalance(int $current, ?int $available = null, string $currency = 'usd'): WebhookEvent
    {
        $isCredit = $this->account->text('category') === 'credit';

        return $this->end('balance', fn (): array => ['balance' => [
            'as_of' => Clock::now(),
            'current' => [$currency => $current],
            'type' => $isCredit ? 'credit' : 'cash',
        ] + ($isCredit ? ['credit' => ['used' => [$currency => $current]]] : ['cash' => ['available' => [$currency => $available ?? $current]]])]);
    }

    /**
     * The bank says whose account it is.
     *
     * @param  list<array{name: string, email?: string|null, phone?: string|null, raw_address?: string|null}>  $owners  Jenny Rosen of Stripe's documentation when empty.
     */
    public function refreshesOwnership(array $owners = []): WebhookEvent
    {
        return $this->end('ownership', fn (): array => ['ownership' => $this->connections->own($this->account, $owners === [] ? [['name' => 'Jenny Rosen', 'email' => 'jenny.rosen@example.com']] : $owners)]);
    }

    /**
     * The bank says what was paid. When your application subscribed to the transactions, this happens every day and needs no request.
     *
     * @param  list<array{amount?: int, currency?: string, description?: string, id?: string, status?: 'pending'|'posted'|'void', transacted_at?: int}>  $transactions  An amount below zero left the account. Give the ID of an earlier transaction to change it.
     */
    public function refreshesTransactions(array $transactions): WebhookEvent
    {
        foreach ($transactions as $transaction) {
            if (! isset($transaction['amount']) && ! isset($transaction['id'])) {
                throw new StripeFakeException('A transaction needs an amount.');
            }
        }
        if (in_array('transactions', $this->account->map('subscriptions'), true)) {
            $this->connections->startRefresh($this->account, 'transactions');
        }

        return $this->end('transactions', function () use ($transactions): array {
            foreach ($transactions as $transaction) {
                $this->connections->addTransaction($this->account, $transaction);
            }

            return [];
        });
    }

    /**
     * The bank did not answer.
     *
     * @param  'balance'|'ownership'|'transactions'  $feature
     */
    public function failsToRefresh(string $feature): WebhookEvent
    {
        return $this->end($feature, fn (): null => null);
    }

    /** Stripe lost access to the account, for example because the customer changed their password. */
    public function isDeactivated(): WebhookEvent
    {
        $this->ensureStatus('active');
        $this->connections->turn($this->account, 'inactive');

        return $this->last('deactivated');
    }

    /** The customer connected it again. */
    public function isReactivated(): WebhookEvent
    {
        $this->ensureStatus('inactive');
        $this->connections->turn($this->account, 'active');

        return $this->last('reactivated');
    }

    /** The customer disconnected it on Stripe's page. */
    public function isDisconnected(): WebhookEvent
    {
        if ($this->account->text('status') === 'disconnected') {
            throw new StripeFakeException("The account {$this->id} is disconnected already.");
        }
        $this->events->afterwards(fn () => $this->connections->disconnect($this->account));

        return $this->last('disconnected');
    }

    /**
     * @param  'balance'|'ownership'|'transactions'  $feature
     * @param  callable(): (array<string, mixed>|null)  $find  What the bank says. Null when it does not answer.
     */
    private function end(string $feature, callable $find): WebhookEvent
    {
        $this->ensureStatus('active');
        if (! FinancialConnections::isAsked($this->account, $feature)) {
            throw new StripeFakeException("Nobody asked for the {$feature} of the account {$this->id}. Your application asks with prefetch in the session, or with a refresh of the account.");
        }
        $this->connections->endRefresh($this->account, $feature, $find());

        return $this->last("refreshed_{$feature}");
    }

    private function last(string $event): WebhookEvent
    {
        return $this->events->last(FinancialConnections::ACCOUNT.".{$event}");
    }

    private function ensureStatus(string $wanted): void
    {
        $status = $this->account->text('status');
        if ($status !== $wanted) {
            throw new StripeFakeException("The account {$this->id} is {$status}, not {$wanted}.");
        }
    }
}
