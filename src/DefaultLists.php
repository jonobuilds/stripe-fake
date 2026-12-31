<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The allow and block lists that every account has from Stripe, and what ends up in them.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/lists#default-lists
 */
final readonly class DefaultLists
{
    public const KIND = 'radar.value_list';

    public const ITEM = 'radar.value_list_item';

    /** Name and type of each, in the order in which Stripe lists them. */
    private const LISTS = [
        'us_bank_account_fingerprint' => ['ACH Direct Debit fingerprint', 'us_bank_account_fingerprint'],
        'sepa_debit_fingerprint' => ['SEPA Direct Debit fingerprint', 'sepa_debit_fingerprint'],
        'crypto_fingerprint' => ['Crypto wallet fingerprint', 'crypto_fingerprint'],
        'email_domain' => ['Email domain', 'string'],
        'email' => ['Email', 'email'],
        'customer_id' => ['Customer ID', 'customer_id'],
        'client_ip_country' => ['Client IP country', 'country'],
        'client_ip_address' => ['Client IP address', 'ip_address'],
        'charge_description' => ['Charge description', 'case_sensitive_string'],
        'card_country' => ['Card country', 'country'],
        'card_fingerprint' => ['Card fingerprint', 'card_fingerprint'],
        'card_bin' => ['Card BIN', 'card_bin'],
    ];

    /** The attribute of a payment that each list is about, in the order of the rule. */
    private const ATTRIBUTES = [
        'charge_description' => 'charge_description', 'client_ip_country' => 'ip_country', 'card_country' => 'card_country', 'email_domain' => 'email_domain', 'client_ip_address' => 'ip_address', 'card_bin' => 'card_bin',
        'email' => 'email', 'card_fingerprint' => 'card_fingerprint', 'customer_id' => 'customer', 'crypto_fingerprint' => 'crypto_fingerprint', 'sepa_debit_fingerprint' => 'sepa_debit_fingerprint', 'us_bank_account_fingerprint' => 'us_bank_account_fingerprint',
    ];

    /** A payment intent with a description from the list goes through all the same, and the last ones are not about cards. */
    private const NOT_FOR_CARDS = ['charge_description', 'crypto_fingerprint', 'sepa_debit_fingerprint', 'us_bank_account_fingerprint'];

    public function __construct(private Library $library) {}

    /** Puts them in the account, before anyone looks. */
    public function open(?string $account): void
    {
        if ($this->library->record(self::KIND, self::id('card_bin_blocklist', $account), $account) !== null) {
            return;
        }
        foreach (['block', 'allow'] as $side) {
            $lists = self::LISTS;
            if ($side === 'block') { // The countries come after the cards there.
                unset($lists['card_country'], $lists['card_bin']);
                $lists += self::LISTS;
            }
            foreach (array_reverse($lists) as $name => [$title, $type]) { // The newest is listed first.
                $alias = "{$name}_{$side}list";
                $id = self::id($alias, $account);
                $this->library->add(new Record(self::KIND, $id, $account, [
                    'alias' => $alias, 'created_by' => 'Stripe', 'item_type' => $type, 'metadata' => [], 'name' => "{$title} {$side} list",
                    'list_items' => new Contents(fn (): array => $this->items($id, $account), "/v1/radar/value_list_items?value_list={$id}", hasTotal: false),
                ]));
            }
        }
    }

    public static function isAlias(string $alias): bool
    {
        return preg_match('/^(\w+)_(allow|block)list$/D', $alias, $of) === 1 && isset(self::LISTS[$of[1]]);
    }

    /** @return array<string, Record> */
    public function items(string $list, ?string $account): array
    {
        return array_filter($this->library->records(self::ITEM, $account), fn (Record $item): bool => $item->text('value_list') === $list);
    }

    /**
     * What the owner of the account says about a payment teaches Radar who to stop.
     *
     * @param  string|null  $report  What was said: fraudulent or safe.
     */
    public function learn(Charge $charge, ?string $report): void
    {
        if (! in_array($report, ['fraudulent', 'safe'], true)) {
            return;
        }
        $payment = $charge->payment;
        $side = $report === 'safe' ? 'allowlist' : 'blocklist';
        $customer = $payment->customer === null ? null : $this->library->find('customer', $payment->customer, $payment->account);
        foreach ([$charge->method()->billingDetails->email(), $customer instanceof Customer ? $customer->email : null, $charge->receiptEmail] as $email) {
            $this->put("email_{$side}", $email, $payment->account);
        }
        if ($charge->type() === PaymentTypes::CARD) {
            $this->put("card_fingerprint_{$side}", $charge->method()->fingerprint(), $payment->account);
        }
    }

    /**
     * Whether a payment by card is in one of the lists.
     *
     * @param  string  $side  allowlist or blocklist.
     */
    public function hold(string $side, RadarFacts $facts, ?string $account): bool
    {
        foreach (array_diff_key(self::ATTRIBUTES, array_flip(self::NOT_FOR_CARDS)) as $name => $attribute) {
            $values = array_values(array_map(fn (Record $item): string => (string) $item->text('value'), $this->items(self::id("{$name}_{$side}", $account), $account)));
            if ($values !== [] && (new RadarRule("Block if :{$attribute}: in @{$name}_{$side}"))->matches($facts->find(...), fn (): array => $values)) {
                return true;
            }
        }

        return false;
    }

    /** The rule about these lists, as Stripe writes it. */
    public static function predicate(string $side): string
    {
        return implode(' or ', array_map(fn (string $name, string $attribute): string => ":{$attribute}: in @{$name}_{$side}", array_keys(self::ATTRIBUTES), self::ATTRIBUTES));
    }

    private function put(string $alias, ?string $value, ?string $account): void
    {
        $this->open($account);
        $list = self::id($alias, $account);
        if ($value !== null && $value !== '' && ! in_array($value, array_map(fn (Record $item): ?string => $item->text('value'), $this->items($list, $account)), true)) {
            $this->library->add(new Record(self::ITEM, Id::make('rsli'), $account, ['created_by' => 'API', 'value' => $value, 'value_list' => $list]));
        }
    }

    private static function id(string $alias, ?string $account): string
    {
        return 'rsl_test_'.substr(hash('sha256', "{$account} {$alias}"), 0, 24);
    }
}
