<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The exchange rates that a test gave, as Stripe's older list of rates shows them. It follows Stripe's documentation only, because Stripe no
 * longer opens this list to new accounts.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/exchange_rates
 */
final readonly class ExchangeRateList implements Endpoints
{
    private const PATH = '/v1/exchange_rates';

    /** "The default is the max." */
    private const MOST = 100;

    public function __construct(private ExchangeRates $rates) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::PATH);
                $all = [];
                foreach ($this->currencies() as $currency) {
                    $all[$currency] = $this->of($currency);
                }
                if ($all === []) {
                    throw self::unknown($request);
                }

                return Page::inOrder(
                    $all, fn (): bool => true, fn (Record $rate): array => $rate->toArray($version), Parameters::ofPage($request), $request->path,
                    fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'exchange rate', $id, $name), self::MOST,
                );
            },
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');
                if (! ChargeLimits::isCurrency($id)) {
                    throw StripeError::noSuch(404, 'exchange rate', $id, 'rate_id');
                }

                return new Response(200, in_array($id, $this->currencies(), true) ? $this->of($id)->toArray($version) : throw self::unknown($request));
            },
        ];
    }

    /** How much of the second currency one of the first makes, such as 0.92, or null when the test did not say. */
    public function between(string $from, string $to): ?float
    {
        $given = $this->rates->find($from, $to);
        $back = $this->rates->find($to, $from);

        return match (true) {
            $from === $to => 1.0,
            $given !== null => (float) $given,
            $back !== null => 1 / (float) $back,
            AccountSettings::current()->settlement->knows($from) && AccountSettings::current()->settlement->knows($to) => (float) AccountSettings::current()->settlement->between($from, $to) * 10 ** (ChargeLimits::places($from) - ChargeLimits::places($to)),
            default => null,
        };
    }

    /**
     * How many of the smallest unit of one currency the smallest unit of another makes, as Sigma has it: 1.62 yen for a cent.
     *
     * @return array<string, array<string, float>>
     */
    public function inSmallestUnits(): array
    {
        $all = [];
        foreach ($this->currencies() as $from) {
            foreach ($this->currencies() as $to) {
                $rate = $this->between($from, $to);
                if ($rate !== null) {
                    $all[$from][$to] = $rate * 10 ** (ChargeLimits::places($to) - ChargeLimits::places($from));
                }
            }
        }

        return $all === [] ? throw new StripeFakeException('the test gave no exchange rates. Give them with hasExchangeRate() or settlesIn()') : $all;
    }

    private function of(string $currency): Record
    {
        $rates = [];
        foreach ($this->currencies() as $other) {
            $rate = $this->between($currency, $other);
            if ($rate !== null && $other !== $currency) {
                $rates[$other] = round($rate, 10);
            }
        }

        return new Record('exchange_rate', $currency, null, ['rates' => $rates]);
    }

    /** @return list<string> */
    private function currencies(): array
    {
        $all = array_unique([...$this->rates->currencies(), ...AccountSettings::current()->settlement->currencies()]);
        sort($all);

        return $all;
    }

    private static function unknown(RecordedRequest $request): UnsupportedRequest
    {
        return UnsupportedRequest::detail($request->method, $request->path, 'exchange rates that the test has not given with hasExchangeRate() or settlesIn()');
    }
}
