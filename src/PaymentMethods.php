<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The PaymentMethod endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class PaymentMethods
{
    private const RETRIEVE = 'GET /v1/payment_methods/{payment_method}';

    private const ATTACH = 'POST /v1/payment_methods/{payment_method}/attach';

    private const DETACH = 'POST /v1/payment_methods/{payment_method}/detach';

    public function __construct(private Vault $vault) {}

    /** @link https://docs.stripe.com/api/payment_methods/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $params = Parameters::read($request, $version, self::RETRIEVE, []);

        return new Response(200, $this->vault->find($id, $request->account(), $params, isInPath: true)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_methods/attach */
    public function attach(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::ATTACH, ['customer']);
        $customer = $this->vault->customerFrom($params, $request->account()) ?? throw StripeError::missingCustomerToAttach();
        $card = $this->vault->find($id, $request->account(), $params, isInPath: true);
        $this->vault->attach($card, $customer, $params);

        return new Response(200, $card->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payment_methods/detach */
    public function detach(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::DETACH, []);
        $card = $this->vault->find($id, $request->account(), $params, isInPath: true);
        if ($card->customer === null) {
            throw StripeError::notAttached($id);
        }
        $this->vault->detach($card);

        return new Response(200, $card->toArray($version));
    }
}
