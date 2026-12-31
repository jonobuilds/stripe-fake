<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What Stripe's form in the browser collected, so that a server can confirm a payment with it. In a test, the server makes one itself.
 *
 * Checked in Stripe test mode on 2026-12-28 and 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/finalize-payments-on-the-server
 */
final readonly class ConfirmationTokens implements Endpoints
{
    private const CREATE = 'POST /v1/test_helpers/confirmation_tokens';

    private const RETRIEVE = 'GET /v1/confirmation_tokens/{id}';

    private const HOURS = 12;

    public function __construct(private Library $library, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::CREATE => $this->create(...), self::RETRIEVE => $this->retrieve(...)];
    }

    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::CREATE);
        $params = Parameters::ofPage($request);
        // Checked in Stripe test mode on 2026-12-31, like the other types and what the customer agrees to.
        if (isset($given['payment_method'], $given['payment_method_data'])) {
            throw StripeError::refusedValue('Send either payment_method or payment_method_data, not both.', 'payment_method');
        }
        if (isset($given['payment_method_data'])) {
            $data = $params->nested('payment_method_data', null);
            $data->required('type');
            $card = $this->vault->makeFromDetails((string) PaymentTypes::ofMethod($data), $request->account(), $data, $version);
        } else {
            $card = $this->vault->find($params->string('payment_method') ?? throw StripeError::refusedValue('A confirmation token needs payment_method or payment_method_data.'), $request->account(), $params);
        }
        $options = is_array($given['payment_method_options'] ?? null) ? $given['payment_method_options'] : null;
        $token = $this->library->add(new Record('confirmation_token', Id::make('ctoken'), $request->account(), [
            'expires_at' => Clock::now() + self::HOURS * 3600,
            'mandate_data' => $card->type() === PaymentTypes::CARD ? null : ['customer_acceptance' => ['online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'stripe-fake'], 'type' => 'online']],
            'payment_intent' => null,
            'payment_method_options' => $options === null ? null : ['card' => ['cvc_token' => null] + (is_array($options['card'] ?? null) ? $options['card'] : [])],
            'payment_method_preview' => $card->preview($version),
            'return_url' => $given['return_url'] ?? null,
            'setup_future_usage' => $given['setup_future_usage'] ?? null,
            'setup_intent' => null,
            'shipping' => $given['shipping'] ?? null,
            'use_stripe_sdk' => true,
            'card' => $card->id,
        ]));

        return new Response(200, $token->toArray($version));
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, self::RETRIEVE);
        $token = $this->library->record('confirmation_token', $id, $request->account()) ?? throw StripeError::noSuch(404, 'confirmation_token', $id, 'confirmation_token');
        $card = $this->vault->card($token->text('card'));
        if ($card !== null) {
            $token->values['payment_method_preview'] = $card->preview($version); // A payment checks the card.
        }

        return new Response(200, $token->toArray($version));
    }

    /**
     * The request to confirm a payment or a setup, as if it had named the card itself.
     *
     * @param  'payment_intent'|'setup_intent'  $kind
     * @param  string|null  $usage  Of a setup.
     */
    public function replace(RecordedRequest $request, string $kind, ?string $usage = null): RecordedRequest
    {
        $id = $request->params['confirmation_token'] ?? null;
        if (! is_string($id)) {
            return $request;
        }
        $token = $this->library->record('confirmation_token', $id, $request->account()) ?? throw StripeError::noSuch(400, 'confirmation_token', $id, 'confirmation_token');
        if ($token->text('payment_intent') !== null || $token->text('setup_intent') !== null) {
            throw StripeError::rule("The confirmation token {$id} was used already.", code: "{$kind}_confirmation_token_invalid");
        }

        if (Clock::now() >= $token->number('expires_at')) { // https://docs.stripe.com/api/confirmation_tokens/object#confirmation_token_object-expires_at
            throw StripeError::rule("The confirmation token {$id} has expired. It can be used for ".self::HOURS.' hours.', code: "{$kind}_confirmation_token_invalid");
        }
        if ($kind === 'setup_intent' && ($token->text('setup_future_usage') ?? '') !== $usage) {
            // The customer has to agree to it in the browser. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::rule("The confirmation token {$id} was made without the setup_future_usage of the SetupIntent.", 'setup_future_usage');
        }

        return $request->without('confirmation_token')->with(array_filter([
            'payment_method' => $token->text('card'),
            'return_url' => $token->text('return_url'),
            'use_stripe_sdk' => 'true', // Checked in Stripe test mode on 2026-12-30.
            'setup_future_usage' => $kind === 'payment_intent' ? $token->text('setup_future_usage') : null,
            'shipping' => $kind === 'payment_intent' ? $token->map('shipping') : null,
            'mandate_data' => $token->map('mandate_data'),
            'payment_method_options' => array_filter(['card' => array_filter(is_array($token->map('payment_method_options')['card'] ?? null) ? $token->map('payment_method_options')['card'] : [])]) + (is_array($request->params['payment_method_options'] ?? null) ? $request->params['payment_method_options'] : []),
        ], fn (string|array|null $value): bool => $value !== null && $value !== []));
    }

    /**
     * Stripe wants the browser and the server to choose the ways to pay alike.
     *
     * Compared with Stripe.js in test mode on 2026-12-30 for allowed_payment_method_types. The other way round is not checked.
     *
     * @param  array{enabled: bool, allow_redirects: string}|null  $automatic
     */
    public function ensureFits(RecordedRequest $request, ?array $automatic): void
    {
        $id = $request->params['confirmation_token'] ?? null;
        $named = is_string($id) ? $this->library->record('confirmation_token', $id, $request->account())?->text('types_named_by') : null;
        if ($named !== null && ($automatic['enabled'] ?? false)) {
            throw StripeError::rule("Stripe Elements collected payment details using {$named}, but the PaymentIntent or SetupIntent uses automatic payment methods. When creating the intent, set {$named} to include every payment method type specified in Elements.");
        }
    }

    /** @param  'payment_intent'|'setup_intent'  $kind */
    public function wasUsed(RecordedRequest $request, string $kind, string $id): void
    {
        $name = $request->params['confirmation_token'] ?? null;
        $token = is_string($name) ? $this->library->record('confirmation_token', $name, $request->account()) : null;
        if ($token !== null) {
            $token->values[$kind] = $id;
        }
    }
}
